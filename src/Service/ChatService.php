<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\AutoReply\ChatAutoReplier;
use Nowo\ChatKitBundle\Contract\ChatAccessPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceWithOriginInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatKitRowLock;
use Nowo\ChatKitBundle\Doctrine\ChatKitRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserLookAlikeException;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Doctrine\UnresolvedChatUser;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Event\ChatCardSharedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Event\ChatMentionEvent;
use Nowo\ChatKitBundle\Event\ChatMessageDeletedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageEditedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageSentEvent;
use Nowo\ChatKitBundle\Event\ChatSupportStatusChangedEvent;
use Nowo\ChatKitBundle\Event\ChatThreadReplyEvent;
use Nowo\ChatKitBundle\Event\SupportTicketReopenedEvent;
use Nowo\ChatKitBundle\Event\SupportTicketStatusChangedEvent;
use Nowo\ChatKitBundle\Hold\ChatHeldMessages;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageMentionRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRevisionRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatReactionRepository;
use Nowo\ChatKitBundle\Repository\ChatThreadReadRepository;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Support\ChatEmojiCatalog;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function assert;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function ksort;

/**
 * Conversation lifecycle and messages. Authorization is the caller's job (ChatVoter); this service only keeps
 * the data consistent (one conversation per pair / channel / support owner, participant rows, read cursors,
 * support reopen on a new owner message) and notifies.
 *
 * 1.24: the default implementation of ChatServiceInterface (aliased to it); type-hint the interface in your code.
 *
 * 1.30 (Beacon spec 239, load readiness): every write is one unit of work run through TransactionRunnerInterface
 * (ChatKit's one-attempt default, or the runner the host binds), and the realtime publish, events and automatic replies
 * happen after it committed. A storage failure therefore leaves no half-written message, no transaction open and no
 * closed entity manager; a transient one surfaces as TransientStorageFailure (409 + Retry-After on ChatKit's routes).
 * A conversation's activity is bumped first in the unit of work, under a row lock and only forward, so two messages in
 * the same conversation queue instead of deadlocking. A first opening (a direct conversation, a channel membership, a
 * read cursor) that loses an insert race to another request re-reads the row the other one wrote.
 */
