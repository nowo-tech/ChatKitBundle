<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatChannelBatchDeletePolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelDeleteRef;
use Nowo\ChatKitBundle\Contract\ChatChannelPolicyInterface;
use Nowo\ChatKitBundle\Model\ChatChannelDecision;
use Nowo\ChatKitBundle\Model\ChatRequestContext;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use RuntimeException;

use function array_map;

/**
 * 2.43: TestChannelPolicy (forwarded) with the batch delete policy. It records every single and every batch question;
 * `$batchAnswer` replaces the batch answer (anything, to test the fail-closed checks) and `$batchFails` makes it throw.
 */
final class TestBatchChannelPolicy implements ChatChannelPolicyInterface, ChatChannelBatchDeletePolicyInterface
{
    /** @var list<string> uuids of the single questions */
    public array $singleCalls = [];

    /** @var list<list<string>> uuids of each batch question */
    public array $batchCalls = [];

    public bool $batchFails = false;

    public mixed $batchAnswer = null;

    public function __construct(
        private readonly TestChannelPolicy $inner,
    ) {
    }

    public function scopesOf(ChatUserInterface $user): array
    {
        return $this->inner->scopesOf($user);
    }

    public function defaultScope(ChatUserInterface $user, ?ChatRequestContext $page, ?string $clientContext): ?string
    {
        return $this->inner->defaultScope($user, $page, $clientContext);
    }

    public function contextOf(string $scopeKey): ?string
    {
        return $this->inner->contextOf($scopeKey);
    }

    public function canCreate(ChatUserInterface $user, string $scopeKey): ChatChannelDecision
    {
        return $this->inner->canCreate($user, $scopeKey);
    }

    public function isModerator(ChatUserInterface $user, string $scopeKey): bool
    {
        return $this->inner->isModerator($user, $scopeKey);
    }

    public function peopleFor(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit): array
    {
        return $this->inner->peopleFor($actor, $scopeKey, $query, $limit);
    }

    public function isUndeletable(string $scopeKey, string $channelKey, string $channelUuid): bool
    {
        $this->singleCalls[] = $channelUuid;

        return $this->inner->isUndeletable($scopeKey, $channelKey, $channelUuid);
    }

    public function undeletableUuids(array $channels): array
    {
        $this->batchCalls[] = array_map(static fn (ChatChannelDeleteRef $channel): string => $channel->channelUuid, $channels);
        if ($this->batchFails) {
            throw new RuntimeException('batch delete policy down');
        }
        if ($this->batchAnswer !== null) {
            /* @var list<string> */
            return $this->batchAnswer;
        }
        $undeletable = [];
        foreach ($channels as $channel) {
            if ($this->inner->isUndeletable($channel->scopeKey, $channel->channelKey, $channel->channelUuid)) {
                $undeletable[] = $channel->channelUuid;
            }
        }

        return $undeletable;
    }
}
