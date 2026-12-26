<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.46: a ChatKit-owned channel as the viewer of its *Channel settings* sees it, for
 * ChatChannelSettingsLinksInterface. The same values as the dock's `channel` object (no member list, no description).
 *
 * Framework-free (REQ-ARCH-001 rules 1 and 3): plain values only.
 */
final readonly class ChatChannelView
{
    /**
     * @param string $uuid The channel's public uuid
     * @param string $key The channel's conversation key
     * @param string $conversationUuid The uuid of the channel's conversation
     * @param string $scopeKey The channel's scope
     * @param string $name The channel name
     * @param string $visibility `public` or `private`
     * @param bool $archived Whether the channel is archived (read only)
     * @param string|null $myRole The viewer's role: `admin`, `member` (also through a group), or null (not a member: a public channel or a moderator)
     * @param bool $canManage Whether the viewer may manage the channel (its admins and the moderators of its scope)
     */
    public function __construct(
        public string $uuid,
        public string $key,
        public string $conversationUuid,
        public string $scopeKey,
        public string $name,
        public string $visibility,
        public bool $archived,
        public ?string $myRole,
        public bool $canManage,
    ) {
    }
}
