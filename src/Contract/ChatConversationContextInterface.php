<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatClientConversationRef;

/**
 * 2.11 (host port, optional): the client API context a conversation belongs to (for example its organization), for
 * work that runs outside a client API request — ChatKit's Web Push dedupe (`push_desktop_dedupe`) asks
 * ChatDesktopPresenceInterface::canShowNotifications() with this context, so a desktop heartbeat of one organization
 * suppresses only that organization's pushes.
 *
 * Default: NoChatConversationContext (null for every conversation: the question is asked without a context, which only
 * a heartbeat without a context answers). Replace the alias of this interface with your implementation. Read-only, at
 * most one query, nothing kept between calls (FrankenPHP worker mode).
 */
interface ChatConversationContextInterface
{
    /**
     * The context key of the conversation (ChatClientPrincipal::KEY_PATTERN); null when it has none or it cannot be
     * told (a direct conversation between people of several organizations).
     *
     * @param ChatClientConversationRef $conversation The conversation
     *
     * @return string|null The context key
     */
    public function contextKeyOf(ChatClientConversationRef $conversation): ?string;
}
