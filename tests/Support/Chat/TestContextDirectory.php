<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatContextDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Model\ChatContact;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

use function array_slice;
use function in_array;
use function stripos;

/**
 * 2.28: the people of each context, set by the tests as public ids. Records what it was asked.
 */
final class TestContextDirectory implements ChatContextDirectoryInterface
{
    /** @var array<string, list<string>> context key => public ids of its people */
    public array $members = [];

    /** @var list<array{string, string|null, int}> context key, query and limit of every search */
    public array $searches = [];

    /** @var list<array{string, string}> context key and other person of every canOpenDirectInContext() */
    public array $asked = [];

    public function __construct(private readonly ChatDirectoryInterface $directory)
    {
    }

    public function contactsForContext(ChatUserInterface $actor, string $contextKey, ?string $query, int $limit): array
    {
        $this->searches[] = [$contextKey, $query, $limit];
        $contacts         = [];
        foreach ($this->members[$contextKey] ?? [] as $publicId) {
            $user = $this->directory->findByPublicId($publicId);
            if ($user instanceof ChatUserInterface && ($query === null || stripos($user->getChatDisplayName(), $query) !== false)) {
                $contacts[] = new ChatContact($user, 'member', $contextKey === 'org:acme' ? 'Acme' : '');
            }
        }

        return array_slice($contacts, 0, $limit);
    }

    public function canOpenDirectInContext(ChatUserInterface $actor, ChatUserInterface $other, string $contextKey): bool
    {
        $this->asked[] = [$contextKey, $other->getChatPublicId()];
        $members       = $this->members[$contextKey] ?? [];

        return in_array($actor->getChatPublicId(), $members, true) && in_array($other->getChatPublicId(), $members, true);
    }
}
