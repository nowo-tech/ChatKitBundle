<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;

/**
 * 1.36: one message ChatService::post() is to write — in the main timeline, as a thread reply, or as a forward. Built
 * per call and never stored (worker mode).
 *
 * @internal
 */
final readonly class ChatDraft
{
    /**
     * @param ChatConversation $conversation Where it goes
     * @param string $body Raw Markdown
     * @param ChatMessage|null $threadRoot The thread it replies in (a reply to a reply goes to its root); null: main timeline
     * @param ChatMessage|null $forwardOf The message it forwards (its text, mentions already plain); null: the author's own text
     * @param string|null $cardContext 2.6 (audit ZCI-M1): the client API context the author writes from (card `canShare()` scope)
     * @param bool $cardApi 2.6 (audit ZCI-M1): written through the client API (card `canShare()` scope)
     * @param bool $allowEmpty 2.7 (spec 259): the text may be empty (the message carries files)
     * @param string|null $origin 2.20 (CK-MCP-ORIGIN): how it was written (ChatMessageOrigin); null: typed by a person
     * @param bool $broadcast 2.42 (spec 027): a thread reply also shown in the conversation's timeline (with `$threadRoot` only)
     */
    public function __construct(
        public ChatConversation $conversation,
        public string $body,
        public ?ChatMessage $threadRoot = null,
        public ?ChatMessage $forwardOf = null,
        public ?string $cardContext = null,
        public bool $cardApi = false,
        public bool $allowEmpty = false,
        public ?string $origin = null,
        public bool $broadcast = false,
    ) {
    }
}
