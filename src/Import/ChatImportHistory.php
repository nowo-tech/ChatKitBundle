<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Import;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Command\ChatSortKeyBackfillCommand;
use Nowo\ChatKitBundle\Contract\ChatHistoryReplacePolicyInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Entity\ChatAttachment;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatImportChannel;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

use function array_chunk;
use function array_map;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function intval;
use function ksort;
use function max;
use function sort;
use function sprintf;

/**
 * 2.45 (D5–D7): the units of work of a `merge` or `replace` import into a kept channel that holds native messages. The
 * import facade runs each of them in its own transaction, under the run's lease; every step is bounded
 * (`import.merge_batch` top-level messages with their replies), idempotent and checkpointed on the run's channel row,
 * so a killed worker's step rolls back and the next call does it again.
 *
 * Rows only change conversation: a moved message keeps its id, author, time, sort key, reactions, pins, links, saved
 * rows, thread reads and mentions (they hang on the message id); the import mappings follow (`container_id`).
 *
 * Locks (house rule): the first statements of a unit are the locks, channel rows in id order then conversations in id
 * order, and no unit takes a locking read on message rows before an insert. A native send takes the channel row shared
 * and its conversation exclusive, so a merge step takes the target channel shared too and never the target
 * conversation exclusive: on MySQL / MariaDB it takes it shared first (the foreign-key check of the moved rows would take
 * it anyway, later); on PostgreSQL the foreign-key check does not wait on a sender, so nothing is taken.
 *
 * Stateless (FrankenPHP worker mode without a kernel reset).
 *
 * @internal
 */
