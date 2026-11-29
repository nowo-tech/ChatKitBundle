<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Model\ChatNotificationPreview;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.11: the notification preview of one message for one viewer, checked **now** (alias of
 * `Service\ChatNotificationPreviews`). The same rules as `GET <prefix>/chat/v1/notifications/preview/{uuid}`, for a
 * host that builds its own preview (a browser Web Push that carries ids only and fetches its text from the host).
 *
 * Stateless: nothing is kept between calls (FrankenPHP worker mode).
 */
interface ChatNotificationPreviewsInterface
{
    /**
     * The preview of a message, at the requested level clamped to the host's maximum
     * (ChatNotificationPreviewPolicyInterface).
     *
     * Null (answer 404) when the message does not exist or is deleted, the viewer may not read its conversation now, or
     * the conversation is muted for the viewer now (a muted conversation never previews).
     *
     * @param ChatUserInterface $viewer Who gets the preview
     * @param string $messageUuid The message
     * @param ChatPreviewLevel $requested The level the client asks for (a browser: `text`, clamped to the maximum)
     * @param string|null $contextKey The client API context, passed to the host's maximum; null outside the client API
     *
     * @return ChatNotificationPreview|null The preview
     */
    public function preview(ChatUserInterface $viewer, string $messageUuid, ChatPreviewLevel $requested, ?string $contextKey = null): ?ChatNotificationPreview;

    /**
     * Whether the viewer may read the message now: it exists, is not deleted, and its conversation is readable by the
     * viewer (membership and access checked at call time; mute does not matter). For a host that links one of its
     * objects to a message (a task created from a message).
     *
     * @param ChatUserInterface|string $viewer The viewer, or their chat public id
     * @param string $messageUuid The message
     *
     * @return bool True when readable now
     */
    public function canRead(ChatUserInterface|string $viewer, string $messageUuid): bool;
}
