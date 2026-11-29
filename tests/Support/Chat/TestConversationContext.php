<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatConversationContextInterface;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;

/**
 * 2.11: the conversation context of the tests: one key for every conversation (null: none), and the conversations asked.
 */
final class TestConversationContext implements ChatConversationContextInterface
{
    public ?string $key = null;

    /** @var list<ChatClientConversationRef> */
    public array $asked = [];

    public function contextKeyOf(ChatClientConversationRef $conversation): ?string
    {
        $this->asked[] = $conversation;

        return $this->key;
    }
}
