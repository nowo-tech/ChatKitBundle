<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.18 (Beacon Desktop, client API v1 `webUrl`): what a web link is asked for. Scalars only (REQ-ARCH-001): the reader's
 * public id, the conversation, and the message or thread root when the link points at one.
 *
 * - `conversation`: the conversation itself (`messageUuid` and `threadRootUuid` null).
 * - `message`: one message (`messageUuid`); `threadRootUuid` is its root when it is a thread reply.
 * - `thread`: the thread panel of a root (`threadRootUuid`, `messageUuid` null).
 *
 * The bundle asks only for items the reader may open in the request's context.
 */
final readonly class ChatWebUrlTarget
{
    /** A link to a conversation. */
    public const string CONVERSATION = 'conversation';

    /** A link to one message. */
    public const string MESSAGE = 'message';

    /** A link to the thread panel of a root message. */
    public const string THREAD = 'thread';

    /**
     * @param string $type CONVERSATION, MESSAGE or THREAD
     * @param string $viewerPublicId The reader (ChatUserInterface::getChatPublicId())
     * @param string $conversationUuid The conversation
     * @param string $conversationKind `direct`, `group`, `channel` or `support`
     * @param string|null $channelKey The channel key (channels only)
     * @param string|null $messageUuid The message (MESSAGE only)
     * @param string|null $threadRootUuid The thread root (THREAD; MESSAGE when the message is a reply)
     * @param string|null $contextKey The client API context of the request; null without one
     */
    public function __construct(
        public string $type,
        public string $viewerPublicId,
        public string $conversationUuid,
        public string $conversationKind,
        public ?string $channelKey = null,
        public ?string $messageUuid = null,
        public ?string $threadRootUuid = null,
        public ?string $contextKey = null,
    ) {
    }
}
