<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.23 (spec 010): one of a person's channels for a host sidebar drawn on every page load
 * (ChatChannelsInterface::channelRefsFor()). Plain values only: no member count, no permissions.
 */
final readonly class ChatChannelRef
{
    /**
     * @param string $key The channel key
     * @param string $uuid The channel's public uuid
     * @param string $conversationUuid The uuid of the channel's conversation
     * @param string $name The channel name
     * @param string $visibility `public` or `private`
     * @param bool $archived Whether the channel is archived (read only)
     * @param int $unread Unread top-level messages of other people (the same count as the conversation list)
     * @param bool $mentioned Whether an unread message mentions the person
     * @param string $kind 2.47: `channel`, or `imported_direct` (an imported direct conversation: ChatChannelKind)
     */
    public function __construct(
        public string $key,
        public string $uuid,
        public string $conversationUuid,
        public string $name,
        public string $visibility,
        public bool $archived,
        public int $unread,
        public bool $mentioned,
        public string $kind = 'channel',
    ) {
    }

    /**
     * The same values as an array (JSON answers).
     *
     * @return array{key: string, uuid: string, conversationUuid: string, name: string, visibility: string, archived: bool, unread: int, mentioned: bool, kind: string}
     */
    public function toArray(): array
    {
        return [
            'key'              => $this->key,
            'uuid'             => $this->uuid,
            'conversationUuid' => $this->conversationUuid,
            'name'             => $this->name,
            'visibility'       => $this->visibility,
            'archived'         => $this->archived,
            'unread'           => $this->unread,
            'mentioned'        => $this->mentioned,
            'kind'             => $this->kind,
        ];
    }
}
