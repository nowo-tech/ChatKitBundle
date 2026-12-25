<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestBatchChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;

use function array_column;
use function array_combine;
use function array_map;
use function ksort;
use function sort;

/**
 * 2.43: with a ChatChannelBatchDeletePolicyInterface on `channels.policy` the channel list asks it once for all its
 * channels (the configured names never), a single read still asks isUndeletable(), and a failing batch fails closed.
 */
final class ChatChannelBatchDeletePolicyTest extends ChannelTestCase
{
    protected function chatKitConfig(): array
    {
        $config                                                         = self::channelsConfig();
        $config['profiles']['default']['channels']['policy']            = TestBatchChannelPolicy::class;
        $config['profiles']['default']['channels']['undeletable_names'] = ['General'];

        return $config;
    }

    public function testTheChannelListAsksTheBatchPolicyOnce(): void
    {
        $ana                                                                  = $this->user('Ana');
        $general                                                              = $this->createChannel($ana, 'General');
        $ops                                                                  = $this->createChannel($ana, 'Ops');
        $dev                                                                  = $this->createChannel($ana, 'Dev');
        $qa                                                                   = $this->createChannel($ana, 'Qa');
        $alerts                                                               = $this->createChannel($ana, 'Alerts');
        $policy                                                               = $this->batch();
        $this->get(TestChannelPolicy::class)->undeletable[$alerts->getUuid()] = true;
        $policy->singleCalls                                                  = [];
        $facade                                                               = $this->get(ChatChannelsInterface::class);

        $list = $facade->channelsFor($ana);

        self::assertCount(1, $policy->batchCalls, 'one question for the whole list');
        $asked = $policy->batchCalls[0];
        sort($asked);
        $expected = [$ops->getUuid(), $dev->getUuid(), $qa->getUuid(), $alerts->getUuid()];
        sort($expected);
        self::assertSame($expected, $asked, 'the configured name is not asked');
        self::assertSame([], $policy->singleCalls);
        $delete = array_combine(array_column($list, 'name'), array_map(static fn (array $channel): bool => $channel['permissions']['delete'], $list));
        self::assertSame(['Alerts' => false, 'Dev' => true, 'General' => false, 'Ops' => true, 'Qa' => true], self::sorted($delete));

        // One channel: the single question, never the list's marks.
        self::assertFalse($facade->get($ana, $alerts->getUuid())['permissions']['delete']);
        self::assertSame([$alerts->getUuid()], $policy->singleCalls);
        self::assertTrue($facade->get($ana, $ops->getUuid())['permissions']['delete']);
        self::assertCount(1, $policy->batchCalls);
        unset($general, $dev, $qa);
    }

    public function testAViewerWhoManagesNothingListsWithoutAnyPortCall(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        foreach (['General', 'Ops', 'Dev'] as $name) {
            $this->createChannel($ana, $name, ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        }
        $policy              = $this->batch();
        $policy->singleCalls = [];

        $list = $this->get(ChatChannelsInterface::class)->channelsFor($luis);

        self::assertCount(3, $list);
        foreach ($list as $channel) {
            self::assertFalse($channel['permissions']['delete'], $channel['name']);
        }
        self::assertSame([], $policy->batchCalls);
        self::assertSame([], $policy->singleCalls);
    }

    public function testADeleteAfterTheListAsksTheSinglePortAgain(): void
    {
        $ana    = $this->user('Ana');
        $ops    = $this->createChannel($ana, 'Ops');
        $policy = $this->batch();
        $facade = $this->get(ChatChannelsInterface::class);
        $list   = $facade->channelsFor($ana);
        self::assertTrue($list[0]['permissions']['delete']);
        self::assertCount(1, $policy->batchCalls);

        // The host marks the channel after the list was drawn: the delete reads the single port, not the list.
        $this->get(TestChannelPolicy::class)->undeletable[$ops->getUuid()] = true;
        $policy->singleCalls                                               = [];
        try {
            $facade->deleteChannel($ana, $ops->getUuid(), 'Ops');
            self::fail('deleted an undeletable channel');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('channel_undeletable', $refused->error);
            self::assertSame(409, $refused->status);
        }
        self::assertContains($ops->getUuid(), $policy->singleCalls);
        self::assertCount(1, $policy->batchCalls, 'no batch call for the delete');
    }

    public function testAFailingBatchMarksTheWholeListUndeletable(): void
    {
        $ana = $this->user('Ana');
        $ops = $this->createChannel($ana, 'Ops');
        $this->createChannel($ana, 'Dev');
        $policy              = $this->batch();
        $policy->batchFails  = true;
        $policy->singleCalls = [];
        $facade              = $this->get(ChatChannelsInterface::class);

        foreach ($facade->channelsFor($ana) as $channel) {
            self::assertFalse($channel['permissions']['delete'], $channel['name']);
        }
        self::assertSame([], $policy->singleCalls);
        // After the list, a single read asks the port again (nothing kept).
        self::assertTrue($facade->get($ana, $ops->getUuid())['permissions']['delete']);

        $policy->batchFails  = false;
        $policy->batchAnswer = [7];
        foreach ($facade->channelsFor($ana) as $channel) {
            self::assertFalse($channel['permissions']['delete'], 'not a list of strings: ' . $channel['name']);
        }
        self::assertCount(2, $policy->batchCalls);
    }

    private function batch(): TestBatchChannelPolicy
    {
        return $this->get(TestBatchChannelPolicy::class);
    }

    /**
     * @param array<string, bool> $values
     *
     * @return array<string, bool>
     */
    private static function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
