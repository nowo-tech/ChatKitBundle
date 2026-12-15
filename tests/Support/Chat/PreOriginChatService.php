<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.20: a host's decoration of ChatServiceInterface written for 2.19 (no origin argument): it must keep working, and
 * a message origin passed through ChatMessaging must be refused instead of silently lost.
 */
final readonly class PreOriginChatService implements ChatServiceInterface
{
    public function __construct(private ChatServiceInterface $inner)
    {
    }

    public function openDirect(ChatUserInterface $actor, ChatUserInterface $other): ChatConversation
    {
        return $this->inner->openDirect($actor, $other);
    }

    public function openChannel(ChatUserInterface $actor, ChatChannel $channel): ChatConversation
    {
        return $this->inner->openChannel($actor, $channel);
    }

    public function openSupport(ChatUserInterface $owner, ?array $context = null): ChatConversation
    {
        return $this->inner->openSupport($owner, $context);
    }

    public function send(ChatUserInterface $author, ChatConversation $conversation, string $body): ChatMessage
    {
        return $this->inner->send($author, $conversation, $body);
    }

    public function buzz(ChatUserInterface $author, ChatConversation $conversation): ChatMessage
    {
        return $this->inner->buzz($author, $conversation);
    }

    public function edit(ChatMessage $message, string $body): void
    {
        $this->inner->edit($message, $body);
    }

    public function delete(ChatUserInterface $by, ChatMessage $message): void
    {
        $this->inner->delete($by, $message);
    }

    public function toggleReaction(ChatUserInterface $user, ChatMessage $message, string $emoji): array
    {
        return $this->inner->toggleReaction($user, $message, $emoji);
    }

    public function resolveSupport(ChatUserInterface $agent, ChatConversation $conversation): void
    {
        $this->inner->resolveSupport($agent, $conversation);
    }

    public function reopenSupport(ChatUserInterface $agent, ChatConversation $conversation): void
    {
        $this->inner->reopenSupport($agent, $conversation);
    }

    public function markRead(ChatUserInterface $user, ChatConversation $conversation, int $messageId): bool
    {
        return $this->inner->markRead($user, $conversation, $messageId);
    }

    public function participant(ChatConversation $conversation, ChatUserInterface $user): ChatParticipant
    {
        return $this->inner->participant($conversation, $user);
    }

    public function pin(ChatUserInterface $user, ChatMessage $message, bool $pinned): void
    {
        $this->inner->pin($user, $message, $pinned);
    }

    public function postSystemLine(ChatConversation $conversation, string $body, ?string $domain = null, array $params = []): ChatMessage
    {
        return $this->inner->postSystemLine($conversation, $body, $domain, $params);
    }

    public function mute(ChatUserInterface $user, ChatConversation $conversation, ?DateTimeImmutable $until): ?ChatParticipant
    {
        return $this->inner->mute($user, $conversation, $until);
    }

    public function archive(ChatUserInterface $user, array $conversations, bool $archived): void
    {
        $this->inner->archive($user, $conversations, $archived);
    }
}
