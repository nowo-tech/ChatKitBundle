<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use function preg_match;

/**
 * 2.19 (spec 010): how a host group shows in the channel settings and the members picker. Amendment B (Beacon review):
 * the picker is two-level — a parent (a project) whose `hasChildren` is true is picked first, then one of its children
 * (any role, or one role) asked with ChatGroupSourceInterface::search($actor, $scope, $query, $limit, $parent). Only a
 * view with `assignable` true can be added as a rule.
 */
final readonly class ChatGroupView
{
    /**
     * @param ChatGroupRef $ref The group
     * @param string $label Display label (plain text; ChatKit escapes it)
     * @param int|null $memberCount Distinct people it reaches now; null when the host does not count (or hides it)
     * @param string|null $icon A UX icon name (`[a-z0-9:-]`); null for none
     * @param bool $hasChildren True for a parent level of the picker (a project): pick it to list its children
     * @param bool $assignable False for a parent that is not a group itself (it cannot be added as a rule)
     */
    public function __construct(
        public ChatGroupRef $ref,
        public string $label,
        public ?int $memberCount = null,
        public ?string $icon = null,
        public bool $hasChildren = false,
        public bool $assignable = true,
    ) {
    }

    /**
     * The view as the web and the client API answer it.
     *
     * @return array{type: string, id: string, label: string, memberCount: int|null, icon: string|null, hasChildren: bool, assignable: bool}
     */
    public function toArray(): array
    {
        return [
            'type'        => $this->ref->type,
            'id'          => $this->ref->id,
            'label'       => $this->label,
            'memberCount' => $this->memberCount,
            'icon'        => $this->icon !== null && preg_match('/^[a-z0-9:-]{1,60}$/D', $this->icon) === 1 ? $this->icon : null,
            'hasChildren' => $this->hasChildren,
            'assignable'  => $this->assignable,
        ];
    }
}
