<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelRowMap;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelRef;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Worker\ChatRequestBoundaryListener;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

use function array_keys;
use function array_map;
use function count;
use function mb_strtoupper;
use function sprintf;

/**
 * 2.23.1 (Beacon): inside a request, ChatKit-owned channel rows and rules are read once (ChatChannelRowMap):
 * channelRefsFor() followed by ChatChannels::get() for each channel (Beacon's access policy) does not grow with the
 * channels, and every write of the bundle in the same request is seen by the next read.
 */
final class ChatChannelRowMapTest extends ChannelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->get(RequestStack::class)->push(new Request());
    }

    public function testRefsThenGetForEachChannelDoNotScale(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        $this->createChannel($ana, 'Channel 0', ChatChannelVisibility::Private, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        [$refsOne, $oneTotal, $oneChannels] = $this->measure($bea);

        for ($i = 1; $i < 25; ++$i) {
            $this->createChannel($ana, sprintf('Channel %d', $i), $i % 2 === 0 ? ChatChannelVisibility::Public : ChatChannelVisibility::Private, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        }
        [$refsMany, $manyTotal, $manyChannels] = $this->measure($bea);

        self::assertSame([1, 25], [$oneChannels, $manyChannels]);
        self::assertSame($refsOne, $refsMany, 'channelRefsFor() keeps its constant count');
        self::assertSame($oneTotal, $manyTotal, 'get() of every listed channel adds the same queries for 1 and 25 channels');
    }

    public function testWritesInTheSameRequestAreSeenByTheNextRead(): void
    {
        $ana      = $this->user('Ana');
        $bea      = $this->user('Bea');
        $facade   = $this->get(ChatChannelsInterface::class);
        $channel  = $this->createChannel($ana, 'Design', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $uuid     = $channel->getUuid();
        $memberOf = static fn (ChatUserInterface $user): array => array_map(static fn (ChatChannelRef $ref): string => $ref->name, $facade->channelRefsFor($user));

        // Read once (kept for the request), then changed by the bundle in the same request.
        self::assertSame('member', $facade->get($bea, $uuid)['myRole']);
        self::assertSame(2, $facade->get($bea, $uuid)['membersCount']);

        $facade->update($ana, $uuid, 'Design team');
        self::assertSame('Design team', $facade->get($bea, $uuid)['name']);

        $facade->leave($bea, $uuid, ChatChannelOrigin::Web);
        self::assertNull($facade->get($bea, $uuid)['myRole'], 'left: still visible (public), no longer a member');
        self::assertSame([], $memberOf($bea));

        self::assertFalse($facade->join($bea, $uuid, ChatChannelOrigin::Web)['replayed']);
        self::assertSame('member', $facade->get($bea, $uuid)['myRole']);
        self::assertSame(['Design team'], $memberOf($bea));

        $rule = $this->get(ChatChannelRuleRepository::class)->personRule($channel, $bea);
        self::assertInstanceOf(ChatChannelRule::class, $rule);
        $facade->setRole($ana, $uuid, $rule->getUuid(), ChatChannelRole::Admin);
        self::assertSame('admin', $facade->get($bea, $uuid)['myRole']);
        self::assertTrue($facade->get($bea, $uuid)['permissions']['manage']);

        $this->user('Gil');
        $this->groupSource()->members["user_group\ndesign"] = ['Gil'];
        $facade->addRules($ana, $uuid, [], [new ChatGroupRef('user_group', 'design')]);
        self::assertSame(3, $facade->get($bea, $uuid)['membersCount'], 'the new group rule counts');

        $facade->update($ana, $uuid, visibility: ChatChannelVisibility::Private);
        self::assertSame('private', $facade->get($bea, $uuid)['visibility']);

        $facade->archive($ana, $uuid);
        self::assertTrue($facade->get($bea, $uuid)['archived']);
        $facade->archive($ana, $uuid, false);
        self::assertFalse($facade->get($bea, $uuid)['archived']);

        $facade->removeRule($ana, $uuid, $rule->getUuid());
        $this->expectException(ChatChannelActionException::class);
        $facade->get($bea, $uuid);
    }

    public function testACreatedChannelIsFoundAfterAMissInTheSameRequest(): void
    {
        $ana   = $this->user('Ana');
        $owned = $this->get(ChatOwnedChannels::class);
        self::assertSame([], $this->get(ChatChannelsInterface::class)->channelRefsFor($ana));

        $created = $this->createChannel($ana, 'Fresh');
        self::assertSame(['Fresh'], array_map(static fn (ChatChannelRef $ref): string => $ref->name, $this->get(ChatChannelsInterface::class)->channelRefsFor($ana)));
        self::assertSame($created, $owned->row($created->getKey()));
        self::assertSame($created, $owned->rowByUuid($created->getUuid()));
        self::assertNull($owned->rowByUuid('0190a7a0-0000-7000-8000-000000000000'));
    }

    public function testTheBatchLoadersReadExactKeysAndEveryRule(): void
    {
        $ana   = $this->user('Ana');
        $bea   = $this->user('Bea');
        $one   = $this->createChannel($ana, 'One', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member], [new ChatGroupRef('user_group', 'design')]);
        $two   = $this->createChannel($ana, 'Two');
        $repo  = $this->get(ChatChannelRepository::class);
        $found = $repo->findManyByKeys([$one->getKey(), $two->getKey(), $two->getKey(), 'chatkit:unknown', 'not a key!', mb_strtoupper($one->getKey())]);

        self::assertSame([$one->getKey(), $two->getKey()], array_keys($found));
        self::assertSame([], $repo->findManyByKeys([]));

        $rules = $this->get(ChatChannelRuleRepository::class)->rulesOfMany([(int) $one->getId(), (int) $two->getId(), 999999]);
        self::assertSame([(int) $one->getId(), (int) $two->getId()], array_keys($rules));
        self::assertSame(array_map(static fn (ChatChannelRule $rule): string => $rule->getUuid(), $this->get(ChatChannelRuleRepository::class)->rulesOf($one)), array_map(static fn (ChatChannelRule $rule): string => $rule->getUuid(), $rules[(int) $one->getId()]));
        self::assertCount(3, $rules[(int) $one->getId()]);
        self::assertCount(1, $rules[(int) $two->getId()]);
        self::assertSame([], $this->get(ChatChannelRuleRepository::class)->rulesOfMany([]));
    }

    public function testTheMapIsAResettableMemoOfTheRequestBoundaries(): void
    {
        $ana = $this->user('Ana');
        $row = $this->createChannel($ana, 'Kept');
        $map = $this->get(ChatChannelRowMap::class);
        $map->byKey($row->getKey());
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        $map->byKey($row->getKey());
        self::assertSame(0, $counter->count());

        // The boundary listener empties it (FrankenPHP worker with the kernel reset off).
        $this->get(ChatRequestBoundaryListener::class)->clear();
        $map->byKey($row->getKey());
        self::assertSame(1, $counter->count());
        // And `kernel.reset` (tagged).
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $resetter = $container->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        self::assertSame([], (new ReflectionProperty(ChatChannelRowMap::class, 'byKey'))->getValue($map));
    }

    /**
     * @return array{int, int, int} channelRefsFor() queries, queries of the refs and a get() of each, channels
     */
    private function measure(ChatUserInterface $user): array
    {
        // A new request: nothing kept from the writes of the setup.
        $stack = $this->get(RequestStack::class);
        $stack->pop();
        $stack->push(new Request());
        $this->em->clear();
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        $facade = $this->get(ChatChannelsInterface::class);
        $refs   = $facade->channelRefsFor($user);
        $after  = $counter->count();
        foreach ($refs as $ref) {
            self::assertSame('member', $facade->get($user, $ref->uuid)['myRole']);
        }

        return [$after, $counter->count(), count($refs)];
    }
}
