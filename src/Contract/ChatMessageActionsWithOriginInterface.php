<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatMessageView;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;

/**
 * 2.20 (CK-MCP-ORIGIN): {@see ChatMessageActionsInterface} with the origin of a thread reply ({@see ChatMessageOrigin}).
 * ChatMessageMenu implements it and is aliased to it. A separate interface so a host's own implementation of
 * ChatMessageActionsInterface keeps working unchanged in 2.x; 3.0 folds the argument into ChatMessageActionsInterface.
 * A null origin is exactly ChatMessageActionsInterface's call.
 */
interface ChatMessageActionsWithOriginInterface extends ChatMessageActionsInterface
{
    /**
     * {@see ChatMessageActionsInterface::replyInThread()} with the reply's origin. A replay of the same key must carry the
     * same origin (`idempotency_mismatch` otherwise); a replay without an origin matches a reply written before 2.20.
     *
     * @param ChatUserInterface $actor The user
     * @param string $conversationUuid Public uuid of the conversation
     * @param string $messageUuid Public uuid of the root (a reply's thread is its root's)
     * @param string $body Raw Markdown
     * @param string $idempotencyKey 1 to 80 characters among letters, digits and `_ . : -`
     * @param string|null $origin How it was written ({@see ChatMessageOrigin::PATTERN}); null: typed by a person
     *
     * @throws ChatNotFoundException When the conversation or the message is unknown or not allowed (THREAD)
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link`, `idempotency_key_invalid`, `idempotency_mismatch` or `invalid_origin`
     *
     * @return ChatMessageView The reply
     */
    public function replyInThread(ChatUserInterface $actor, string $conversationUuid, string $messageUuid, string $body, string $idempotencyKey, ?string $origin = null): ChatMessageView;
}
