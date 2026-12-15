<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;

use function array_column;

/**
 * 2.19 (spec 010, amendment E): the `ChatChannelsInterface` facade for host code and MCP tools.
 */
final class ChatChannelsFacadeTest extends ChannelTestCase
{
    public function testTheFacadeRunsTheLifecycleWithTheSameChecks(): void
    {
        $ana    = $this->user('Ana');
        $luis   = $this->user('Luis');
        $bea    = $this->user('Bea');
        $facade = $this->get(ChatChannelsInterface::class);
        self::assertTrue($facade->enabled());

        $created = $facade->create($ana, new ChatChannelDraft('Design', 'Weekly', ChatChannelVisibility::Private, null, [$luis->getChatPublicId() => ChatChannelRole::Member], []), ChatChannelOrigin::Mcp, 'key-1');
        self::assertFalse($created['replayed']);
        $uuid = $created['channel']['uuid'];
        self::assertTrue($facade->create($ana, new ChatChannelDraft('Design', 'Weekly', ChatChannelVisibility::Private, null, [$luis->getChatPublicId() => ChatChannelRole::Member], []), ChatChannelOrigin::Mcp, 'key-1')['replayed']);

        self::assertSame(['Design'], array_column($facade->channelsFor($luis), 'name'));
        self::assertSame([], $facade->channelsFor($bea));
        self::assertSame(['Design'], array_column($facade->channelsOf('org:acme', 0), 'name'));
        self::assertTrue($facade->canWrite($luis, $uuid));
        self::assertFalse($facade->canWrite($bea, $uuid));
        self::assertFalse($facade->canWrite($luis, '00000000-0000-4000-8000-000000000000'));
        self::assertSame('Weekly', $facade->get($luis, $uuid)['description']);

        self::assertSame('Design team', $facade->update($ana, $uuid, 'Design team', null)['name']);
        $added = $facade->addRules($ana, $uuid, [$bea->getChatPublicId() => ChatChannelRole::Member], [new ChatGroupRef('user_group', 'design')], ChatChannelOrigin::Mcp, 'k2');
        self::assertCount(2, $added['added']);
        $first = $facade->rules($ana, $uuid, null, 1);
        self::assertCount(1, $first['rules']);
        self::assertNotNull($first['next']);
        $rest = $facade->rules($ana, $uuid, $first['next'], 50);
        self::assertCount(3, $rest['rules']);
        self::assertNull($rest['next']);

        $beaRule = $added['added'][0]['ruleId'];
        self::assertSame('admin', $facade->setRole($ana, $uuid, $beaRule, ChatChannelRole::Admin)['role']);
        $facade->removeRule($ana, $uuid, $added['added'][1]['ruleId']);
        $facade->leave($luis, $uuid);
        self::assertFalse($facade->canWrite($luis, $uuid));

        self::assertTrue($facade->archive($ana, $uuid)['archived']);
        self::assertFalse($facade->canWrite($bea, $uuid));
        self::assertFalse($facade->archive($ana, $uuid, false)['archived']);

        try {
            $facade->get($luis, $uuid);
            self::fail('A private channel is not visible to someone who left.');
        } catch (ChatChannelActionException $exception) {
            self::assertSame(404, $exception->status);
        }
    }
}
