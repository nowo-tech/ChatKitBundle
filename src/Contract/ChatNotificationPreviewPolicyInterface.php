<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.11 (host port): the most a notification preview of a conversation may show, whatever level the client asks for —
 * for example an organization setting "previews: sender only". ChatKit clamps the requested level to it
 * ({@see ChatPreviewLevel::clamp()}) in every preview it answers (`GET <prefix>/chat/v1/notifications/preview/{uuid}` and
 * ChatNotificationPreviewsInterface::preview()).
 *
 * Default: no maximum (NoChatPreviewMaximum). Replace the alias of this interface with your implementation.
 *
 * The host:
 *
 * - answers from the conversation it is given (its kind, channel key, and the two people of a direct conversation);
 *   null means no maximum;
 * - reads only what it needs (one query at most), and keeps nothing of one call for the next unless it is reset
 *   between requests (FrankenPHP worker mode, kernel reset false);
 * - never throws for an unknown conversation: it answers its strictest level (`none`) instead.
 */
interface ChatNotificationPreviewPolicyInterface
{
    /**
     * The maximum preview level of this conversation for this viewer.
     *
     * @param ChatUserInterface $viewer Who gets the preview (already checked: may read the message now)
     * @param ChatClientConversationRef $conversation The conversation of the message
     * @param string|null $contextKey The client API context of the request; null outside the client API (Web Push) or
     *                                for a host without contexts
     *
     * @return ChatPreviewLevel|null The maximum; null: no maximum
     */
    public function maximumFor(ChatUserInterface $viewer, ChatClientConversationRef $conversation, ?string $contextKey = null): ?ChatPreviewLevel;
}
