<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelDeletePolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelExplorePolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelScopeLabelInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelVisibilityPolicyInterface;
use Nowo\ChatKitBundle\Model\ChatChannelDecision;
use Nowo\ChatKitBundle\Model\ChatRequestContext;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use RuntimeException;

use function array_filter;
use function array_slice;
use function array_values;
use function in_array;
use function str_contains;
use function str_starts_with;
use function strtolower;

/**
 * 2.19 (spec 010): the test host's channel rules. Everyone is in `org:acme`, except "Stranger …" (in `org:other`) and
 * "Gone …" (no scope); "Mod …" moderate `org:acme`; "Viewer …" may not create channels; `$limitReached` refuses every
 * create with `limit_reached`; `$extraScopes` adds scopes by display name.
 *
 * 2.22: `$explorable` narrows the explorable scopes by display name (unset: every scope); `$privateOnly` lists scopes
 * where only "Admin …" people may make a channel public (the import, with no actor, never may);
 * `$visibilityCalls` records each allowsPublic() question.
 *
 * 2.40: `$undeletable` lists channel uuids that may never be deleted; `$undeletableFails` makes the question throw.
 */
final class TestChannelPolicy implements ChatChannelPolicyInterface, ChatChannelExplorePolicyInterface, ChatChannelVisibilityPolicyInterface, ChatChannelScopeLabelInterface, ChatChannelDeletePolicyInterface
{
    /** @var array<string, true> 2.40: channel uuid => undeletable */
    public array $undeletable = [];

    public bool $undeletableFails = false;

    /** @var array<string, list<mixed>> */
    public array $explorable = [];

    /** @var array<string, true> */
    public array $privateOnly = [];

    /** @var list<array{string|null, string}> */
    public array $visibilityCalls = [];

    /** Audit ZMI-L1: the optional ports throw. */
    public bool $failing = false;

    public const string SCOPE = 'org:acme';

    public const string OTHER_SCOPE = 'org:other';

    public bool $limitReached = false;

    public ?string $default = null;

    /** @var array<string, list<string>> */
    public array $extraScopes = [];

    public int $scopeCalls = 0;

    /** @var array<string, string> Client contexts of further scopes (`org:acme` maps to the `org:acme` context) */
    public array $contexts = [];

    /** @var array<string, string> 2.26: scope => label of the Explore Account select (unset: null, the key) */
    public array $labels = [];

    /** 2.26: scopeLabel() throws. */
    public bool $labelFails = false;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function scopesOf(ChatUserInterface $user): array
    {
        ++$this->scopeCalls;
        $name = $user->getChatDisplayName();

        return [...match (true) {
            str_starts_with($name, 'Gone')     => [],
            str_starts_with($name, 'Stranger') => [self::OTHER_SCOPE],
            default                            => [self::SCOPE],
        }, ...$this->extraScopes[$name] ?? []];
    }

    public function defaultScope(ChatUserInterface $user, ?ChatRequestContext $page, ?string $clientContext): ?string
    {
        return $this->default;
    }

    public function contextOf(string $scopeKey): ?string
    {
        return $scopeKey === self::SCOPE ? 'org:acme' : $this->contexts[$scopeKey] ?? null;
    }

    public function canCreate(ChatUserInterface $user, string $scopeKey): ChatChannelDecision
    {
        return match (true) {
            str_starts_with($user->getChatDisplayName(), 'Viewer') => ChatChannelDecision::forbidden(),
            $this->limitReached                                    => ChatChannelDecision::limitReached(),
            default                                                => ChatChannelDecision::allow(),
        };
    }

    public function explorableScopesOf(ChatUserInterface $user): array
    {
        if ($this->failing) {
            throw new RuntimeException('explore policy down');
        }

        return $this->explorable[$user->getChatDisplayName()] ?? $this->scopesOf($user);
    }

    public function allowsPublic(?ChatUserInterface $actor, string $scopeKey): bool
    {
        $this->visibilityCalls[] = [$actor?->getChatDisplayName(), $scopeKey];
        if ($this->failing) {
            throw new RuntimeException('visibility policy down');
        }

        return !isset($this->privateOnly[$scopeKey]) || ($actor instanceof ChatUserInterface && str_starts_with($actor->getChatDisplayName(), 'Admin'));
    }

    public function isModerator(ChatUserInterface $user, string $scopeKey): bool
    {
        return $scopeKey === self::SCOPE && str_starts_with($user->getChatDisplayName(), 'Mod');
    }

    public function peopleFor(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit): array
    {
        $people = array_filter(
            $this->entityManager->getRepository(TestUser::class)->findAll(),
            fn (TestUser $user): bool => $user->getChatPublicId() !== $actor->getChatPublicId()
                && in_array($scopeKey, $this->scopesOf($user), true)
                && ($query === null || $query === '' || str_contains(strtolower($user->getChatDisplayName()), strtolower($query))),
        );

        return array_slice(array_values($people), 0, $limit);
    }

    public function scopeLabel(ChatUserInterface $user, string $scopeKey): ?string
    {
        if ($this->labelFails) {
            throw new RuntimeException('label policy down');
        }

        return $this->labels[$scopeKey] ?? null;
    }

    public function isUndeletable(string $scopeKey, string $channelKey, string $channelUuid): bool
    {
        if ($this->undeletableFails) {
            throw new RuntimeException('delete policy down');
        }

        return isset($this->undeletable[$channelUuid]);
    }
}
