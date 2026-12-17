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
 *
 * **The cursor is client-supplied (audit ZMH-I1).** The host's `nextCursor` travels to the browser or the native client
 * inside ChatKit's opaque cursor and comes back unchanged or tampered with. Treat `$cursor` as untrusted input:
 * validate it (format, length) and answer an empty page or the first page for one you do not recognise; never read a
 * scope, a user, a tenant or a permission from it (use `$user` and `$scopeKey`); never put a secret or anything the
 * person may not see in it (sign it if it must not be forged). ChatKit only checks that it is a string of at most 1024
 * bytes.
 */
interface ChatChannelDiscoveryInterface
{
    /**
     * A page of the host channels of a scope the person may find.
     *
     * @param ChatUserInterface $user Who explores
     * @param string $scopeKey One of the person's scopes
     * @param string|null $query What the person typed (trimmed, at most 100 characters); null for none
     * @param string|null $cursor The host's `nextCursor` of the previous page of this scope, as the client sent it back
     *                            (untrusted: validate it); null for the first page
     * @param int $limit At most this many channels (1–50)
     *
     * @return array{channels: list<ChatDiscoveredChannel>, nextCursor: string|null}
     */
    public function discoverable(ChatUserInterface $user, string $scopeKey, ?string $query, ?string $cursor, int $limit): array;
}
