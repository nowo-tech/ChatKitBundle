<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatDiscoveredChannel;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.21 (spec 010, Explore): optional companion of ChatChannelSourceInterface for hosts that want their own channels
 * listed in *Explore channels* (`channels.discovery_source`). Host channels have no public / private notion, so ChatKit
 * never lists them on its own: the host decides what a person may find. They are shown after ChatKit's own channels,
 * scope by scope (ChatChannelPolicyInterface::scopesOf(), in the request's client context), read only (`canJoin`
 * false: joining happens in the host).
 *
 * Asked on every Explore page that reaches the host phase; never cached by ChatKit (worker mode).
 */
interface ChatChannelDiscoveryInterface
{
    /**
     * A page of the host channels of a scope the person may find.
     *
     * @param ChatUserInterface $user Who explores
     * @param string $scopeKey One of the person's scopes
     * @param string|null $query What the person typed (trimmed, at most 100 characters); null for none
     * @param string|null $cursor The host's `nextCursor` of the previous page of this scope; null for the first page
     * @param int $limit At most this many channels (1–50)
     *
     * @return array{channels: list<ChatDiscoveredChannel>, nextCursor: string|null}
     */
    public function discoverable(ChatUserInterface $user, string $scopeKey, ?string $query, ?string $cursor, int $limit): array;
}
