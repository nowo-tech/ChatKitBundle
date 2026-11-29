<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Notification;

use Nowo\ChatKitBundle\Contract\ChatNotificationPreviewPolicyInterface;
use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.11: the default ChatNotificationPreviewPolicyInterface: no maximum (the client's requested level applies).
 */
final readonly class NoChatPreviewMaximum implements ChatNotificationPreviewPolicyInterface
{
    /**
     * {@inheritDoc}
     */
    public function maximumFor(ChatUserInterface $viewer, ChatClientConversationRef $conversation, ?string $contextKey = null): ?ChatPreviewLevel
    {
        return null;
    }
}
