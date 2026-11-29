<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.11: whether a person's desktop client can show chat notifications right now, from the client's heartbeat
 * `POST <prefix>/chat/v1/presence/desktop {notifications: true|false}` (sent every 60 s while the client's notifications
 * are on and not paused). Only that heartbeat counts: other client API calls and a realtime subscription never do.
 *
 * A person "can be notified on the desktop" while their last heartbeat said `notifications: true` less than
 * {@see self::TTL_SECONDS} seconds ago; a heartbeat with `false` ends it at once (never throttled).
 *
 * **Per person and per context.** The marker is kept per person **and** per context key (the client API context of the
 * heartbeat, such as an organization): a heartbeat in one context never answers for another. A heartbeat without a
 * context (a host without contexts) counts only for a question without a context — never for every context. A host uses it to skip the browser's
 * Web Push while the desktop client shows the notification (`push_desktop_dedupe` does it in ChatKit's own Web Push).
 *
 * Default: `Realtime\ChatDesktopPresence`, kept in `presence_cache_pool` (default: ChatKit's `cache_pool`; use a pool
 * shared by every worker, Messenger consumer and replica, such as Redis); a repeated `true` within
 * {@see self::WRITE_INTERVAL_SECONDS} seconds of the last write is not written again.
 * Replace the alias of this interface to keep it elsewhere. Implementations keep nothing in memory between requests
 * (FrankenPHP worker mode, kernel reset false).
 */
interface ChatDesktopPresenceInterface
{
    /** How long a `notifications: true` heartbeat counts. */
    public const int TTL_SECONDS = 120;

    /** The interval a desktop client sends the heartbeat at. */
    public const int HEARTBEAT_SECONDS = 60;

    /** The shortest interval between two writes of one person's heartbeat. */
    public const int WRITE_INTERVAL_SECONDS = 30;

    /**
     * Records a heartbeat of a desktop client.
     *
     * @param ChatUserInterface $user The token's person
     * @param string $tokenId The token's id (never the secret)
     * @param bool $notifications Whether the client can show chat notifications now (`false` applies at once)
     * @param string|null $contextKey The context of the heartbeat; null for a host without contexts
     */
    public function record(ChatUserInterface $user, string $tokenId, bool $notifications, ?string $contextKey = null): void;

    /**
     * Whether the person's desktop client can show chat notifications now.
     *
     * @param ChatUserInterface|string $user The person, or their chat public id
     * @param string|null $contextKey The context the notification belongs to (the conversation's organization); null
     *                                for a host without contexts
     *
     * @return bool True while a `notifications: true` heartbeat of that context is less than {@see self::TTL_SECONDS}
     *              seconds old
     */
    public function canShowNotifications(ChatUserInterface|string $user, ?string $contextKey = null): bool;
}
