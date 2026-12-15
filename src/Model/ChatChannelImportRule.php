<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use Nowo\ChatKitBundle\Enum\ChatChannelRole;

/**
 * 2.19 (spec 010): one membership rule of a host channel being imported (ChatChannelImport): a person with a role, or
 * a group (always `member`). `addedBy` may be null (amendment D).
 */
final readonly class ChatChannelImportRule
{
    private function __construct(
        public ?ChatUserInterface $user,
        public ?ChatGroupRef $group,
        public ChatChannelRole $role,
        public ?ChatUserInterface $addedBy,
    ) {
    }

    /**
     * A person rule.
     *
     * @param ChatUserInterface $user The person
     * @param ChatChannelRole $role Their role
     * @param ChatUserInterface|null $addedBy Who added them; null when unknown
     */
    public static function person(ChatUserInterface $user, ChatChannelRole $role = ChatChannelRole::Member, ?ChatUserInterface $addedBy = null): self
    {
        return new self($user, null, $role, $addedBy);
    }

    /**
     * A group rule (always `member`).
     *
     * @param ChatGroupRef $group The group
     * @param ChatUserInterface|null $addedBy Who added it; null when unknown
     */
    public static function group(ChatGroupRef $group, ?ChatUserInterface $addedBy = null): self
    {
        return new self(null, $group, ChatChannelRole::Member, $addedBy);
    }
}
