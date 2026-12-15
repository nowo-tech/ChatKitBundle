<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatGroupView;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.19 (spec 010, optional): the host's groups (user groups, project roles …) that ChatKit-owned channels can name in a
 * membership rule. Without it only people can be members. Framework-free; asked on every request, never memoised
 * across requests: a person removed from a group loses the channel on their next request.
 *
 * Refs are matched exactly: a person in project role `project_role:<uuid>:dev` returns both
 * `project_role:<uuid>:dev` and `project_role:<uuid>:*` from groupsOf(), and ChatKit looks both up with an exact
 * `(type, id)` match.
 */
interface ChatGroupSourceInterface
{
    /**
     * Every group ref the user belongs to in the scope (one call per request and scope).
     *
     * @param ChatUserInterface $user The person
     * @param string $scopeKey The scope
     *
     * @return list<ChatGroupRef> The refs (no cap)
     */
    public function groupsOf(ChatUserInterface $user, string $scopeKey): array;

    /**
     * Everyone in these groups (realtime recipients, push, digest, `@channel`, member counts).
     *
     * @param list<ChatGroupRef> $groups The groups
     * @param string $scopeKey The scope
     *
     * @return list<ChatUserInterface> The people
     */
    public function members(array $groups, string $scopeKey): array;

    /**
     * Labels and counts for display, as the viewer may see them: leave out (or hide the label and count of) groups the
     * viewer may not see — a moderator who cannot see a project gets no label for its rules (amendment C). Unknown refs
     * are left out (shown as "Unknown group").
     *
     * @param ChatUserInterface $viewer Who looks
     * @param list<ChatGroupRef> $groups The groups
     * @param string $scopeKey The scope
     *
     * @return array<string, ChatGroupView> Keyed by ChatGroupRef::key()
     */
    public function describe(ChatUserInterface $viewer, array $groups, string $scopeKey): array;

    /**
     * The members picker (two levels, amendment B): without `$parent`, the first level (user groups, and projects with
     * `hasChildren`); with a parent, its children (any role, or one role). Never a flat list of projects × roles.
     *
     * @param ChatUserInterface $actor Who picks
     * @param string $scopeKey The channel's scope
     * @param string|null $query What the actor typed
     * @param int $limit At most this many views
     * @param ChatGroupRef|null $parent The picked parent; null for the first level
     *
     * @return list<ChatGroupView> The views
     */
    public function search(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit, ?ChatGroupRef $parent = null): array;

    /**
     * May the actor add this group to a channel of the scope? Asked again on every add.
     *
     * @param ChatUserInterface $actor Who adds
     * @param ChatGroupRef $group The group
     * @param string $scopeKey The channel's scope
     */
    public function canAssign(ChatUserInterface $actor, ChatGroupRef $group, string $scopeKey): bool;
}
