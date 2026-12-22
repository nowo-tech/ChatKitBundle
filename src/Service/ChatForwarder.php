<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use Closure;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentViews;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatForwardPolicyInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatMessageForwardedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageForwardingEvent;
use Nowo\ChatKitBundle\Model\ChatForwardRequest;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_values;
use function count;
use function is_array;
use function is_string;
use function preg_replace;
use function trim;
use function usort;

/**
 * 1.36 (Beacon, D-20261118-02): "Forward" (`message_menu.forward`) — copies a text message to up to `max_targets`
 * conversations (or new direct conversations), all or nothing: every target is checked first (SEND, tickets only for
 * agents, ChatMessageForwardingEvent, ChatForwardPolicyInterface) and one refusal refuses the whole forward. The copy
 * mentions nobody (mention tokens become plain names, `@channel` / `@here` plain words), keeps its #reference tokens
 * (each reader sees what they may open) and remembers its source, which a reader sees named only when they may read it.
 * One unit of work for every target, under an `Idempotency-Key`. Access to the source (ChatVoter::FORWARD) is the
 * caller's job. Stateless.
 *
 * 2.33 (races, dock and client API): in the unit, after the key's claim, the ChatKit-owned channel rows of the targets
 * are locked (shared, in id order, before the conversation locks: the house order channel → conversation) and a channel
 * archived meanwhile refuses the forward (ChatForwardRefused with its index); after the conversation locks the source is
 * read again under a shared row lock (audit ZOV-M1: the copies' foreign keys already hold one) and one deleted meanwhile
 * answers `not_found`. Nothing is
 * written then. Rights the host decides are checked before the unit only (no host call under a lock).
 */
