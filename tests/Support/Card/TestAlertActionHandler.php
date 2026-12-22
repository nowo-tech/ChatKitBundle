<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Card;

use Nowo\ChatKitBundle\Contract\ChatCardActionHandlerInterface;
use Nowo\ChatKitBundle\Model\ChatCardActionOption;
use Nowo\ChatKitBundle\Model\ChatCardActionResult;
use Nowo\ChatKitBundle\Model\ChatCardScope;
use RuntimeException;

use function in_array;
use function ucfirst;

/**
 * 2.16 (Beacon spec 275): runs *Resolve* and *Assign* on the `alert` cards (idempotent: sets a state), allowed for the
 * `triage` role only (deny by default).
 */
final class TestAlertActionHandler implements ChatCardActionHandlerInterface
{
    public function __construct(private readonly TestAlertStore $store)
    {
    }

    public function cardType(): string
    {
        return 'alert';
    }

    public function isAllowed(ChatCardScope $scope, string $id, string $action): bool
    {
        return !$this->store->refuse && !in_array($action, $this->store->refused, true) && !in_array($action, $this->store->refusedFor[$scope->viewerPublicId] ?? [], true) && ($this->store->roles[$scope->viewerPublicId] ?? null) === 'triage';
    }

    public function options(ChatCardScope $scope, string $id, string $action): iterable
    {
        if ($this->store->failOptions) {
            throw new RuntimeException('options down for ' . $id);
        }
        foreach ($this->store->assignees as $value => $label) {
            yield new ChatCardActionOption($value, $label);
        }
        foreach ($this->store->repeated as $value) {
            yield new ChatCardActionOption($value, 'Again ' . $value);
        }
    }

    public function handle(ChatCardScope $scope, string $id, string $action, ?string $value): ChatCardActionResult
    {
        if ($this->store->fail) {
            throw new RuntimeException('tracker down for ' . $id);
        }
        $this->store->scopes[] = ['viewer' => $scope->viewerPublicId, 'conversation' => $scope->conversationUuid, 'kind' => $scope->conversationKind, 'channel' => $scope->channelKey, 'context' => $scope->contextKey, 'api' => $scope->api];
        if ($this->store->recheck && !$this->isAllowed($scope, $id, $action)) {
            throw new RuntimeException('not allowed on a second look');
        }
        $this->store->runs[] = [$id, $action, $value];
        if ($action === 'resolve') {
            $this->store->status[$id] = 'resolved';

            return new ChatCardActionResult('Resolved');
        }
        if ($action !== 'assign') {
            // 2.17: Archive, Analyze, Escalate (the wide card).
            $this->store->status[$id] = $action;

            return new ChatCardActionResult(ucfirst($action) . 'd');
        }
        $this->store->assignee[$id] = (string) $value;

        return new ChatCardActionResult('Assigned to ' . $this->store->assignees[(string) $value]);
    }
}
