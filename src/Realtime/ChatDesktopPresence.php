<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Realtime;

use Nowo\ChatKitBundle\Contract\ChatDesktopPresenceInterface;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;

use function hash;
use function is_int;
use function is_string;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.11: the default ChatDesktopPresenceInterface: one item per person and context in `presence_cache_pool` (default
 * ChatKit's `cache_pool`) holding the time of the last `notifications: true` heartbeat, expiring after
 * {@see ChatDesktopPresenceInterface::TTL_SECONDS} seconds. `false` deletes it at once (never throttled); a repeated
 * `true` within {@see ChatDesktopPresenceInterface::WRITE_INTERVAL_SECONDS} seconds of the last write is not written
 * again. Two devices racing write the same kind of value (last writer wins, which is the newest heartbeat); nothing
 * is kept in memory between requests (FrankenPHP worker mode, kernel reset false).
 */
final readonly class ChatDesktopPresence implements ChatDesktopPresenceInterface
{
    /**
     * @param CacheItemPoolInterface $cache The presence pool (shared by every worker and replica)
     * @param ClockInterface $clock The clock
     */
    public function __construct(
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock = new Clock(),
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function record(ChatUserInterface $user, string $tokenId, bool $notifications, ?string $contextKey = null): void
    {
        $key = self::key($user->getChatPublicId(), $contextKey);
        if (!$notifications) {
            $this->cache->deleteItem($key);

            return;
        }
        $now  = $this->clock->now()->getTimestamp();
        $item = $this->cache->getItem($key);
        $last = $item->isHit() ? $item->get() : null;
        if (is_int($last) && $last <= $now && $now - $last < self::WRITE_INTERVAL_SECONDS) {
            return;
        }
        $this->cache->save($item->set($now)->expiresAfter(self::TTL_SECONDS));
    }

    /**
     * {@inheritDoc}
     */
    public function canShowNotifications(ChatUserInterface|string $user, ?string $contextKey = null): bool
    {
        $item = $this->cache->getItem(self::key(is_string($user) ? $user : $user->getChatPublicId(), $contextKey));
        $last = $item->isHit() ? $item->get() : null;
        $now  = $this->clock->now()->getTimestamp();

        return is_int($last) && $last <= $now && $now - $last < self::TTL_SECONDS;
    }

    /**
     * The cache key of a person in a context (hashed: no id or context in the key; null and every context differ).
     *
     * @param string $publicId The person's chat public id
     * @param string|null $contextKey The context
     *
     * @return string The key
     */
    public static function key(string $publicId, ?string $contextKey): string
    {
        return 'nowo_chat_desktop_' . hash('sha256', json_encode([$publicId, $contextKey], JSON_THROW_ON_ERROR));
    }
}
