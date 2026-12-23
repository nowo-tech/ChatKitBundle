<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Support;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserLookAlikeException;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Event\ChatSupportStatusChangedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketAssignedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketCreatedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketReopenedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketStatusChangedEvent;
use Nowo\ChatKitBundle\Model\ChatSupportScope;
use Nowo\ChatKitBundle\Model\ChatSupportTopic;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatIdempotencyConflict;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_map;
use function in_array;
use function is_string;

/**
 * Support tickets: opening support (continue the active ticket, or the intake draft with the topic / "continue or
 * new?" question), choosing a topic (number, default assignee, automatic replies), continuing an earlier ticket,
 * status changes and assignment. Each change posts a bot line in the ticket and dispatches the ticket events.
 * Authorization is the caller's job (ChatApiController); this service keeps the data consistent.
 *
 * 1.30 (Beacon spec 239): every change is one unit of work run through TransactionRunnerInterface (ticket number,
 * bot lines, status, activity); the realtime updates and ticket events follow its commit.
 *
 * 2.36 (spec 021, client API own tickets): every change reads the ticket's row again under its lock (a locking read) and
 * decides on that row: a draft another request opened meanwhile is not opened twice, a ticket closed or turned read-only
 * meanwhile is not reopened or continued by its requester, a status or assignee already set is not set again. The
 * client API's keyed writes pass the `Idempotency-Key`'s claim (`$before`, first statement of the unit) and completion
 * (`$after`, last statement, with the uuids of the lines posted).
 */
