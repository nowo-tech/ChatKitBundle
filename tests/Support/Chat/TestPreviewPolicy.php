<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatNotificationPreviewPolicyInterface;
use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.11: the host's preview maximum of the tests: one maximum for every conversation (null: none), and the calls.
 */
final class TestPreviewPolicy implements ChatNotificationPreviewPolicyInterface
{
    public ?ChatPreviewLevel $maximum = null;

    /** @var list<array{ChatClientConversationRef, string|null}> */
    public array $asked = [];

    public function maximumFor(ChatUserInterface $viewer, ChatClientConversationRef $conversation, ?string $contextKey = null): ?ChatPreviewLevel
    {
        $this->asked[] = [$conversation, $contextKey];

        return $this->maximum;
    }
}