final readonly class ChatImportHistory
{
    /** The system line posted at the seal of a `replace`. */
    public const string REPLACED_LINE_KEY = 'chat.import.replaced_line';

    /** The system line posted when a history snapshot is restored. */
    public const string RESTORED_LINE_KEY = 'chat.import.restored_line';

    /** Ids per UPDATE … IN (…). */
    private const int CHUNK = 500;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's entity manager
     * @param ChatChannelRepository $channels Channel rows and their locks
     * @param ChatConversationRepository $conversations Conversation rows and their locks
     * @param ChatImportRefRepository $refs The import mappings
     * @param ChatOwnedChannels $owned The owned channels (trash days)
     * @param ChatHistoryReplacePolicyInterface|null $replacePolicy `import.replace_policy` (null: replace refused)
     * @param ClockInterface $clock The clock
     * @param int $mergeBatch `import.merge_batch`
     * @param int $maxPins `max_pins`
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatChannelRepository $channels,
        private ChatConversationRepository $conversations,
        private ChatImportRefRepository $refs,
        private ChatOwnedChannels $owned,
        private ?ChatHistoryReplacePolicyInterface $replacePolicy = null,
        private ClockInterface $clock = new Clock(),
        private int $mergeBatch = 500,
        private int $maxPins = 20,
    ) {
    }

    /**
     * Inside the upsert's unit (the target channel and its conversation locked, read again): the run's first upsert of a
     * kept channel in `merge` or `replace` mode. `merge` creates the hidden staging channel the chunks write into (the
     * target stays visible and writable); `replace` asks the host's port, hides the target and creates the trashed
     * snapshot its history moves into.
     *
     * @throws ChatImportException `import_disabled` (the sort-key backfill has not finished for the channel),
     *                             `replace_forbidden`
     */
    public function start(ChatImport $run, ChatChannel $target, ChatImportNativeMode $mode, DateTimeImmutable $now): ChatImportChannel
    {
        $conversation = $target->getConversation();
        if (!ChatSortKeyBackfillCommand::isFilled($this->entityManager, (int) $conversation->getId())) {
            // Q-MG-17: the channel's rows have no timeline position yet (nowo:chat:sort-key-backfill).
            throw new ChatImportException(ChatImportException::IMPORT_DISABLED);
        }
        if ($mode === ChatImportNativeMode::Replace) {
            $this->assertMayReplace($run, $target);
        }
        $shadowConversation = ChatConversation::channel($this->owned->prefix() . Uuid::v7()->toRfc4122(), $now);
        $this->entityManager->persist($shadowConversation);
        $shadow = $mode === ChatImportNativeMode::Merge ? ChatChannel::staging($target, $shadowConversation, $now) : ChatChannel::snapshot($target, $shadowConversation, $now);
        $this->entityManager->persist($shadow);
        $this->entityManager->flush(); // @phpstan-ignore frankenphp.worker.noFlushWithoutClosedManagerRecovery (the facade runs every unit through ChatKitWrites::runRecovering)
        $runChannel = new ChatImportChannel($run, $target, ChatImportChannel::TARGET_EXISTING);
        $runChannel->begin($mode->value, $mode === ChatImportNativeMode::Merge ? ChatImportChannel::IMPORTING : ChatImportChannel::CLEARING, (int) $shadow->getId());
        $this->entityManager->persist($runChannel);
        if ($mode === ChatImportNativeMode::Replace) {
            // FR-MG-201: hidden for the whole swap (one consistent history at a time, Q-MG-8).
            $target->importing(true);
        }

        return $runChannel;
    }

    /**
     * The shadow channel of a run's channel (staging or snapshot); null once it is gone.
     */
    public function shadowOf(ChatImportChannel $runChannel): ?ChatChannel
    {
        $id = $runChannel->getShadowChannelId();

        return $id === null ? null : $this->channels->find($id);
    }

    /**
     * Rows still to move in the pending phase (0 when none).
     */
    public function remaining(ChatImportChannel $runChannel): int
    {
        $shadow = $this->shadowOf($runChannel);
        $from   = match ($runChannel->getPhase()) {
            ChatImportChannel::MERGING, ChatImportChannel::RESTORING => $shadow?->getConversation(),
            ChatImportChannel::CLEARING                              => $runChannel->getChannel()->getConversation(),
            default                                                  => null,
        };

        return $from instanceof ChatConversation ? $this->count((int) $from->getId()) : 0;
    }

    /**
     * The unit that starts a merge seal (`phase: merging`): counts the target's native rows once (`nativeKept`).
     *
     * @throws ChatImportException `channel_sealed`
     */
    public function beginMerge(ChatImportChannel $runChannel): ChatImportChannel
    {
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        $target     = $runChannel->getChannel();
        $this->channels->lockSharedArchived($target);
        $this->lockIds([$runChannel->getShadowChannelId()]);
        $this->entityManager->refresh($runChannel);
        if (!$runChannel->isImporting()) {
            throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
        }
        if ($runChannel->getPhase() === ChatImportChannel::IMPORTING) {
            $natives = (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE conversation_id = ? AND history = ?', [(int) $target->getConversation()->getId(), false], [ParameterType::INTEGER, ParameterType::BOOLEAN]);
            $runChannel->count(['nativeKept' => $natives]);
            $runChannel->enter(ChatImportChannel::MERGING);
        }

        return $runChannel;
    }

    /**
     * One merge step (FR-MG-103): the next staged rows move into the target. The target channel is locked shared (as
     * a native send does), the staging channel and conversation exclusive; the target conversation is never locked
     * exclusive, so native sends go on.
     *
     * @return bool Whether the staging conversation is empty now (the last unit may run)
     */
    public function mergeStep(ChatImportChannel $runChannel): bool
    {
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        $target     = $runChannel->getChannel();
        $shadow     = $this->shadowOf($runChannel);
        $this->channels->lockSharedArchived($target);
        if (!$shadow instanceof ChatChannel) {
            $this->entityManager->refresh($runChannel);

            return true;
        }
        $this->lockIds([(int) $shadow->getId()]);
        if (!$this->entityManager->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // Taken in the house order now rather than by the foreign-key check of the first UPDATE.
            $this->conversations->lockActivity($target->getConversation(), true);
        }
        $this->conversations->lockActivity($shadow->getConversation());
        $this->entityManager->refresh($runChannel);
        if ($runChannel->getPhase() !== ChatImportChannel::MERGING) {
            return true;
        }
        $moved = $this->move((int) $shadow->getConversation()->getId(), (int) $target->getConversation()->getId());
        if ($moved !== []) {
            $runChannel->count(['merged' => count($moved)]);
            $runChannel->checkpoint(max($moved));
        }

        return $this->count((int) $shadow->getConversation()->getId()) === 0;
    }

    /**
     * The merge's last unit (FR-MG-104): thread counters of the moved threads, the pin cap on imported pins only, the
     * import line (history), the activity time forward only, the staging channel and conversation deleted, sealed.
     *
     * @return bool False when staged rows are still left (more steps first)
     */
    public function finishMerge(ChatImport $run, ChatImportChannel $runChannel, string $lineKey): bool
    {
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        $target     = $runChannel->getChannel();
        $shadow     = $this->shadowOf($runChannel);
        $this->lockIds([(int) $target->getId(), $shadow?->getId()]);
        $conversation = $target->getConversation();
        $stored       = $this->conversations->lockActivity($conversation);
        if ($shadow instanceof ChatChannel) {
            $this->conversations->lockActivity($shadow->getConversation());
        }
        $this->entityManager->refresh($runChannel);
        $this->entityManager->refresh($conversation);
        if ($runChannel->getPhase() !== ChatImportChannel::MERGING) {
            throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
        }
        if ($shadow instanceof ChatChannel && $this->count((int) $shadow->getConversation()->getId()) > 0) {
            return false;
        }
        $now = $this->clock->now();
        $id  = (int) $conversation->getId();
        $this->recountThreads($id, true);
        $runChannel->count(['pinsDroppedImported' => $this->capImportedPins($id)]);
        $placeholders = ($runChannel->getCounts()['placeholders'] ?? 0) - ($runChannel->getCounts()['placeholdersFilled'] ?? 0);
        $runChannel->count(['placeholdersEmpty' => $placeholders]);
        // Q-I-17: "Imported from <source> on <date>", as history (never unread, never the list preview: D4).
        $line = ChatMessage::importLine($conversation, $lineKey, NowoChatKitBundle::TRANSLATION_DOMAIN, $run->getSource(), $now);
        $line->markHistory();
        $this->entityManager->persist($line);
        $this->entityManager->flush(); // @phpstan-ignore frankenphp.worker.noFlushWithoutClosedManagerRecovery (the facade runs every unit through ChatKitWrites::runRecovering)
        // FR-MG-010: forward only.
        $newest = $runChannel->getNewestCreatedAt();
        if ($newest instanceof DateTimeImmutable && (!$stored instanceof DateTimeImmutable || $newest > $stored)) {
            $conversation->touch($newest);
        }
        if ($shadow instanceof ChatChannel) {
            $this->dropShadow($shadow);
        }
        $runChannel->dropShadow();
        $runChannel->seal($now);

        return true;
    }

    /**
     * Inside the discard's unit (the target and the staging locked): a merge whose seal has not started drops the
     * staging channel; its conversation is purged after the commit (returned).
     *
     * @throws ChatImportException `channel_busy` once the seal started moving rows (FR-MG-105)
     */
    public function discardMerge(ChatImportChannel $runChannel): ?string
    {
        if ($runChannel->getPhase() === ChatImportChannel::MERGING) {
            throw new ChatImportException(ChatImportException::CHANNEL_BUSY);
        }
        $shadow = $this->shadowOf($runChannel);
        $uuid   = null;
        if ($shadow instanceof ChatChannel) {
            $uuid = $shadow->getConversation()->getUuid();
            $this->refs->deleteContainer(ChatImportRef::MESSAGE, (int) $shadow->getConversation()->getId());
            $this->entityManager->createQueryBuilder()->delete(ChatChannel::class, 'ch')->where('ch.id = :id')->setParameter('id', $shadow->getId())->getQuery()->execute();
            ChatKitManagedRows::forgetGone($this->entityManager, [ChatChannel::class]);
        }
        $runChannel->dropShadow();
        $runChannel->discard();

        return $uuid;
    }

    /**
     * One clearing step of a `replace` (FR-MG-202): the next rows of the hidden target move into the snapshot; the
     * host's port is asked again on the first step, under the locks. With none left the phase is `importing` and the
     * read floor is reset (cursors stay: they are ids and only move forward).
     *
     * @throws ChatImportException `replace_forbidden`, `channel_sealed`
     *
     * @return bool Whether the clear is over
     */
    public function clearStep(ChatImport $run, ChatImportChannel $runChannel): bool
    {
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        $target     = $runChannel->getChannel();
        $shadow     = $this->shadowOf($runChannel) ?? throw new ChatImportException(ChatImportException::CHANNEL_NOT_FOUND);
        $this->lockIds([(int) $target->getId(), (int) $shadow->getId()]);
        $conversation = $target->getConversation();
        $this->lockConversations([$conversation, $shadow->getConversation()]);
        $this->entityManager->refresh($runChannel);
        $this->entityManager->refresh($target);
        if ($runChannel->getPhase() !== ChatImportChannel::CLEARING) {
            return true;
        }
        if ($runChannel->getCheckpointId() === 0) {
            // A hold placed since the upsert wins (section 4.3).
            $this->assertMayReplace($run, $target);
        }
        $from  = (int) $conversation->getId();
        $to    = (int) $shadow->getConversation()->getId();
        $moved = $this->move($from, $to);
        if ($moved !== []) {
            $runChannel->count($this->clearedCounts($moved, $to));
            $runChannel->checkpoint(max($moved));
        }
        if ($this->count($from) > 0) {
            return false;
        }
        $runChannel->enter(ChatImportChannel::IMPORTING);
        $runChannel->checkpoint(1);
        $this->entityManager->refresh($conversation);
        $conversation->resetImportFloor();

        return true;
    }

    /**
     * Inside the seal's unit of a `replace` (the target and its conversation locked): the "history replaced" line
     * (history, never unread nor notified: Q-MG-9), with the counts and the snapshot's purge date.
     */
    public function replacedLine(ChatImport $run, ChatImportChannel $runChannel, DateTimeImmutable $now): void
    {
        $conversation = $runChannel->getChannel()->getConversation();
        $counts       = $runChannel->getCounts();
        $purgeAt      = $now->modify(sprintf('+%d days', $this->owned->trashDays()));
        $line         = ChatMessage::system($conversation, self::REPLACED_LINE_KEY, NowoChatKitBundle::TRANSLATION_DOMAIN, [
            'source'   => $run->getSource(),
            'date'     => $now->format('Y-m-d'),
            'purgeAt'  => $purgeAt->format('Y-m-d'),
            'cleared'  => (string) ($counts['cleared'] ?? 0),
            'imported' => (string) (($counts['messages'] ?? 0) + ($counts['replies'] ?? 0)),
        ], $now);
        $line->markHistory();
        $this->entityManager->persist($line);
    }

    /**
     * Inside the discard's unit of a `replace` (FR-MG-206): the rows this run imported go (as a spec 024 discard of a
     * delta), then the restoring phase starts (or, with nothing put aside yet, the snapshot goes at once).
     *
     * @param list<int> $written The ids of the rows the run wrote into the target
     */
    public function beginRestore(ChatImportChannel $runChannel, array $written): void
    {
        if ($written !== []) {
            $this->refs->deleteTargets(ChatImportRef::MESSAGE, $written);
            $this->deleteMessages($written);
        }
        $runChannel->enter(ChatImportChannel::RESTORING);
    }

    /**
     * One restoring step (FR-MG-206): the snapshot's rows move back into the target; with none left the snapshot goes,
     * the target is visible again and the run's channel is discarded.
     *
     * @return bool Whether the restore is over
     */
    public function restoreStep(ChatImportChannel $runChannel): bool
    {
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        $target     = $runChannel->getChannel();
        $shadow     = $this->shadowOf($runChannel);
        $this->lockIds([(int) $target->getId(), $shadow?->getId()]);
        $this->lockConversations([$target->getConversation(), $shadow?->getConversation()]);
        $this->entityManager->refresh($runChannel);
        $this->entityManager->refresh($target);
        if ($runChannel->getPhase() !== ChatImportChannel::RESTORING) {
            return true;
        }
        if ($shadow instanceof ChatChannel) {
            $from = (int) $shadow->getConversation()->getId();
            $this->move($from, (int) $target->getConversation()->getId());
            if ($this->count($from) > 0) {
                return false;
            }
            $this->dropShadow($shadow);
        }
        $this->recountThreads((int) $target->getConversation()->getId(), false);
        $runChannel->dropShadow();
        $runChannel->discard();
        $target->importing(false);

        return true;
    }

    /**
     * Moves the next rows of a conversation into another one (no locks: the caller holds them): up to `merge_batch`
     * top-level rows by id with all their replies, or, when only replies are left (replies under a root elsewhere), up
     * to `merge_batch` of them. Their attachments and import mappings follow.
     *
     * @return list<int> The ids moved
     */
    public function move(int $from, int $to): array
    {
        $connection = $this->entityManager->getConnection();
        $table      = $this->table();
        $roots      = array_map(intval(...), $connection->createQueryBuilder()->select('id')->from($table)
            ->where('conversation_id = :c AND thread_root_id IS NULL')->setParameter('c', $from, ParameterType::INTEGER)
            ->orderBy('id', 'ASC')->setMaxResults($this->mergeBatch)->executeQuery()->fetchFirstColumn());
        $ids = $roots;
        if ($roots !== []) {
            foreach (array_chunk($roots, self::CHUNK) as $chunk) {
                $ids = array_merge($ids, array_map(intval(...), $connection->fetchFirstColumn('SELECT id FROM ' . $table . ' WHERE conversation_id = ? AND thread_root_id IN (?)', [$from, $chunk], [ParameterType::INTEGER, ArrayParameterType::INTEGER])));
            }
        } else {
            $ids = array_map(intval(...), $connection->createQueryBuilder()->select('id')->from($table)
                ->where('conversation_id = :c')->setParameter('c', $from, ParameterType::INTEGER)
                ->orderBy('id', 'ASC')->setMaxResults($this->mergeBatch)->executeQuery()->fetchFirstColumn());
        }
        if ($ids === []) {
            return [];
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        $attachments = $this->entityManager->getClassMetadata(ChatAttachment::class)->getTableName();
        $refs        = $this->entityManager->getClassMetadata(ChatImportRef::class)->getTableName();
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            // A mapping whose external id the destination maps already is dropped: the destination's row stays the
            // mapped one (a history restore drops such rows before: dropReimported()).
            $externals = $connection->fetchFirstColumn('SELECT external_id FROM ' . $refs . ' WHERE kind = ? AND container_id = ? AND target_id IN (?)', [ChatImportRef::MESSAGE, $from, $chunk], [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::INTEGER]);
            $taken     = $externals === [] ? [] : $connection->fetchFirstColumn('SELECT external_id FROM ' . $refs . ' WHERE kind = ? AND container_id = ? AND external_id IN (?)', [ChatImportRef::MESSAGE, $to, $externals], [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::STRING]);
            if ($taken !== []) {
                $connection->executeStatement('DELETE FROM ' . $refs . ' WHERE kind = ? AND container_id = ? AND external_id IN (?)', [ChatImportRef::MESSAGE, $from, $taken], [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::STRING]);
            }
            $connection->executeStatement('UPDATE ' . $table . ' SET conversation_id = ? WHERE id IN (?)', [$to, $chunk], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
            $connection->executeStatement('UPDATE ' . $attachments . ' SET conversation_id = ? WHERE message_id IN (?)', [$to, $chunk], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
            $connection->executeStatement('UPDATE ' . $refs . ' SET container_id = ? WHERE kind = ? AND container_id = ? AND target_id IN (?)', [$to, ChatImportRef::MESSAGE, $from, $chunk], [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::INTEGER]);
        }
        // The manager may hold some of them (a chunk's rows are released, a host's are not): read them again.
        ChatKitManagedRows::refresh($this->entityManager, ChatMessage::class, $ids);

        return $ids;
    }

    /**
     * FR-MG-208 (Q-MG-12): whether the host holds the snapshot's channel now (the purge keeps it).
     */
    public function holdsPurge(ChatChannel $snapshot): bool
    {
        $of = $snapshot->getShadowOfId();
        if ($snapshot->getShadowKind() !== ChatChannel::SHADOW_HISTORY || $of === null || !$this->replacePolicy instanceof ChatHistoryReplacePolicyInterface) {
            return false;
        }
        $channel = $this->channels->find($of);

        return $channel instanceof ChatChannel && $this->replacePolicy->holdsPurge($snapshot->getScopeKey(), $channel->getUuid());
    }

    /**
     * One unit of a history restore (FR-MG-207): the channel and the snapshot locked (then their conversations), the
     * next rows moved back (natives keep `history = false` and their ids, below the readers' cursors: they come back
     * read; imported rows stay, merged by sort key). The first unit puts the snapshot in the trash again at `$now`, so
     * the purge never takes it while it is being restored. A snapshot row whose source message the newer import brought
     * again (its mapping's external id is mapped in the channel) is not restored: the same message, so nothing is lost
     * and the timeline has no duplicate (its native replies move under the channel's row). With none left the snapshot
     * goes and the "previous history restored" line (history: never unread) is posted.
     *
     * @param int $restored The rows the earlier units moved (for the line)
     *
     * @throws ChatImportException `channel_not_found` when the snapshot was restored, purged or the channel deleted
     *
     * @return array{bool, int, int} Whether it is over, the rows this unit moved, and the snapshot rows it dropped
     */
    public function restoreHistoryStep(ChatChannel $target, ChatChannel $snapshot, bool $first, int $restored, DateTimeImmutable $now): array
    {
        $target   = ChatKitWrites::attach($this->entityManager, $target);
        $snapshot = ChatKitWrites::attach($this->entityManager, $snapshot);
        $this->lockIds([(int) $target->getId(), (int) $snapshot->getId()]);
        $this->lockConversations([$target->getConversation(), $snapshot->getConversation()]);
        $this->entityManager->refresh($target);
        $this->entityManager->refresh($snapshot);
        if (!$snapshot->isDeleted() || $snapshot->isPurging() || $target->isDeleted() || $snapshot->getShadowOfId() !== (int) $target->getId()) {
            throw new ChatImportException(ChatImportException::CHANNEL_NOT_FOUND);
        }
        if ($first) {
            $snapshot->trash($now);
        }
        $from    = (int) $snapshot->getConversation()->getId();
        $into    = (int) $target->getConversation()->getId();
        $dropped = $this->dropReimported($from, $into);
        $moved   = $this->move($from, $into);
        if ($this->count($from) > 0) {
            return [false, count($moved), $dropped];
        }
        $this->recountThreads($into, false);
        $this->dropShadow($snapshot);
        $line = ChatMessage::system($target->getConversation(), self::RESTORED_LINE_KEY, NowoChatKitBundle::TRANSLATION_DOMAIN, ['restored' => (string) ($restored + count($moved))], $now);
        $line->markHistory();
        $this->entityManager->persist($line);

        return [true, count($moved), $dropped];
    }

    /**
     * Inside a restore unit (both conversations locked): up to `merge_batch` rows of `$from` whose import mapping's
     * external id `$into` maps too are deleted, after their replies were moved under the row `$into` maps (a
     * reply's thread follows the same source message).
     *
     * @return int The rows deleted
     */
    private function dropReimported(int $from, int $into): int
    {
        $connection = $this->entityManager->getConnection();
        $refs       = $this->entityManager->getClassMetadata(ChatImportRef::class)->getTableName();
        $pairs      = $connection->fetchAllNumeric(
            'SELECT s.target_id, d.target_id FROM ' . $refs . ' s INNER JOIN ' . $refs . ' d ON d.kind = s.kind AND d.container_id = ? AND d.external_id = s.external_id'
            . ' WHERE s.kind = ? AND s.container_id = ? ORDER BY s.target_id ASC LIMIT ' . $this->mergeBatch,
            [$into, ChatImportRef::MESSAGE, $from],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER],
        );
        if ($pairs === []) {
            return 0;
        }
        $table = $this->table();
        $gone  = [];
        foreach ($pairs as [$source, $kept]) {
            $connection->executeStatement('UPDATE ' . $table . ' SET thread_root_id = ? WHERE conversation_id = ? AND thread_root_id = ?', [(int) $kept, $from, (int) $source], [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER]);
            $gone[] = (int) $source;
        }
        $this->refs->deleteTargets(ChatImportRef::MESSAGE, $gone);
        $this->deleteMessages($gone);

        return count($gone);
    }

    /**
     * @throws ChatImportException `replace_forbidden`
     */
    private function assertMayReplace(ChatImport $run, ChatChannel $target): void
    {
        if (!$this->replacePolicy instanceof ChatHistoryReplacePolicyInterface) {
            throw new ChatImportException(ChatImportException::REPLACE_FORBIDDEN);
        }
        $decision = $this->replacePolicy->mayReplace($run->getStartedBy(), $target->getScopeKey(), $target->getUuid(), $run->getSource());
        if (!$decision->allowed()) {
            throw new ChatImportException(ChatImportException::REPLACE_FORBIDDEN, hostReason: $decision->refusal);
        }
    }

    /**
     * Channel rows locked exclusive in id order (null entries skipped).
     *
     * @param list<int|null> $ids
     */
    private function lockIds(array $ids): void
    {
        $wanted = [];
        foreach ($ids as $id) {
            if ($id !== null) {
                $wanted[] = $id;
            }
        }
        $this->channels->lockIds($wanted);
    }

    /**
     * Conversation rows locked exclusive in id order (null entries skipped).
     *
     * @param list<ChatConversation|null> $conversations
     */
    private function lockConversations(array $conversations): void
    {
        $byId = [];
        foreach ($conversations as $conversation) {
            if ($conversation instanceof ChatConversation) {
                $byId[(int) $conversation->getId()] = $conversation;
            }
        }
        ksort($byId);
        foreach ($byId as $conversation) {
            $this->conversations->lockActivity($conversation);
        }
    }

    /**
     * The rows of a conversation.
     */
    private function count(int $conversationId): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE conversation_id = ?', [$conversationId], [ParameterType::INTEGER]);
    }

    /**
     * Thread counters recomputed: of the roots with a history reply (merge), or of every root (restore).
     */
    private function recountThreads(int $conversationId, bool $historyOnly): void
    {
        $connection = $this->entityManager->getConnection();
        $table      = $this->table();
        $roots      = array_map(intval(...), $connection->fetchFirstColumn(
            'SELECT DISTINCT thread_root_id FROM ' . $table . ' WHERE conversation_id = ? AND thread_root_id IS NOT NULL' . ($historyOnly ? ' AND history = ?' : ''),
            $historyOnly ? [$conversationId, true] : [$conversationId],
            $historyOnly ? [ParameterType::INTEGER, ParameterType::BOOLEAN] : [ParameterType::INTEGER],
        ));
        foreach (array_chunk($roots, self::CHUNK) as $chunk) {
            $threads = $connection->fetchAllAssociative('SELECT thread_root_id AS root_id, COUNT(id) AS reply_count, MAX(created_at) AS last_reply FROM ' . $table . ' WHERE thread_root_id IN (?) GROUP BY thread_root_id', [$chunk], [ArrayParameterType::INTEGER]);
            foreach ($threads as $thread) {
                $connection->executeStatement('UPDATE ' . $table . ' SET thread_reply_count = ?, thread_last_reply_at = ? WHERE id = ?', [(int) $thread['reply_count'], $thread['last_reply'], (int) $thread['root_id']], [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER]);
            }
        }
        ChatKitManagedRows::refresh($this->entityManager, ChatMessage::class, $roots);
    }

    /**
     * FR-MG-008: the newest `max_pins` pins stay; beyond them only imported (history) pins are dropped, never a native
     * one.
     *
     * @return int The imported pins dropped
     */
    private function capImportedPins(int $conversationId): int
    {
        $connection = $this->entityManager->getConnection();
        $table      = $this->table();
        $pins       = $connection->fetchAllAssociative('SELECT id, history FROM ' . $table . ' WHERE conversation_id = ? AND pinned_at IS NOT NULL ORDER BY pinned_at DESC, id DESC', [$conversationId], [ParameterType::INTEGER]);
        $dropped    = [];
        foreach (array_slice($pins, $this->maxPins) as $pin) {
            if ((bool) $pin['history']) {
                $dropped[] = (int) $pin['id'];
            }
        }
        if ($dropped !== []) {
            $connection->executeStatement('UPDATE ' . $table . ' SET pinned_at = NULL, pinned_by_id = NULL WHERE id IN (?)', [$dropped], [ArrayParameterType::INTEGER]);
            ChatKitManagedRows::refresh($this->entityManager, ChatMessage::class, $dropped);
        }

        return count($dropped);
    }

    /**
     * The `cleared*` counts of rows a clearing step moved (now in the snapshot conversation).
     *
     * @param list<int> $ids
     *
     * @return array<string, int>
     */
    private function clearedCounts(array $ids, int $snapshotConversationId): array
    {
        $connection = $this->entityManager->getConnection();
        $table      = $this->table();
        $counts     = ['cleared' => count($ids), 'clearedThreads' => 0, 'clearedPins' => 0, 'clearedReactions' => 0, 'clearedAttachments' => 0];
        $reactions  = $this->entityManager->getClassMetadata(ChatReaction::class)->getTableName();
        $files      = $this->entityManager->getClassMetadata(ChatAttachment::class)->getTableName();
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $counts['clearedThreads'] += (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE id IN (?) AND thread_reply_count > 0', [$chunk], [ArrayParameterType::INTEGER]);
            $counts['clearedPins'] += (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE id IN (?) AND pinned_at IS NOT NULL', [$chunk], [ArrayParameterType::INTEGER]);
            $counts['clearedReactions'] += (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $reactions . ' WHERE message_id IN (?)', [$chunk], [ArrayParameterType::INTEGER]);
            $counts['clearedAttachments'] += (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $files . ' WHERE message_id IN (?) AND conversation_id = ?', [$chunk, $snapshotConversationId], [ArrayParameterType::INTEGER, ParameterType::INTEGER]);
        }

        return $counts;
    }

    /**
     * An empty shadow channel and its conversation deleted (inside the unit).
     */
    private function dropShadow(ChatChannel $shadow): void
    {
        $conversation = $shadow->getConversation();
        $this->refs->deleteContainer(ChatImportRef::MESSAGE, (int) $conversation->getId());
        $qb = $this->entityManager->createQueryBuilder(...);
        $qb()->delete(ChatChannel::class, 'ch')->where('ch.id = :id')->setParameter('id', $shadow->getId())->getQuery()->execute();
        $qb()->delete(ChatConversation::class, 'c')->where('c.id = :id')->setParameter('id', $conversation->getId())->getQuery()->execute();
        ChatKitManagedRows::forgetGone($this->entityManager, [ChatChannel::class, ChatConversation::class]);
    }

    /**
     * Rows deleted with what hangs on them (replies first: the thread root's foreign key).
     *
     * @param list<int> $ids
     */
    private function deleteMessages(array $ids): void
    {
        $qb = $this->entityManager->createQueryBuilder(...);
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ([ChatReaction::class, ChatMessageLink::class] as $class) {
                $qb()->delete($class, 'x')->where('IDENTITY(x.message) IN (:ids)')->setParameter('ids', $chunk)->getQuery()->execute();
            }
        }
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $qb()->delete(ChatMessage::class, 'm')->where('m.id IN (:ids) AND m.threadRoot IS NOT NULL')->setParameter('ids', $chunk)->getQuery()->execute();
        }
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $qb()->delete(ChatMessage::class, 'm')->where('m.id IN (:ids)')->setParameter('ids', $chunk)->getQuery()->execute();
        }
        ChatKitManagedRows::forgetGone($this->entityManager, [ChatMessage::class, ChatReaction::class, ChatMessageLink::class]);
    }

    private function table(): string
    {
        return $this->entityManager->getClassMetadata(ChatMessage::class)->getTableName();
    }
}