final readonly class ChatSupportTickets
{
    /** Earlier tickets listed in the intake panel. */
    public const int TICKETS_LIMIT = 10;

    private TransactionRunnerInterface $transactions;

    /**
     * Builds the ticket service.
     *
     * @param EntityManagerInterface $entityManager Persists drafts, bot messages and ticket changes
     * @param ChatConversationRepository $conversations Drafts and the requester's tickets
     * @param ChatMessageRepository $messages Moves a draft's messages into the continued ticket
     * @param ChatServiceInterface $chat Participant rows
     * @param ChatSupportTopics $topics The topics
     * @param ChatSupportPolicy $policy Resume and read-only rules
     * @param ChatTicketNumbers $numbers Sequential ticket numbers
     * @param ChatDirectoryInterface $directory Resolves a topic's default assignee
     * @param ChatAccess $access Whether that assignee answers support
     * @param ChatNotifier $notifier Realtime updates
     * @param ChatPresenter $presenter Ticket blocks of the intake panel
     * @param ClockInterface $clock The clock
     * @param EventDispatcherInterface|null $events Receives the ticket events; null dispatches none
     * @param TransactionRunnerInterface|null $transactions 1.30: runs every change; null uses ChatKit's default runner
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatServiceInterface $chat,
        private ChatSupportTopics $topics,
        private ChatSupportPolicy $policy,
        private ChatTicketNumbers $numbers,
        private ChatDirectoryInterface $directory,
        private ChatAccess $access,
        private ChatNotifier $notifier,
        private ChatPresenter $presenter,
        private ClockInterface $clock = new Clock(),
        private ?EventDispatcherInterface $events = null,
        ?TransactionRunnerInterface $transactions = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * What "Support" opens: the latest ticket while it is active and recent, otherwise the intake draft (created on
     * first use), where the user picks a topic or answers "continue or new?". `$context` (`url`, `label`) records
     * where the request comes from.
     *
     * @param ChatUserInterface $owner The user asking for support
     * @param array{url?: mixed, label?: mixed}|null $context Page the request comes from; null keeps the stored one
     *
     * @throws ChatUserLookAlikeException 1.28, `string` user references only: the owner's participant row would go into
     *                                    a user column that folds onto a look-alike's row (nothing is left pending)
     *
     * @return ChatConversation The active ticket or the draft
     */
    public function open(ChatUserInterface $owner, ?array $context = null): ChatConversation
    {
        return $this->openKeyed($owner, $context)[0];
    }

    /**
     * 2.36 (client API): open() with an `Idempotency-Key`'s claim (`$before`, the unit's first statement) and completion
     * (`$after`, its last statement, with the conversation's uuid and `created` or `existing`), and whether this call
     * created the draft. A new draft and its participant row are plain inserts of the unit (no locking read before them).
     *
     * @param ChatUserInterface $owner The user asking for support
     * @param array{url?: mixed, label?: mixed}|null $context Page the request comes from; null keeps the stored one
     * @param (Closure(): bool)|null $before The key's claim; false refuses the unit (ChatIdempotencyConflict)
     * @param (Closure(list<string>): void)|null $after The key's completion
     * @param (Closure(ChatConversation): void)|null $shown 2.36: checks the conversation this call will write on (the
     *                                                      unsaved draft when it creates one) before anything is
     *                                                      written; it throws to refuse
     *
     * @throws ChatUserLookAlikeException As open()
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return array{0: ChatConversation, 1: bool} The active ticket or the draft, and whether this call created the draft
     */
    public function openKeyed(ChatUserInterface $owner, ?array $context = null, ?Closure $before = null, ?Closure $after = null, ?Closure $shown = null): array
    {
        $conversation = $this->peek($owner);
        $created      = !$conversation instanceof ChatConversation;
        // 2.36: a new draft is persisted inside the unit, after the key's claim: the runner flushes pending work on its
        // own before a unit, so a draft persisted earlier was written even when the claim then refused the unit.
        $conversation ??= ChatConversation::support($owner, $this->clock->now());
        // 2.36 (audit ZOY-I2): the caller's check runs on the very conversation this call writes on, before the unit.
        if ($shown instanceof Closure) {
            $shown($conversation);
        }
        $entityManager = $this->entityManager;
        $chat          = $this->chat;
        $participant   = null;

        try {
            $conversation = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, static function () use ($context, $conversation, $created, $before, $after, $entityManager, $chat, $owner, &$participant): ChatConversation {
                if ($before instanceof Closure && $before() !== true) {
                    throw new ChatIdempotencyConflict();
                }
                if ($created) {
                    // Plain inserts, no locking read before them. 1.28 (audit PV-L7): a look-alike refusal rolls the
                    // unit back and leaves nothing pending (forget() below).
                    $entityManager->persist($conversation);
                    $participant = $chat->participant($conversation, $owner);
                }
                if ($context !== null) {
                    // @igor-ignore - Doctrine entity (one row), not a shared worker service.
                    $conversation->setSupportContext(is_string($context['url'] ?? null) ? $context['url'] : null, is_string($context['label'] ?? null) ? $context['label'] : null);
                }
                if ($after instanceof Closure) {
                    $after([$conversation->getUuid(), $created ? 'created' : 'existing']);
                }

                return $conversation;
            });
        } catch (Throwable $failed) {
            // 2.36: a new draft whose unit failed (a key another request holds, a lock conflict, a look-alike) must not
            // stay pending: the request's next flush would insert it, a second draft of the person.
            if ($created) {
                $this->forget($conversation, $participant);
            }

            throw $failed;
        }

        return [$conversation, $created];
    }

    /**
     * 2.36: what open() would answer now, without writing anything: the latest ticket while it is active and recent,
     * else the owner's existing draft; null when open() would create a draft.
     *
     * @param ChatUserInterface $owner The user asking for support
     *
     * @return ChatConversation|null The active ticket or the draft
     */
    public function peek(ChatUserInterface $owner): ?ChatConversation
    {
        $latest = $this->conversations->findTickets($owner, 1)[0] ?? null;
        if ($latest instanceof ChatConversation && !$this->policy->needsResumeQuestion($latest)) {
            return $latest;
        }

        return $this->conversations->findSupportDraft($owner);
    }

    /**
     * The intake panel of a draft: `prompt` (`topic`, or `resume` when the latest ticket can be continued), the
     * topics, that ticket (`resume`) and the requester's earlier tickets.
     *
     * @param ChatUserInterface $owner The requester
     *
     * @return array{prompt: string, topics: list<array{key: string, label: string, icon: string|null, emoji: string}>, resume: array<string, mixed>|null, tickets: list<array<string, mixed>>, resumeAfterDays: int}
     */
    public function intake(ChatUserInterface $owner): array
    {
        $tickets = $this->conversations->findTickets($owner, self::TICKETS_LIMIT);
        $latest  = $tickets[0] ?? null;
        $resume  = $latest instanceof ChatConversation && !$this->policy->isReadOnly($latest) ? $this->presenter->ticket($latest) : null;

        return [
            'prompt'          => $resume === null ? 'topic' : 'resume',
            'topics'          => $this->topics->options(),
            'resume'          => $resume,
            'tickets'         => $this->rows($tickets),
            'resumeAfterDays' => $this->policy->resumeAfterDays(),
        ];
    }

    /**
     * The requester's tickets, newest activity first, as ticket blocks.
     *
     * @param ChatUserInterface $owner The requester
     * @param int $limit Maximum number of tickets
     *
     * @return list<array<string, mixed>> The ticket blocks
     */
    public function tickets(ChatUserInterface $owner, int $limit = self::TICKETS_LIMIT): array
    {
        return $this->rows($this->conversations->findTickets($owner, $limit));
    }

    /**
     * Chooses the topic. On the requester's draft it opens the ticket: next number, the topic's default assignee,
     * the "ticket opened" line and the topic's automatic reply (SupportTicketCreatedEvent). On a ticket (an agent)
     * it changes the topic and posts a line.
     *
     * 2.36 (Q4): decided on the row read again under its lock: a draft another request opened meanwhile is not opened
     * again (no second number, line, automatic reply or event; nothing is posted), a topic already set is not set again.
     *
     * @param ChatUserInterface $actor The requester (draft) or an agent (ticket)
     * @param ChatConversation $conversation The draft or the ticket
     * @param string $key Topic key
     * @param (Closure(): bool)|null $before 2.36: an `Idempotency-Key`'s claim, first statement of the unit
     * @param (Closure(list<string>): void)|null $after 2.36: the key's completion, last statement of the unit (the lines' uuids)
     * @param ChatSupportScope|null $scope 2.37: where the change came from, for the ticket events (null: not the client API)
     *
     * @throws InvalidArgumentException `topic` when the key is unknown
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return list<ChatMessage> The bot messages posted
     */
    public function chooseTopic(ChatUserInterface $actor, ChatConversation $conversation, string $key, ?Closure $before = null, ?Closure $after = null, ?ChatSupportScope $scope = null): array
    {
        $topic = $this->topics->find($key) ?? throw new InvalidArgumentException('topic');
        $keyed = $before instanceof Closure || $after instanceof Closure;
        if (!$conversation->isSupportDraft()) {
            if (!$keyed && $conversation->getTicketTopic() === $topic->key) {
                return [];
            }
            [$conversation, $posted] = $this->change($conversation, function (ChatConversation $conversation) use ($actor, $topic): array {
                if ($conversation->getTicketTopic() === $topic->key) {
                    return [];
                }
                $conversation->changeTopic($topic->key);

                return [$this->bot($conversation, 'support.bot.topic_changed', ['by' => $actor->getChatDisplayName()], $topic->key)];
            }, $before, $after);

            return $posted === [] ? [] : $this->announce($conversation, $posted);
        }

        $assignee                = $this->defaultAssignee($topic);
        [$conversation, $posted] = $this->change($conversation, function (ChatConversation $conversation) use ($topic, $assignee): array {
            if (!$conversation->isSupportDraft()) {
                // Opened by another request while this one waited for the row (two devices, a double tap).
                return [];
            }
            // 1.30: the number and the ticket commit together (gap-free); the counter row stays locked until then.
            $conversation->openTicket($this->numbers->assign($conversation), $topic->key);
            $posted = [$this->bot($conversation, 'support.bot.ticket_opened', ['number' => (string) $this->policy->format($conversation->getTicketNumber())], $topic->key)];
            if ($topic->reply !== null) {
                $posted[] = ChatMessage::bot($conversation, $topic->reply, $topic->domain, [], $topic->key, $this->clock->now());
                $this->entityManager->persist($posted[1]);
            }
            if ($assignee instanceof ChatUserInterface) {
                $conversation->assign($assignee);
            }

            return $posted;
        }, $before, $after);
        if ($posted === []) {
            return [];
        }
        $this->announce($conversation, $posted);
        $this->events?->dispatch(new SupportTicketCreatedEvent($conversation, $actor, $scope));
        if ($assignee instanceof ChatUserInterface) {
            $this->events?->dispatch(new SupportTicketAssignedEvent($conversation, $assignee, $actor, $scope));
        }

        return $posted;
    }

    /**
     * The requester continues an earlier ticket: the draft's messages (written before answering) move into it and an
     * idle, waiting or resolved ticket goes back to open (SupportTicketReopenedEvent).
     *
     * 2.36 (Q5): the read-only rule again on the row read under its lock (closed by an agent meanwhile: `read_only`,
     * nothing written).
     *
     * @param ChatUserInterface $owner The requester
     * @param ChatConversation $ticket The ticket to continue
     * @param ChatConversation|null $draft The requester's draft; null when none
     * @param (Closure(): bool)|null $before 2.36: an `Idempotency-Key`'s claim, first statement of the unit
     * @param (Closure(list<string>): void)|null $after 2.36: the key's completion, last statement of the unit (the line's uuid)
     * @param ChatSupportScope|null $scope 2.37: where the change came from, for the ticket events (null: not the client API)
     *
     * @throws InvalidArgumentException `read_only` when the ticket is read-only
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     */
    public function resume(ChatUserInterface $owner, ChatConversation $ticket, ?ChatConversation $draft = null, ?Closure $before = null, ?Closure $after = null, ?ChatSupportScope $scope = null): void
    {
        if ($this->policy->isReadOnly($ticket)) {
            throw new InvalidArgumentException('read_only');
        }
        $previous          = $ticket->getSupportStatus() ?? SupportStatus::Open;
        [$ticket, $posted] = $this->change($ticket, function (ChatConversation $ticket) use ($owner, $draft, &$previous): array {
            if ($this->policy->isReadOnly($ticket)) {
                throw new InvalidArgumentException('read_only');
            }
            $previous = $ticket->getSupportStatus() ?? SupportStatus::Open;
            // 2.36 (audit ZOY-L1): the draft as committed now, under a shared lock taken after the ticket's (ticket
            // first, then draft; a topic choice locks the draft and then the counter, never a ticket). A draft another
            // request opened as a ticket meanwhile keeps its messages; the ticket is continued as with no draft.
            $draft = $draft instanceof ChatConversation ? $this->lockedDraft($draft, $owner) : null;
            if ($draft instanceof ChatConversation) {
                $this->messages->moveAll($draft, $ticket);
            }
            $ticket->changeSupportStatus(SupportStatus::Open, $owner, $this->clock->now());

            return [$this->bot($ticket, 'support.bot.continued', ['by' => $owner->getChatDisplayName()])];
        }, $before, $after);
        $this->announce($ticket, $posted);
        $this->statusEvents($ticket, $previous, $owner, $scope);
    }

    /**
     * Changes the ticket status. The requester may only reopen a waiting or resolved ticket that is not read-only;
     * agents may set any status. Posts a line and dispatches SupportTicketStatusChangedEvent (and
     * SupportTicketReopenedEvent when it goes back to open).
     *
     * 2.36 (Q5): decided on the row read again under its lock (the status already set: nothing written; closed or turned
     * read-only meanwhile: `read_only` for the requester).
     *
     * @param ChatUserInterface $actor The requester or an agent
     * @param ChatConversation $ticket The ticket
     * @param SupportStatus $status The new status
     * @param bool $asAgent Whether the actor acts as a support agent
     * @param (Closure(): bool)|null $before 2.36: an `Idempotency-Key`'s claim, first statement of the unit
     * @param (Closure(list<string>): void)|null $after 2.36: the key's completion, last statement of the unit (the line's uuid; none when nothing changed)
     * @param ChatSupportScope|null $scope 2.37: where the change came from, for the ticket events (null: not the client API)
     * @param list<SupportStatus>|null $onlyFrom 2.37: the statuses the row read again under the lock must have for the
     *                                           change (the dock's resolve and reopen buttons); any other: nothing
     *                                           written. Null: any
     *
     * @throws InvalidArgumentException `status` when the requester asks for anything but a reopen, `read_only` when the ticket is read-only for the requester
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return bool True when the status changed
     */
    public function changeStatus(ChatUserInterface $actor, ChatConversation $ticket, SupportStatus $status, bool $asAgent, ?Closure $before = null, ?Closure $after = null, ?ChatSupportScope $scope = null, ?array $onlyFrom = null): bool
    {
        $previous = $ticket->getSupportStatus() ?? SupportStatus::Open;
        if ($previous === $status && !$before instanceof Closure && !$after instanceof Closure) {
            return false;
        }
        if (!$asAgent) {
            if ($status !== SupportStatus::Open) {
                throw new InvalidArgumentException('status');
            }
            if ($previous !== $status && $this->policy->isReadOnly($ticket)) {
                throw new InvalidArgumentException('read_only');
            }
        }
        [$ticket, $posted] = $this->change($ticket, function (ChatConversation $ticket) use ($actor, $status, $asAgent, $onlyFrom, &$previous): array {
            $previous = $ticket->getSupportStatus() ?? SupportStatus::Open;
            if ($previous === $status || ($onlyFrom !== null && !in_array($previous, $onlyFrom, true))) {
                return [];
            }
            if (!$asAgent && $this->policy->isReadOnly($ticket)) {
                throw new InvalidArgumentException('read_only');
            }
            $ticket->changeSupportStatus($status, $actor, $this->clock->now());

            return [$this->bot($ticket, 'support.bot.status_' . $status->value, ['by' => $actor->getChatDisplayName()])];
        }, $before, $after);
        if ($posted === []) {
            return false;
        }
        $this->announce($ticket, $posted);
        $this->statusEvents($ticket, $previous, $actor, $scope);

        return true;
    }

    /**
     * Assigns the ticket to an agent (null: unassigned), posts a line and dispatches SupportTicketAssignedEvent.
     *
     * 2.36: decided on the row read again under its lock (the assignee already set: nothing written).
     *
     * 2.37 (spec 022, client API agents' inbox): the keyed variant (an `Idempotency-Key`'s claim first, its completion
     * last); a keyed call always runs the unit (the claim must be written even when nothing changes).
     *
     * @param ChatUserInterface $agent The agent who assigns
     * @param ChatConversation $ticket The ticket
     * @param ChatUserInterface|null $assignee The new assignee (a support agent); null to unassign
     * @param (Closure(): bool)|null $before 2.37: an `Idempotency-Key`'s claim, first statement of the unit
     * @param (Closure(list<string>): void)|null $after 2.37: the key's completion, last statement of the unit (the line's uuid; none when nothing changed)
     * @param ChatSupportScope|null $scope 2.37: where the change came from, for the ticket event (null: not the client API)
     *
     * @throws InvalidArgumentException `assignee` when the assignee does not answer support or is not reachable
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return bool True when the assignee changed
     */
    public function assign(ChatUserInterface $agent, ChatConversation $ticket, ?ChatUserInterface $assignee, ?Closure $before = null, ?Closure $after = null, ?ChatSupportScope $scope = null): bool
    {
        // 2.37 (audit ZOZ-L3): an assignee who is not reachable (disabled, removed) is refused as well, for every caller.
        if ($assignee instanceof ChatUserInterface && (!$this->access->isReachable($assignee) || !$this->access->isSupportAgent($assignee))) {
            throw new InvalidArgumentException('assignee');
        }
        if (!$before instanceof Closure && !$after instanceof Closure && self::sameAssignee($ticket, $assignee)) {
            return false;
        }
        [$ticket, $posted] = $this->change($ticket, function (ChatConversation $ticket) use ($agent, $assignee): array {
            if (self::sameAssignee($ticket, $assignee)) {
                return [];
            }
            $ticket->assign($assignee instanceof ChatUserInterface ? $assignee : null);

            return [$assignee instanceof ChatUserInterface
                ? $this->bot($ticket, 'support.bot.assigned', ['name' => $assignee->getChatDisplayName()])
                : $this->bot($ticket, 'support.bot.unassigned', ['by' => $agent->getChatDisplayName()])];
        }, $before, $after);
        if ($posted === []) {
            return false;
        }
        $this->announce($ticket, $posted);
        $this->events?->dispatch(new SupportTicketAssignedEvent($ticket, $assignee, $agent, $scope));

        return true;
    }

    private static function sameAssignee(ChatConversation $ticket, ?ChatUserInterface $assignee): bool
    {
        return $ticket->getAssignee() === $assignee || ChatUserReferences::same($ticket->getAssignee(), $assignee);
    }

    /**
     * @param array<string, string> $params
     */
    private function bot(ChatConversation $ticket, string $key, array $params, ?string $topic = null): ChatMessage
    {
        $message = ChatMessage::bot($ticket, $key, ChatPresenter::DOMAIN, $params, $topic, $this->clock->now());
        $this->entityManager->persist($message);

        return $message;
    }

    /**
     * 1.30: one unit of work on a ticket (or draft): its row locked first and its activity moved forward (bot lines
     * insert after the lock, so two changes of one ticket queue instead of deadlocking), then the change, flushed with
     * its bot lines before the commit.
     *
     * 2.36: the key's claim (`$before`) is the unit's first statement; the row is then locked and read again (a locking
     * read: what another change committed while this one waited), and the change decides on it. A change that posts
     * nothing writes nothing (the activity time stays). `$after` gets the uuids of the lines posted.
     *
     * @param callable(ChatConversation): list<ChatMessage> $change Applies the change, returns the bot lines posted
     * @param (Closure(): bool)|null $before The key's claim
     * @param (Closure(list<string>): void)|null $after The key's completion
     *
     * @return array{0: ChatConversation, 1: list<ChatMessage>} The ticket the change was written on and its bot lines
     */
    private function change(ChatConversation $ticket, callable $change, ?Closure $before = null, ?Closure $after = null): array
    {
        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($ticket, $change, $before, $after): array {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            $ticket = ChatKitWrites::attach($this->entityManager, $ticket);
            $now    = $this->clock->now();
            $stored = $this->conversations->lockActivity($ticket);
            // The row as committed now (this unit holds its lock): a locking read, never an older snapshot.
            $this->entityManager->refresh($ticket, LockMode::PESSIMISTIC_READ);
            $posted = $change($ticket);
            if ($posted !== [] && (!$stored instanceof DateTimeImmutable || $now > $stored)) {
                $ticket->touch($now);
            }
            if ($after instanceof Closure) {
                $after(array_map(static fn (ChatMessage $message): string => $message->getUuid(), $posted));
            }

            return [$ticket, $posted];
        });
    }

    /**
     * After the commit: the bot lines and the ticket's new state to the open clients.
     *
     * @param list<ChatMessage> $posted
     *
     * @return list<ChatMessage>
     */
    private function announce(ChatConversation $ticket, array $posted): array
    {
        foreach ($posted as $message) {
            $this->notifier->botMessage($message);
        }
        $this->notifier->supportStatusChanged($ticket);

        return $posted;
    }

    /**
     * 2.36 (audit ZOY-L1): the draft read again with a locking read (shared), when it is still a draft of the owner;
     * null when it was opened as a ticket, removed or is not the owner's.
     */
    private function lockedDraft(ChatConversation $draft, ChatUserInterface $owner): ?ChatConversation
    {
        try {
            $draft = ChatKitWrites::attach($this->entityManager, $draft);
            if ($draft->getId() === null) {
                return null;
            }
            $this->entityManager->refresh($draft, LockMode::PESSIMISTIC_READ);
        } catch (ChatNotFoundException|EntityNotFoundException) {
            return null;
        }
        $draftOwner = $draft->getSupportOwner();

        return $draft->isSupportDraft() && $draftOwner instanceof ChatUserInterface && ChatUserReferences::same($draftOwner, $owner) ? $draft : null;
    }

    /** 2.36: takes a new draft and its participant row out of the manager when they were not written. */
    private function forget(ChatConversation $conversation, ?ChatParticipant $participant): void
    {
        foreach ([$participant, $conversation] as $row) {
            if ($row !== null && $this->entityManager->contains($row)) {
                $this->entityManager->detach($row);
            }
        }
    }

    private function statusEvents(ChatConversation $ticket, SupportStatus $previous, ChatUserInterface $by, ?ChatSupportScope $scope = null): void
    {
        $status = $ticket->getSupportStatus();
        if ($status === $previous) {
            return;
        }
        $this->events?->dispatch(new SupportTicketStatusChangedEvent($ticket, $previous, $by, $scope));
        if ($status === SupportStatus::Open) {
            $this->events?->dispatch(new SupportTicketReopenedEvent($ticket, $by, $scope));
        }
        if ($status === SupportStatus::Resolved || $previous === SupportStatus::Resolved) {
            $this->events?->dispatch(new ChatSupportStatusChangedEvent($ticket, $by, $scope));
        }
    }

    private function defaultAssignee(ChatSupportTopic $topic): ?ChatUserInterface
    {
        $assignee = $topic->assignee === null ? null : $this->directory->findByPublicId($topic->assignee);

        // House rule LQ: a directory that folds case, accents or padding must not hand back a look-alike agent.
        return $assignee instanceof ChatUserInterface && $assignee->getChatPublicId() === $topic->assignee && $this->access->isSupportAgent($assignee) ? $assignee : null;
    }

    /**
     * @param list<ChatConversation> $tickets
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $tickets): array
    {
        return array_values(array_filter(array_map($this->presenter->ticket(...), $tickets)));
    }
}
