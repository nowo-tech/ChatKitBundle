<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatAttachment;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatImportChannel;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;
use Nowo\ChatKitBundle\Entity\ChatMessageRevision;
use Nowo\ChatKitBundle\Entity\ChatMessageUnfurl;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Entity\ChatThreadRead;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatConversationDeletedEvent;
use Nowo\ChatKitBundle\Hold\ChatPurgeHolds;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportHistory;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Realtime\ChatPublisher;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_map;
use function array_merge;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function intval;
use function max;
use function mb_strlen;
use function mb_substr;
use function min;
use function sprintf;

use const DATE_ATOM;

/**
 * 2.40 (spec 025): deleting a ChatKit-owned channel into a restorable trash, restoring it, and purging it for good.
 *
 * - **Delete** (D1–D2, D4, D7, D9, D10): the channel's admins and the scope's moderators (ChatChannelVoter::DELETE),
 *   with the channel's name typed again; never an undeletable channel (`409 channel_undeletable`) nor one an import is
 *   writing (`409 channel_busy`). One unit of work: the channel row is locked first, then the conversation row (the
 *   order of every channel writer); the rights, the import state and the undeletable mark are read again under the
 *   lock; the row goes to the trash (its name freed), its import mappings are parked. The channel then exists for nobody
 *   (ChatChannel::isHidden()): lists, search, mentions, saved, unread counts and the client API leave it out. After the
 *   commit: a `channel_deleted` realtime hint to everyone it reached (open docks drop it; no notification) and
 *   ChatChannelChangedEvent `deleted` with counts only (messages, members, attachments).
 * - **Restore** (D3, D4): the same people, until the purge. The name comes back when it is still free, else the first
 *   free `name-2`, `name-3` …; parked import mappings are bound again when their key is still free. A name or a key taken
 *   by a concurrent write makes the unique key refuse the unit, which is retried once more with the new state.
 * - **Purge** (D3, D5, D6): channels in the trash for `channels.trash_days`, a chunk of messages per unit of work (each
 *   unit locks the channel row again and stops when it was restored meanwhile), their attachments marked deleted in the
 *   same unit (StorageKit objects removed after the commit), then the channel, its conversation and every row that hangs
 *   on them. Idempotent: a run cut short continues where it stopped.
 *
 * Stateless (FrankenPHP worker mode without a kernel reset): every answer is read again on every call.
 */
