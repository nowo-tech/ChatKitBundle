<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatAttachment;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatRefusalReason;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Import\ChatImportRules;
use Nowo\ChatKitBundle\Model\ChatImportedDirectChannelView;
use Nowo\ChatKitBundle\Model\ChatImportedDirectDiscardResult;
use Nowo\ChatKitBundle\Realtime\ChatPublisher;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatImportChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function max;
use function min;
use function preg_match;
use function sort;
use function strlen;

/**
 * 2.47: ChatImportedDirectChannelsInterface — hide, unhide, discard and mark imported direct conversations, as the host
 * or the system (no member actor).
 *
 * Every unit of work locks the channel row first (by primary key: no gap lock), then its conversation row (the order of
 * every channel writer), and reads the state again under them; it only updates or deletes rows (never a locking read
 * before an insert, MySQL / MariaDB). The discard's first unit puts the channel (and its shadow rows) in the trash with
 * its purge begun — never restorable from then on — and turns its import mapping into a tombstone; the next units are the
 * trash purge's own (ChatChannelTrash::purgeStarted()), so a discard cut short is finished by the next call or by
 * `nowo:chat:purge`. Realtime hints and events follow the commit.
 *
 * Stateless (FrankenPHP worker mode without a kernel reset): every answer is read again on every call.
 */
