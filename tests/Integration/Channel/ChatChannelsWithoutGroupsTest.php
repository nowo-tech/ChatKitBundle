<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;

use function array_column;

/**
 * 2.19 (spec 010): without `channels.group_source` only people can be members; the group picker is empty.
 */
final class ChatChannelsWithoutGroupsTest extends ChannelTestCase
{
    protected function chatKitConfig(): array
    {
        $config = self::channelsConfig();
        unset($config['profiles']['default']['channels']['group_source']);

        return $config;
    }

    public function testTheGroupPickerIsEmpty(): void
    {
        $ana = $this->user('Ana');
        $this->user('Luis');

        self::assertSame([], $this->get(ChatChannels::class)->groups($ana, 'org:acme', 'des'));
        self::assertSame(['Luis'], array_column($this->get(ChatChannels::class)->people($ana, 'org:acme', null, 20), 'name'));
    }
}
