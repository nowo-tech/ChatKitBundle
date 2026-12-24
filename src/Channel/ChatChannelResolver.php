<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Nowo\ChatKitBundle\Contract\ChatChannelMentionPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelThreadReplyPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelWritePolicyInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\Port\Ports;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

use function array_values;
use function get_debug_type;

/**
 * 2.19 (spec 010): the channel port while `channels.enabled` is on. It decorates the host's port:
 *
 * 1. a key that starts with `channels.key_prefix` is answered only by ChatKit's store (ChatOwnedChannels); a host
 *    answer for such a key is ignored and logged once per request (class name only): a host can never shadow a
 *    ChatKit-owned channel, and an imported key is served by ChatKit the moment its row commits;
 * 2. any other key goes to the host port exactly as before;
 * 3. lists merge both, a key returned by both is ChatKit's.
 *
 * It also answers the optional companions (write and mention policies): ChatKit-owned channels are written by every
 * member while not archived (`readOnly`) and `@channel` / `@here` is allowed to their admins and the scope's
 * moderators; other keys ask the host's companions as before. Stateless (memo per request in ChatChannelRequestMemo).
 *
 * @internal
 */
final readonly class ChatChannelResolver implements ChatChannelPort, ChatChannelWritePolicyInterface, ChatChannelMentionPolicyInterface, ChatChannelThreadReplyPolicyInterface
{
    /**
     * @param ChatChannelPort $inner The host's port (or ChatKit's null port)
     * @param ChatOwnedChannels $owned ChatKit's channels
     * @param ChatChannelRequestMemo $memo Per-request memo (the once-per-request warning)
     * @param LoggerInterface|null $logger Where a shadowing host answer is reported
     */
    public function __construct(
        private ChatChannelPort $inner,
        private ChatOwnedChannels $owned,
        private ChatChannelRequestMemo $memo,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * ChatKit's channels of the user, then the host's (owned keys from the host dropped).
     *
     * @param ChatUserInterface $user The viewer
     *
     * @return list<ChatChannel>
     */
    public function channelsFor(ChatUserInterface $user): array
    {
        $channels = [];
        foreach ($this->owned->channelsFor($user) as $channel) {
            $channels[$channel->key] = $channel;
        }
        foreach ($this->inner->channelsFor($user) as $channel) {
            if ($this->owned->owns($channel->key)) {
                $this->shadowed();

                continue;
            }
            $channels[$channel->key] ??= $channel;
        }

        return array_values($channels);
    }

    /**
     * A channel by key: ChatKit's for an owned key, the host's otherwise.
     *
     * @param string $key Channel key
     */
    public function find(string $key): ?ChatChannel
    {
        return $this->owned->owns($key) ? $this->owned->find($key) : $this->inner->find($key);
    }

    /**
     * The page's channel (the host's; an owned key from the host is ignored).
     *
     * @param ChatUserInterface $user The viewer
     * @param Request $request The page request
     */
    public function contextChannel(ChatUserInterface $user, Request $request): ?ChatChannel
    {
        $channel = $this->inner->contextChannel($user, $request);
        if ($channel instanceof ChatChannel && $this->owned->owns($channel->key)) {
            $this->shadowed();

            return null;
        }

        return $channel;
    }

    /**
     * Whether the user may read the channel: a member now for an owned key, the host's answer otherwise.
     *
     * @param ChatUserInterface $user The user
     * @param ChatChannel $channel The channel
     */
    public function canUse(ChatUserInterface $user, ChatChannel $channel): bool
    {
        if (!$this->owned->owns($channel->key)) {
            return $this->inner->canUse($user, $channel);
        }
        $row = $this->owned->row($channel->key);

        return $row instanceof ChannelRow && $this->owned->isMember($user, $row);
    }

    /**
     * The members now: ChatKit's rules for an owned key, the host's answer otherwise.
     *
     * @param ChatChannel $channel The channel
     *
     * @return list<ChatUserInterface>
     */
    public function members(ChatChannel $channel): array
    {
        if (!$this->owned->owns($channel->key)) {
            return $this->inner->members($channel);
        }
        $row = $this->owned->row($channel->key);

        return $row instanceof ChannelRow ? $this->owned->members($row) : [];
    }

    /**
     * Owned channels: every member writes (an archived one is read only through `readOnly`); other keys: the host's
     * write policy, when it has one.
     *
     * @param ChatUserInterface $user The member
     * @param ChatChannel $channel The channel
     */
    public function canWrite(ChatUserInterface $user, ChatChannel $channel): bool
    {
        if ($this->owned->owns($channel->key)) {
            return true;
        }
        $policy = Ports::companion($this->inner);

        return !$policy instanceof ChatChannelWritePolicyInterface || $policy->canWrite($user, $channel);
    }

    /**
     * 2.42 (spec 027, B1): owned channels never (every member writes; archived: nobody); other keys: the host's
     * reply-only policy, when it has one.
     *
     * @param ChatUserInterface $user The member
     * @param ChatChannel $channel The channel
     */
    public function canReplyInThread(ChatUserInterface $user, ChatChannel $channel): bool
    {
        if ($this->owned->owns($channel->key)) {
            return false;
        }
        $policy = Ports::companion($this->inner);

        return $policy instanceof ChatChannelThreadReplyPolicyInterface && $policy->canReplyInThread($user, $channel);
    }

    /**
     * Owned channels: admins and the scope's moderators; other keys: the host's mention policy (nobody without one).
     *
     * @param ChatUserInterface $user The writer
     * @param ChatChannel $channel The channel
     * @param int $memberCount Readers now
     */
    public function canMentionAll(ChatUserInterface $user, ChatChannel $channel, int $memberCount): bool
    {
        if ($this->owned->owns($channel->key)) {
            $row = $this->owned->row($channel->key);

            return $row instanceof ChannelRow && !$row->isArchived() && ($this->owned->isAdmin($user, $row) || $this->owned->isModerator($user, $row));
        }
        $policy = Ports::companion($this->inner);

        return $policy instanceof ChatChannelMentionPolicyInterface && $policy->canMentionAll($user, $channel, $memberCount);
    }

    /**
     * The host's port behind the resolver.
     */
    public function inner(): ChatChannelPort
    {
        return $this->inner;
    }

    private function shadowed(): void
    {
        $this->memo->remember('shadow-warning', function (): bool {
            $this->logger?->warning('nowo_chat_kit: the host channel source answered a ChatKit-owned channel key; the answer is ignored.', ['source' => get_debug_type(Ports::companion($this->inner))]);

            return true;
        });
    }
}
