<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Closure;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;

use function array_filter;
use function array_map;
use function array_values;

/**
 * 2.47: a moderator who is not a member of a private channel may rename it, archive it and remove members, but may not
 * add members (themselves included) or make it public — either would let them read it.
 */
final class ChatChannelModeratorPrivateTest extends ChannelTestCase
{
    /**
     * The lock paths run on the server databases too (CHAT_KIT_RACE_DATABASE_URL).
     */
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    public function testANonMemberModeratorMayNotOpenAPrivateChannel(): void
    {
        [$ana, $bob, $mod, $eve] = [$this->user('Ana'), $this->user('Bob'), $this->user('Mod Mia'), $this->user('Eve')];
        $channel                 = $this->createChannel($ana, 'secret', ChatChannelVisibility::Private, [$bob->getChatPublicId() => ChatChannelRole::Member]);
        $facade                  = $this->get(ChatChannelsInterface::class);
        $denied                  = $this->record(ChatChannelDeniedEvent::class);

        $shown = $facade->get($mod, $channel->getUuid());
        self::assertSame('channel', $shown['kind']);
        self::assertSame(['manage' => true, 'archive' => true, 'addMembers' => false, 'makePublic' => false], [
            'manage'     => $shown['permissions']['manage'], 'archive' => $shown['permissions']['archive'],
            'addMembers' => $shown['permissions']['addMembers'], 'makePublic' => $shown['permissions']['makePublic'],
        ]);
        foreach ([
            'add self'    => static fn (): mixed => $facade->addRules($mod, $channel->getUuid(), [$mod->getChatPublicId() => ChatChannelRole::Admin], []),
            'add other'   => static fn (): mixed => $facade->addRules($mod, $channel->getUuid(), [$eve->getChatPublicId() => ChatChannelRole::Member], []),
            'make public' => static fn (): mixed => $facade->update($mod, $channel->getUuid(), null, false, ChatChannelVisibility::Public),
        ] as $what => $call) {
            self::assertSame(['manage_forbidden', 403], self::refusal($call), $what);
        }
        self::assertSame(['manage_forbidden', 'manage_forbidden', 'manage_forbidden'], array_map(static fn (ChatChannelDeniedEvent $event): string => $event->error, $denied->events));
        self::assertCount(2, $this->get(ChatChannelRuleRepository::class)->rulesOf($channel), 'nobody added');

        // Still allowed: rename, keep it private, remove a member, archive.
        self::assertSame('secret-2', $facade->update($mod, $channel->getUuid(), 'secret-2', false, ChatChannelVisibility::Private)['name']);
        $bobRule = array_values(array_filter($this->get(ChatChannelRuleRepository::class)->rulesOf($channel), static fn (ChatChannelRule $rule): bool => $rule->getRole() === ChatChannelRole::Member))[0];
        $facade->removeRule($mod, $channel->getUuid(), $bobRule->getUuid());
        self::assertTrue($facade->archive($mod, $channel->getUuid())['archived']);
    }

    public function testAMemberModeratorAndPublicChannelsAreUnchanged(): void
    {
        [$ana, $mod, $eve] = [$this->user('Ana'), $this->user('Mod Mia'), $this->user('Eve')];
        $facade            = $this->get(ChatChannelsInterface::class);
        $private           = $this->createChannel($ana, 'secret', ChatChannelVisibility::Private, [$mod->getChatPublicId() => ChatChannelRole::Member]);
        $public            = $this->createChannel($ana, 'open');

        self::assertTrue($facade->get($mod, $private->getUuid())['permissions']['addMembers']);
        self::assertTrue($facade->get($mod, $public->getUuid())['permissions']['addMembers']);
        self::assertCount(1, $facade->addRules($mod, $private->getUuid(), [$eve->getChatPublicId() => ChatChannelRole::Member], [])['added']);
        self::assertCount(1, $facade->addRules($mod, $public->getUuid(), [$eve->getChatPublicId() => ChatChannelRole::Member], [])['added']);
        self::assertSame('public', $facade->update($mod, $private->getUuid(), null, false, ChatChannelVisibility::Public)['visibility']);
    }

    public function testAModeratorRemovedWhileTheRequestWaitedIsReadAgainUnderTheLock(): void
    {
        [$ana, $mod, $eve] = [$this->user('Ana'), $this->user('Mod Mia'), $this->user('Eve')];
        $channel           = $this->createChannel($ana, 'secret', ChatChannelVisibility::Private, [$mod->getChatPublicId() => ChatChannelRole::Member]);
        $owned             = $this->get(ChatOwnedChannels::class);

        foreach ([
            'add'         => fn (): mixed => $this->manager()->addRules($mod, $channel, [$eve->getChatPublicId() => ChatChannelRole::Member], [], ChatChannelOrigin::Web),
            'make public' => fn (): mixed => $this->manager()->update($mod, $channel, null, false, ChatChannelVisibility::Public, null, ChatChannelOrigin::Web),
        ] as $what => $call) {
            // The request read the rules while the moderator was a member; another request removes them.
            self::assertTrue($owned->isMember($mod, $channel));
            $this->em->getConnection()->executeStatement('DELETE FROM nowo_chat_channel_rule WHERE channel_id = ? AND user_id = ?', [$channel->getId(), $mod->getId()]);
            self::assertSame(['manage_forbidden', 403], self::refusal($call), $what);
            $this->manager()->addRules($ana, $channel, [$mod->getChatPublicId() => ChatChannelRole::Member], [], ChatChannelOrigin::Web);
        }
        self::assertTrue($channel->isPrivate());
    }

    /**
     * @return array{string, int}
     */
    private static function refusal(Closure $call): array
    {
        try {
            $call();
        } catch (ChatChannelActionException $refused) {
            return [$refused->error, $refused->status];
        }
        self::fail('Expected a refusal');
    }
}
