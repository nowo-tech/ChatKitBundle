<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Closure;
use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Enum\ChatChannelKind;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use Symfony\Component\Uid\Uuid;

use function array_map;
use function array_values;
use function count;
use function sort;

/**
 * 2.47: an imported direct conversation is private and locked — its members may only leave; nobody else learns it
 * exists (every answer to a non-member, moderators included, is the one of an unknown channel); the import never adds
 * people to it after the run that created it, never imports into it, and never brings a discarded one back.
 */
final class ChatImportedDirectLockTest extends ImportTestCase
{
    private const string KEY = 'other_chat:T1:D1';

    public function testItIsPrivateWithPlainMembersAndItsKindIsPublic(): void
    {
        [$ana, $bob] = [$this->user('Ana'), $this->user('Bob')];
        $run         = $this->begin($ana);
        $view        = $this->importer()->upsertChannel($run, self::input([$ana, $bob]));
        self::assertSame('imported_direct', $view->kind);
        $this->importer()->sealChannel($run, $view->channelKey);
        $row = $this->row($view->channelKey);

        self::assertTrue($row->isImportedDirect());
        self::assertSame(ChatChannelKind::ImportedDirect, $row->getKind());
        self::assertTrue($row->isPrivate(), 'the source asked public: a direct conversation is private');
        self::assertSame(['member', 'member'], array_map(static fn (ChatChannelRule $rule): string => $rule->getRole()->value, $this->get(ChatChannelRuleRepository::class)->rulesOf($row)));

        $facade = $this->get(ChatChannelsInterface::class);
        $shown  = $facade->get($ana, $row->getUuid());
        self::assertSame('imported_direct', $shown['kind']);
        self::assertSame(['manage' => false, 'archive' => false, 'leave' => true, 'addMembers' => false, 'makePublic' => false, 'delete' => false], $shown['permissions']);
        self::assertSame('imported_direct', $facade->channelRefsFor($ana)[0]->kind);
        self::assertSame('imported_direct', $facade->channelRefsFor($ana)[0]->toArray()['kind']);
        self::assertSame(['imported_direct'], array_map(static fn (array $channel): string => $channel['kind'], $facade->channelsOf(self::SCOPE)));
        self::assertSame('imported_direct', $this->importer()->status($run)->channels[0]->kind);
    }

    public function testItsMembersMayOnlyLeave(): void
    {
        [$ana, $bob, $eve] = [$this->user('Ana'), $this->user('Bob'), $this->user('Eve')];
        $row               = $this->direct([$ana, $bob]);
        $uuid              = $row->getUuid();
        $bobRule           = $this->ruleOf($row, $bob);
        $facade            = $this->get(ChatChannelsInterface::class);
        $denied            = $this->record(ChatChannelDeniedEvent::class);

        $calls = [
            'rename'      => static fn (): mixed => $facade->update($ana, $uuid, 'renamed'),
            'describe'    => static fn (): mixed => $facade->update($ana, $uuid, null, 'a topic'),
            'make public' => static fn (): mixed => $facade->update($ana, $uuid, null, false, ChatChannelVisibility::Public),
            'archive'     => static fn (): mixed => $facade->archive($ana, $uuid),
            'add'         => static fn (): mixed => $facade->addRules($ana, $uuid, [$eve->getChatPublicId() => ChatChannelRole::Member], []),
            'add self'    => static fn (): mixed => $facade->addRules($ana, $uuid, [$ana->getChatPublicId() => ChatChannelRole::Admin], []),
            'remove'      => static function () use ($facade, $ana, $uuid, $bobRule): null {
                $facade->removeRule($ana, $uuid, $bobRule->getUuid());

                return null;
            },
            'promote'     => static fn (): mixed => $facade->setRole($ana, $uuid, $bobRule->getUuid(), ChatChannelRole::Admin),
            'join'        => static fn (): mixed => $facade->join($ana, $uuid),
            'join by key' => static fn (): mixed => $facade->join($ana, $row->getKey()),
            'delete'      => static fn (): mixed => $facade->deleteChannel($ana, $uuid, $row->getName()),
        ];
        foreach ($calls as $what => $call) {
            self::assertSame(['imported_direct_locked', 409], self::refusal($call), $what);
        }
        self::assertCount(count($calls), $denied->events);
        self::assertSame(['imported_direct_locked'], array_values(array_unique(array_map(static fn (ChatChannelDeniedEvent $event): string => $event->error, $denied->events))));
        self::assertCount(2, $this->get(ChatChannelRuleRepository::class)->rulesOf($row), 'nothing changed');

        // Leaving is the one change (no "last admin" duty: nobody manages it); the last member may leave too.
        $facade->leave($ana, $uuid, ChatChannelOrigin::Web);
        $facade->leave($bob, $uuid, ChatChannelOrigin::Web);
        $this->em->clear();
        self::assertSame([], $this->get(ChatChannelRuleRepository::class)->rulesOf($this->row($row->getKey())));
    }

