<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatClientFeaturePolicyInterface;
use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use RuntimeException;

/**
 * 2.38 (spec 023): the host's client feature policy of the tests: every feature unless a test sets $answer (for every
 * person) or $byPerson; $fail makes it throw. Records what it was asked.
 */
final class TestClientFeaturePolicy implements ChatClientFeaturePolicyInterface
{
    public ?ChatClientFeatures $answer = null;

    /** @var array<string, ChatClientFeatures> public id => the answer for that person */
    public array $byPerson = [];

    public bool $fail = false;

    /** @var list<array{string, string|null}> public id and context of every call */
    public array $asked = [];

    public function featuresFor(ChatClientPrincipal $principal, ?string $contextKey): ChatClientFeatures
    {
        $person        = $principal->user->getChatPublicId();
        $this->asked[] = [$person, $contextKey];
        if ($this->fail) {
            throw new RuntimeException('The host policy is down.');
        }

        return $this->byPerson[$person] ?? $this->answer ?? ChatClientFeatures::all();
    }
}
