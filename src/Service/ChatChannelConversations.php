<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use ArrayObject;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function substr;

/**
 * 2.18.1: makes sure every channel a user may read today has its conversation row before a conversation list is read.
 *
 * A channel's members come from the application (its audience: a person, a group, a project role …), so nobody needs a
 * participant row to read it; until 2.18.1 its conversation row was only written when someone opened it or posted the
 * first message, and the lists (web sidebar, JSON API, client API, ChatQueryInterface::conversationsFor()) had nothing to
 * show. The lists now call ensure() first: the channels of `channelsFor()` the user may use (ChatAccess::canUseChannel(),
 * the VIEW rule) whose row does not exist yet are created through ChatService::channelConversation() — the same idempotent,
 * race-safe path as the first opening (ChatChannelOpeningEvent first, with `$origin` `list`; losing to a simultaneous
 * creation reads the winner's row). No participant row is written, so the new conversation is neither closed nor muted
 * and has no unread message. `channels.create_on_list: false` turns this off (nothing is written on a list).
 *
 * Access never widens: only channels the provider lists for the user AND lets the user use are created, and the lists
 * still filter every row through the same rules. A refused opening (a listener's deny()), a transient storage failure or
 * a lost race whose row cannot be read here leave that channel out of this list (as before 2.18.1); the next list tries
 * again (since 2.19 also any other failure: audit ZKC-L3). At most {@see self::MAX_PER_CALL} rows are created per call
 * (by default; refused channels do not count, audit ZKC-L1/L2); the rest follow on the next lists
 * (existing installations backfill lazily this way, no command needed). Stateless (FrankenPHP worker mode, kernel reset
 * false).
 */
final readonly class ChatChannelConversations
{
    /** Most conversation rows one list call creates. */
    public const int MAX_PER_CALL = 100;

    /** 2.19 (audit ZKC-L1): most attempts per allowed creation (refused channels count here, not toward the cap). */
    public const int ATTEMPTS_PER_CREATION = 3;

    /** Request memo key of the keys refused earlier in the request. */
    private const string DENIED_MEMO = 'ensure.denied';

    /**
     * @param ChatConversationRepository $conversations Conversations (the existing channel rows)
     * @param ChatAccess $access The VIEW rule of a channel (canUseChannel())
     * @param ChatService $service The idempotent creation (ChatService::channelConversation())
     * @param int $maxPerCall Most rows one call creates (default {@see self::MAX_PER_CALL})
     * @param ChatChannelRequestMemo|null $memo 2.19: remembers the keys refused earlier in the request
     * @param LoggerInterface|null $logger 2.19: logs the class of an unexpected failure
     * @param bool $createOnList `channels.create_on_list` (env-only, default true); false: ensure() writes nothing and a
     *                           channel without a conversation row stays out of the lists until someone opens it (the
     *                           2.18.0 behaviour)
     */
    public function __construct(
        private ChatConversationRepository $conversations,
        private ChatAccess $access,
        private ChatService $service,
        private int $maxPerCall = self::MAX_PER_CALL,
        private ?ChatChannelRequestMemo $memo = null,
        private ?LoggerInterface $logger = null,
        private bool $createOnList = true,
    ) {
    }

    /**
     * Creates the missing conversation rows of the given channels the user may use (see the class).
     *
     * @param ChatUserInterface $user The viewer
     * @param list<ChatChannel> $channels The channels offered to the viewer (ChatChannelPort::channelsFor())
     */
    public function ensure(ChatUserInterface $user, array $channels): void
    {
        if (!$this->createOnList) {
            return;
        }
        /** @var array<string, ChatChannel> $missing */
        $missing = [];
        foreach ($channels as $channel) {
            if (!isset($missing['k' . $channel->key]) && ChatChannelKey::isValid($channel->key) && $this->access->canUseChannel($user, $channel->key)) {
                // Prefixed keys: a numeric-looking key would become an int array key.
                $missing['k' . $channel->key] = $channel;
            }
        }
        if ($missing === []) {
            return;
        }
        $keys = array_map(static fn (string $key): string => substr($key, 1), array_keys($missing));
        foreach ($this->conversations->findBy(['channelKey' => $keys]) as $conversation) {
            // The SQL IN runs on the column collation: only a row whose key is exactly the channel's counts (house rule LQ).
            unset($missing['k' . $conversation->getChannelKey()]);
        }
        // 2.51: a channel that exists may have a key with ChatKit's prefix; a new one cannot, so nothing is tried.
        $missing = array_filter($missing, static fn (ChatChannel $channel): bool => !ChatChannelKey::isReserved($channel->key));
        // 2.19 (audit ZKC-L1/L2): only real creations count toward the cap, so a channel that is always refused cannot
        // starve the others; a key refused earlier in this request is not asked again (no repeated opening events), and
        // the attempts stay bounded.
        /** @var ArrayObject<string, true> $denied */
        $denied   = $this->memo?->remember(self::DENIED_MEMO, static fn (): ArrayObject => new ArrayObject()) ?? new ArrayObject();
        $created  = 0;
        $attempts = 0;
        foreach ($missing as $tag => $channel) {
            if ($created >= $this->maxPerCall || $attempts >= $this->maxPerCall * self::ATTEMPTS_PER_CREATION) {
                break;
            }
            if ($denied->offsetExists($tag)) {
                continue;
            }
            ++$attempts;
            try {
                // ChatChannelOpeningEvent::$origin `list`: nobody asked to open it (a listener should not charge for it).
                $this->service->channelConversation($user, $channel, ChatChannelOpeningEvent::ORIGIN_LIST);
                ++$created;
            } catch (ChatChannelDeniedException|TransientStorageFailure|UniqueConstraintViolationException) {
                // Not listed this time (as before 2.18.1); the next request asks again.
                $denied->offsetSet($tag, true);
            } catch (Throwable $failure) {
                // 2.19 (audit ZKC-L3): a failing host listener (or a row written but not readable here) never fails the
                // list; only the class name is logged (the message may carry host data).
                $denied->offsetSet($tag, true);
                $this->logger?->warning('ChatKit could not create a channel conversation before a list ({class}).', ['class' => $failure::class]);
            }
        }
    }
}
