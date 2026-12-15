<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatMessageView;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;

/**
 * 2.20 (CK-MCP-ORIGIN): {@see ChatMessagingInterface} with the origin of a message ({@see ChatMessageOrigin}: `mcp`, `api`,
 * `import`, …) on send() and edit(): what a host's MCP server (Beacon spec 278) calls so every reader sees the message
 * was written "via agent". ChatMessaging implements it and is aliased to it. A separate interface so a host's own
 * implementation of ChatMessagingInterface keeps working unchanged in 2.x; 3.0 folds the argument into
 * ChatMessagingInterface. A null origin is exactly ChatMessagingInterface's call.
 *
 * The actor is authorised exactly as without an origin (the origin is a label for readers, never a credential).
 */
interface ChatMessagingWithOriginInterface extends ChatMessagingInterface
{
    /**
     * {@see ChatMessagingInterface::send()} with the message's origin.
     *
     * @param ChatUserInterface $author The writer
     * @param string $conversationUuid Public uuid of the conversation
     * @param string $body Raw Markdown text
     * @param string|null $origin How it was written ({@see ChatMessageOrigin::PATTERN}); null: typed by a person
     *
     * @throws ChatNotFoundException When no conversation has exactly this uuid or the actor may not do this there
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link` or `invalid_origin` (nothing is written)
     * @throws LogicException With an origin, when ChatServiceInterface is replaced by a service without origins
     *
     * @return ChatMessageView The stored message
     */
    public function send(ChatUserInterface $author, string $conversationUuid, string $body, ?string $origin = null): ChatMessageView;

    /**
     * {@see ChatMessagingInterface::edit()} with the origin of the edit (the message keeps its first origin; this one is
     * its `editedOrigin`).
     *
     * @param ChatUserInterface $actor The user who edits it
     * @param string $conversationUuid Public uuid of the conversation
     * @param string $messageUuid Public uuid of the message (in that conversation)
     * @param string $body New raw Markdown text
     * @param string|null $origin How the edit was made ({@see ChatMessageOrigin::PATTERN}); null: by a person
     *
     * @throws ChatNotFoundException When the conversation or the message is unknown, or the actor may not do this there
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link` or `invalid_origin` (nothing is written)
     * @throws LogicException With an origin, when ChatServiceInterface is replaced by a service without origins
     *
     * @return ChatMessageView The message after the edit
     */
    public function edit(ChatUserInterface $actor, string $conversationUuid, string $messageUuid, string $body, ?string $origin = null): ChatMessageView;
}
