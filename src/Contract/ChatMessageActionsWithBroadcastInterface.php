<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatMessageView;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;

/**
 * 2.42 (spec 027, Q-027-15): {@see ChatMessageActionsWithOriginInterface} with "Also send to #channel": the thread reply
 * also shows in the conversation's timeline (one message). ChatMessageMenu implements it and is aliased to it. A separate
 * interface so a host's own implementation of the older interfaces keeps working unchanged in 2.x. `$broadcast` false
 * is exactly ChatMessageActionsWithOriginInterface's call.
 */
interface ChatMessageActionsWithBroadcastInterface extends ChatMessageActionsWithOriginInterface
{
    /**
     * {@see ChatMessageActionsWithOriginInterface::replyInThread()}, optionally also sent to the conversation. A replay of
     * the same key must carry the same flag (`idempotency_mismatch` otherwise).
     *
     * @param ChatUserInterface $actor The user
     * @param string $conversationUuid Public uuid of the conversation
     * @param string $messageUuid Public uuid of the root (a reply's thread is its root's)
     * @param string $body Raw Markdown
     * @param string $idempotencyKey 1 to 80 characters among letters, digits and `_ . : -`
     * @param string|null $origin How it was written ({@see ChatMessageOrigin::PATTERN}); null: typed by a person
     * @param bool $broadcast Also send the reply to the conversation's timeline (needs `thread_broadcast`)
     *
     * @throws ChatNotFoundException When the conversation or the message is unknown or not allowed (THREAD)
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link`, `idempotency_key_invalid`, `idempotency_mismatch`, `invalid_origin` or `broadcast_not_allowed`
     *
     * @return ChatMessageView The reply
     */
    public function replyInThread(ChatUserInterface $actor, string $conversationUuid, string $messageUuid, string $body, string $idempotencyKey, ?string $origin = null, bool $broadcast = false): ChatMessageView;
}
