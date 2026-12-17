<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.21 (spec 010, Explore): a host-owned channel the host lists in *Explore channels*
 * (ChatChannelDiscoveryInterface). ChatKit shows it after its own channels, read only: joining a host channel happens
 * in the host (`canJoin` is always false in the answer).
 */
final readonly class ChatDiscoveredChannel
{
    /**
     * @param string $key The channel key (ChatChannelKey format; never one of ChatKit's own keys)
     * @param string $name The name shown in the list
     * @param string|null $description One line under the name
     * @param int $membersCount People who read it now
     * @param bool $joined Whether the person reads it now
     */
    public function __construct(
        public string $key,
        public string $name,
        public ?string $description = null,
        public int $membersCount = 0,
        public bool $joined = false,
    ) {
    }
}
