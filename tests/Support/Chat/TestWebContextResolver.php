<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Closure;
use Nowo\ChatKitBundle\Contract\ChatWebContextResolverInterface;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * 2.24: the host's choice of context for the web lists in the tests: `key` for everyone (null: no filter), counting
 * the calls; `during` runs inside each call.
 */
final class TestWebContextResolver implements ChatWebContextResolverInterface
{
    public ?string $key = null;

    public int $calls = 0;

    /** @var (Closure(ChatUserInterface): void)|null Runs inside contextFor() when set (a resolver that reads the chat, or throws). */
    public ?Closure $during = null;

    public function contextFor(ChatUserInterface $user, Request $request): ?string
    {
        ++$this->calls;
        if ($this->during !== null) {
            ($this->during)($user);
        }

        return $this->key;
    }
}