final readonly class ChatService implements ChatServiceWithOriginInterface
{
    /** 2.42 (audit ZPN-3): broadcast replies published again after their root changes (the newest; older lines repaint on reload). */
    private const int BROADCAST_REPUBLISH_MAX = 50;

    private TransactionRunnerInterface $transactions;

    /**
     * Builds the service from the entity manager, repositories, renderer, notifier and the offered reactions.
     *
     * @param list<string> $reactions emojis offered for reactions (anything else is rejected)
     * @param ClockInterface $clock Clock for every timestamp it writes (conversations, participants, messages, reactions, resolution)
     * @param EventDispatcherInterface|null $events Receives the chat events; null dispatches none
     * @param ChatMentions|null $mentions Validates and stores @mentions; null keeps mention tokens as written
     * @param ChatMessageMentionRepository|null $mentionRows Mention rows (removed with a deleted message, read with the thread)
     * @param ChatReferences|null $references Validates #reference tokens; null keeps them as written
     * @param ChatLinks|null $links 1.19: validates the link cards and keeps the link index; null keeps cards as written and indexes nothing
     * @param TransactionRunnerInterface|null $transactions 1.30: runs every write unit of work; null uses ChatKit's default runner
     * @param ChatReadTimes|null $readTimes 1.35: stores read times for message info; null stores none
     * @param ChatThreadReadRepository|null $threadReads 1.36: thread followers and read cursors; null records none
     * @param ChatMessageRevisionRepository|null $revisions 1.36: previous texts of edited messages; null keeps none
     * @param ChatMenuOptions|null $menuOptions 1.36: whether edit history is kept (`message_menu.edit_history`)
     * @param ChatAttachmentCleanup|null $attachmentCleanup 2.7 (spec 259): a deleted message's files go with it; null: attachments off
     * @param ChatKitConfigProviderInterface|null $runtimeSettings 2.15: `max_pins` asked on every pin; null keeps $maxPins
     * @param ChatChannelRepository|null $channelRows 2.40 (spec 025): a channel deleted while a write waited takes nothing
     * @param bool $skinTones 2.50 (CK-REACTION-TONES): `reaction_skin_tones` (an accepted emoji with one skin tone)
     * @param ChatAccessPolicyInterface|null $access 2.50 (audit ZRW-L2): an imported root's author follows only when reachable or a participant
     * @param ChatHeldMessages|null $held 2.51 (spec 028): keeps, hidden, what a person deletes or edits under a hold; null: nothing is held
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatConversationRepository $conversations,
        private ChatParticipantRepository $participants,
        private ChatReactionRepository $reactionRepository,
        private ChatMarkdownRenderer $markdown,
        private ChatNotifier $notifier,
        private array $reactions = [],
        private ClockInterface $clock = new Clock(),
        private ?EventDispatcherInterface $events = null,
        private ?ChatMentions $mentions = null,
        private ?ChatMessageMentionRepository $mentionRows = null,
        private ?ChatReferences $references = null,
        private int $maxPins = 20,
        private ?ChatMessageRepository $messageRepository = null,
        private ?ChatAutoReplier $autoReplies = null,
        private ?ChatLinks $links = null,
        ?TransactionRunnerInterface $transactions = null,
        private ?ChatReadTimes $readTimes = null,
        private ?ChatThreadReadRepository $threadReads = null,
        private ?ChatMessageRevisionRepository $revisions = null,
        private ?ChatMenuOptions $menuOptions = null,
        private ?ChatAttachmentCleanup $attachmentCleanup = null,
        private ?ChatKitConfigProviderInterface $runtimeSettings = null,
        private ?ChatChannelRepository $channelRows = null,
        private bool $skinTones = false,
        private ?ChatAccessPolicyInterface $access = null,
        private ?ChatHeldMessages $held = null,
    ) {
        // 1.30: the container passes the runner bound to TransactionRunnerInterface; direct construction gets the default.
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * Returns the direct conversation of the two users, creating it (with both participant rows) on first use.
     *
     * @param ChatUserInterface $actor The user who opens it
     * @param ChatUserInterface $other The other person
     *
     * @return ChatConversation The direct conversation
     */
    public function openDirect(ChatUserInterface $actor, ChatUserInterface $other): ChatConversation
    {
        $conversation = $this->conversations->findDirect($actor, $other);
        if ($conversation instanceof ChatConversation) {
            return $conversation;
        }

        try {
            return $this->create(fn (ChatUserInterface ...$users): ChatConversation => ChatConversation::direct($users[0], $users[1], $this->clock->now()), [$actor, $other]);
        } catch (UniqueConstraintViolationException $lost) {
            // 1.30: another request opened the pair's conversation at the same moment: open that one.
            return $this->conversations->findDirect($actor, $other) ?? throw $lost;
        }
    }

    /**
     * 2.28 (client API): openDirect() inside one unit of work with an idempotency claim, telling whether this call created
     * the conversation. Two calls for one pair create it once: the loser's unit is rolled back whole (its claim too) and
     * runs again on the winner's row. Access is the caller's job. Publishes nothing.
     *
     * @param ChatUserInterface $actor The user who opens the conversation
     * @param ChatUserInterface $other The other person
     * @param Closure(): bool $before First statement of the unit; false aborts it
     * @param Closure(ChatConversation, bool): void $after Last statement of the unit (the conversation, whether it is new)
     * @param ChatConversation|null $existing The pair's conversation when the caller already found it: none is created
     *
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return array{ChatConversation, bool} The conversation, and whether this call created it
     *
     * @internal
     */
    public function openDirectWith(ChatUserInterface $actor, ChatUserInterface $other, Closure $before, Closure $after, ?ChatConversation $existing = null): array
    {
        $open = function () use ($actor, $other, $before, $after, $existing): array {
            if (!$before()) {
                throw new ChatIdempotencyConflict();
            }
            $found        = $existing ?? $this->conversations->findDirect($actor, $other);
            $conversation = $found ?? $this->create(fn (ChatUserInterface ...$users): ChatConversation => ChatConversation::direct($users[0], $users[1], $this->clock->now()), [$actor, $other]);
            $after($conversation, !$found instanceof ChatConversation);

            return [$conversation, !$found instanceof ChatConversation];
        };
        try {
            return $this->write($open);
        } catch (UniqueConstraintViolationException) {
            // Another request opened the pair's conversation at the same moment: it is read in a new unit (a repeatable
            // read never shows it in the first one).
            return $this->write($open);
        }
    }

    /**
     * Returns the channel's conversation (created on first use) and makes sure the actor has a participant row. Channel
     * conversations are created only here and in channelConversation() (2.18.1, the lists): ChatChannelOpeningEvent
     * (1.21) runs before it, in the same transaction, once per attempt, and a channel already in use always opens.
     *
     * @param ChatUserInterface $actor The user who opens it
     * @param ChatChannel $channel The application channel
     *
     * @throws ChatChannelDeniedException When a listener refuses to create it; nothing is written
     * @throws ChatNotFoundException 2.51: when a channel without a conversation has a reserved key (ChatChannelKey::isReserved())
     * @throws LogicException When the channel key breaks the ChatChannelKey format rule; nothing is written
     *
     * @return ChatConversation The channel conversation
     */
    public function openChannel(ChatUserInterface $actor, ChatChannel $channel): ChatConversation
    {
        $conversation = $this->channelConversation($actor, $channel);
        // 1.28: the look-alike refusal before any write. 1.30: one unit of work; a membership another request of the
        // same person wrote first is read instead (the insert runs in a savepoint: nothing else is undone, audit QD-M2).
        $this->checkMember($conversation, $actor);

        return $this->write(function () use ($conversation, $actor): ChatConversation {
            $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
            $this->participants->claim($conversation, $actor, $this->clock->now());

            return $conversation;
        });
    }

    /**
     * 2.18.1: the channel's conversation, created when it does not exist yet (ChatChannelOpeningEvent first, exactly as
     * openChannel()), without a participant row for the actor. Conversation lists call it (ChatChannelConversations) so
     * a channel whose members come from its audience is listed before its first message. The caller checks access.
     *
     * @param ChatUserInterface $actor The user the channel is resolved for (the opening event's user)
     * @param ChatChannel $channel The application channel
     * @param string $origin The opening event's origin (ChatChannelOpeningEvent::ORIGIN_*; the lists pass `list`)
     *
     * @throws ChatChannelDeniedException When a listener refuses to create it; nothing is written
     * @throws ChatNotFoundException 2.51: when a channel without a conversation has a reserved key (ChatChannelKey::isReserved())
     * @throws LogicException When the channel key breaks the ChatChannelKey format rule; nothing is written
     * @throws UniqueConstraintViolationException When another creation won and its row cannot be read here (a caller's own transaction on a repeatable read)
     * @throws TransientStorageFailure When the storage failed transiently (the connection is repaired; retry later)
     *
     * @return ChatConversation The channel conversation
     */
    public function channelConversation(ChatUserInterface $actor, ChatChannel $channel, string $origin = ChatChannelOpeningEvent::ORIGIN_OPEN): ChatConversation
    {
        $conversation = $this->conversations->findChannel($channel->key);
        if ($conversation instanceof ChatConversation) {
            return $conversation;
        }
        if (ChatChannelKey::isReserved($channel->key)) {
            // 2.51 (spec 028): nobody can create one, so it is as unknown as any other key.
            throw new ChatNotFoundException('channel', $channel->key);
        }
        ChatChannelKey::assertValid($channel->key);

        return $this->createChannel($actor, $channel, $origin);
    }

    /**
     * The owner's latest support conversation (created on first use). `$context` (`url`, `label`) records where the
     * problem was reported from, for the agents. Since 1.8 the dock opens support through ChatSupportTickets::open()
     * (active ticket or the intake draft).
     *
     * @param ChatUserInterface $owner The user asking for support
     * @param array{url?: mixed, label?: mixed}|null $context Page the request comes from; null keeps the stored one
     *
     * @return ChatConversation The support thread
     */
    public function openSupport(ChatUserInterface $owner, ?array $context = null): ChatConversation
    {
        $conversation = $this->conversations->findSupportFor($owner)
            ?? $this->create(fn (ChatUserInterface ...$users): ChatConversation => ChatConversation::support($users[0], $this->clock->now()), [$owner]);
        if ($context !== null) {
            $conversation = $this->write(function () use ($conversation, $context): ChatConversation {
                $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
                // @igor-ignore - Doctrine entity (one row), not a shared worker service.
                $conversation->setSupportContext(is_string($context['url'] ?? null) ? $context['url'] : null, is_string($context['label'] ?? null) ? $context['label'] : null);

                return $conversation;
            });
        }

        return $conversation;
    }

    /**
     * Stores a new message (rendered to HTML) with its validated #references (ChatReferences) and its @mentions of conversation members, bumps the conversation
     * activity, moves the support status (the owner's message reopens a resolved ticket and turns a waiting one open;
     * an agent's reply turns an open ticket to waiting for the user), notifies and dispatches ChatMentionEvent when
     * it mentions someone.
     *
     * @param ChatUserInterface $author The writer
     * @param ChatConversation $conversation The conversation
     * @param string $body Raw Markdown text
     * @param string|null $origin 2.20 (CK-MCP-ORIGIN): how it was written (ChatMessageOrigin: `mcp`, `api`, …); null: typed by a person
     *
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link`, (2.6) `card_not_allowed` (1.19: a link card with a link that is not accepted) or (2.20) `invalid_origin`
     *
     * @return ChatMessage The stored message
     */
    public function send(ChatUserInterface $author, ChatConversation $conversation, string $body, ?string $origin = null): ChatMessage
    {
        return $this->sendWith($author, $conversation, $body, origin: $origin);
    }

    /**
     * 1.36: send() with the statements an `Idempotency-Key` adds to its unit of work (post()).
     *
     * @param ChatUserInterface $author The writer
     * @param ChatConversation $conversation The conversation
     * @param string $body Raw Markdown text
     * @param (Closure(): bool)|null $before First statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit
     * @param string|null $cardContext 2.6 (audit ZCI-M1): the client API context of the write (card `canShare()` scope)
     * @param bool $cardApi 2.6 (audit ZCI-M1): written through the client API (card `canShare()` scope)
     * @param bool $allowEmpty 2.7 (spec 259): an empty text is accepted (the caller attaches files in `$after`)
     * @param string|null $origin 2.20 (CK-MCP-ORIGIN): how it was written (ChatMessageOrigin); null: typed by a person
     *
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link`, (2.6) `card_not_allowed` or (2.20) `invalid_origin`
     *
     * @return ChatMessage The stored message
     *
     * @internal
     */
    public function sendWith(ChatUserInterface $author, ChatConversation $conversation, string $body, ?Closure $before = null, ?Closure $after = null, ?string $cardContext = null, bool $cardApi = false, bool $allowEmpty = false, ?string $origin = null): ChatMessage
    {
        [[$message, $mentioned]] = $this->postAll($author, [new ChatDraft($conversation, $body, null, null, $cardContext, $cardApi, $allowEmpty, $origin)], $before, $after);
        // 1.11: automatic replies of the other person (direct) or of the people mentioned (channels), after the commit.
        try {
            $this->autoReplies?->afterSend($message, array_values($mentioned));
        } catch (TransientStorageFailure) {
            // 1.30: the message is committed. Automatic replies are best effort: a transient failure of theirs must not
            // report the sent message as failed (the client would send it again).
        }

        return $message;
    }

    /**
     * 1.36: writes several messages in one unit of work — the main timeline, thread replies (`ChatDraft::$threadRoot`),
     * forwards (`ChatDraft::$forwardOf`: the text is copied as given, nobody is mentioned) — with the same pipeline as
     * send(): mentions, references, links, support status, read cursors; realtime, Web Push and events after the commit.
     * The conversations are locked in id order. `$before` runs first in the unit (an idempotency claim: returning false
     * rolls the unit back and throws ChatIdempotencyConflict), `$after` last with the new messages.
     *
     * A thread reply stays out of the main timeline: it does not move the conversation's activity, the author's read
     * cursor or the closed lists; its root counts it, and its followers (the root's author, the repliers, the people it
     * mentions) are notified. No automatic reply answers a reply or a forward.
     *
     * @param ChatUserInterface $author The writer
     * @param list<ChatDraft> $drafts The messages, in order
     * @param (Closure(): bool)|null $before First statement of the unit; false aborts it
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit
     *
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link`, (2.6) `card_not_allowed` or (a root deleted meanwhile) `not_threadable`; nothing is written
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return list<ChatMessage> The stored messages, in order
     *
     * @internal
     */
    public function post(ChatUserInterface $author, array $drafts, ?Closure $before = null, ?Closure $after = null): array
    {
        return array_map(static fn (array $row): ChatMessage => $row[0], $this->postAll($author, $drafts, $before, $after));
    }

    /**
     * A nudge, stored as a `buzz` line so offline recipients see it too.
     *
     * @param ChatUserInterface $author The user who buzzes
     * @param ChatConversation $conversation The conversation
     *
     * @return ChatMessage The stored buzz message
     */
    public function buzz(ChatUserInterface $author, ChatConversation $conversation): ChatMessage
    {
        return $this->buzzWith($author, $conversation);
    }

    /**
     * 2.34: buzz() with the statements an `Idempotency-Key` adds to its unit of work (client API v1): `$before` claims
     * the key as the unit's first statement, `$after` completes it with the buzz line.
     *
     * @param ChatUserInterface $author The user who buzzes
     * @param ChatConversation $conversation The conversation
     * @param (Closure(): bool)|null $before First statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit
     *
     * @return ChatMessage The stored buzz message
     */
    public function buzzWith(ChatUserInterface $author, ChatConversation $conversation, ?Closure $before = null, ?Closure $after = null): ChatMessage
    {
        // 1.28 (audit PV-L7): a look-alike refusal comes before any write, so nothing stays pending.
        $this->checkMember($conversation, $author);
        $now     = $this->clock->now();
        $channel = $this->channelRowsOf([$conversation]);
        $message = $this->write(function () use ($author, $conversation, $now, $before, $after, $channel): ChatMessage {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            $this->assertNotTrashed($channel);
            $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
            $this->bump($conversation, $now);
            $participant = $this->participants->claim($conversation, $author, $now);
            $message     = ChatMessage::buzz($conversation, $author, $now);
            $this->entityManager->persist($message);
            $this->store($message, $participant);
            if ($after instanceof Closure) {
                $after([$message]);
            }

            return $message;
        });
        $this->announce($message);

        return $message;
    }

    /**
     * Replaces the message text (re-rendered) and its @mentions, marks it edited, notifies the recipients and
     * dispatches ChatMentionEvent for the people the edit mentions for the first time.
     *
     * @param ChatMessage $message The message to edit
     * @param string $body New raw Markdown text
     * @param string|null $origin 2.20 (CK-MCP-ORIGIN): how this edit was made (ChatMessageOrigin); null: by a person. The
     *                            message keeps its first origin; this one is its `edited_origin`
     *
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link`, (2.6) `card_not_allowed` or (2.20) `invalid_origin`
     */
    public function edit(ChatMessage $message, string $body, ?string $origin = null): void
    {
        $this->editWith($message, $body, origin: $origin);
    }

    /**
     * 2.5: edit() with the statements an `Idempotency-Key` adds to its unit of work (client API v1). The message never
     * changes for the same text. When the text read before the unit already equals it, nothing runs and no key is
     * claimed (the client's retry gets the same 200 again); once the unit runs, `$before` claims the key whatever it
     * finds under the lock (another edit committed the same text meanwhile, or the message was deleted), and `$after`
     * completes it with the message, so a replay answers it (audit ZCG-I2).
     *
     * @param ChatMessage $message The message to edit
     * @param string $body New raw Markdown text
     * @param (Closure(): bool)|null $before First statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit, with the message
     * @param string|null $origin 2.20 (CK-MCP-ORIGIN): how this edit was made (ChatMessageOrigin); null: by a person
     *
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link`, (2.6) `card_not_allowed`, (2.20) `invalid_origin`
     *                                  or (2.45) `history_immutable`
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @internal
     */
    public function editWith(ChatMessage $message, string $body, ?Closure $before = null, ?Closure $after = null, ?string $origin = null): void
    {
        if ($message->isHistory()) {
            // 2.45 (C6): imported history is never edited, by anyone (the HTTP routes answer 409).
            throw new InvalidArgumentException('history_immutable');
        }
        // 2.20: an origin outside the slug rule is refused before anything else.
        ChatMessageOrigin::check($origin);
        $body   = $this->normalize($body);
        $body   = $this->links?->normalizeCards($body) ?? $body;
        $author = $message->getAuthor();
        // 2.6 (spec 259): an edit changes the text only; the message's cards stay as they were sent (not asked again).
        $shared = [];
        if ($this->references instanceof ChatReferences) {
            $body   = $this->references->keepCards($message->getBody(), $body);
            $shared = array_map(static fn (array $card): string => $card['type'] . ':' . $card['id'], $this->references->cardTokens($message->getBody()));
        }
        // A reference the author may no longer open (or a forged one) is kept as plain text.
        $body                       = $author instanceof ChatUserInterface ? ($this->references?->validate($message->getConversation(), $author, $body, $shared) ?? $body) : $body;
        [$body, $mentioned, $group] = $author instanceof ChatUserInterface && $this->mentions instanceof ChatMentions
            ? $this->mentions->resolve($message->getConversation(), $author, $body, $message->getMentionAll())
            : [$body, [], null];
        // 1.36: the same text again (a replay, a save without change) is no edit.
        if ($body === $message->getBody()) {
            return;
        }
        $html                                   = $this->markdown->render($body);
        $now                                    = $this->clock->now();
        $history                                = $this->menuOptions?->historyEnabled() === true ? $this->revisions : null;
        [$message, $added, $revision, $changed] = $this->write(function () use ($message, $body, $html, $now, $mentioned, $group, $history, $before, $after, $origin): array {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            $message = ChatKitWrites::attach($this->entityManager, $message);
            // The conversation's row first, as every unit of work that writes its rows (one lock order: audit QD-L2).
            $this->conversations->lockActivity($message->getConversation());
            // 1.36: the text another edit committed meanwhile is the previous text (read under the lock).
            $this->lockMessage($message);
            $result = [$message, [], null, false];
            if ($body !== $message->getBody() && !$message->isDeleted()) {
                // 2.51 (spec 028): under a hold no previous text is lost (hidden: only the host reads it).
                $this->held?->beforeEdit($message, $history instanceof ChatMessageRevisionRepository ? $this->menuOptions?->maxRevisions() ?? 20 : null, $now);
                $revision = $history?->record($message, $message->getBody(), $now, $this->menuOptions?->maxRevisions() ?? 20);
                $message->edit($body, $html, $now, $origin);
                $message->mentionAll($group);
                $added = $this->mentions?->sync($message, $mentioned) ?? [];
                $this->links?->index($message);
                $result = [$message, $added, $revision, true];
            }
            if ($after instanceof Closure) {
                $after([$message]);
            }

            return $result;
        });
        if (!$changed) {
            return;
        }
        $this->notifier->messageUpdated($message, $this->reactionsOf($message));
        $this->republishBroadcasts($message);
        if ($added !== []) {
            $this->events?->dispatch(new ChatMentionEvent($message, $added, $message->getConversation(), true));
        }
        $this->events?->dispatch(new ChatMessageEditedEvent($message, $revision?->getId()));
    }

    /**
     * Turns the message into a tombstone, removes its reactions, notifies and dispatches ChatMessageDeletedEvent
     * (moderated when the deleter is not the author).
     *
     * @param ChatUserInterface $by The user who deletes it
     * @param ChatMessage $message The message
     */
    public function delete(ChatUserInterface $by, ChatMessage $message): void
    {
        $this->deleteWith($by, $message);
    }

    /**
     * 2.5: delete() with the statements an `Idempotency-Key` adds to its unit of work (client API v1).
     *
     * @param ChatUserInterface $by The user who deletes it
     * @param ChatMessage $message The message
     * @param (Closure(): bool)|null $before First statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit, with the message
     *
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @internal
     */
    public function deleteWith(ChatUserInterface $by, ChatMessage $message, ?Closure $before = null, ?Closure $after = null): void
    {
        // A deleted message leaves the pinned bar.
        $wasPinned                   = $message->getPinnedAt() instanceof DateTimeImmutable;
        [$message, $deleted, $files] = $this->write(function () use ($by, $message, $before, $after): array {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            $message = ChatKitWrites::attach($this->entityManager, $message);
            $this->conversations->lockActivity($message->getConversation());
            // 1.36 (audit UB-4): read again under the lock; a delete another request committed first is not repeated (a
            // reply would leave its root's count twice).
            $this->lockMessage($message);
            if ($message->isDeleted()) {
                if ($after instanceof Closure) {
                    $after([$message]);
                }

                return [$message, false, false];
            }
            // 2.38.1: the deletion time is read under the lock, after every reply this unit waited for: a reply that
            // committed first is never newer than its root's deletion (the time read before the wait could be older).
            $now = $this->clock->now();
            // 2.51 (spec 028): under a hold the texts are put aside first; everything below stays the same for every reader.
            $kept = $this->held?->beforeDelete($message, $now) === true;
            $message->delete($by, $now);
            $message->pin(null, null);
            foreach ($this->reactionRepository->findBy(['message' => $message]) as $reaction) {
                $this->entityManager->remove($reaction);
            }
            $this->mentionRows?->removeFor($message);
            // 1.19: a deleted message leaves the Links panel.
            $this->links?->forget($message);
            // 1.36: a deleted message keeps no text (its previous ones go too), and a deleted reply leaves the count.
            $this->revisions?->deleteFor([(int) $message->getId()]);
            // 2.7 (spec 259): its files are deleted in the same unit (their objects go after the commit).
            $files = ($kept ? $this->attachmentCleanup?->hold([(int) $message->getId()], $now) : $this->attachmentCleanup?->forMessages([(int) $message->getId()], $now)) === true;
            $root  = $message->getThreadRoot();
            if ($root instanceof ChatMessage) {
                $this->entityManager->flush();
                $this->messageRepository?->countReply($root, -1, null);
                $this->entityManager->refresh($root);
            }
            if ($after instanceof Closure) {
                $after([$message]);
            }

            return [$message, true, $files];
        });
        if (!$deleted) {
            return;
        }
        if ($files) {
            $this->attachmentCleanup?->afterCommit();
        }
        $this->notifier->messageUpdated($message);
        $this->republishBroadcasts($message);
        $root = $message->getThreadRoot();
        if ($root instanceof ChatMessage) {
            $this->notifier->messageUpdated($root, $this->reactionsOf($root));
            $this->notifier->thread($root, $this->threadReads?->followers($root) ?? []);
        }
        if ($wasPinned) {
            $this->notifier->pinsChanged($message->getConversation());
        }
        $this->events?->dispatch(new ChatMessageDeletedEvent($message, $by, $message->isModerated()));
    }

    /**
     * 2.51: an edit or a delete locks the message row (with its thread root, whose count a delete changes) right after the
     * conversation's, and reads it again under that lock, whatever the unit read before.
     *
     * @throws ChatNotFoundException When the retention purge hid the message meanwhile (a hold keeps it)
     */
    private function lockMessage(ChatMessage $message): void
    {
        $this->messageRepository?->lockIds(array_values(array_filter([$message->getThreadRoot()?->getId(), $message->getId()], is_int(...))));
        $this->entityManager->refresh($message, LockMode::PESSIMISTIC_READ);
        if ($message->getConversation()->isShelf()) {
            throw new ChatNotFoundException('row', (string) $message->getId());
        }
    }

    /**
     * 1.36 (audit UB-7): removes a direct conversation that holds no message (one a failed forward opened), with its
     * participant rows, in one unit of work under its row lock. A conversation with any message (another request wrote
     * meanwhile) stays.
     *
     * @param ChatConversation $conversation The direct conversation
     *
     * @return bool True when it was removed
     *
     * @internal
     */
    public function dropEmptyDirect(ChatConversation $conversation): bool
    {
        return $this->write(function () use ($conversation): bool {
            // Audit UB2-1: the row lock is the unit's first read (by id: no entity read before it). On MySQL / MariaDB a
            // plain read first would fix the REPEATABLE READ snapshot, and the count below would miss a first message
            // committed before the lock was granted; it would then be deleted with the conversation.
            $this->conversations->lockActivity($conversation);
            $id = (int) $conversation->getId();
            if ((int) $this->entityManager->createQueryBuilder()->select('COUNT(m.id)')->from(ChatMessage::class, 'm')->where('IDENTITY(m.conversation) = :id')->setParameter('id', $id)->getQuery()->getSingleScalarResult() > 0) {
                return false;
            }
            $this->entityManager->createQueryBuilder()->delete(ChatParticipant::class, 'p')->where('IDENTITY(p.conversation) = :id')->setParameter('id', $id)->getQuery()->execute();
            $this->entityManager->createQueryBuilder()->delete(ChatConversation::class, 'c')->where('c.id = :id')->setParameter('id', $id)->getQuery()->execute();
            // 2.0: the conversation and its participant rows the manager held are forgotten (the DQL deletes bypassed it).
            ChatKitManagedRows::forgetGone($this->entityManager, [ChatConversation::class, ChatParticipant::class]);

            return true;
        });
    }

    /**
     * Adds the reaction, or removes it when the user had already reacted with that emoji.
     *
     * @param ChatUserInterface $user The reacting user
     * @param ChatMessage $message The message
     * @param string $emoji One of the offered emojis
     *
     * @throws InvalidArgumentException `reaction` when the emoji is not offered
     *
     * @return array<string, list<string>> the message's reactions after the change
     */
    public function toggleReaction(ChatUserInterface $user, ChatMessage $message, string $emoji): array
    {
        if (!ChatEmojiCatalog::isAccepted($emoji, $this->reactions, $this->skinTones)) {
            throw new InvalidArgumentException('reaction');
        }
        if (!$this->reactionRepository->findOneFor($message, $user, $emoji) instanceof ChatReaction) {
            // 1.28: refused before any write when the read found a look-alike's reaction (folding user column).
            $this->reactionRepository->assertInsertable($user);
        }
        $now     = $this->clock->now();
        $message = $this->write(function () use ($user, $message, $emoji, $now): ChatMessage {
            $message = ChatKitWrites::attach($this->entityManager, $message);
            $this->conversations->lockActivity($message->getConversation());
            // Read again under the lock: a toggle of the same reaction from another tab is one step, not two.
            $existing = $this->reactionRepository->findOneFor($message, $user, $emoji);
            if ($existing instanceof ChatReaction) {
                $this->entityManager->remove($existing);
            } else {
                // 1.30 (audit QD-M2): a reaction another request added at the same moment is kept (savepoint insert).
                $this->reactionRepository->claim($message, $user, $emoji, $now);
            }

            return $message;
        });
        $reactions = $this->reactionsOf($message);
        $this->notifier->messageUpdated($message, $reactions);

        return $reactions;
    }

    /**
     * 2.5 (client API v1): sets (`$on`) or removes the user's reaction with the emoji, idempotently: adding a reaction the
     * user already has, or removing one they do not have, writes nothing and publishes nothing. Read again under the
     * conversation's row lock, so two devices never add it twice (and a concurrent add is kept: savepoint insert).
     *
     * @param ChatUserInterface $user The reacting user
     * @param ChatMessage $message The message
     * @param string $emoji One of the accepted emojis
     * @param bool $on True to set it, false to remove it
     * @param (Closure(): bool)|null $before First statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit, with the message
     *
     * @throws InvalidArgumentException `reaction` when the emoji is not accepted
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return array<string, list<string>> the message's reactions after the change
     *
     * @internal
     */
    public function setReaction(ChatUserInterface $user, ChatMessage $message, string $emoji, bool $on, ?Closure $before = null, ?Closure $after = null): array
    {
        if (!ChatEmojiCatalog::isAccepted($emoji, $this->reactions, $this->skinTones)) {
            throw new InvalidArgumentException('reaction');
        }
        if ($on && !$this->reactionRepository->findOneFor($message, $user, $emoji) instanceof ChatReaction) {
            // Refused before any write when the read found a look-alike's reaction (folding user column).
            $this->reactionRepository->assertInsertable($user);
        }
        $now                 = $this->clock->now();
        [$message, $changed] = $this->write(function () use ($user, $message, $emoji, $on, $now, $before, $after): array {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            $message = ChatKitWrites::attach($this->entityManager, $message);
            $this->conversations->lockActivity($message->getConversation());
            $existing = $this->reactionRepository->findOneFor($message, $user, $emoji);
            $changed  = $on !== $existing instanceof ChatReaction;
            if ($changed && $existing instanceof ChatReaction) {
                $this->entityManager->remove($existing);
            } elseif ($changed) {
                $this->reactionRepository->claim($message, $user, $emoji, $now);
            }
            if ($after instanceof Closure) {
                $after([$message]);
            }

            return [$message, $changed];
        });
        $reactions = $this->reactionsOf($message);
        if ($changed) {
            $this->notifier->messageUpdated($message, $reactions);
        }

        return $reactions;
    }

    /**
     * Marks the support thread resolved by the agent, notifies and dispatches ChatSupportStatusChangedEvent.
     *
     * 2.37 (audit ZOZ-L2): decided on the row locked and read again in the unit of work (what another change committed
     * meanwhile): only an open or waiting thread is resolved (the dock offers the button for those); a resolved or
     * closed one is left as it is, with no update and no event. ChatApiController sends a ticket's button through
     * ChatSupportTickets::changeStatus() (its line and ticket events); this is the path of other support threads and of
     * ChatMessagingInterface.
     *
     * @param ChatUserInterface $agent The support agent
     * @param ChatConversation $conversation The support thread
     */
    public function resolveSupport(ChatUserInterface $agent, ChatConversation $conversation): void
    {
        // 1.30 (audit QD-M1): the refusal before the unit of work.
        $this->assertSupport($conversation);
        $now                      = $this->clock->now();
        [$conversation, $changed] = $this->write(function () use ($agent, $conversation, $now): array {
            $conversation = $this->lockedSupport($conversation);
            $status       = $conversation->getSupportStatus() ?? SupportStatus::Open;
            if ($status !== SupportStatus::Open && $status !== SupportStatus::Waiting) {
                return [$conversation, false];
            }
            $conversation->resolve($agent, $now);

            return [$conversation, true];
        });
        if (!$changed) {
            return;
        }
        $this->notifier->supportStatusChanged($conversation);
        $this->events?->dispatch(new ChatSupportStatusChangedEvent($conversation, $agent));
    }

    /**
     * An agent reopens a resolved support thread (no-op when it is not resolved).
     *
     * 2.37 (audit ZOZ-L2): decided on the row locked and read again in the unit of work, as resolveSupport().
     *
     * @param ChatUserInterface $agent The support agent
     * @param ChatConversation $conversation The support thread
     */
    public function reopenSupport(ChatUserInterface $agent, ChatConversation $conversation): void
    {
        if (!$conversation->isResolved()) {
            return;
        }
        $this->assertSupport($conversation);
        [$conversation, $changed] = $this->write(function () use ($conversation): array {
            $conversation = $this->lockedSupport($conversation);
            if (!$conversation->isResolved()) {
                return [$conversation, false];
            }
            $conversation->reopen();

            return [$conversation, true];
        });
        if (!$changed) {
            return;
        }
        $this->notifier->supportStatusChanged($conversation);
        $this->events?->dispatch(new ChatSupportStatusChangedEvent($conversation, $agent));
    }

    /**
     * Moves the user's read cursor forward to the message (marking the user's mentions up to it read) and publishes
     * the read receipt when it moved.
     *
     * @param ChatUserInterface $user The reader
     * @param ChatConversation $conversation The conversation
     * @param int $messageId Id of the last message read
     *
     * @return bool True when the cursor moved (it never goes back)
     */
    public function markRead(ChatUserInterface $user, ChatConversation $conversation, int $messageId): bool
    {
        $member = $this->checkMember($conversation, $user);
        $now    = $this->clock->now();
        // 1.30: the cursor and the mention rows it marks read in one unit of work. The conversation's row is locked
        // first, shared (readers do not wait for each other) unless the cursor's row must be created, so it never meets a
        // new message's unit of work in the other order (audit QD-L2).
        // 1.35: the receipt cursor (what other people see) moves only past what they saw already; after "Mark unread from
        // here" a read that catches up again reaches only the reader's own tabs.
        [$moved, $receiptMoved] = $this->write(function () use ($user, $conversation, $messageId, $member, $now): array {
            $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
            $this->conversations->lockActivity($conversation, $member);
            // Audit TK-7: the participant row is read again under an exclusive lock, so a "mark unread" racing this read
            // in another tab is applied before or after it, never lost.
            $participant = $this->participants->claim($conversation, $user, $now);
            $this->entityManager->refresh($participant, LockMode::PESSIMISTIC_WRITE);
            $receipt = $participant->getReceiptMessageId();
            $moved   = $participant->markReadUpTo($messageId);
            if ($moved) {
                $this->mentionRows?->markReadUpTo($user, $conversation, $messageId, $now);
            }
            $receiptMoved = $moved && ($receipt === null || $messageId > $receipt);
            if ($receiptMoved) {
                $this->readTimes?->record($participant, $user, $messageId, $now);
            }

            return [$moved, $receiptMoved];
        });
        if ($receiptMoved) {
            $this->notifier->read($conversation, $user, $messageId);
        } elseif ($moved) {
            $this->notifier->readOwn($conversation, $user, $messageId);
        }

        return $moved;
    }

    /**
     * Participant row of the user, created on first use (channels, support agents in support threads).
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $user The user
     *
     * @return ChatParticipant The existing or newly persisted (not flushed) row
     */
    public function participant(ChatConversation $conversation, ChatUserInterface $user): ChatParticipant
    {
        $participant = $this->participants->findOneFor($conversation, $user);
        if (!$participant instanceof ChatParticipant) {
            // 1.28: refused before the insert when the read found a look-alike's row (folding user column).
            $this->participants->assertInsertable($user);
            $participant = new ChatParticipant($conversation, $user, $this->clock->now());
            $this->entityManager->persist($participant);
        }

        return $participant;
    }

    /**
     * Pins a message to the top of its conversation (1.10) and posts the "X pinned a message" line, or unpins it.
     * Access (ChatAccess::canPin) is the caller's job.
     *
     * @param ChatUserInterface $user Who pins or unpins
     * @param ChatMessage $message A text message, not deleted
     * @param bool $pinned True to pin, false to unpin
     *
     * @throws InvalidArgumentException `not_pinnable` for lines, bot messages and tombstones; `too_many_pins` over the limit
     */
    public function pin(ChatUserInterface $user, ChatMessage $message, bool $pinned): void
    {
        $this->pinWith($user, $message, $pinned);
    }

    /**
     * 2.33: inside a unit of work (post()'s `$after`, a forward): whether the message is still there (not deleted),
     * read under a **shared** row lock (`FOR SHARE`; MariaDB `LOCK IN SHARE MODE`). A delete committed meanwhile is
     * seen (a locking read reads the latest committed row) and a delete arriving later waits until the unit ends.
     * Shared, not exclusive: each forwarded copy's foreign key to the message already holds a shared lock on its row,
     * so two forwards of one message (into different conversations) asking for an exclusive lock would deadlock
     * (audit ZOV-M1); shared locks never wait for each other.
     *
     * @param ChatMessage $message The message
     *
     * @return bool False when the message is deleted or gone
     *
     * @internal
     */
    public function stillThereShared(ChatMessage $message): bool
    {
        $metadata   = $this->entityManager->getClassMetadata(ChatMessage::class);
        $connection = $this->entityManager->getConnection();
        $deleted    = ChatKitRowLock::fetchOne($connection, $connection->createQueryBuilder()
            ->select('CASE WHEN ' . $metadata->getColumnName('deletedAt') . ' IS NULL THEN 0 ELSE 1 END')
            ->from($metadata->getTableName())
            ->where($metadata->getSingleIdentifierColumnName() . ' = :id')
            ->setParameter('id', (int) $message->getId(), ParameterType::INTEGER), true);

        return $deleted !== false && (int) $deleted === 0;
    }

    /**
     * 2.32: pin() with an `Idempotency-Key`'s claim and completion in the unit (the client API). When the state read
     * before the unit already is the target and no key is given, nothing runs. Under the conversation's row lock the
     * message is read again (`FOR UPDATE`): a pin or unpin committed meanwhile by another tab, device or person is seen,
     * so two pins of one message at once never write two "pinned a message" lines nor move the pin time (2.32 race fix;
     * the dock's route goes through here too). The pinnable rules are applied again to that row: a message deleted
     * meanwhile answers `not_pinnable` and nothing is written. `max_pins` stays a soft cap (docs/CONCURRENCY.md).
     *
     * @param ChatUserInterface $user Who pins or unpins
     * @param ChatMessage $message A text message, not deleted
     * @param bool $pinned True to pin, false to unpin
     * @param (Closure(): bool)|null $before First statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit, with the message
     *
     * @throws InvalidArgumentException `not_pinnable` for lines, bot messages and tombstones; `too_many_pins` over the limit
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return bool Whether this call changed the pin
     *
     * @internal
     */
    public function pinWith(ChatUserInterface $user, ChatMessage $message, bool $pinned, ?Closure $before = null, ?Closure $after = null): bool
    {
        // 1.36: a thread reply is not pinned to the conversation.
        if (!$message->isPinnable() || $message->getThreadRoot() instanceof ChatMessage) {
            throw new InvalidArgumentException('not_pinnable');
        }
        $keyed = $before instanceof Closure || $after instanceof Closure;
        if (!$keyed && $pinned === ($message->getPinnedAt() instanceof DateTimeImmutable)) {
            return false;
        }
        $conversation = $message->getConversation();
        // 2.15: `max_pins` asked on every pin (runtime settings).
        $maxPins = $this->runtimeSettings?->current()->limit(ChatKitSettings::MAX_PINS) ?? $this->maxPins;
        if ($pinned && !$message->getPinnedAt() instanceof DateTimeImmutable && $this->messageRepository instanceof ChatMessageRepository && count($this->messageRepository->findPinned($conversation, $maxPins)) >= $maxPins) {
            throw new InvalidArgumentException('too_many_pins');
        }
        $now                        = $this->clock->now();
        [$message, $line, $changed] = $this->write(function () use ($user, $message, $pinned, $now, $before, $after): array {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            $message      = ChatKitWrites::attach($this->entityManager, $message);
            $conversation = $message->getConversation();
            $stored       = $this->conversations->lockActivity($conversation);
            $this->entityManager->refresh($message, LockMode::PESSIMISTIC_WRITE);
            // Audit ZOU-L1: the pinnable rules again on the row read under the lock (a delete committed meanwhile).
            if (!$message->isPinnable() || $message->getThreadRoot() instanceof ChatMessage) {
                throw new InvalidArgumentException('not_pinnable');
            }
            $line    = null;
            $changed = $pinned !== ($message->getPinnedAt() instanceof DateTimeImmutable);
            if ($changed) {
                if ($pinned && (!$stored instanceof DateTimeImmutable || $now > $stored)) {
                    $conversation->touch($now);
                }
                $message->pin($user, $pinned ? $now : null);
                if ($pinned) {
                    $line = ChatMessage::pinLine($conversation, $user, $message, $now);
                    $this->entityManager->persist($line);
                }
            }
            if ($after instanceof Closure) {
                $after([$message]);
            }

            return [$message, $line, $changed];
        });
        if (!$changed) {
            return false;
        }
        $this->notifier->messageUpdated($message);
        if ($line instanceof ChatMessage) {
            $this->notifier->botMessage($line);
        }
        $this->notifier->pinsChanged($message->getConversation());

        return true;
    }

    /**
     * 1.24: posts a system line in the conversation (no author: e.g. "Ana renamed the channel"), bumps its activity and
     * tells its readers. Server only: no API route posts one, so call it from your own use cases after your own access
     * checks. `$body` is a translation key of `$domain` translated for each reader (plain text when `$domain` is null);
     * `$params` fill its `%name%` placeholders. The dock shows it as text, never as HTML.
     *
     * @param ChatConversation $conversation The conversation
     * @param string $body Translation key, or plain text when `$domain` is null (at most ChatMessage::MAX_LENGTH characters)
     * @param string|null $domain Translation domain of the key; null for plain text
     * @param array<string, string> $params Translation parameters (`name` => value, without the `%`)
     *
     * @throws InvalidArgumentException `empty` or `too_long`
     *
     * @return ChatMessage The stored system line
     */
    public function postSystemLine(ChatConversation $conversation, string $body, ?string $domain = null, array $params = []): ChatMessage
    {
        $body = $this->normalize($body);
        $now  = $this->clock->now();
        $line = $this->write(function () use ($conversation, $body, $domain, $params, $now): ChatMessage {
            $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
            $this->bump($conversation, $now);
            $line = ChatMessage::system($conversation, $body, $domain, $params, $now);
            $this->entityManager->persist($line);

            return $line;
        });
        $this->notifier->botMessage($line);

        return $line;
    }

    /**
     * 2.16 (Beacon spec 275): posts a bot card message (no author) in the main timeline, or as a reply of `$root`'s thread.
     * The main timeline bumps the conversation's activity and brings it back to the lists that closed it; a reply counts
     * on its root (under the conversation's lock, the root read again: one deleted meanwhile takes no reply) and the root's
     * author follows it. Then the realtime publish, Web Push / digest to the readers and ChatMessageSentEvent (plus
     * ChatThreadReplyEvent for a reply), as any message. Server only (ChatBotCardsInterface validates the bot, the card
     * and the root first).
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatBotIdentity $bot The author identity (snapshotted)
     * @param string $body The card tokens
     * @param ChatMessage|null $root The thread root (a message of the same conversation); null for the main timeline
     *
     * @throws InvalidArgumentException `not_threadable` when the root cannot take a thread any more
     *
     * @return ChatMessage The stored message
     */
    public function postBotCard(ChatConversation $conversation, ChatBotIdentity $bot, string $body, ?ChatMessage $root = null): ChatMessage
    {
        $html    = $this->markdown->render($body);
        $now     = $this->clock->now();
        $channel = $this->channelRowsOf([$conversation]);
        $message = $this->write(function () use ($conversation, $bot, $body, $html, $root, $now, $channel): ChatMessage {
            // 2.40 (spec 025): a channel in the trash takes no card either (the same shared lock as a message).
            $this->assertNotTrashed($channel);
            $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
            $root instanceof ChatMessage ? $this->conversations->lockActivity($conversation) : $this->bump($conversation, $now);
            $message = ChatMessage::botCard($conversation, $body, $html, $bot, $now);
            if ($root instanceof ChatMessage) {
                $root = ChatKitWrites::attach($this->entityManager, $root);
                $this->entityManager->refresh($root);
                if (!$root->canStartThread()) {
                    throw new InvalidArgumentException('not_threadable');
                }
                $message->replyIn($root);
            }
            $this->entityManager->persist($message);
            $this->entityManager->flush();
            if ($root instanceof ChatMessage) {
                $this->messageRepository?->countReply($root, 1, $now);
                $this->entityManager->refresh($root);
                $rootAuthor = $root->getAuthor();
                if ($this->threadReads instanceof ChatThreadReadRepository && $rootAuthor instanceof ChatUserInterface && $this->followsAsRootAuthor($root, $rootAuthor)) {
                    $this->threadReads->claim($root, $rootAuthor, $now);
                }
            } else {
                $this->participants->reopenArchived($conversation, $now);
            }

            return $message;
        });
        $this->announce($message);

        return $message;
    }

    /**
     * 2.16 (Beacon spec 275): replaces the cards of a bot card message in place, under the conversation's row lock (the
     * message read again there), and sends `message_updated` after the commit. Not an edit (no edit time, no previous
     * text). 2.51: under a hold the replaced card is kept, hidden (ChatHeldContentInterface::previousTexts()).
     *
     * @param ChatMessage $message A bot card message
     * @param string $body The new card tokens
     * @param int|null $expectedRevision The revision the caller read; null: last writer wins
     *
     * @throws InvalidArgumentException `not_bot_card`, `not_found` (deleted meanwhile) or `card_conflict` (another update came first)
     *
     * @return ChatMessage The message after the update
     */
    public function replaceBotCard(ChatMessage $message, string $body, ?int $expectedRevision = null): ChatMessage
    {
        $html    = $this->markdown->render($body);
        $message = $this->write(function () use ($message, $body, $html, $expectedRevision): ChatMessage {
            $message = ChatKitWrites::attach($this->entityManager, $message);
            $this->conversations->lockActivity($message->getConversation());
            $this->lockMessage($message);
            if (!$message->isBotCard()) {
                throw new InvalidArgumentException('not_bot_card');
            }
            if ($message->isDeleted()) {
                throw new InvalidArgumentException('not_found');
            }
            if ($expectedRevision !== null && $expectedRevision !== $message->getCardRevision()) {
                throw new InvalidArgumentException('card_conflict');
            }
            if ($body !== $message->getBody()) {
                // 2.51 (spec 028): a card may quote what people wrote: under a hold the replaced one is put aside too.
                $this->held?->beforeCard($message, $this->clock->now());
            }
            $message->replaceCard($body, $html);

            return $message;
        });
        $this->notifier->messageUpdated($message, $this->reactionsOf($message));

        return $message;
    }

    /**
     * 1.24: mutes the conversation for the user until the given time (no Web Push, no e-mail digest, left out of
     * group mentions, not counted in the dock's total badge, no sound; its own unread count stays), or unmutes it with
     * null. Unmuting a conversation the user has no participant row in changes nothing (audit KC-L4: no row is created). Access is the caller's job (ChatVoter::VIEW).
     *
     * @param ChatUserInterface $user The user
     * @param ChatConversation $conversation The conversation
     * @param DateTimeImmutable|null $until Mute end; null to unmute
     *
     * @return ChatParticipant|null The user's participant row; null when unmuting without one
     */
    public function mute(ChatUserInterface $user, ChatConversation $conversation, ?DateTimeImmutable $until): ?ChatParticipant
    {
        $member = $until instanceof DateTimeImmutable ? $this->checkMember($conversation, $user) : $this->participants->findOneFor($conversation, $user) instanceof ChatParticipant;
        if (!$member && !$until instanceof DateTimeImmutable) {
            return null;
        }
        $now = $this->clock->now();

        return $this->write(function () use ($user, $conversation, $until, $member, $now): ChatParticipant {
            $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
            $this->conversations->lockActivity($conversation, $member);
            $participant = $this->participants->claim($conversation, $user, $now);
            $participant->muteUntil($until);

            return $participant;
        });
    }

    /**
     * Closes (archives) conversations in the user's list, or reopens them; only for that user, nothing is deleted.
     *
     * @param ChatUserInterface $user The user
     * @param list<ChatConversation> $conversations The conversations
     * @param bool $archived True to close, false to reopen
     */
    public function archive(ChatUserInterface $user, array $conversations, bool $archived): void
    {
        $this->archiveWith($user, $conversations, $archived);
    }

    /**
     * 2.34: archive() with the statements an `Idempotency-Key` adds to its unit of work (client API "Close all read"):
     * `$before` claims the key as the unit's first statement, `$after` is its last statement.
     *
     * @param ChatUserInterface $user The user
     * @param list<ChatConversation> $conversations The conversations
     * @param bool $archived True to close, false to reopen
     * @param (Closure(): bool)|null $before First statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(): void)|null $after Last statement of the unit
     */
    public function archiveWith(ChatUserInterface $user, array $conversations, bool $archived, ?Closure $before = null, ?Closure $after = null): void
    {
        foreach ($conversations as $conversation) {
            // 1.28: every look-alike refusal before the first write.
            $this->checkMember($conversation, $user);
        }
        // One lock order for several conversations: by id.
        usort($conversations, static fn (ChatConversation $a, ChatConversation $b): int => $a->getId() <=> $b->getId());
        $now = $this->clock->now();
        $this->write(function () use ($user, $conversations, $archived, $now, $before, $after): void {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            foreach ($conversations as $conversation) {
                $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
                $this->conversations->lockActivity($conversation);
                $this->participants->claim($conversation, $user, $now)->archive($archived ? $now : null);
            }
            if ($after instanceof Closure) {
                $after();
            }
        });
    }

    /**
     * 1.36: the pipeline of send() for several drafts (post()).
     *
     * @param list<ChatDraft> $drafts
     * @param (Closure(): bool)|null $before
     * @param (Closure(list<ChatMessage>): void)|null $after
     *
     * @return list<array{ChatMessage, array<int|string, ChatUserInterface>}> Each message with the people it mentions
     */
    private function postAll(ChatUserInterface $author, array $drafts, ?Closure $before, ?Closure $after): array
    {
        $prepared = [];
        foreach ($drafts as $draft) {
            // 2.20: an origin outside the slug rule is refused before anything else.
            ChatMessageOrigin::check($draft->origin);
            $conversation = $draft->conversation;
            $forward      = $draft->forwardOf instanceof ChatMessage;
            $body         = $this->normalize($draft->body, $draft->allowEmpty);
            $body         = $this->links?->normalizeCards($body) ?? $body;
            // A forward keeps its #reference tokens: they are resolved for each reader of the target (the neutral chip
            // for whoever may not open them), and it mentions nobody.
            $body                       = $forward ? $body : ($this->references?->validate($conversation, $author, $body, [], $draft->cardContext, $draft->cardApi) ?? $body);
            [$body, $mentioned, $group] = $forward ? [$body, [], null] : ($this->mentions?->resolve($conversation, $author, $body) ?? [$body, [], null]);
            // 1.28 (audit PV-D7): a look-alike refusal of the author's participant row comes before any write.
            $this->checkMember($conversation, $author);
            // 1.30 (audit QD-I2): rendered before the unit of work, not under the conversation's row lock.
            $prepared[] = [$draft, $body, $this->markdown->render($body), $mentioned, $group];
        }
        $now = $this->clock->now();
        // 2.40 (spec 025): the channel rows are found before the unit (its first reads are its locks).
        $channels = $this->channelRowsOf(array_map(static fn (array $entry): ChatConversation => $entry[0]->conversation, $prepared));
        // 1.30: one unit of work (messages, mentions, links, activity, support status, read cursors, reopened lists).
        $written = $this->write(function () use ($author, $prepared, $now, $before, $after, $channels): array {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            // One lock order for several conversations: by id. A conversation that gets a main-timeline message moves
            // its activity forward; one that only gets thread replies is locked without it.
            $locks = [];
            foreach ($prepared as [$draft]) {
                $id = (int) $draft->conversation->getId();
                // 2.42 (spec 027): a broadcast reply joins the timeline, so it moves the activity like a send.
                $locks[$id] = ($locks[$id] ?? false) || !$draft->threadRoot instanceof ChatMessage || $draft->broadcast;
            }
            ksort($locks);
            // 2.40 (spec 025): the channel rows first (shared), then the conversations: a channel deleted meanwhile takes nothing.
            $this->assertNotTrashed($channels);
            $attached = [];
            foreach ($locks as $id => $main) {
                $conversation = null;
                foreach ($prepared as [$draft]) {
                    if ((int) $draft->conversation->getId() === $id) {
                        $conversation = ChatKitWrites::attach($this->entityManager, $draft->conversation);

                        break;
                    }
                }
                assert($conversation instanceof ChatConversation);
                $main ? $this->bump($conversation, $now) : $this->conversations->lockActivity($conversation);
                $attached[$id] = $conversation;
            }
            $rows = [];
            foreach ($prepared as [$draft, $body, $html, $mentioned, $group]) {
                $conversation = $attached[(int) $draft->conversation->getId()];
                $participant  = $this->participants->claim($conversation, $author, $now);
                $message      = new ChatMessage($conversation, $author, $body, $html, $now);
                $message->originate($draft->origin);
                $message->mentionAll($group);
                $root = $draft->threadRoot instanceof ChatMessage ? ChatKitWrites::attach($this->entityManager, $draft->threadRoot) : null;
                if ($root instanceof ChatMessage) {
                    // 1.36 (audit UB-4): the root read again under the conversation's lock: one deleted meanwhile takes no reply.
                    $this->entityManager->refresh($root);
                    if (!$root->canStartThread()) {
                        throw new InvalidArgumentException('not_threadable');
                    }
                    $message->replyIn($root, $draft->broadcast);
                }
                if ($draft->forwardOf instanceof ChatMessage) {
                    $message->forwardOf(ChatKitWrites::attach($this->entityManager, $draft->forwardOf));
                }
                $this->entityManager->persist($message);
                // 1.19: the message's links go to the index of the Links panel (flushed with the message).
                $this->links?->index($message);
                $mentioned = $this->mentions?->sync($message, $mentioned) ?? [];
                $reopened  = !$root instanceof ChatMessage && $this->supportTransition($conversation, $author);
                if ($root instanceof ChatMessage) {
                    $this->storeReply($message, $mentioned, $now);
                    // 2.42 (spec 027): a broadcast reply is also a timeline message: the author's read cursor moves
                    // onto it and the conversation comes back to the lists of those who closed it.
                    if ($message->isThreadBroadcast()) {
                        $this->store($message, $participant);
                    }
                } else {
                    $this->store($message, $participant);
                }
                $rows[] = [$message, $mentioned, $reopened];
            }
            if ($after instanceof Closure) {
                $after(array_map(static fn (array $row): ChatMessage => $row[0], $rows));
            }

            return $rows;
        });
        $result = [];
        foreach ($written as [$message, $mentioned, $reopened]) {
            $conversation = $message->getConversation();
            $this->announce($message);
            if ($reopened) {
                $this->events?->dispatch(new ChatSupportStatusChangedEvent($conversation, $author));
                if ($conversation->isTicket()) {
                    $this->events?->dispatch(new SupportTicketStatusChangedEvent($conversation, SupportStatus::Resolved, $author));
                    $this->events?->dispatch(new SupportTicketReopenedEvent($conversation, $author));
                }
            }
            if ($mentioned !== []) {
                $this->events?->dispatch(new ChatMentionEvent($message, $mentioned, $conversation));
            }
            // 2.6 (spec 259): one event per typed card, ids only (a forward never holds cards).
            foreach ($message->isForwarded() ? [] : $this->references?->cardTokens($message->getBody()) ?? [] as $card) {
                $this->events?->dispatch(new ChatCardSharedEvent($card['type'], $card['id'], $conversation->getUuid(), $message->getUuid(), $author->getChatPublicId()));
            }
            $result[] = [$message, $mentioned];
        }

        return $result;
    }

    /**
     * 1.36: inside the unit of work of a thread reply: stores it, counts it on its root (one statement, under the
     * conversation's lock), and records the followers — the author (who has read it), the root's author and the people
     * it mentions.
     *
     * @param array<int|string, ChatUserInterface> $mentioned
     */
    private function storeReply(ChatMessage $reply, array $mentioned, DateTimeImmutable $now): void
    {
        $this->entityManager->flush();
        $root = $reply->getThreadRoot();
        assert($root instanceof ChatMessage);
        $this->messageRepository?->countReply($root, 1, $now);
        $this->entityManager->refresh($root);
        $author = $reply->getAuthor();
        assert($author instanceof ChatUserInterface);
        // Audit UB-5: only the people the reply names follow it (@channel / @here notify, they do not follow).
        $named      = ChatMentions::parse($reply->getBody());
        $followers  = array_values(array_filter($mentioned, static fn (ChatUserInterface $user): bool => isset($named[$user->getChatPublicId()])));
        $rootAuthor = $root->getAuthor();
        // 2.45 (Q-MG-21): the author of an imported root exists only in the imported thread: never made a follower.
        if ($rootAuthor instanceof ChatUserInterface && $this->followsAsRootAuthor($root, $rootAuthor)) {
            $followers[] = $rootAuthor;
        }
        if ($this->threadReads instanceof ChatThreadReadRepository) {
            $this->threadReads->readUpTo($this->threadReads->claim($root, $author, $now), (int) $reply->getId(), $now);
            foreach ($followers as $follower) {
                if (!ChatUserReferences::same($follower, $author)) {
                    $this->threadReads->claim($root, $follower, $now);
                }
            }
        }
    }

    /**
     * Whether a thread root's author follows the thread when someone replies: a resolved user, not on a history row
     * (2.45, Q-MG-21). 2.50 (audit ZRW-L2): on an imported root only a reachable author or one who takes part in the
     * conversation; the author-only account of an import never gets a follower row.
     */
    private function followsAsRootAuthor(ChatMessage $root, ChatUserInterface $author): bool
    {
        if ($author instanceof UnresolvedChatUser || $root->isHistory()) {
            return false;
        }

        return !$root->isImported() || $this->access?->isReachable($author) !== false || $this->participants->findOneFor($root->getConversation(), $author) instanceof ChatParticipant;
    }

    /**
     * 2.42 (audit ZPN-3): after a root is edited or deleted, its live broadcast replies are published again, so open
     * timelines repaint their context row (the new excerpt, or "deleted") instead of keeping the old text.
     *
     * @param ChatMessage $message The edited or deleted message (nothing happens unless it is a root with replies)
     */
    private function republishBroadcasts(ChatMessage $message): void
    {
        if ($message->getThreadRoot() instanceof ChatMessage || $message->getThreadReplyCount() < 1 || !$this->messageRepository instanceof ChatMessageRepository) {
            return;
        }
        $replies = $this->messageRepository->findLiveBroadcastReplies($message, self::BROADCAST_REPUBLISH_MAX);
        if ($replies === []) {
            return;
        }
        $reactions = $this->reactionRepository->summaryFor(array_map(static fn (ChatMessage $reply): int => (int) $reply->getId(), $replies));
        foreach ($replies as $reply) {
            $this->notifier->messageUpdated($reply, $reactions[(int) $reply->getId()] ?? []);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function reactionsOf(ChatMessage $message): array
    {
        return $this->reactionRepository->summaryFor([(int) $message->getId()])[(int) $message->getId()] ?? [];
    }

    /**
     * Support status after a new message; true when the owner reopened a resolved thread (events to dispatch).
     */
    private function supportTransition(ChatConversation $conversation, ChatUserInterface $author): bool
    {
        if (!$conversation->isSupport()) {
            return false;
        }
        $isOwner = ChatUserReferences::same($conversation->getSupportOwner(), $author);
        $status  = $conversation->getSupportStatus();
        if ($isOwner && $status === SupportStatus::Resolved) {
            $conversation->reopen();

            return true;
        }
        if ($isOwner && $status === SupportStatus::Waiting) {
            $conversation->changeSupportStatus(SupportStatus::Open, $author, $this->clock->now());
        } elseif (!$isOwner && $status === SupportStatus::Open && $conversation->isTicket()) {
            $conversation->changeSupportStatus(SupportStatus::Waiting, $author, $this->clock->now());
        }

        return false;
    }

    private function normalize(string $body, bool $allowEmpty = false): string
    {
        $body = trim(str_replace(["\r\n", "\r"], "\n", ChatMarkdownRenderer::clean($body)));
        if ($body === '' && !$allowEmpty) {
            throw new InvalidArgumentException('empty');
        }
        if (mb_strlen($body) > ChatMessage::MAX_LENGTH) {
            throw new InvalidArgumentException('too_long');
        }

        return $body;
    }

    /**
     * Inside the unit of work of a new message: stores it (its id), moves the author's read cursor onto it and brings
     * the conversation back to the lists of those who closed it.
     */
    private function store(ChatMessage $message, ChatParticipant $participant): void
    {
        // The id of the new message (the author's read cursor points at it).
        $this->entityManager->flush();
        // The author has read everything up to their own message (1.35: and the read time of what they had not read yet).
        if ($participant->markReadUpTo((int) $message->getId())) {
            $this->readTimes?->record($participant, $participant->getUser(), (int) $message->getId(), $message->getCreatedAt());
        }
        // 1.10: a new message brings the conversation back to the lists of those who closed it (not muted ones; a
        // resolved or closed ticket stays closed).
        $conversation = $message->getConversation();
        if (!$conversation->isSupport() || !in_array($conversation->getSupportStatus(), [SupportStatus::Resolved, SupportStatus::Closed], true)) {
            $this->participants->reopenArchived($conversation, $message->getCreatedAt());
        }
    }

    /**
     * After the commit: the realtime publish and ChatMessageSentEvent of a new message.
     */
    private function announce(ChatMessage $message): void
    {
        $root = $message->getThreadRoot();
        if (!$root instanceof ChatMessage) {
            $this->notifier->messageCreated($message);
            $this->events?->dispatch(new ChatMessageSentEvent($message));

            return;
        }
        // 1.36: every reader's open thread gets the reply and the root its count; Web Push only to the followers.
        // 2.42 (spec 027): a broadcast reply is a timeline message too: Web Push and the digest reach every reader once.
        $followers = $this->threadReads?->followers($root) ?? [];
        $this->notifier->messageCreated($message, [], $message->isThreadBroadcast() ? null : $followers);
        $this->notifier->messageUpdated($root, $this->reactionsOf($root));
        $this->notifier->thread($root, $followers);
        $this->events?->dispatch(new ChatMessageSentEvent($message));
        $this->events?->dispatch(new ChatThreadReplyEvent($root, $message));
    }

    /**
     * 1.30: the first statement of a unit of work that adds a line to the conversation. It locks the conversation row
     * (exclusive) before any insert takes a shared foreign-key lock on it, so two messages of one conversation queue
     * instead of deadlocking (MySQL / MariaDB), and moves the activity time forward only: a concurrent message that
     * committed a later time is never set back.
     */
    /**
     * 2.40 (spec 025): the channel rows of the channel conversations a write goes to, read before its unit of work
     * (ChatChannelRepository::rowIdsOf()); empty without the channel rows (a host that builds the service itself).
     *
     * @param list<ChatConversation> $conversations The conversations written to
     *
     * @return array<int, array{int, string}> Channel row id and conversation uuid, by conversation id
     */
    private function channelRowsOf(array $conversations): array
    {
        $uuids = [];
        foreach ($conversations as $conversation) {
            if ($conversation->isChannel()) {
                $uuids[(int) $conversation->getId()] = $conversation->getUuid();
            }
        }
        $rows = [];
        foreach ($this->channelRows?->rowIdsOf(array_keys($uuids)) ?? [] as $conversationId => $rowId) {
            $rows[$conversationId] = [$rowId, $uuids[$conversationId]];
        }

        return $rows;
    }

    /**
     * 2.40 (spec 025): inside the unit, before the conversations' locks: a shared lock on the channel rows found by
     * channelRowsOf() (ChatChannelRepository::lockSharedTrashed()); one in the trash refuses the whole write (nothing
     * is pending yet). The order of every channel writer (channel row, then conversation), so a delete is seen whether
     * it commits before this unit or waits for it.
     *
     * @param array<int, array{int, string}> $channels Channel row id and conversation uuid, by conversation id
     *
     * @throws ChatNotFoundException When a conversation's channel is in the trash
     */
    private function assertNotTrashed(array $channels): void
    {
        if ($channels === []) {
            return;
        }
        foreach ($this->channelRows?->lockSharedTrashed(array_map(static fn (array $channel): int => $channel[0], $channels)) ?? [] as $gone) {
            throw new ChatNotFoundException('conversation', $channels[$gone][1]);
        }
    }

    private function bump(ChatConversation $conversation, DateTimeImmutable $now): void
    {
        $stored = $this->conversations->lockActivity($conversation);
        if (!$stored instanceof DateTimeImmutable || $now > $stored) {
            $conversation->touch($now);
        }
    }

    /**
     * Before any write (1.28): whether the user has a participant row; without one, a look-alike's row read in the same
     * column refuses the insert that would clash with it (nothing is pending when it throws).
     *
     * @throws ChatUserLookAlikeException When the user's row would fold onto a look-alike's
     *
     * @return bool Whether the row exists
     */
    private function checkMember(ChatConversation $conversation, ChatUserInterface $user): bool
    {
        if ($this->participants->findOneFor($conversation, $user) instanceof ChatParticipant) {
            return true;
        }
        $this->participants->assertInsertable($user);

        return false;
    }

    /**
     * 1.30 (audit QD-M1): the support-only refusal of resolve / reopen, before the unit of work.
     */
    private function assertSupport(ChatConversation $conversation): void
    {
        if (!$conversation->isSupport()) {
            throw new LogicException('Only support conversations can be resolved or reopened.');
        }
    }

    /**
     * 1.30: runs one write unit of work through ChatKit's runner (flushed inside it).
     *
     * @template T
     *
     * @return T
     */
    /**
     * 2.37 (audit ZOZ-L2): inside a unit of work, the support thread attached, its row locked (`FOR UPDATE`, before any
     * other statement on it) and read again under the lock (a locking read on the row already held: no upgrade).
     */
    private function lockedSupport(ChatConversation $conversation): ChatConversation
    {
        $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
        $this->conversations->lockActivity($conversation);
        $this->entityManager->refresh($conversation, LockMode::PESSIMISTIC_READ);

        return $conversation;
    }

    private function write(callable $work): mixed
    {
        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, $work);
    }

    /**
     * The first opening of a channel: the event and the insert in one unit of work (ChatChannelOpeningEvent once per
     * attempt), then the row, whoever wrote it.
     *
     * @throws ChatChannelDeniedException When a listener refused and the channel still does not exist
     * @throws UniqueConstraintViolationException When another opening won and its row cannot be read here (a caller's own transaction on a repeatable read)
     */
    private function createChannel(ChatUserInterface $actor, ChatChannel $channel, string $origin): ChatConversation
    {
        // A listener's `SELECT … FOR UPDATE` lasts until this commit. The connection's transaction, not the
        // EntityManager's: that one flushes pending changes whatever happened (audit GZ-L2: a refusal never flushes
        // what is pending). What a listener flushed stays even if it throws afterwards, so its exception leaves the unit
        // of work as a value. 1.30: a connection-only runner instead of Connection::transactional(), whose rollback
        // failed after a nested deadlock (savepoint gone, 1305) and hid the deadlock: the connection is repaired and a
        // transient failure surfaces as TransientStorageFailure (409 + Retry-After). The row goes in through DBAL, so the manager has
        // nothing of this unit to flush or discard.
        $runner = ChatKitTransactionRunner::forConnection($this->entityManager->getConnection());
        // @igor-ignore - The runner calls the closure once, now, and keeps nothing (stateless, per call).
        [$opening, $failure, $lost] = $runner->run(function () use ($actor, $channel, $origin): array {
            $opening = new ChatChannelOpeningEvent($channel, $actor, $origin);
            try {
                $this->events?->dispatch($opening);
            } catch (Throwable $thrown) {
                return [$opening, $thrown, null];
            }

            return [$opening, null, $opening->isDenied() ? null : $this->insertChannel($channel)];
        });
        if ($failure instanceof Throwable) {
            throw $failure;
        }
        // Read after the commit: inside the transaction a repeatable read may not see the row of whoever got there first.
        // A channel that now exists opens for this person too, even if the limit was reached by creating it.
        $conversation = $this->conversations->findChannel($channel->key);
        if ($conversation instanceof ChatConversation) {
            return $conversation;
        }
        if ($opening->isDenied()) {
            throw new ChatChannelDeniedException($channel->key, $opening->reason());
        }

        throw $lost ?? new LogicException('The channel row was written but cannot be read.');
    }

    /**
     * Writes the channel's row through DBAL in a savepoint (ChatKitRows): losing to another first opening of the same
     * channel is not an error and leaves the transaction usable (Postgres aborts it otherwise).
     *
     * @return UniqueConstraintViolationException|null What stopped the insert; null when this call wrote the row
     */
    private function insertChannel(ChatChannel $channel): ?UniqueConstraintViolationException
    {
        return ChatKitRows::insert($this->entityManager, ChatConversation::channel($channel->key, $this->clock->now()));
    }

    /**
     * A new conversation with its participant rows, in one unit of work.
     *
     * 1.30 (audit QD-M2): the conversation's row goes in through a savepoint (ChatKitRows). Two simultaneous first
     * messages to the same pair hit its unique key: the loser's unit of work is rolled back with nothing else undone
     * (no manager reset, the caller's entities stay managed) and the caller reads the winner's row.
     *
     * 1.28 (audit PV-L2, `string` mode): the participant rows are claimed one by one; the read before each insert finds
     * a look-alike's row on a column that folds (`Bob` next to `bob`), and ChatUserLookAlikeException is thrown. Audit
     * PV-D1: the whole unit is rolled back on the refusal (a savepoint inside the caller's own transaction) and only
     * ChatKit's rows are detached. Audit PV-L6: ChatKit's runner flushes the caller's pending changes on their own
     * first, so a refusal never rolls them back.
     *
     * @param callable(ChatUserInterface ...): ChatConversation $make Builds the new conversation
     * @param list<ChatUserInterface> $participants
     *
     * @throws ChatUserLookAlikeException When the participant column folds two of the participants into one
     * @throws UniqueConstraintViolationException When another request created the same conversation first
     */
    private function create(callable $make, array $participants): ChatConversation
    {
        return $this->write(function () use ($make, $participants): ChatConversation {
            $new  = $make(...$participants);
            $lost = ChatKitRows::insert($this->entityManager, $new);
            if ($lost instanceof UniqueConstraintViolationException) {
                throw $lost;
            }
            $conversation = $this->conversations->findOneByUuid($new->getUuid()) ?? throw new LogicException('The conversation row was written but cannot be read.');
            $now          = $this->clock->now();
            foreach ($participants as $user) {
                $this->participants->claim($conversation, $user, $now);
            }

            return $conversation;
        });
    }
}