final readonly class ChatChannelTrash
{
    /** Messages deleted per unit of work of the purge. */
    public const int PURGE_CHUNK = 500;

    /** The most rows of the *Deleted channels* list. */
    public const int LIST_MAX = 100;

    /** Attempts of a restore whose name or import key a concurrent write took. */
    private const int RESTORE_ATTEMPTS = 3;

    private TransactionRunnerInterface $transactions;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param ChatOwnedChannels $owned Scopes, membership, the undeletable mark and `trash_days`
     * @param ChatChannelVoter $voter DELETE and RESTORE
     * @param ChatChannelRepository $channels The channel rows (locks, trash queries)
     * @param ChatConversationRepository $conversations The conversation row lock
     * @param ChatImportRefRepository $refs The import mappings (parked, bound again, purged)
     * @param ChatChannelRequestMemo $memo The request memo (dropped under the locks)
     * @param ChatChannelRowMap|null $rowMap The request's channel rows and rules (dropped after a change)
     * @param ChatRecipients|null $recipients The recipient cache (dropped after a change)
     * @param ChatPublisher|null $publisher Realtime hints (after the commit)
     * @param EventDispatcherInterface|null $events ChatChannelChangedEvent, ChatChannelDeniedEvent, ChatConversationDeletedEvent
     * @param ChatAttachmentCleanup|null $attachments The files of purged messages (null: attachments off)
     * @param ClockInterface $clock Now
     * @param TransactionRunnerInterface|null $transactions The write units
     * @param ChatChannelRuleRepository|null $rules The channel's rules, read again under the lock (a role changed by another request)
     * @param ChatImportHistory|null $history 2.45: history snapshots (restore, purge holds); null: no snapshot is restorable
     * @param ChatPurgeHolds|null $holds 2.51 (spec 028): a channel the host holds stays; null: nothing is held
     * @param LoggerInterface|null $logger 2.51: says which channel a hold kept (ids only)
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatOwnedChannels $owned,
        private ChatChannelVoter $voter,
        private ChatChannelRepository $channels,
        private ChatConversationRepository $conversations,
        private ChatImportRefRepository $refs,
        private ChatChannelRequestMemo $memo,
        private ?ChatChannelRowMap $rowMap = null,
        private ?ChatRecipients $recipients = null,
        private ?ChatPublisher $publisher = null,
        private ?EventDispatcherInterface $events = null,
        private ?ChatAttachmentCleanup $attachments = null,
        private ClockInterface $clock = new Clock(),
        ?TransactionRunnerInterface $transactions = null,
        private ?ChatChannelRuleRepository $rules = null,
        private ?ChatImportHistory $history = null,
        private ?ChatPurgeHolds $holds = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * Puts the channel in the trash.
     *
     * @param ChatUserInterface $actor Who deletes it
     * @param ChannelRow $channel The channel (a visible one: ChatChannels::visible())
     * @param string $confirmName The name the person typed again (compared with the channel's name as normalised)
     * @param ChatChannelOrigin $origin Where the request came from
     *
     * @throws ChatChannelActionException 404 `not_found`, 403 `manage_forbidden`, 409 `channel_undeletable`,
     *                                    409 `channel_busy`, 422 `name_mismatch`
     *
     * @return array{deletedAt: DateTimeImmutable, purgeAt: DateTimeImmutable}
     */
    public function delete(ChatUserInterface $actor, ChannelRow $channel, string $confirmName, ChatChannelOrigin $origin): array
    {
        $this->assertMayDelete($actor, $channel, $origin);
        if ((ChatChannelName::normalise($confirmName)['name'] ?? null) !== $channel->getName()) {
            throw new ChatChannelActionException('name_mismatch', 422);
        }
        $before = $this->owned->members($channel);
        /** @var array{ChatChannelCapacity, array{messages: int, members: int, attachments: int}} $done */
        $done = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($actor, &$channel, $origin): array {
            $channel = ChatKitWrites::attach($this->entityManager, $channel);
            // The channel row first, then the conversation row (the order of every channel writer).
            $this->channels->lock($channel);
            if ($channel->isDeleted()) {
                throw ChatChannelActionException::notFound(); // Deleted by someone else while this request waited.
            }
            $this->conversations->lockActivity($channel->getConversation());
            $this->memo->reset();
            $this->rowMap?->reset();
            // A role another request changed meanwhile: the manager may hold an older copy of the rules.
            $this->rules?->freshRulesOf($channel);
            $this->assertMayDelete($actor, $channel, $origin);
            $counts = [
                'messages'    => $this->countMessages($channel->getConversation()),
                'members'     => count($this->owned->members($channel)),
                'attachments' => $this->countAttachments($channel->getConversation()),
            ];
            $channel->trash($this->clock->now());
            $this->refs->park((int) $channel->getId());

            return [$this->owned->isAdmin($actor, $channel) ? ChatChannelCapacity::Admin : ChatChannelCapacity::Moderator, $counts];
        });
        $this->forget($channel);
        $reached = $this->reached($before);
        // Open docks drop the channel (its window closes, its row leaves the list); nobody is notified.
        $this->publisher?->publish('channel_deleted', ['conversationUuid' => $channel->getConversation()->getUuid(), 'channelUuid' => $channel->getUuid()], $reached);
        $this->publisher?->publish('list', [], $reached);
        $this->changed(ChatChannelChange::Deleted, $channel, $actor, $done[0], $origin, $done[1]);
        $deletedAt = $channel->getDeletedAt() ?? $this->clock->now();

        return ['deletedAt' => $deletedAt, 'purgeAt' => $this->purgeAt($deletedAt)];
    }

    /**
     * Takes a channel out of the trash.
     *
     * @param ChatUserInterface $actor Who restores it
     * @param string $channelUuid The channel's uuid
     * @param ChatChannelOrigin $origin Where the request came from
     *
     * @throws ChatChannelActionException 404 `not_found` (unknown, not in the trash, past its purge time, or not the
     *                                    actor's to restore)
     *
     * @return array{channel: ChannelRow, renamed: bool}
     */
    public function restore(ChatUserInterface $actor, string $channelUuid, ChatChannelOrigin $origin): array
    {
        $channel = $this->trashed($actor, $channelUuid);
        $now     = $this->clock->now();
        for ($attempt = 1;; ++$attempt) {
            try {
                /** @var array{ChatChannelCapacity, bool, array{rebound: int, dropped: int}}|null $done */
                $done = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($actor, &$channel, $now): ?array {
                    $channel = ChatKitWrites::attach($this->entityManager, $channel);
                    $this->channels->lock($channel);
                    if (!$channel->isDeleted()) {
                        return null; // Restored meanwhile (by someone else, or a retry): the same answer, nothing written.
                    }
                    $this->memo->reset();
                    $this->rowMap?->reset();
                    $this->rules?->freshRulesOf($channel);
                    if (!$this->restorable($actor, $channel, $now)) {
                        throw ChatChannelActionException::notFound();
                    }
                    $conversation = $channel->getConversation();
                    $stored       = $this->conversations->lockActivity($conversation);
                    $old          = $channel->getName();
                    $name         = $this->freeName($channel->getScopeKey(), $old);
                    $channel->untrash($name, $now);
                    $refs     = $this->refs->rebind($channel->getScopeKey(), (int) $channel->getId());
                    $capacity = $this->owned->isAdmin($actor, $channel) ? ChatChannelCapacity::Admin : ChatChannelCapacity::Moderator;
                    if (!$stored instanceof DateTimeImmutable || $now > $stored) {
                        $conversation->touch($now);
                    }
                    $named = $capacity === ChatChannelCapacity::Admin;
                    $this->entityManager->persist(ChatMessage::channelLine($conversation, $named ? $actor : null, 'chat.channel_line.restored' . ($named ? '' : '_moderator'), NowoChatKitBundle::TRANSLATION_DOMAIN, [], $now));

                    return [$capacity, $name !== $old, $refs];
                });
            } catch (UniqueConstraintViolationException $taken) {
                // A create, a rename or an import took the name or a key meanwhile: read the new state and try again
                // (the runner recovered the manager; the rows are read again).
                $this->memo->reset();
                $this->rowMap?->reset();
                if ($attempt >= self::RESTORE_ATTEMPTS) {
                    throw new ChatChannelActionException('channel_conflict', 409, [], $taken);
                }
                $channel = $this->trashed($actor, $channelUuid);

                continue;
            }

            break;
        }
        $this->forget($channel);
        if ($done === null) {
            return ['channel' => $channel, 'renamed' => false];
        }
        $reached = $this->reached($this->owned->members($channel));
        $this->publisher?->publish('list', [], $reached);
        $this->publisher?->publish('conversation', ['conversationUuid' => $channel->getConversation()->getUuid()], $reached);
        $this->changed(ChatChannelChange::Restored, $channel, $actor, $done[0], $origin, [
            'renamed'           => $done[1],
            'importKeysRebound' => $done[2]['rebound'],
            'importKeysDropped' => $done[2]['dropped'],
        ]);

        return ['channel' => $channel, 'renamed' => $done[1]];
    }

    /**
     * 2.45 (FR-MG-207, Q-MG-14): moves a history snapshot of the channel (the history a `replace` import put aside) back
     * into it, in bounded units: natives come back read with their ids, imported rows stay, merged by sort key; a
     * "previous history restored" line (history: never unread) is posted. The channel's admins and the scope's
     * moderators (a private channel only as one of its members), under a hold too (it only brings data back).
     *
     * @param ChatUserInterface $actor Who restores it
     * @param ChannelRow $channel The channel (visible to the actor)
     * @param string $snapshotUuid The snapshot
     * @param ChatChannelOrigin $origin Where the request came from
     *
     * @throws ChatChannelActionException 404 `not_found` (unknown snapshot, another channel's, past its purge time, or
     *                                    not the actor's to restore), 409 `channel_busy` (an import runs)
     *
     * @return array{restored: int, skipped: int} The rows moved back, and the snapshot rows not restored because the
     *                                            newer import brought the same source message (the channel keeps that one)
     */
    public function restoreHistory(ChatUserInterface $actor, ChannelRow $channel, string $snapshotUuid, ChatChannelOrigin $origin): array
    {
        $history  = $this->history;
        $snapshot = $this->channels->findOneByChannelUuid($snapshotUuid);
        $now      = $this->clock->now();
        if (!$history instanceof ChatImportHistory || !$snapshot instanceof ChannelRow || !$this->isSnapshotOf($snapshot, $channel, $now) || !$this->mayRestoreHistory($actor, $channel)) {
            throw ChatChannelActionException::notFound();
        }
        if ($channel->isImporting() || $this->entityManager->getRepository(ChatImportChannel::class)->hasOpenRun($channel)) {
            throw new ChatChannelActionException('channel_busy', 409);
        }
        $restored = 0;
        $skipped  = 0;
        for ($first = true;; $first = false) {
            try {
                // @igor-ignore - The runner calls the closure once, now, and keeps nothing (stateless, per call).
                [$done, $moved, $dropped] = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, static fn (): array => $history->restoreHistoryStep($channel, $snapshot, $first, $restored, $now));
            } catch (ChatImportException $refused) {
                // An import began meanwhile: busy; restored by someone else, purged, past its purge time or the channel
                // deleted meanwhile: not found.
                throw $refused->reason === ChatImportException::CHANNEL_BUSY ? new ChatChannelActionException('channel_busy', 409) : ChatChannelActionException::notFound();
            }
            $restored += $moved;
            $skipped += $dropped;
            if ($done) {
                break;
            }
        }
        $this->forget($channel);
        $reached = $this->reached($this->owned->members($channel));
        // C3: open docks load the page again; nobody is notified. The audience of the channel's own realtime events
        // (whoever may be viewing it; forget() above dropped the cached list).
        $this->publisher?->publish('chat.history_reloaded', ['conversation' => $channel->getConversation()->getUuid()], $this->recipients?->of($channel->getConversation()) ?? $reached);
        $capacity = $this->owned->isAdmin($actor, $channel) ? ChatChannelCapacity::Admin : ChatChannelCapacity::Moderator;
        $this->changed(ChatChannelChange::HistoryRestored, $channel, $actor, $capacity, $origin, ['restored' => $restored, 'skipped' => $skipped, 'snapshotUuid' => $snapshotUuid]);

        return ['restored' => $restored, 'skipped' => $skipped];
    }

    /**
     * 2.45 (Q-MG-15): the channel's history snapshots the actor may restore (newest first), with their purge dates.
     *
     * @param ChatUserInterface $actor Who asks
     * @param ChannelRow $channel The channel (visible to the actor)
     *
     * @return list<array{uuid: string, replacedAt: string, purgeAt: string, messages: int}>
     */
    public function historySnapshots(ChatUserInterface $actor, ChannelRow $channel): array
    {
        if (!$this->mayRestoreHistory($actor, $channel)) {
            return [];
        }
        $now  = $this->clock->now();
        $rows = [];
        foreach ($this->channels->findBy(['shadowOfId' => (int) $channel->getId(), 'shadowKind' => ChannelRow::SHADOW_HISTORY], ['id' => 'DESC'], self::LIST_MAX) as $snapshot) {
            if (!$this->isSnapshotOf($snapshot, $channel, $now)) {
                continue;
            }
            $deletedAt = $snapshot->getDeletedAt() ?? $now;
            $rows[]    = [
                'uuid'       => $snapshot->getUuid(),
                'replacedAt' => $deletedAt->format(DATE_ATOM),
                'purgeAt'    => $this->purgeAt($deletedAt)->format(DATE_ATOM),
                'messages'   => $this->countMessages($snapshot->getConversation()),
            ];
        }

        return $rows;
    }

    /**
     * A restorable history snapshot of the channel: in the trash, not past its purge time nor being purged.
     */
    private function isSnapshotOf(ChannelRow $snapshot, ChannelRow $channel, DateTimeImmutable $now): bool
    {
        $deletedAt = $snapshot->getDeletedAt();

        return $snapshot->getShadowKind() === ChannelRow::SHADOW_HISTORY && $snapshot->getShadowOfId() === (int) $channel->getId()
            && $deletedAt instanceof DateTimeImmutable && !$snapshot->isPurging() && $this->purgeAt($deletedAt) > $now;
    }

    /**
     * Q-MG-14: the spec 025 restore rule on the live channel (its admins and the scope's moderators; a private channel
     * only as one of its members).
     */
    private function mayRestoreHistory(ChatUserInterface $actor, ChannelRow $channel): bool
    {
        return $this->voter->decide(ChatChannelVoter::MANAGE, $channel, $actor) && (!$channel->isPrivate() || $this->owned->isMember($actor, $channel));
    }

    /**
     * The channels in the trash the person may restore (newest deletion first), optionally of one of their scopes.
     *
     * @param ChatUserInterface $actor Who asks
     * @param string|null $scope One of the person's scopes; null: every one
     * @param int $limit At most this many (1–LIST_MAX)
     *
     * @return list<array{uuid: string, name: string, visibility: string, scope: string, deletedAt: string, purgeAt: string}>
     */
    public function list(ChatUserInterface $actor, ?string $scope = null, int $limit = 50): array
    {
        $scopes = $this->owned->scopesOf($actor);
        if ($scope !== null) {
            $scopes = in_array($scope, $scopes, true) ? [$scope] : [];
        }
        $limit = min(self::LIST_MAX, max(1, $limit));
        $now   = $this->clock->now();
        $rows  = [];
        // Read more than asked: the rows the person may not restore are left out.
        foreach ($this->channels->findTrashed($scopes, self::LIST_MAX * 5) as $row) {
            if (count($rows) >= $limit) {
                break;
            }
            if (!$this->restorable($actor, $row, $now)) {
                continue;
            }
            $deletedAt = $row->getDeletedAt() ?? $now;
            $rows[]    = [
                'uuid'       => $row->getUuid(),
                'name'       => $row->getName(),
                'visibility' => $row->getVisibility()->value,
                'scope'      => $row->getScopeKey(),
                'deletedAt'  => $deletedAt->format(DATE_ATOM),
                'purgeAt'    => $this->purgeAt($deletedAt)->format(DATE_ATOM),
            ];
        }

        return $rows;
    }

    /**
     * Purges the channels in the trash for `channels.trash_days` (oldest first), in bounded units of work.
     *
     * 2.51 (spec 028): with a hold service, a channel the host holds (itself, one of its authors, or something kept of its
     * messages) stays whole and hidden; it uses up neither the channels nor the batches of the run (`kept` counts them).
     *
     * Without one, a channel stays the same way while anything a hold kept of it is stored.
     *
     * @param int $maxChannels The most channels examined in this run
     * @param int $maxBatches The most units of work in this run (one per chunk of messages, one per channel at the end)
     * @param bool $withoutHolds 2.51: without a hold service, do not look for what a hold kept (`nowo:chat:purge` looked
     *                           already, or the host said that its holds ended)
     *
     * @return array{channels: int, messages: int, kept?: int} `kept` with a hold service, or when a channel stayed
     */
    public function purge(int $maxChannels = 100, int $maxBatches = 100, bool $withoutHolds = false): array
    {
        $cutoff   = $this->clock->now()->modify(sprintf('-%d days', $this->owned->trashDays()));
        $channels = 0;
        $messages = 0;
        $batches  = 0;
        $kept     = 0;
        $active   = $this->holds?->active() === true;
        $ask      = $active || !$withoutHolds;
        foreach ($ask ? $this->trashedChannelsAfter($cutoff) : $this->channels->idsTrashedBefore($cutoff, max(1, $maxChannels)) as $id) {
            if ($ask && $channels >= max(1, $maxChannels)) {
                break;
            }
            $ids     = [];
            $authors = $ask ? $this->authorsOf($id) : null;
            while ($batches < $maxBatches) {
                $unit = $this->purgeUnit($id, $cutoff, $authors);
                if ($unit === false) {
                    ++$kept;

                    break;
                }
                ++$batches;
                if ($unit === null) {
                    break; // Gone, restored, or no longer past the cutoff.
                }
                $ids = array_merge($ids, $unit['messageIds']);
                if ($unit['done'] !== null) {
                    ++$channels;
                    $this->purged($unit['done'], $ids);

                    break;
                }
            }
            $messages += count($ids);
            if ($batches >= $maxBatches) {
                break;
            }
        }

        return ['channels' => $channels, 'messages' => $messages] + ($active || $kept > 0 ? ['kept' => $kept] : []);
    }

    /**
     * 2.51: the ids of the channels the purge may delete, by id, read a page at a time (a kept one never hides the next).
     *
     * @return iterable<int>
     */
    private function trashedChannelsAfter(DateTimeImmutable $cutoff): iterable
    {
        $after = 0;
        do {
            $page = $this->channels->idsTrashedBefore($cutoff, self::PURGE_CHUNK, $after);
            foreach ($page as $id) {
                $after = $id;

                yield $id;
            }
        } while (count($page) === self::PURGE_CHUNK);
    }

    /**
     * 2.51: who wrote in the channel, once per run and channel (nobody writes in a channel in the trash). Each unit
     * asks the host about all of them again, those whose messages are deleted already included.
     *
     * @return list<string>
     */
    private function authorsOf(int $channelId): array
    {
        if ($this->holds?->active() !== true) {
            return [];
        }
        $channel = $this->channels->find($channelId);

        return $channel instanceof ChannelRow ? $this->holds->authorsOf((int) $channel->getConversation()->getId()) : [];
    }

    /**
     * 2.51 (spec 028), under the channel's lock, before anything of the channel changes: whether the host holds it (or,
     * without a hold service, whether something a hold kept of it is stored).
     *
     * @param list<string>|null $authors {@see self::authorsOf()}; null: read now, under the lock (a channel people still write in)
     *
     * @internal ChatImportedDirectChannels asks it before a discard begins
     */
    public function isHeld(ChannelRow $channel, ?array $authors = null): bool
    {
        if (!$this->holds instanceof ChatPurgeHolds) {
            return false;
        }
        $conversation = $channel->getConversation();
        $this->conversations->lockActivity($conversation);
        if (!$this->holds->keepsWhole((int) $conversation->getId(), $authors ?? $this->holds->authorsOf((int) $conversation->getId()))) {
            return false;
        }
        $this->logger?->info('ChatKit: a channel was kept by a hold; nothing was deleted.', ['channel' => $channel->getUuid()]);

        return true;
    }

    /**
     * 2.47: goes on with the purge of a channel whose purge began (ChatChannel::isPurging(): an imported direct
     * conversation the host discards), whatever its time in the trash, in at most `$maxBatches` units of work.
     *
     * @internal ChatImportedDirectChannels only
     *
     * @param int $channelId The channel's row id
     * @param int $maxBatches The most units of work
     *
     * @return array{done: bool, messages: int, batches: int, held?: true} Whether nothing is left of it, the messages deleted, the units used and
     *                                                                     (2.51) whether a hold stopped it
     */
    public function purgeStarted(int $channelId, int $maxBatches): array
    {
        $ids     = [];
        $batches = 0;
        $authors = $this->authorsOf($channelId);
        while ($batches < $maxBatches) {
            ++$batches;
            $unit = $this->purgeUnit($channelId, $this->clock->now(), $authors);
            if ($unit === false) {
                // 2.51: a hold arrived after the purge began: nothing more of it is deleted while it lasts.
                return ['done' => false, 'messages' => count($ids), 'batches' => $batches, 'held' => true];
            }
            if ($unit === null) {
                return ['done' => true, 'messages' => count($ids), 'batches' => $batches]; // Gone already.
            }
            $ids = array_merge($ids, $unit['messageIds']);
            if ($unit['done'] !== null) {
                $this->purged($unit['done'], $ids);

                return ['done' => true, 'messages' => count($ids), 'batches' => $batches];
            }
        }

        return ['done' => false, 'messages' => count($ids), 'batches' => $batches];
    }

    /**
     * The purge time of a channel deleted at that moment.
     */
    public function purgeAt(DateTimeImmutable $deletedAt): DateTimeImmutable
    {
        return $deletedAt->modify(sprintf('+%d days', $this->owned->trashDays()));
    }

    /**
     * One unit of work of the purge: the channel row locked (then its conversation), a chunk of its messages deleted;
     * with none left, the channel and everything that hangs on it.
     *
     * @param list<string>|null $authors {@see self::authorsOf()}; null: do not ask
     *
     * @return array{messageIds: list<int>, done: array{uuid: string, conversationId: int, conversationUuid: string, key: string, scope: string}|null}|false|null Null when there is nothing to purge (gone, restored, or not past the cutoff); false (2.51) when a hold keeps it
     */
    private function purgeUnit(int $id, DateTimeImmutable $cutoff, ?array $authors): array|false|null
    {
        /** @var array{messageIds: list<int>, done: array{uuid: string, conversationId: int, conversationUuid: string, key: string, scope: string}|null}|false|null $unit */
        $unit = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($id, $cutoff, $authors): array|false|null {
            if ($this->channels->lockIds([$id]) === []) {
                return null;
            }
            $channel = $this->channels->find($id);
            if (!$channel instanceof ChannelRow) {
                // Defensive: the row was locked above.
                return null; // @codeCoverageIgnore
            }
            $this->entityManager->refresh($channel);
            $deletedAt = $channel->getDeletedAt();
            if (!$deletedAt instanceof DateTimeImmutable || ($deletedAt > $cutoff && !$channel->isPurging())) {
                return null;
            }
            if (!$channel->isPurging() && $this->history?->holdsPurge($channel) === true) {
                // 2.45 (FR-MG-208, Q-MG-12): a history snapshot of a channel the host holds stays (not restorable once
                // past its purge time).
                return null;
            }
            if ($authors !== null && $this->isHeld($channel, $authors)) {
                // 2.51 (spec 028): before startPurge(), so a kept channel is never half purged.
                return false;
            }
            // From the first unit on the channel is never restorable: part of it may be gone already.
            $channel->startPurge($this->clock->now());
            $this->entityManager->flush();
            $conversation   = $channel->getConversation();
            $conversationId = (int) $conversation->getId();
            $this->conversations->lockActivity($conversation);
            $hidden = $this->conversations->shelfOf($conversation);
            // 2.51 (spec 028): first what a hold that ended kept of it: a hidden reply goes before a root that is not hidden.
            $ids = ($hidden === null ? [] : $this->chunk($hidden)) ?: $this->chunk($conversationId);
            if ($ids !== []) {
                $this->entityManager->getRepository(ChatMessage::class)->lockIds($ids);
                $this->deleteMessages($ids);

                return ['messageIds' => $ids, 'done' => null];
            }
            $done = ['uuid' => $channel->getUuid(), 'conversationId' => $conversationId, 'conversationUuid' => $conversation->getUuid(), 'key' => $channel->getKey(), 'scope' => $channel->getScopeKey()];
            $this->deleteChannel($channel, $conversationId, $hidden);

            return ['messageIds' => [], 'done' => $done];
        });
        $this->attachments?->afterCommit();
        ChatKitManagedRows::forgetGone($this->entityManager, [...ChatKitManagedRows::CONVERSATION_ROWS, ChannelRow::class, ChatChannelRule::class, ChatImportChannel::class]);

        return $unit;
    }

    /**
     * The next chunk of message ids of the conversation: thread replies first (they point at their roots).
     *
     * @return list<int>
     */
    private function chunk(int $conversationId): array
    {
        $qb      = $this->entityManager->createQueryBuilder(...);
        $replies = $qb()->select('m.id')->from(ChatMessage::class, 'm')
            ->where('IDENTITY(m.conversation) = :c AND m.threadRoot IS NOT NULL')->setParameter('c', $conversationId)
            ->orderBy('m.id', 'ASC')->setMaxResults(self::PURGE_CHUNK)->getQuery()->getSingleColumnResult();
        if ($replies !== []) {
            return array_values(array_map(intval(...), $replies));
        }

        return array_values(array_map(intval(...), $qb()->select('m.id')->from(ChatMessage::class, 'm')
            ->where('IDENTITY(m.conversation) = :c')->setParameter('c', $conversationId)
            ->orderBy('m.id', 'ASC')->setMaxResults(self::PURGE_CHUNK)->getQuery()->getSingleColumnResult()));
    }

    /**
     * Inside the unit: these messages and the rows that hang on them; their files marked deleted (D6).
     *
     * @param list<int> $ids Message ids (at most PURGE_CHUNK)
     */
    private function deleteMessages(array $ids): void
    {
        $qb = $this->entityManager->createQueryBuilder(...);
        $this->attachments?->forMessages($ids, $this->clock->now());
        foreach ([[ChatMessageMention::class, 'message'], [ChatReaction::class, 'message'], [ChatSavedMessage::class, 'message'], [ChatMessageLink::class, 'message'], [ChatMessageUnfurl::class, 'message'], [ChatMessageRevision::class, 'message'], [ChatThreadRead::class, 'root']] as [$entity, $field]) {
            $qb()->delete($entity, 'x')->where('IDENTITY(x.' . $field . ') IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
        }
        $this->entityManager->getRepository(ChatMessageHeld::class)->deleteFor($ids);
        // Forwards of these messages (here or in other conversations) keep their neutral "Forwarded" marker.
        $qb()->update(ChatMessage::class, 'f')->set('f.forwardedFrom', ':none')
            ->where('IDENTITY(f.forwardedFrom) IN (:ids)')->setParameter('none', null)->setParameter('ids', $ids)->getQuery()->execute();
        $qb()->delete(ChatMessage::class, 'm')->where('m.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
    }

    /**
     * Inside the last unit: everything else of the channel, children before parents (no database cascade is relied on).
     */
    private function deleteChannel(ChannelRow $channel, int $conversationId, ?int $hidden): void
    {
        $qb        = $this->entityManager->createQueryBuilder(...);
        $channelId = (int) $channel->getId();
        // Drafts that were never sent.
        $this->attachments?->forConversation($conversationId, $this->clock->now());
        $qb()->update(ChatMessage::class, 'f')->set('f.forwardedFromConversation', ':none')
            ->where('IDENTITY(f.forwardedFromConversation) = :c')->setParameter('none', null)->setParameter('c', $conversationId)->getQuery()->execute();
        foreach ($hidden === null ? [$conversationId] : [$conversationId, $hidden] as $place) {
            $participants = $qb()->select('p.id')->from(ChatParticipant::class, 'p')->where('IDENTITY(p.conversation) = :c')->setParameter('c', $place)->getQuery()->getSingleColumnResult();
            for ($offset = 0; $offset < count($participants); $offset += self::PURGE_CHUNK) {
                $qb()->delete(ChatReadMark::class, 'rm')->where('IDENTITY(rm.participant) IN (:ids)')->setParameter('ids', array_slice($participants, $offset, self::PURGE_CHUNK))->getQuery()->execute();
            }
            $qb()->delete(ChatParticipant::class, 'p')->where('IDENTITY(p.conversation) = :c')->setParameter('c', $place)->getQuery()->execute();
            $qb()->delete(ChatConversationLink::class, 'l')->where('IDENTITY(l.conversation) = :c')->setParameter('c', $place)->getQuery()->execute();
        }
        $this->refs->deleteChannel($channelId, $conversationId);
        $qb()->delete(ChatImportChannel::class, 'ic')->where('IDENTITY(ic.channel) = :ch')->setParameter('ch', $channelId)->getQuery()->execute();
        $qb()->delete(ChatChannelRule::class, 'r')->where('IDENTITY(r.channel) = :ch')->setParameter('ch', $channelId)->getQuery()->execute();
        $qb()->delete(ChannelRow::class, 'ch')->where('ch.id = :ch')->setParameter('ch', $channelId)->getQuery()->execute();
        $qb()->delete(ChatConversation::class, 'c')->where('c.id IN (:c)')->setParameter('c', $hidden === null ? [$conversationId] : [$conversationId, $hidden])->getQuery()->execute();
    }

    /**
     * After the last unit of a channel: ChatChannelChangedEvent `purged` (counts only) and ChatConversationDeletedEvent
     * (ids only, as every conversation deleted for good).
     *
     * @param array{uuid: string, conversationId: int, conversationUuid: string, key: string, scope: string} $done
     * @param list<int> $messageIds
     */
    private function purged(array $done, array $messageIds): void
    {
        $this->events?->dispatch(new ChatChannelChangedEvent(ChatChannelChange::Purged, $done['uuid'], $done['conversationUuid'], $done['scope'], null, ChatChannelCapacity::System, ChatChannelOrigin::System, ['messages' => count($messageIds)]));
        $this->events?->dispatch(new ChatConversationDeletedEvent($done['conversationId'], $done['conversationUuid'], 'channel', $done['key'], $messageIds));
    }

    /**
     * Who may delete the channel now (asked before the unit and again under its lock).
     *
     * @throws ChatChannelActionException
     */
    private function assertMayDelete(ChatUserInterface $actor, ChannelRow $channel, ChatChannelOrigin $origin): void
    {
        if (!$this->voter->decide(ChatChannelVoter::SEE, $channel, $actor)) {
            throw ChatChannelActionException::notFound();
        }
        if ($channel->isImportedDirect()) {
            // 2.47: only the host discards an imported direct conversation (ChatImportedDirectChannelsInterface).
            $this->events?->dispatch(new ChatChannelDeniedEvent(ChatChannelActionException::IMPORTED_DIRECT_LOCKED, ChatUserReferences::reference($actor), $channel->getUuid(), $channel->getScopeKey(), $origin));

            throw ChatChannelActionException::importedDirectLocked();
        }
        if (!$this->voter->decide(ChatChannelVoter::MANAGE, $channel, $actor)) {
            $this->events?->dispatch(new ChatChannelDeniedEvent('manage_forbidden', ChatUserReferences::reference($actor), $channel->getUuid(), $channel->getScopeKey(), $origin));

            throw ChatChannelActionException::forbidden();
        }
        if (!$channel->isImporting() && !$this->owned->isUndeletable($channel) && !$this->voter->decide(ChatChannelVoter::DELETE, $channel, $actor)) {
            // Q-025-14: a private channel the moderator is not a member of (the same answer as an unknown channel).
            throw ChatChannelActionException::notFound();
        }
        if ($this->owned->isUndeletable($channel)) {
            throw new ChatChannelActionException('channel_undeletable', 409);
        }
        if ($channel->isImporting() || $this->entityManager->getRepository(ChatImportChannel::class)->hasOpenRun($channel)) {
            // An import began writing it while this request waited for the lock (before it, the channel is hidden: 404);
            // 2.45 (FR-MG-106): a merge is pending (the channel stays visible meanwhile).
            throw new ChatChannelActionException('channel_busy', 409);
        }
    }

    /**
     * The channel in the trash the actor may restore now; 404 otherwise (the same answer for every reason).
     *
     * @throws ChatChannelActionException
     */
    private function trashed(ChatUserInterface $actor, string $channelUuid): ChannelRow
    {
        $row = $this->owned->enabled() ? $this->channels->findOneByChannelUuid($channelUuid) : null;
        // 2.45 (FR-MG-207): a history snapshot is never restored as a channel (restoreHistory()).
        if (!$row instanceof ChannelRow || $row->isShadow() || !$this->owned->owns($row->getKey()) || !$this->restorable($actor, $row, $this->clock->now())) {
            throw ChatChannelActionException::notFound();
        }

        return $row;
    }

    /**
     * Whether the actor may restore the channel now: in the trash, not past its purge time, ChatChannelVoter::RESTORE.
     */
    private function restorable(ChatUserInterface $actor, ChannelRow $row, DateTimeImmutable $now): bool
    {
        $deletedAt = $row->getDeletedAt();

        return $deletedAt instanceof DateTimeImmutable && !$row->isPurging() && $this->purgeAt($deletedAt) > $now && $this->voter->decide(ChatChannelVoter::RESTORE, $row, $actor);
    }

    /**
     * The name a restored channel takes: its own when no other channel of the scope holds it, else the first free
     * `-2`, `-3` … (cut to the longest name).
     */
    private function freeName(string $scope, string $name): string
    {
        $candidate = $name;
        for ($n = 2; $this->channels->findNameHolder($scope, ChatChannelName::skeleton($candidate)) instanceof ChannelRow; ++$n) {
            $suffix    = '-' . $n;
            $candidate = mb_substr($name, 0, ChatChannelName::MAX_LENGTH - mb_strlen($suffix)) . $suffix;
        }

        return $candidate;
    }

    private function countMessages(ChatConversation $conversation): int
    {
        return (int) $this->entityManager->createQueryBuilder()->select('COUNT(m.id)')->from(ChatMessage::class, 'm')
            ->where('m.conversation = :c')->setParameter('c', $conversation)->getQuery()->getSingleScalarResult();
    }

    private function countAttachments(ChatConversation $conversation): int
    {
        return (int) $this->entityManager->createQueryBuilder()->select('COUNT(a.id)')->from(ChatAttachment::class, 'a')
            ->where('IDENTITY(a.conversation) = :c AND a.state NOT IN (:gone)')->setParameter('c', (int) $conversation->getId())
            ->setParameter('gone', ChatAttachmentState::GONE)->getQuery()->getSingleScalarResult();
    }

    /**
     * After a commit: the request memo, the identity map of channel rows and the recipient cache dropped.
     */
    private function forget(ChannelRow $channel): void
    {
        $this->memo->reset();
        $this->rowMap?->reset();
        $this->recipients?->forget($channel->getConversation());
    }

    /**
     * Everyone in the list, once each.
     *
     * @param list<ChatUserInterface> $people
     *
     * @return list<ChatUserInterface>
     */
    private function reached(array $people): array
    {
        $reached = [];
        foreach ($people as $user) {
            $reached[(string) ChatUserReferences::key($user)] = $user;
        }

        return array_values($reached);
    }

    /**
     * @param array<string, bool|int|string|null> $details Counts and flags only (D10)
     */
    private function changed(ChatChannelChange $change, ChannelRow $channel, ChatUserInterface $actor, ChatChannelCapacity $capacity, ChatChannelOrigin $origin, array $details): void
    {
        $this->events?->dispatch(new ChatChannelChangedEvent($change, $channel->getUuid(), $channel->getConversation()->getUuid(), $channel->getScopeKey(), ChatUserReferences::reference($actor), $capacity, $origin, $details));
    }
}
