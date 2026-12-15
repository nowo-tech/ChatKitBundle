<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Doctrine\ChatUserLookAlikeException;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.20 (CK-MCP-ORIGIN): {@see ChatServiceInterface} with the origin of a message ({@see ChatMessageOrigin}: `mcp`, `api`,
 * `import`, …) on send() and edit(). ChatService implements it and is aliased to it. A separate interface so a host's own
 * implementation or decoration of ChatServiceInterface keeps working unchanged in 2.x; 3.0 folds the argument into
 * ChatServiceInterface. A null origin is exactly ChatServiceInterface's call.
 *
 * The origin is a label for readers, never a credential: authorisation stays the caller's job and never reads it.
 */
interface ChatServiceWithOriginInterface extends ChatServiceInterface
{
    /**
     * {@see ChatServiceInterface::send()} with the message's origin.
     *
     * @param ChatUserInterface $author The writer
     * @param ChatConversation $conversation The conversation
     * @param string $body Raw Markdown text
     * @param string|null $origin How it was written ({@see ChatMessageOrigin::PATTERN}); null: typed by a person
     *
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link` or `invalid_origin` (nothing is written)
     * @throws ChatUserLookAlikeException `string` user references only (see ChatServiceInterface::send())
     *
     * @return ChatMessage The stored message
     */
    public function send(ChatUserInterface $author, ChatConversation $conversation, string $body, ?string $origin = null): ChatMessage;

    /**
     * {@see ChatServiceInterface::edit()} with the origin of the edit. The message keeps the origin it was written with;
     * this one becomes its `edited_origin` (the latest edit's; null when a person edits it).
     *
     * @param ChatMessage $message The message to edit
     * @param string $body New raw Markdown text
     * @param string|null $origin How the edit was made ({@see ChatMessageOrigin::PATTERN}); null: by a person
     *
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link` or `invalid_origin` (nothing is written)
     */
    public function edit(ChatMessage $message, string $body, ?string $origin = null): void;
}
