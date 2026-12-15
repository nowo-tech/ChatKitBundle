<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_map;

/**
 * 2.19 (spec 010): the lifecycle of ChatKit-owned channels through ChatChannelManager (US-01..US-05, US-10).
 */
final class ChatChannelManagerTest extends ChannelTestCase
{
    public function testCreateWritesTheChannelItsConversationTheRulesAndALineInOneUnit(): void
    {
        $ana                                                = $this->user('Ana');
        $luis                                               = $this->user('Luis');
        $opened                                             = $this->record(ChatChannelOpeningEvent::class);
        $heard                                              = $this->record(ChatChannelChangedEvent::class);
        $this->groupSource()->members["user_group\ndesign"] = ['Bea'];

        $channel = $this->createChannel($ana, '  #Design   review ', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member], [new ChatGroupRef('user_group', 'design')], 'Weekly');

        self::assertSame('Design review', $channel->getName());
        self::assertSame('design-review', $channel->getNameKey());
        self::assertSame('org:acme', $channel->getScopeKey());
        self::assertSame('chatkit:' . $channel->getUuid(), $channel->getKey());
        self::assertTrue($channel->isPrivate());
        self::assertSame('Weekly', $channel->getDescription());
        self::assertSame(ChatChannelOpeningEvent::ORIGIN_CREATE, $opened->events[0]->origin);
        $rules = $this->get(ChatChannelRuleRepository::class)->rulesOf($channel);
        self::assertCount(3, $rules);
        self::assertTrue($rules[0]->isAdmin());
        self::assertSame(ChatChannelRole::Member, $rules[1]->getRole());
        self::assertSame(['created', 'member_added', 'member_added', 'member_added'], array_map(static fn (ChatChannelChangedEvent $event): string => $event->change->value, $heard->events));
        self::assertSame(ChatChannelOrigin::Web, $heard->events[0]->origin);
        $line = $this->em->getRepository(ChatMessage::class)->findOneBy(['conversation' => $channel->getConversation()]);
        self::assertInstanceOf(ChatMessage::class, $line);
        self::assertTrue($line->isSystem());
        self::assertSame('Ana created the channel', $this->get(ChatPresenter::class)->botText($line));
    }

    public function testTheResolverListsAndServesOwnedChannelsToMembersOnly(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $bea     = $this->user('Bea');
        $channel = $this->createChannel($ana, 'design', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $port    = $this->get(ChatChannelPort::class);
        $access  = $this->get(ChatAccess::class);

        self::assertContains($channel->getKey(), array_map(static fn ($c): string => $c->key, $port->channelsFor($luis)));
        self::assertNotContains($channel->getKey(), array_map(static fn ($c): string => $c->key, $port->channelsFor($bea)));
        self::assertTrue($access->canView($channel->getConversation(), $luis));
        self::assertFalse($access->canView($channel->getConversation(), $bea));
        self::assertTrue($access->canWriteChannel($luis, $channel->getKey()));
        self::assertCount(2, $port->members($port->find($channel->getKey()) ?? self::fail('unknown')));
        // The host's own channel still works next to it.
        self::assertNotNull($port->find('project:acme'));
    }

    public function testNamesAreRefusedOrTakenAsLookAlikes(): void
    {
        $ana    = $this->user('Ana');
        $denied = $this->record(ChatChannelDeniedEvent::class);
        $this->createChannel($ana, 'design-review');

        foreach (['Design_Review', 'Design - Review', 'DESIGN.REVIEW', 'des1gn review'] as $name) {
            try {
                $this->createChannel($ana, $name);
                self::fail('look-alike accepted: ' . $name);
            } catch (ChatChannelActionException $refused) {
                self::assertSame('name_taken', $refused->error, $name);
                self::assertSame(409, $refused->status);
            }
        }
        foreach (['x' => 'length', "bad\u{202E}name" => 'characters', '🎉🎉' => 'emoji_only', "p\u{0430}ypal" => 'mixed_script'] as $name => $reason) {
            try {
                $this->createChannel($ana, (string) $name);
                self::fail('accepted: ' . $name);
            } catch (ChatChannelActionException $refused) {
                self::assertSame('invalid_name', $refused->error);
                self::assertSame(['reason' => $reason], $refused->details);
            }
        }
        self::assertNotSame([], $denied->events);
    }

    public function testCreateIsRefusedOutsideThePolicy(): void
    {
        $viewer = $this->user('Viewer Val');
        $gone   = $this->user('Gone Gil');
        $ana    = $this->user('Ana');
        $codes  = [];
        foreach ([[$viewer, 'create_forbidden'], [$gone, 'create_forbidden']] as [$user, $code]) {
            try {
                $this->createChannel($user, 'general');
            } catch (ChatChannelActionException $refused) {
                $codes[] = $refused->error;
            }
        }
        $this->policy()->limitReached = true;
        try {
            $this->createChannel($ana, 'general');
        } catch (ChatChannelActionException $refused) {
            $codes[] = $refused->error;
        }
        self::assertSame(['create_forbidden', 'create_forbidden', 'limit_reached'], $codes);
    }

    public function testCreateWithAKeyReplaysAndRefusesAnotherRequest(): void
    {
        $ana                  = $this->user('Ana');
        $draft                = new ChatChannelDraft('general');
        $key                  = $this->manager()::idempotencyKey('web', 'k1');
        [$first, $replayed]   = $this->manager()->create($ana, $draft, ChatChannelOrigin::Web, $key, 'h1');
        [$second, $replayed2] = $this->manager()->create($ana, $draft, ChatChannelOrigin::Web, $key, 'h1');

        self::assertFalse($replayed);
        self::assertTrue($replayed2);
        self::assertSame($first->getUuid(), $second->getUuid());
        $this->expectExceptionObject(new ChatChannelActionException('idempotency_mismatch', 422));
        $this->manager()->create($ana, new ChatChannelDraft('other'), ChatChannelOrigin::Web, $key, 'h2');
    }

    public function testAnAdminRenamesDescribesAndChangesVisibilityWithLines(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'design');
        $heard   = $this->record(ChatChannelChangedEvent::class);

        $this->manager()->update($ana, $channel, 'Design Team', 'About', ChatChannelVisibility::Private, $channel->getVersion(), ChatChannelOrigin::Web);
        self::assertSame('Design Team', $channel->getName());
        self::assertTrue($channel->isPrivate());
        self::assertSame(['renamed', 'description_changed', 'visibility_changed'], array_map(static fn (ChatChannelChangedEvent $event): string => $event->change->value, $heard->events));
        self::assertSame(['old' => 'design', 'new' => 'Design Team'], $heard->events[0]->details);

        // Same skeleton, other spelling: allowed. A stale version: 409.
        $this->manager()->update($ana, $channel, 'design_team', false, null, null, ChatChannelOrigin::Web);
        self::assertSame('design_team', $channel->getName());
        $this->expectExceptionObject(new ChatChannelActionException('channel_conflict', 409));
        $this->manager()->update($ana, $channel, 'other', false, null, 1, ChatChannelOrigin::Web);
    }

    public function testAMemberCannotManageAndAStrangerGetsNotFound(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $eve     = $this->user('Stranger Eve');
        $channel = $this->createChannel($ana, 'design', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);

        foreach ([[$luis, 403], [$eve, 404], [$this->user('Bea'), 404]] as [$user, $status]) {
            try {
                $this->manager()->archive($user, $channel, true, ChatChannelOrigin::Web);
                self::fail('allowed');
            } catch (ChatChannelActionException $refused) {
                self::assertSame($status, $refused->status);
            }
        }
    }

    public function testArchiveMakesTheChannelReadOnlyAndAModeratorIsNeverNamed(): void
    {
        $ana     = $this->user('Ana');
        $mod     = $this->user('Mod Max');
        $channel = $this->createChannel($ana, 'design', ChatChannelVisibility::Private);
        $heard   = $this->record(ChatChannelChangedEvent::class);

        $this->manager()->archive($mod, $channel, true, ChatChannelOrigin::Web);
        self::assertTrue($channel->isArchived());
        self::assertTrue($channel->isArchivedByModerator());
        self::assertFalse($this->get(ChatAccess::class)->canWriteChannel($ana, $channel->getKey()));
        self::assertSame(ChatChannelCapacity::Moderator, $heard->events[0]->actorCapacity);
        self::assertNotNull($heard->events[0]->actorRef);
        $lines = $this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $channel->getConversation()], ['id' => 'ASC']);
        self::assertSame('A moderator archived the channel', $this->get(ChatPresenter::class)->botText($lines[1]));
        // A moderator who is not a member of a private channel never reads it.
        self::assertFalse($this->get(ChatAccess::class)->canView($channel->getConversation(), $mod));
        self::assertFalse($this->get(ChatVoter::class)->decide(ChatVoter::MODERATE, $channel->getConversation(), $mod));

        $this->manager()->archive($ana, $channel, false, ChatChannelOrigin::Web);
        self::assertFalse($channel->isArchived());
        // Archiving again changes nothing.
        $this->manager()->archive($ana, $channel, false, ChatChannelOrigin::Web);
        self::assertCount(2, $heard->events);
    }

    public function testTheLastAdminCannotLeaveWhileOthersRemainAndAGroupMemberIsToldToClose(): void
    {
        $ana                                                = $this->user('Ana');
        $luis                                               = $this->user('Luis');
        $bea                                                = $this->user('Bea');
        $this->groupSource()->members["user_group\ndesign"] = ['Bea'];
        $channel                                            = $this->createChannel($ana, 'design', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member, $bea->getChatPublicId() => ChatChannelRole::Member], [new ChatGroupRef('user_group', 'design')]);

        try {
            $this->manager()->leave($ana, $channel, ChatChannelOrigin::Web);
            self::fail('last admin left');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('last_admin', $refused->error);
        }
        try {
            $this->manager()->leave($bea, $channel, ChatChannelOrigin::Web);
            self::fail('left through a group');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('leave_through_group', $refused->error);
            self::assertSame(['group' => ['type' => 'user_group', 'id' => 'design']], $refused->details);
        }
        $this->manager()->leave($luis, $channel, ChatChannelOrigin::Web);
        self::assertFalse($this->get(ChatAccess::class)->canView($channel->getConversation(), $luis));
    }

    public function testMembersAreAddedRemovedPromotedAndDemoted(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $bea     = $this->user('Bea');
        $channel = $this->createChannel($ana, 'design');

        $result = $this->manager()->addRules($ana, $channel, [$luis->getChatPublicId() => ChatChannelRole::Member, $ana->getChatPublicId() => ChatChannelRole::Admin], [new ChatGroupRef('user_group', 'design')], ChatChannelOrigin::Web);
        self::assertCount(2, $result['added']);
        self::assertCount(1, $result['unchanged']);
        $luisRule = $result['added'][0];

        $this->manager()->setRole($ana, $channel, $luisRule->getUuid(), ChatChannelRole::Admin, ChatChannelOrigin::Web);
        self::assertTrue($luisRule->isAdmin());
        try {
            $this->manager()->setRole($ana, $channel, $result['added'][1]->getUuid(), ChatChannelRole::Admin, ChatChannelOrigin::Web);
            self::fail('promoted a group');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('not_a_person', $refused->error);
        }
        // Ana steps down: Luis is still an admin.
        $own = $this->get(ChatChannelRuleRepository::class)->personRule($channel, $ana);
        self::assertInstanceOf(ChatChannelRule::class, $own);
        $this->manager()->setRole($ana, $channel, $own->getUuid(), ChatChannelRole::Member, ChatChannelOrigin::Web);
        // Luis may not demote himself now (last admin), a moderator may.
        try {
            $this->manager()->setRole($luis, $channel, $luisRule->getUuid(), ChatChannelRole::Member, ChatChannelOrigin::Web);
            self::fail('last admin demoted');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('last_admin', $refused->error);
        }
        $this->manager()->removeRule($this->user('Mod Max'), $channel, $luisRule->getUuid(), ChatChannelOrigin::Web);
        self::assertFalse($this->get(ChatAccess::class)->canView($channel->getConversation(), $luis));
        try {
            $this->manager()->addRules($ana, $channel, [$bea->getChatPublicId() => ChatChannelRole::Member], [], ChatChannelOrigin::Web);
            self::fail('a member added people');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('manage_forbidden', $refused->error);
        }
    }

    public function testUnknownMembersAndGroupsRefuseTheWholeRequest(): void
    {
        $ana = $this->user('Ana');
        $eve = $this->user('Stranger Eve');
        try {
            $this->createChannel($ana, 'design', ChatChannelVisibility::Public, [$eve->getChatPublicId() => ChatChannelRole::Member, 'nobody' => ChatChannelRole::Member]);
            self::fail('accepted');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('unknown_member', $refused->error);
            self::assertSame(['members' => [$eve->getChatPublicId(), 'nobody']], $refused->details);
        }
        try {
            $this->createChannel($ana, 'design', ChatChannelVisibility::Public, [], [new ChatGroupRef('project', 'atlas')]);
            self::fail('accepted');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('member_not_allowed', $refused->error);
        }
        self::assertSame(0, $this->em->getRepository(ChatChannel::class)->count([]));
    }

    public function testAVetoOfTheOpeningEventRefusesTheCreate(): void
    {
        $this->get(EventDispatcherInterface::class)->addListener(ChatChannelOpeningEvent::class, static fn (ChatChannelOpeningEvent $event) => $event->deny('No'));
        $this->expectExceptionObject(new ChatChannelActionException('create_forbidden', 403));
        $this->createChannel($this->user('Ana'), 'design');
    }
}
