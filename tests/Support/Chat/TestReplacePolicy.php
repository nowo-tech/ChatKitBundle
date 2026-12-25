<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatHistoryReplacePolicyInterface;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\Import\ChatReplaceDecision;

/**
 * 2.45: the test host's replace port: allowed unless `$refusal` is set; `$held` holds every snapshot of its channels.
 */
final class TestReplacePolicy implements ChatHistoryReplacePolicyInterface
{
    public ?string $refusal = null;

    public bool $held = false;

    /** @var list<string> Channel uuids asked */
    public array $calls = [];

    public function mayReplace(?ChatUserInterface $actor, string $scopeKey, string $channelUuid, string $source): ChatReplaceDecision
    {
        $this->calls[] = $channelUuid;

        return $this->refusal === null ? ChatReplaceDecision::allow() : ChatReplaceDecision::refuse($this->refusal);
    }

    public function holdsPurge(string $scopeKey, string $channelUuid): bool
    {
        return $this->held;
    }
}
