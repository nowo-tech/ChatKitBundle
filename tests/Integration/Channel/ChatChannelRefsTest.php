<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatQueryInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatChannelRef;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestAccessPolicy;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;

use function array_column;
use function array_map;
use function count;
use function sort;
use function sprintf;

/**
 * 2.23 (spec 010): ChatChannelsInterface::channelRefsFor(), the light read of a person's channels for a host sidebar
 * drawn on every page load — the same channels as channelsFor(), in a constant number of queries.
 */
final class ChatChannelRefsTest extends ChannelTestCase
{
    public function testTheSameChannelsAsChannelsForWithUnreadAndMentions(): void
    {
        $ana                                                = $this->user('Ana');
        $bea                                                = $this->user('Bea');
        $this->groupSource()->members["user_group\ndesign"] = ['Bea'];
        $direct                                             = $this->createChannel($ana, 'Direct', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $viaGroup                                           = $this->createChannel($ana, 'Design', ChatChannelVisibility::Private, [], [new ChatGroupRef('user_group', 'design')]);
        $old                                                = $this->createChannel($ana, 'Old', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $this->manager()->archive($ana, $old, true, ChatChannelOrigin::Web);
        $this->createChannel($ana, 'Not mine');
        $this->policy()->extraScopes = ['Ana' => ['org:beta'], 'Bea' => ['org:beta']];
        $beta                        = $this->betaChannel($ana, 'Beta', [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $chat                        = $this->get(ChatServiceInterface::class);
        $chat->send($ana, $direct->getConversation(), 'one');
        $chat->send($ana, $direct->getConversation(), 'two @[Bea](' . $bea->getChatPublicId() . ')');
        $chat->send($bea, $viaGroup->getConversation(), 'my own message is not unread');
        $facade = $this->get(ChatChannelsInterface::class);

        $refs = $facade->channelRefsFor($bea);
        self::assertContainsOnlyInstancesOf(ChatChannelRef::class, $refs);
        self::assertSame(self::sorted(array_column($facade->channelsFor($bea), 'uuid')), self::sorted(array_map(static fn (ChatChannelRef $ref): string => $ref->uuid, $refs)));
        self::assertSame(['Direct', 'Design', 'Old', 'Beta'], array_map(static fn (ChatChannelRef $ref): string => $ref->name, $refs));
        $byName = [];
        foreach ($refs as $ref) {
            $byName[$ref->name] = $ref->toArray();
        }
        self::assertSame([
            'key'              => $direct->getKey(),
            'uuid'             => $direct->getUuid(),
            'conversationUuid' => $direct->getConversation()->getUuid(),
            'name'             => 'Direct',
            'visibility'       => 'public',
            'archived'         => false,
            'unread'           => $this->get(ChatQueryInterface::class)->unreadCounts($bea, [$direct->getConversation()->getUuid()])[$direct->getConversation()->getUuid()],
            'mentioned'        => true,
            'kind'             => 'channel',
        ], $byName['Direct']);
        // The conversation list's own count: the two messages and the channel's timeline lines.
        self::assertGreaterThanOrEqual(2, $byName['Direct']['unread']);
        self::assertSame(['private', false], [$byName['Design']['visibility'], $byName['Design']['mentioned']]);
        self::assertSame($this->get(ChatQueryInterface::class)->unreadCounts($bea, [$viaGroup->getConversation()->getUuid()])[$viaGroup->getConversation()->getUuid()] ?? 0, $byName['Design']['unread']);
        self::assertTrue($byName['Old']['archived']);
        self::assertSame($beta->getUuid(), $byName['Beta']['uuid']);

        // Nobody's channels: not a member, out of every scope, unreachable.
        self::assertSame([], $facade->channelRefsFor($this->user('Gone Gus')));
        self::assertSame([], $facade->channelRefsFor($this->user('Stranger Sam')));
        $this->get(TestAccessPolicy::class)->unreachable[$bea->getChatPublicId()] = true;
        $this->get(ChatChannelRequestMemo::class)->reset();
        self::assertSame([], $facade->channelRefsFor($bea));
        $this->get(TestAccessPolicy::class)->unreachable = [];
        $this->get(ChatChannelRequestMemo::class)->reset();

        // A removed person rule and a leave: no longer listed.
        $rule = $this->get(ChatChannelRuleRepository::class)->personRule($direct, $bea);
        self::assertInstanceOf(ChatChannelRule::class, $rule);
        $this->manager()->removeRule($ana, $direct, $rule->getUuid(), ChatChannelOrigin::Web);
        $this->manager()->leave($bea, $beta, ChatChannelOrigin::Web);
        $this->get(ChatChannelRequestMemo::class)->reset();
        self::assertSame(['Design', 'Old'], array_map(static fn (ChatChannelRef $ref): string => $ref->name, $facade->channelRefsFor($bea)));
        self::assertSame(self::sorted(array_column($facade->channelsFor($bea), 'uuid')), self::sorted(array_map(static fn (ChatChannelRef $ref): string => $ref->uuid, $facade->channelRefsFor($bea))));
    }

    /**
     * The query count does not grow with the channels, nor with the person's groups.
     */
    public function testTheQueryCountIsConstant(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        $this->createChannel($ana, 'Channel 0', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $one = $this->queriesOf($bea);

        for ($i = 1; $i < 50; ++$i) {
            $this->createChannel($ana, sprintf('Channel %d', $i), $i % 2 === 0 ? ChatChannelVisibility::Public : ChatChannelVisibility::Private, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        }
        for ($i = 0; $i < 5; ++$i) {
            $this->groupSource()->members["user_group\ng" . $i] = ['Bea'];
            $this->createChannel($ana, sprintf('Group %d', $i), ChatChannelVisibility::Private, [], [new ChatGroupRef('user_group', 'g' . $i)]);
        }
        $this->get(ChatServiceInterface::class)->send($ana, $this->createChannel($ana, 'Busy', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member])->getConversation(), 'hi');
        $calls = $this->groupSource()->groupsOfCalls;
        $many  = $this->queriesOf($bea);

        self::assertSame(56, $many[1]);
        self::assertSame($one[0], $many[0], 'the same number of queries for 1 and 56 channels');
        // The group source: once per scope of the person (one scope here).
        self::assertSame(1, $this->groupSource()->groupsOfCalls - $calls);
    }

    /**
     * @return array{int, int} queries, channels
     */
    private function queriesOf(ChatUserInterface $user): array
    {
        $this->get(ChatChannelRequestMemo::class)->reset();
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        $count = count($this->get(ChatChannelsInterface::class)->channelRefsFor($user));

        return [$counter->count(), $count];
    }

    /**
     * @param array<string, ChatChannelRole> $people
     */
    private function betaChannel(ChatUserInterface $actor, string $name, array $people): ChatChannel
    {
        return $this->manager()->create($actor, new ChatChannelDraft($name, null, ChatChannelVisibility::Public, 'org:beta', $people), ChatChannelOrigin::Web)[0];
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
