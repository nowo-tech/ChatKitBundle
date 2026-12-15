<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Contract\ChatGroupSourceInterface;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatGroupView;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;

use function array_filter;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function in_array;
use function str_starts_with;
use function strrpos;
use function substr;

/**
 * 2.19 (spec 010): the test host's groups. `$members` maps a ref key (`type\nid`) to display names; a person in
 * `project_role:<p>:<role>` is also in `project_role:<p>:*`. Two-level picker: `project:<p>` parents with their roles.
 * "Viewer …" may assign no group; `$hidden` refs get no label (a group the viewer may not see).
 */
final class TestGroupSource implements ChatGroupSourceInterface
{
    /** @var array<string, list<string>> */
    public array $members = [];

    /** @var list<string> Ref keys described without a label */
    public array $hidden = [];

    public int $groupsOfCalls = 0;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function groupsOf(ChatUserInterface $user, string $scopeKey): array
    {
        ++$this->groupsOfCalls;
        $refs = [];
        foreach ($this->members as $key => $names) {
            if (in_array($user->getChatDisplayName(), $names, true)) {
                [$type, $id] = explode("\n", $key, 2);
                $refs[]      = new ChatGroupRef($type, $id);
                if ($type === 'project_role') {
                    $refs[] = new ChatGroupRef($type, substr($id, 0, (int) strrpos($id, ':')) . ':*');
                }
            }
        }

        return $refs;
    }

    public function members(array $groups, string $scopeKey): array
    {
        $names = [];
        foreach ($groups as $group) {
            foreach ($this->members as $key => $people) {
                [$type, $id] = explode("\n", $key, 2);
                $wild        = $type === 'project_role' ? substr($id, 0, (int) strrpos($id, ':')) . ':*' : null;
                if ($key === $group->key() || ($wild !== null && $group->type === $type && $group->id === $wild)) {
                    foreach ($people as $name) {
                        $names[$name] = true;
                    }
                }
            }
        }

        return array_values(array_filter($this->entityManager->getRepository(TestUser::class)->findAll(), static fn (TestUser $user): bool => isset($names[$user->getChatDisplayName()])));
    }

    public function describe(ChatUserInterface $viewer, array $groups, string $scopeKey): array
    {
        $views = [];
        foreach ($groups as $group) {
            if (!in_array($group->key(), $this->hidden, true)) {
                $views[$group->key()] = new ChatGroupView($group, 'Group ' . $group->id, count($this->members([$group], $scopeKey)));
            }
        }

        return $views;
    }

    public function search(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit, ?ChatGroupRef $parent = null): array
    {
        if ($parent instanceof ChatGroupRef) {
            return $parent->type === 'project' ? [
                new ChatGroupView(new ChatGroupRef('project_role', $parent->id . ':*'), 'Any role'),
                new ChatGroupView(new ChatGroupRef('project_role', $parent->id . ':dev'), 'Developers'),
            ] : [];
        }

        return array_slice([
            new ChatGroupView(new ChatGroupRef('user_group', 'design'), 'Design', 2, 'lucide:users'),
            new ChatGroupView(new ChatGroupRef('project', 'atlas'), 'Project Atlas', null, null, true, false),
        ], 0, $limit);
    }

    public function canAssign(ChatUserInterface $actor, ChatGroupRef $group, string $scopeKey): bool
    {
        return !str_starts_with($actor->getChatDisplayName(), 'Viewer') && $group->type !== 'project';
    }
}
