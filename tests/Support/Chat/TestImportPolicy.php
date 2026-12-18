<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatImportPolicyInterface;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): the test host's import policy: everyone may import unless `$allowed` is false; records each call.
 */
final class TestImportPolicy implements ChatImportPolicyInterface
{
    public bool $allowed = true;

    /** @var list<array{string|null, string, string}> */
    public array $calls = [];

    public function mayImport(?ChatUserInterface $actor, string $scopeKey, string $source): bool
    {
        $this->calls[] = [$actor?->getChatDisplayName(), $scopeKey, $source];

        return $this->allowed;
    }
}