    public function testAModeratorWhoIsAMemberIsLockedToo(): void
    {
        [$ana, $mod, $eve] = [$this->user('Ana'), $this->user('Mod Mia'), $this->user('Eve')];
        $row               = $this->direct([$ana, $mod]);
        $facade            = $this->get(ChatChannelsInterface::class);

        self::assertSame(['imported_direct_locked', 409], self::refusal(static fn (): mixed => $facade->addRules($mod, $row->getUuid(), [$eve->getChatPublicId() => ChatChannelRole::Member], [])));
        self::assertSame(['imported_direct_locked', 409], self::refusal(static fn (): mixed => $facade->update($mod, $row->getUuid(), null, false, ChatChannelVisibility::Public)));
        self::assertSame(['imported_direct_locked', 409], self::refusal(static fn (): mixed => $facade->archive($mod, $row->getUuid())));
    }

    public function testANonMemberModeratorOrOutsiderLearnsNothing(): void
    {
        [$ana, $bob, $mod, $eve] = [$this->user('Ana'), $this->user('Bob'), $this->user('Mod Mia'), $this->user('Eve')];
        $row                     = $this->direct([$ana, $bob]);
        $bobRule                 = $this->ruleOf($row, $bob);
        $facade                  = $this->get(ChatChannelsInterface::class);
        $unknown                 = Uuid::v7()->toRfc4122();
        $voter                   = $this->get(ChatChannelVoter::class);
        $history                 = $this->get(ChatChannelHistoryInterface::class);

        foreach ([$mod, $eve] as $stranger) {
            foreach ([ChatChannelVoter::SEE, ChatChannelVoter::JOIN, ChatChannelVoter::MANAGE, ChatChannelVoter::ARCHIVE, ChatChannelVoter::DELETE, ChatChannelVoter::LEAVE] as $attribute) {
                self::assertFalse($voter->decide($attribute, $row, $stranger), $attribute);
            }
            $denied = $this->record(ChatChannelDeniedEvent::class);
            foreach ([
                'get'      => static fn (string $uuid): mixed => $facade->get($stranger, $uuid),
                'members'  => static fn (string $uuid): mixed => $facade->rules($stranger, $uuid),
                'rename'   => static fn (string $uuid): mixed => $facade->update($stranger, $uuid, 'renamed'),
                'public'   => static fn (string $uuid): mixed => $facade->update($stranger, $uuid, null, false, ChatChannelVisibility::Public),
                'archive'  => static fn (string $uuid): mixed => $facade->archive($stranger, $uuid),
                'add self' => static fn (string $uuid): mixed => $facade->addRules($stranger, $uuid, [$stranger->getChatPublicId() => ChatChannelRole::Admin], []),
                'remove'   => static function (string $uuid) use ($facade, $stranger, $bobRule): null {
                    $facade->removeRule($stranger, $uuid, $bobRule->getUuid());

                    return null;
                },
                'promote' => static fn (string $uuid): mixed => $facade->setRole($stranger, $uuid, $bobRule->getUuid(), ChatChannelRole::Admin),
                'join'    => static fn (string $uuid): mixed => $facade->join($stranger, $uuid),
                'leave'   => static function (string $uuid) use ($facade, $stranger): null {
                    $facade->leave($stranger, $uuid);

                    return null;
                },
                'delete'    => static fn (string $uuid): mixed => $facade->deleteChannel($stranger, $uuid, $row->getName()),
                'snapshots' => static fn (string $uuid): mixed => $history->historySnapshots($stranger, $uuid),
            ] as $what => $call) {
                // The same answer as a channel that does not exist: no oracle.
                self::assertSame(self::refusal(static fn (): mixed => $call($unknown)), self::refusal(static fn (): mixed => $call($row->getUuid())), $what);
                self::assertSame(['not_found', 404], self::refusal(static fn (): mixed => $call($row->getUuid())), $what);
            }
            self::assertSame([], $denied->events, 'a refusal audited only for this channel would tell it exists');
            self::assertSame([], $facade->channelsFor($stranger));
            self::assertSame([], $facade->explore($stranger)['channels']);
            self::assertFalse($this->get(ChatAccess::class)->canView($row->getConversation(), $stranger));
        }
        // Its name holds no name: a channel of the same name is no clash, so nothing tells it exists.
        self::assertStringStartsWith(ChatChannel::DIRECT_NAME_KEY_PREFIX, $row->getNameKey());
        $same = $this->manager()->create($mod, new ChatChannelDraft($row->getName(), null, ChatChannelVisibility::Private), ChatChannelOrigin::Web)[0];
        self::assertSame($row->getName(), $same->getName());
        // And a re-import keeps the direct conversation's name as the source says, never suffixed.
        $run  = $this->begin($ana, 'job-names');
        $view = $this->importer()->upsertChannel($run, self::input([$ana, $bob]));
        self::assertSame($row->getName(), $view->name);
        $this->importer()->sealChannel($run, $view->channelKey);
        self::assertStringStartsWith(ChatChannel::DIRECT_NAME_KEY_PREFIX, $this->row($row->getKey())->getNameKey());
        // Renamed in the source: renamed, still holding no name.
        $run  = $this->begin($ana, 'job-rename');
        $view = $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'mpdm-ana--bob--eve', null, ChatChannelVisibility::Private, [new ChatImportMember($ana)], direct: true));
        $this->importer()->sealChannel($run, $view->channelKey);
        $renamed = $this->row($row->getKey());
        self::assertSame(['mpdm-ana--bob--eve', ChatChannel::DIRECT_NAME_KEY_PREFIX . $renamed->getUuid()], [$renamed->getName(), $renamed->getNameKey()]);
    }

    public function testAChannelMarkedWhileTheRequestWaitedIsLockedUnderTheLock(): void
    {
        [$ana, $eve] = [$this->user('Ana'), $this->user('Eve')];
        $channel     = $this->createChannel($ana, 'ops', ChatChannelVisibility::Public);
        $stale       = $this->manager();
        // Another request marks it (the row this request read is still a public channel).
        $this->em->getConnection()->executeStatement("UPDATE nowo_chat_channel SET kind = 'imported_direct', visibility = 'private' WHERE id = ?", [$channel->getId()]);

        self::assertSame(['imported_direct_locked', 409], self::refusal(static fn (): mixed => $stale->addRules($ana, $channel, [$eve->getChatPublicId() => ChatChannelRole::Member], [], ChatChannelOrigin::Web)));

        $other = $this->createChannel($ana, 'ops-2', ChatChannelVisibility::Public);
        $this->em->getConnection()->executeStatement("UPDATE nowo_chat_channel SET kind = 'imported_direct', visibility = 'private' WHERE id = ?", [$other->getId()]);
        // Eve, not a member, may not even see it once read under the lock.
        self::assertSame(['not_found', 404], self::refusal(static fn (): mixed => $stale->join($eve, $other, ChatChannelOrigin::Web)));
    }

    public function testTheImportNeverOpensIt(): void
    {
        [$ana, $bob, $eve] = [$this->user('Ana'), $this->user('Bob'), $this->user('Eve')];
        $row               = $this->direct([$ana, $bob]);

        // Never a target, whoever runs the import (a member, a moderator).
        foreach ([$ana, $this->user('Mod Mia')] as $actor) {
            $run = $this->begin($actor, 'target-' . $actor->getId());
            self::assertSame(ChatImportException::TARGET_FORBIDDEN, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C7', 'x', targetChannelUuid: $row->getUuid(), addMembers: true))));
        }
        self::assertSame(ChatImportException::INVALID_BODY, self::importRefusal(static fn (): mixed => new ChatImportChannel(self::KEY, 'x', targetChannelUuid: $row->getUuid(), direct: true)));

        // A later run never adds anyone (nor changes the visibility), and the key keeps its kind.
        $run  = $this->begin($ana, 'job-2');
        $view = $this->importer()->upsertChannel($run, self::input([$ana, $bob, $eve]));
        self::assertSame(0, $view->count('membersAdded'));
        $this->importer()->sealChannel($run, $view->channelKey);
        self::assertCount(2, $this->get(ChatChannelRuleRepository::class)->rulesOf($this->row($row->getKey())));
        $run = $this->begin($ana, 'job-3');
        self::assertSame(ChatImportException::KIND_CHANGED, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($run, new ChatImportChannel(self::KEY, 'x', members: [new ChatImportMember($eve)]))));

        // A channel imported as a channel never becomes a direct conversation through the import.
        $channel = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'general'));
        $this->importer()->sealChannel($run, $channel->channelKey);
        $run = $this->begin($ana, 'job-4');
        self::assertSame(ChatImportException::KIND_CHANGED, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'general', direct: true))));

        // Hidden: no import; discarded: never again.
        $host = $this->get(ChatImportedDirectChannelsInterface::class);
        $host->hide($row->getUuid());
        self::assertSame(ChatImportException::CHANNEL_HELD, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($run, self::input([$ana]))));
        self::assertTrue($host->discard($row->getUuid())->isDone());
        self::assertSame(ChatImportException::CHANNEL_DISCARDED, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($run, self::input([$ana]))));
        self::assertSame(ChatImportException::CHANNEL_DISCARDED, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($this->importer()->begin(new ChatImportStart(self::SCOPE, 'other_chat', 'job-5', $ana))->uuid, self::input([$ana]))));
    }

    public function testAGroupRuleGrantsNothingOnIt(): void
    {
        [$ana, $bob, $eve] = [$this->user('Ana'), $this->user('Bob'), $this->user('Eve')];
        $row               = $this->direct([$ana, $bob]);
        // A group rule written before 2.47 (or by hand): Eve is in the group.
        $this->groupSource()->members["user_group\ndesign"] = ['Eve', 'Ana'];
        $this->em->persist(ChatChannelRule::group($this->em->find(ChatChannel::class, $row->getId()) ?? self::fail('row'), new ChatGroupRef('user_group', 'design'), null, new DateTimeImmutable()));
        $this->em->flush();
        $this->em->clear();
        $row    = $this->row($row->getKey());
        $facade = $this->get(ChatChannelsInterface::class);
        $owned  = $this->get(ChatOwnedChannels::class);

        self::assertFalse($this->get(ChatChannelVoter::class)->decide(ChatChannelVoter::SEE, $row, $eve));
        self::assertFalse($owned->isMember($eve, $row));
        self::assertNull($owned->membershipOf($eve, $row));
        self::assertSame([], $facade->channelsFor($eve));
        self::assertFalse($facade->canWrite($eve, $row->getUuid()));
        self::assertFalse($this->get(ChatAccess::class)->canView($row->getConversation(), $eve));
        self::assertSame(['not_found', 404], self::refusal(static fn (): mixed => $facade->get($eve, $row->getUuid())));
        self::assertSame(2, $owned->memberCount($row)['count']);
        $members = array_map(static fn ($user): string => $user->getChatDisplayName(), $owned->members($row));
        sort($members);
        self::assertSame(['Ana', 'Bob'], $members);
        // Ana stays a member through her person rule.
        self::assertTrue($owned->membershipOf($ana, $row)?->isPerson());
    }

    public function testADirectImportIntoAnExistingChannelIsRefused(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'ops', ChatChannelVisibility::Private);
        $run     = $this->begin($ana);
        $view    = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C5', 'ops', targetChannelUuid: $channel->getUuid()));
        $this->importer()->sealChannel($run, $view->channelKey);
        $run = $this->begin($ana, 'job-2');

        // The key was imported into a channel people made: it never becomes a direct conversation.
        self::assertSame(ChatImportException::KIND_CHANGED, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C5', 'ops', direct: true))));
        self::assertFalse($this->row($channel->getKey())->isImportedDirect());
    }

    public function testTheWholeConversationPurgeRefusesAChannelChatKitOwns(): void
    {
        [$ana, $bob] = [$this->user('Ana'), $this->user('Bob')];
        $direct      = $this->direct([$ana, $bob]);
        $channel     = $this->createChannel($ana, 'ops');
        $messaging   = $this->get(ChatMessagingInterface::class);

        foreach ([$direct, $channel] as $row) {
            self::assertFalse($messaging->deleteConversation($row->getConversation()->getUuid()));
            self::assertFalse($messaging->purgeChannel($row->getKey()));
            $this->em->clear();
            self::assertInstanceOf(ChatChannel::class, $this->em->getRepository(ChatChannel::class)->find($row->getId()));
        }
    }

    /**
     * @param list<TestUser> $members
     */
    private static function input(array $members): ChatImportChannel
    {
        return new ChatImportChannel(self::KEY, 'mpdm-ana--bob', null, ChatChannelVisibility::Public, array_map(static fn (TestUser $user): ChatImportMember => new ChatImportMember($user, ChatChannelRole::Admin), $members), direct: true);
    }

    /**
     * A sealed imported direct conversation of these people, with one message.
     *
     * @param list<TestUser> $members
     */
    private function direct(array $members): ChatChannel
    {
        $run  = $this->begin($members[0]);
        $view = $this->importer()->upsertChannel($run, self::input($members));
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1.0', $members[0], 'a private word', 1)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);

        return $this->row($view->channelKey);
    }

    private function ruleOf(ChatChannel $row, TestUser $user): ChatChannelRule
    {
        foreach ($this->get(ChatChannelRuleRepository::class)->rulesOf($row) as $rule) {
            if ($rule->getUserReference() === ChatUserReferences::reference($user)) {
                return $rule;
            }
        }
        self::fail('No rule');
    }

    /**
     * @return array{string, int}
     */
    private static function refusal(Closure $call): array
    {
        $refused = self::exception($call);

        return [$refused->error, $refused->status];
    }

    private static function exception(Closure $call): ChatChannelActionException
    {
        try {
            $call();
        } catch (ChatChannelActionException $refused) {
            return $refused;
        }
        self::fail('Expected a refusal');
    }

    private static function importRefusal(Closure $call): string
    {
        try {
            $call();
        } catch (ChatImportException $refused) {
            return $refused->reason;
        }
        self::fail('Expected an import refusal');
    }
}