final readonly class ChatImportedDirectChannels implements ChatImportedDirectChannelsInterface
{
    /** The format of a reason given for the audit. */
    private const string REASON = '/^[a-z0-9_]{1,40}$/D';

    /** The longest operator reference (the user reference column). */
    private const int OPERATOR_MAX = 191;

    private TransactionRunnerInterface $transactions;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param ChatOwnedChannels $owned Ownership and members
     * @param ChatChannelRepository $channels The channel rows (locks, lists)
     * @param ChatChannelRuleRepository $rules The members
     * @param ChatConversationRepository $conversations The conversation row lock
     * @param ChatImportRefRepository $refs The import mappings (tombstones)
     * @param ChatImportChannelRepository $runChannels Open import runs
     * @param ChatChannelTrash $trash The purge units
     * @param ChatChannelRequestMemo $memo The request memo (dropped after a change)
     * @param ChatChannelRowMap|null $rowMap The request's channel rows (dropped after a change)
     * @param ChatRecipients|null $recipients The recipient cache (dropped after a change)
     * @param ChatPublisher|null $publisher Realtime hints (after the commit)
     * @param EventDispatcherInterface|null $events ChatChannelChangedEvent (after the commit)
     * @param ClockInterface $clock Now
     * @param TransactionRunnerInterface|null $transactions The write units
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatOwnedChannels $owned,
        private ChatChannelRepository $channels,
        private ChatChannelRuleRepository $rules,
        private ChatConversationRepository $conversations,
        private ChatImportRefRepository $refs,
        private ChatImportChannelRepository $runChannels,
        private ChatChannelTrash $trash,
        private ChatChannelRequestMemo $memo,
        private ?ChatChannelRowMap $rowMap = null,
        private ?ChatRecipients $recipients = null,
        private ?ChatPublisher $publisher = null,
        private ?EventDispatcherInterface $events = null,
        private ClockInterface $clock = new Clock(),
        ?TransactionRunnerInterface $transactions = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * {@inheritDoc}
     */
    public function list(string $scopeKey, ?string $afterUuid = null, int $limit = 100, ?bool $held = null): array
    {
        $after = 0;
        if ($afterUuid !== null) {
            $row   = $this->channels->findOneByChannelUuid($afterUuid);
            $after = $row instanceof ChannelRow && $row->getScopeKey() === $scopeKey && $row->isImportedDirect() ? (int) $row->getId() : throw new ChatImportedDirectException(ChatImportedDirectException::NOT_FOUND);
        }
        $views = [];
        foreach ($this->channels->findImportedDirect($scopeKey, $after, min(self::LIST_MAX, max(1, $limit)), $held) as $row) {
            if ($this->owned->owns($row->getKey())) {
                $views[] = $this->view($row);
            }
        }

        return $views;
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $channelUuid): ?ChatImportedDirectChannelView
    {
        $row = $this->channels->findOneByChannelUuid($channelUuid);

        return $row instanceof ChannelRow && $this->isOurs($row) && (!$row->isDeleted() || $row->isPurging()) ? $this->view($row) : null;
    }

    /**
     * {@inheritDoc}
     */
    public function hide(string $channelUuid, ?string $operatorRef = null, ?string $reason = null): bool
    {
        return $this->hold($channelUuid, true, $operatorRef, $reason);
    }

    /**
     * {@inheritDoc}
     */
    public function unhide(string $channelUuid, ?string $operatorRef = null, ?string $reason = null): bool
    {
        return $this->hold($channelUuid, false, $operatorRef, $reason);
    }

    /**
     * {@inheritDoc}
     */
    public function discard(string $channelUuid, ?string $operatorRef = null, ?string $reason = null, int $maxBatches = 20): ChatImportedDirectDiscardResult
    {
        $this->assertAudit($operatorRef, $reason);
        $row = $this->channels->findOneByChannelUuid($channelUuid);
        if (!$row instanceof ChannelRow) {
            return new ChatImportedDirectDiscardResult($channelUuid, ChatImportedDirectDiscardResult::GONE);
        }
        if (!$this->isOurs($row)) {
            throw new ChatImportedDirectException(ChatImportedDirectException::NOT_FOUND);
        }
        $id = (int) $row->getId();
        // Read before the unit (a plain read as its first statement would fix the MySQL / MariaDB snapshot before its
        // locks); which shadow rows belong to a channel never changes once it is discarded.
        $shadows = $this->channels->shadowIdsOf($id);
        if (!$row->isPurging()) {
            $before = $row->isHidden() ? [] : $this->owned->members($row);
            $counts = $this->write(function () use (&$row, $id, $shadows): array|false|null {
                return $this->beginDiscard($row, $id, $shadows);
            });
            if ($counts === false) {
                // Nothing changed: a hold keeps it.
                return new ChatImportedDirectDiscardResult($channelUuid, ChatImportedDirectDiscardResult::DISCARDING, 0, ChatRefusalReason::Held);
            }
            if ($counts === null) {
                return new ChatImportedDirectDiscardResult($channelUuid, ChatImportedDirectDiscardResult::GONE);
            }
            if ($counts !== []) {
                $this->forget($row);
                $this->publisher?->publish('channel_deleted', ['conversationUuid' => $row->getConversation()->getUuid(), 'channelUuid' => $row->getUuid()], $before);
                $this->publisher?->publish('list', [], $before);
                $this->changed(ChatChannelChange::Discarded, $row, $operatorRef, ['reason' => $reason] + $counts);
            }
        }
        $budget   = max(1, $maxBatches);
        $messages = 0;
        foreach ([...$shadows, $id] as $channelId) {
            if ($budget <= 0) {
                return new ChatImportedDirectDiscardResult($channelUuid, ChatImportedDirectDiscardResult::DISCARDING, $messages);
            }
            $step = $this->trash->purgeStarted($channelId, $budget);
            $messages += $step['messages'];
            $budget -= $step['batches'];
            if (!$step['done']) {
                return new ChatImportedDirectDiscardResult($channelUuid, ChatImportedDirectDiscardResult::DISCARDING, $messages, isset($step['held']) ? ChatRefusalReason::Held : null);
            }
        }

        return new ChatImportedDirectDiscardResult($channelUuid, ChatImportedDirectDiscardResult::DISCARDED, $messages);
    }

    /**
     * {@inheritDoc}
     */
    public function markImportedDirect(string $scopeKey, array $externalKeys): int
    {
        if (count($externalKeys) > self::MARK_MAX) {
            throw new ChatImportedDirectException(ChatImportedDirectException::INVALID_ARGUMENT);
        }
        $marked = 0;
        foreach (array_values(array_unique($externalKeys)) as $key) {
            $ref = is_string($key) && ChatImportRules::isExternalId($key) ? $this->refs->channelRef($scopeKey, ['externalId' => $key]) : null;
            $row = $ref instanceof ChatImportRef && $ref->getExternalId() === $key ? $this->channels->find($ref->getTargetId()) : null;
            if (!$row instanceof ChannelRow || $row->getScopeKey() !== $scopeKey || $row->isShadow() || !$this->owned->owns($row->getKey())) {
                continue;
            }
            $wasPublic = $this->write(function () use (&$row): ?bool {
                if (!$this->lockRow($row) || $row->isDeleted() || $row->isImportedDirect()) {
                    return null;
                }
                $this->conversations->lockActivity($row->getConversation());
                if (!$this->markable($row)) {
                    return null;
                }
                $public = !$row->isPrivate();
                $row->markImportedDirect($this->clock->now());

                return $public;
            });
            if ($wasPublic === null) {
                continue;
            }
            ++$marked;
            $this->forget($row);
            if ($wasPublic) {
                // Whoever was not a member loses sight of it.
                $this->changed(ChatChannelChange::VisibilityChanged, $row, null, ['old' => ChatChannelVisibility::Public->value, 'new' => ChatChannelVisibility::Private->value]);
            }
            $this->publisher?->publish('list', [], $this->owned->members($row));
        }

        return $marked;
    }

    /**
     * Under the channel's lock: whether markImportedDirect() may mark this channel — one an import created (never an
     * existing channel an import only wrote into), with person members only (a group rule could widen it) and no import
     * writing it now (as hide and discard).
     */
    private function markable(ChannelRow $row): bool
    {
        if ($row->isImporting() || $this->runChannels->hasOpenRun($row) || !$this->runChannels->wasCreatedByImport($row)) {
            return false;
        }
        foreach ($this->rules->freshRulesOf($row) as $rule) {
            if (!$rule->isPerson()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Hides the channel, or shows it again.
     *
     * @throws ChatImportedDirectException
     */
    private function hold(string $channelUuid, bool $hide, ?string $operatorRef, ?string $reason): bool
    {
        $this->assertAudit($operatorRef, $reason);
        $row = $this->channels->findOneByChannelUuid($channelUuid);
        if (!$row instanceof ChannelRow || !$this->isOurs($row) || $row->isDeleted()) {
            throw new ChatImportedDirectException(ChatImportedDirectException::NOT_FOUND);
        }
        $before  = $hide && !$row->isHidden() ? $this->owned->members($row) : [];
        $members = $this->write(function () use (&$row, $hide): ?int {
            // The channel row first, then the conversation row (the order of every channel writer).
            if (!$this->lockRow($row) || $row->isDeleted()) {
                throw new ChatImportedDirectException(ChatImportedDirectException::NOT_FOUND); // Discarded meanwhile.
            }
            $this->conversations->lockActivity($row->getConversation());
            if ($row->isHeld() === $hide) {
                return null;
            }
            if ($row->isImporting() || $this->runChannels->hasOpenRun($row)) {
                throw new ChatImportedDirectException(ChatImportedDirectException::CHANNEL_BUSY);
            }
            $now = $this->clock->now();
            $row->hold($hide ? $now : null, $now);

            return $this->rules->countRules($row);
        });
        if ($members === null) {
            return false;
        }
        $this->forget($row);
        if ($hide) {
            // Open docks drop it (its window closes, its row leaves the list); nobody is notified.
            $this->publisher?->publish('channel_deleted', ['conversationUuid' => $row->getConversation()->getUuid(), 'channelUuid' => $row->getUuid()], $before);
            $this->publisher?->publish('list', [], $before);
        } else {
            $this->publisher?->publish('list', [], $this->owned->members($row));
        }
        $this->changed($hide ? ChatChannelChange::Hidden : ChatChannelChange::Unhidden, $row, $operatorRef, ['reason' => $reason, 'members' => $members]);

        return true;
    }

    /**
     * Inside the discard's first unit: the channel and its shadow rows locked, put in the trash with their purge begun,
     * the import mapping turned into a tombstone.
     *
     * @param list<int> $shadows The shadow rows' ids (read before the unit)
     *
     * @throws ChatImportedDirectException `channel_busy`
     *
     * @return array{messages: int, members: int, attachments: int}|array{}|false|null The counts; [] when a concurrent call
     *                                                                                 began it first; null when it is gone; false when a hold keeps it
     */
    private function beginDiscard(ChannelRow &$row, int $id, array $shadows): array|false|null
    {
        if (!in_array($id, $this->channels->lockIds([$id, ...$shadows]), true)) {
            return null;
        }
        $row = ChatKitWrites::attach($this->entityManager, $row);
        $this->entityManager->refresh($row);
        if ($row->isPurging()) {
            return [];
        }
        $conversation = $row->getConversation();
        $this->conversations->lockActivity($conversation);
        if ($row->isImporting() || $this->runChannels->hasOpenRun($row)) {
            throw new ChatImportedDirectException(ChatImportedDirectException::CHANNEL_BUSY);
        }
        foreach ([$id, ...$shadows] as $channelId) {
            $channel = $channelId === $id ? $row : $this->channels->find($channelId);
            if ($channel instanceof ChannelRow && $this->trash->isHeld($channel)) {
                // 2.51 (spec 028): asked before the purge begins, so a kept conversation stays as it is.
                return false;
            }
        }
        $counts = [
            'messages'    => $this->countMessages((int) $conversation->getId()),
            'members'     => $this->rules->countRules($row),
            'attachments' => $this->countAttachments((int) $conversation->getId()),
        ];
        $now = $this->clock->now();
        foreach ($shadows as $shadowId) {
            $shadow = $this->channels->find($shadowId);
            if ($shadow instanceof ChannelRow) {
                $this->entityManager->refresh($shadow);
                $this->begin($shadow, $now);
            }
        }
        $this->begin($row, $now);
        $this->refs->tombstone($id);

        return $counts;
    }

    /**
     * Inside a unit: locks the channel row by its id and reads it again (the managed instance); false when it is gone.
     */
    private function lockRow(ChannelRow &$row): bool
    {
        if ($this->channels->lockIds([(int) $row->getId()]) === []) {
            return false;
        }
        $row = ChatKitWrites::attach($this->entityManager, $row);
        $this->entityManager->refresh($row);

        return true;
    }

    /**
     * A channel row in the trash with its purge begun (never restorable from then on).
     */
    private function begin(ChannelRow $row, DateTimeImmutable $now): void
    {
        if (!$row->isDeleted()) {
            $row->trash($now);
        }
        $row->startPurge($now);
    }

    /**
     * Whether the row is an imported direct conversation ChatKit owns (never a shadow row).
     */
    private function isOurs(ChannelRow $row): bool
    {
        return $row->isImportedDirect() && !$row->isShadow() && $this->owned->owns($row->getKey());
    }

    private function view(ChannelRow $row): ChatImportedDirectChannelView
    {
        $members = [];
        foreach ($this->rules->rulesOf($row) as $rule) {
            $reference = $rule->isPerson() ? $rule->getUserReference() : null;
            if ($reference !== null) {
                $members[] = $reference;
            }
        }
        sort($members);
        $ref = $this->refs->channelRef($row->getScopeKey(), ['targetId' => (int) $row->getId()]);

        return new ChatImportedDirectChannelView(
            $row->getUuid(),
            $row->getKey(),
            $row->getConversation()->getUuid(),
            $row->getScopeKey(),
            $row->getName(),
            $members,
            $row->isHeld(),
            $row->getHeldAt(),
            $row->isPurging(),
            $ref instanceof ChatImportRef ? $ref->getExternalId() : null,
            $row->getCreatedAt(),
        );
    }

    /**
     * @throws ChatImportedDirectException `invalid_argument`
     */
    private function assertAudit(?string $operatorRef, ?string $reason): void
    {
        if (($reason !== null && preg_match(self::REASON, $reason) !== 1)
            || ($operatorRef !== null && ($operatorRef === '' || strlen($operatorRef) > self::OPERATOR_MAX || preg_match('/[\p{Cc}\p{Cf}]/u', $operatorRef) !== 0))) {
            throw new ChatImportedDirectException(ChatImportedDirectException::INVALID_ARGUMENT);
        }
    }

    private function countMessages(int $conversationId): int
    {
        return (int) $this->entityManager->createQueryBuilder()->select('COUNT(m.id)')->from(ChatMessage::class, 'm')
            ->where('IDENTITY(m.conversation) = :c')->setParameter('c', $conversationId)->getQuery()->getSingleScalarResult();
    }

    private function countAttachments(int $conversationId): int
    {
        return (int) $this->entityManager->createQueryBuilder()->select('COUNT(a.id)')->from(ChatAttachment::class, 'a')
            ->where('IDENTITY(a.conversation) = :c AND a.state NOT IN (:gone)')->setParameter('c', $conversationId)
            ->setParameter('gone', ChatAttachmentState::GONE)->getQuery()->getSingleScalarResult();
    }

    /**
     * After a commit: the request memo, the identity map of channel rows and the recipient cache dropped.
     */
    private function forget(ChannelRow $row): void
    {
        $this->memo->reset();
        $this->rowMap?->reset();
        $this->recipients?->forget($row->getConversation());
    }

    /**
     * @param array<string, bool|int|string|null> $details Counts and the reason only
     */
    private function changed(ChatChannelChange $change, ChannelRow $row, ?string $operatorRef, array $details): void
    {
        $this->events?->dispatch(new ChatChannelChangedEvent($change, $row->getUuid(), $row->getConversation()->getUuid(), $row->getScopeKey(), $operatorRef, ChatChannelCapacity::System, ChatChannelOrigin::System, $details));
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function write(callable $work): mixed
    {
        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, $work);
    }
}
