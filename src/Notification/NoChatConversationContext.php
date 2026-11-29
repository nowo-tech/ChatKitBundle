<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Notification;

use Nowo\ChatKitBundle\Contract\ChatConversationContextInterface;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;

/**
 * 2.11: the default ChatConversationContextInterface: no conversation has a context (hosts without contexts).
 */
final readonly class NoChatConversationContext implements ChatConversationContextInterface
{
    /**
     * {@inheritDoc}
     */
    public function contextKeyOf(ChatClientConversationRef $conversation): ?string
    {
        return null;
    }
}