final readonly class ChatForwarder
{
    /** 2.7 (spec 259, Q-259-8 A): the refusal of a forward of a message with files. */
    public const string HAS_ATTACHMENTS = 'has_attachments';

    /**
     * @param ChatForwardPolicyInterface $policy The application's veto (the default allows every forward)
     * @param EventDispatcherInterface|null $events ChatMessageForwardingEvent (before) and ChatMessageForwardedEvent (after the commit)
     * @param ChatReferences|null $references Neutralizes the #references the forwarder may not open (audit UB-2)
     * @param ChatAttachmentViews|null $attachments 2.7: refuses a message with files (Q-259-8 A); null: attachments off
     * @param ChatChannelRepository|null $channelRows 2.33: the owned target channels read again under a lock; null: not re-read
     * @param ChatOwnedChannels|null $ownedChannels 2.33: which target channels ChatKit owns
     */
    public function __construct(
        private ChatService $chat,
        private ChatMenuOptions $options,
        private ChatAccess $access,
        private ChatVoter $voter,
        private ChatConversationRepository $conversations,
        private ChatDirectoryInterface $directory,
        private ChatIdempotency $idempotency,
        private ChatForwardPolicyInterface $policy,
        private ?EventDispatcherInterface $events = null,
        private ?ChatReferences $references = null,
        private ?ChatAttachmentViews $attachments = null,
        private ?ChatChannelRepository $channelRows = null,
        private ?ChatOwnedChannels $ownedChannels = null,
    ) {
    }

    /**
     * Whether "Forward" is offered.
     */
    public function enabled(): bool
    {
        return $this->options->forwardEnabled();
    }

    /**
     * 2.33: the most targets of one forward (`message_menu.forward.max_targets`, asked on every use: runtime settings).
     */
    public function maxTargets(): int
    {
        return $this->options->maxForwardTargets();
    }

    /**
     * Whether the user may forward into a conversation: SEND there; into a ticket, support agents only.
     *
     * @param ChatUserInterface $user The user
     * @param ChatConversation $target The conversation
     */
    public function mayForwardInto(ChatUserInterface $user, ChatConversation $target): bool
    {
        return $this->voter->decide(ChatVoter::VIEW, $target, $user) && $this->voter->decide(ChatVoter::SEND, $target, $user)
            && (!$target->isSupport() || $this->access->isSupportAgent($user));
    }

    /**
     * Whether the user may start a direct conversation with someone to forward to them.
     *
     * @param ChatUserInterface $user The user
     * @param ChatUserInterface $other The other person
     */
    public function mayForwardTo(ChatUserInterface $user, ChatUserInterface $other): bool
    {
        return $this->access->canOpenDirect($user, $other) && $this->access->canWriteDirect($user, $other);
    }

    /**
     * Forwards the message.
     *
     * @param ChatUserInterface $actor Who forwards (ChatVoter::FORWARD on the source)
     * @param ChatMessage $source The message
     * @param list<mixed> $targets `{conversationUuid}` or `{contactUuid}` each
     * @param string|null $comment Posted first in each target as the actor's own message
     * @param string $key The `Idempotency-Key`
     * @param string|null $context 2.33: the client API context the comment is written from (card `canShare()` scope)
     * @param bool $api 2.33: written through the client API (card `canShare()` scope of the comment)
     *
     * @throws InvalidArgumentException `invalid_targets` (none, too many, malformed), `not_found` (an unknown target;
     *                                  2.33: the source deleted meanwhile),
     *                                  `empty`, `too_long`, `invalid_link`, `idempotency_mismatch`, (2.6) `card_not_allowed`
     * @throws ChatForwardRefused When a target is refused (nothing is written)
     *
     * @return array{list<ChatMessage>, bool} The forwarded copies (one per target, in order), and whether an earlier
     *                                        request with the key created them
     */
    public function forward(ChatUserInterface $actor, ChatMessage $source, array $targets, ?string $comment, string $key, ?string $context = null, bool $api = false): array
    {
        if ($targets === [] || count($targets) > $this->options->maxForwardTargets()) {
            throw new InvalidArgumentException('invalid_targets');
        }
        // 2.6 (spec 259, owner decision): no forwarding of a message holding typed cards in v1 (a card is shared once,
        // by its author, where the provider allowed it).
        if ($this->references?->hasCards($source->getBody()) === true) {
            throw new InvalidArgumentException(ChatReferences::CARD_NOT_ALLOWED);
        }
        // 2.7 (spec 259, Q-259-8 A): no forwarding of a message with files in v1 (one row, one stored object).
        if (($this->attachments?->forMessages([$source]) ?? []) !== []) {
            throw new InvalidArgumentException(self::HAS_ATTACHMENTS);
        }
        $comment = $comment === null || trim($comment) === '' ? null : $comment;
        // Each target: an open conversation, or a person (a direct conversation opened once every check passed).
        $resolved = [];
        $keys     = [];
        foreach (array_values($targets) as $index => $target) {
            [$conversation, $person] = $this->resolve($actor, $target, $index);
            $id                      = $conversation instanceof ChatConversation ? 'c' . $conversation->getUuid() : 'u' . $person?->getChatPublicId();
            if (isset($keys[$id])) {
                continue;
            }
            $keys[$id] = true;
            $this->veto($actor, $source, $conversation, $person, $index);
            $resolved[] = [$conversation, $person, $index];
        }
        $channels = $this->ownedTargetChannels($resolved);
        // The request as sent (a person whose direct conversation the first forward opened is still the same request).
        $hash = ChatIdempotency::hash(['forward', $source->getUuid(), array_values($targets), $comment]);

        // @igor-ignore - The closure runs once, now, inside run(), and is kept nowhere (stateless, per call).
        [$messages, $replayed] = $this->idempotency->run($actor, $key, $hash, function (Closure $before, Closure $after) use ($actor, $source, $resolved, $comment, $channels, $context, $api): array {
            $drafts = [];
            $opened = [];
            // Audit UB-2: a #reference the forwarder may not open is copied without its title.
            $body = self::plainText($this->references?->neutralizeFor($actor, $source->getBody()) ?? $source->getBody());
            foreach ($resolved as [$conversation, $person]) {
                if (!$conversation instanceof ChatConversation) {
                    $conversation = $this->chat->openDirect($actor, $person ?? throw new InvalidArgumentException('not_found'));
                    $opened[]     = $conversation;
                }
                if ($comment !== null) {
                    $drafts[] = new ChatDraft($conversation, $comment, null, null, $context, $api);
                }
                $drafts[] = new ChatDraft($conversation, $body, null, $source);
            }
            // 2.33: the owned target channels after the key's claim (before the conversation locks), the source after them.
            $claim = function () use ($before, $channels): bool {
                if ($before() !== true) {
                    return false;
                }
                $this->lockTargetChannels($channels);

                return true;
            };
            $complete = function (array $messages) use ($after, $source): void {
                // Audit ZOV-M1: a shared lock (the copies' foreign keys already hold one on the source).
                if (!$this->chat->stillThereShared($source)) {
                    throw new InvalidArgumentException('not_found');
                }
                $after(array_values($messages));
            };
            try {
                return $this->chat->post($actor, $drafts, $claim, $complete);
            } catch (Throwable $failure) {
                // Audit UB-7: a direct conversation this forward opened goes again when the forward wrote nothing (not when
                // another request with the key committed: that one wrote into it).
                foreach ($failure instanceof ChatIdempotencyConflict ? [] : $opened as $conversation) {
                    $this->chat->dropEmptyDirect($conversation);
                }

                throw $failure;
            }
        });
        $copies = array_values(array_filter($messages, static fn (ChatMessage $message): bool => $message->isForwarded()));
        if (!$replayed) {
            foreach ($copies as $copy) {
                $this->events?->dispatch(new ChatMessageForwardedEvent($source, $copy, $actor));
            }
        }

        return [$copies, $replayed];
    }

    /**
     * The text of a forward: mention tokens as plain names, so nobody is mentioned again (`@channel` and `@here` stay
     * words: a forward never mentions a group).
     *
     * @param string $body The source's Markdown
     */
    public static function plainText(string $body): string
    {
        return (string) preg_replace(ChatMentions::TOKEN, '@$1', $body);
    }

    /**
     * 2.33: the ChatKit-owned channels among the targets, with their index, in channel id order (the lock order).
     *
     * @param list<array{ChatConversation|null, ChatUserInterface|null, int}> $resolved
     *
     * @return list<array{ChannelRow, int}>
     */
    private function ownedTargetChannels(array $resolved): array
    {
        if (!$this->channelRows instanceof ChatChannelRepository || $this->ownedChannels?->enabled() !== true) {
            return [];
        }
        $rows = [];
        foreach ($resolved as [$conversation, , $index]) {
            $key = $conversation instanceof ChatConversation && $conversation->isChannel() ? (string) $conversation->getChannelKey() : null;
            $row = $key !== null && $this->ownedChannels->owns($key) ? $this->channelRows->findOneByKey($key) : null;
            if ($row instanceof ChannelRow && $row->getKey() === $key) {
                $rows[] = [$row, $index];
            }
        }
        usort($rows, static fn (array $a, array $b): int => $a[0]->getId() <=> $b[0]->getId());

        return $rows;
    }

    /**
     * 2.33: inside the unit, before the conversation locks: each owned target channel's row under a shared lock; one
     * archived (or gone) meanwhile refuses the whole forward.
     *
     * @param list<array{ChannelRow, int}> $channels
     *
     * @throws ChatForwardRefused When a target channel was archived meanwhile
     */
    private function lockTargetChannels(array $channels): void
    {
        foreach ($channels as [$row, $index]) {
            if ($this->channelRows?->lockSharedArchived($row) === true) {
                throw new ChatForwardRefused($index);
            }
        }
    }

    /**
     * @return array{ChatConversation|null, ChatUserInterface|null}
     */
    private function resolve(ChatUserInterface $actor, mixed $target, int $index): array
    {
        $conversationUuid = is_array($target) ? ($target['conversationUuid'] ?? null) : null;
        $contactUuid      = is_array($target) ? ($target['contactUuid'] ?? null) : null;
        if (is_string($conversationUuid) && $contactUuid === null) {
            $conversation = $this->conversations->findOneByUuid($conversationUuid);
            if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $conversationUuid || !$this->voter->decide(ChatVoter::VIEW, $conversation, $actor)) {
                throw new InvalidArgumentException('not_found');
            }
            if (!$this->mayForwardInto($actor, $conversation)) {
                throw new ChatForwardRefused($index);
            }

            return [$conversation, null];
        }
        if (is_string($contactUuid) && $conversationUuid === null) {
            $other = $this->directory->findByPublicId($contactUuid);
            if (!$other instanceof ChatUserInterface || $other->getChatPublicId() !== $contactUuid) {
                throw new InvalidArgumentException('not_found');
            }
            if (!$this->mayForwardTo($actor, $other)) {
                throw new ChatForwardRefused($index);
            }
            $direct = $this->conversations->findDirect($actor, $other);

            return [$direct, $direct instanceof ChatConversation ? null : $other];
        }

        throw new InvalidArgumentException('invalid_targets');
    }

    private function veto(ChatUserInterface $actor, ChatMessage $source, ?ChatConversation $target, ?ChatUserInterface $person, int $index): void
    {
        $event = new ChatMessageForwardingEvent($source, $actor, $target, $person);
        $this->events?->dispatch($event);
        if ($event->isDenied()) {
            throw new ChatForwardRefused($index, $event->reason());
        }
        $from = $source->getConversation();
        if (!$this->policy->mayForward(new ChatForwardRequest(
            $actor->getChatPublicId(),
            $source->getUuid(),
            $from->getUuid(),
            $from->getKind()->value,
            $from->getChannelKey(),
            $target?->getUuid(),
            $target instanceof ChatConversation ? $target->getKind()->value : 'direct',
            $target?->getChannelKey(),
            $target instanceof ChatConversation ? $this->access->directPeer($target, $actor)?->getChatPublicId() : $person?->getChatPublicId(),
        ))) {
            throw new ChatForwardRefused($index);
        }
    }
}
