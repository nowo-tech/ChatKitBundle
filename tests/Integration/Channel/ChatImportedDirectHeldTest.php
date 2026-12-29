<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Closure;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatImportedEvent;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\ChatImportedDirectChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Push\ChatPushDispatcher;
use Nowo\ChatKitBundle\Push\DeliverChatPushMessage;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_map;
use function array_replace_recursive;
use function array_slice;
use function count;
use function range;
use function str_contains;

/**
 * 2.48: an imported direct conversation created hidden by its import (`held`), the host's list filter, the push that
 * reads access again at delivery, and the members' search of their own imported direct conversations.
 */
final class ChatImportedDirectHeldTest extends ImportTestCase
{
    private const string KEY = 'other_chat:T1:D1';

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(parent::chatKitConfig(), ['profiles' => ['default' => ['push' => true]]]);
    }

    public function testAConversationImportedHiddenIsNeverSeenByAnyone(): void
    {
        [$ana, $bob, $mod]   = [$this->user('Ana'), $this->user('Bob'), $this->user('Mod Mia')];
        $realtime            = $this->get(RecordingRealtime::class);
        $heard               = $this->record(ChatChannelChangedEvent::class);
        $sealed              = $this->record(ChatImportedEvent::class);
        $run                 = $this->begin($ana);
        $realtime->published = [];

        $view = $this->importer()->upsertChannel($run, self::input([$ana, $bob], true));
        self::assertSame([], $realtime->published, 'no hint: nobody ever saw it');
        self::assertSame([['hidden', null, ['reason' => null, 'members' => 2]]], array_map(static fn (ChatChannelChangedEvent $event): array => [$event->change->value, $event->actorRef, $event->details], $heard->events));
        $this->assertSeenByNobody($view->channelUuid, [$ana, $bob, $mod]);

        // The same run goes on (a repeated upsert, messages, the seal): still hidden, one event only.
        $again = $this->importer()->upsertChannel($run, self::input([$ana, $bob], true));
        self::assertSame($view->channelUuid, $again->channelUuid);
        $this->importer()->importMessages($run, self::KEY, [self::text('1.0', $ana, 'a private word', 1)]);
        $this->importer()->sealChannel($run, self::KEY);
        self::assertSame(ChatImportException::CHANNEL_SEALED, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($run, self::input([$ana, $bob], true))), 'its own run after the seal: sealed');
        $this->importer()->finish($run);
        self::assertSame(['hidden'], array_values(array_filter(array_map(static fn (ChatChannelChangedEvent $event): string => $event->change->value, $heard->events), static fn (string $change): bool => $change === 'hidden')));
        self::assertSame([], $realtime->published);
        self::assertSame([true], array_map(static fn (ChatImportedEvent $event): bool => $event->held, $sealed->events));
        self::assertSame([true], self::importedHeld($heard->events));
        $this->assertSeenByNobody($view->channelUuid, [$ana, $bob, $mod]);
        $row = $this->row($view->channelKey);
        self::assertTrue($row->isHeld() && $row->isImportedDirect());

        // A later run is refused while it is hidden; once shown, `held` is ignored.
        $host = $this->get(ChatImportedDirectChannelsInterface::class);
        $next = $this->begin($ana, 'job-2');
        self::assertSame(ChatImportException::CHANNEL_HELD, self::importRefusal(fn (): mixed => $this->importer()->upsertChannel($next, self::input([$ana, $bob], true))));
        self::assertTrue($host->unhide($row->getUuid()));
        $count = count($heard->events);
        $this->importer()->upsertChannel($next, self::input([$ana, $bob], true));
        $this->importer()->sealChannel($next, self::KEY);
        self::assertFalse($this->row($view->channelKey)->isHeld());
        self::assertSame([true, false], array_map(static fn (ChatImportedEvent $event): bool => $event->held, $sealed->events));
        self::assertSame([true, false], self::importedHeld($heard->events));
        self::assertSame([], array_values(array_filter(array_slice($heard->events, $count), static fn (ChatChannelChangedEvent $event): bool => $event->change->value === 'hidden')));
        $this->get(ChatAccess::class)->reset();
        self::assertSame($row->getUuid(), $this->get(ChatChannelsInterface::class)->get($ana, $row->getUuid())['uuid']);
    }

    public function testHeldNeedsDirect(): void
    {
        self::assertSame(ChatImportException::INVALID_BODY, self::importRefusal(static fn (): mixed => new ChatImportChannel(self::KEY, 'x', held: true)));
        self::assertFalse((new ChatImportChannel(self::KEY, 'x', direct: true))->held);
    }

    public function testTheHostListsHiddenOrVisibleOnes(): void
    {
        $ana   = $this->user('Ana');
        $one   = $this->direct('other_chat:T1:D1', [$ana], 'job-1', false);
        $two   = $this->direct('other_chat:T1:D2', [$ana], 'job-2', true);
        $three = $this->direct('other_chat:T1:D3', [$ana], 'job-3', false);
        $host  = $this->get(ChatImportedDirectChannelsInterface::class);
        $uuids = static fn (array $views): array => array_map(static fn (ChatImportedDirectChannelView $view): string => $view->uuid, $views);

        self::assertSame([$one, $two, $three], $uuids($host->list(self::SCOPE)));
        self::assertSame([$two], $uuids($host->list(self::SCOPE, null, 100, true)));
        self::assertSame([$one, $three], $uuids($host->list(self::SCOPE, null, 100, false)));
        // The cursor works the same with the filter.
        self::assertSame([$one], $uuids($host->list(self::SCOPE, null, 1, false)));
        self::assertSame([$three], $uuids($host->list(self::SCOPE, $one, 1, false)));
        self::assertSame([], $uuids($host->list(self::SCOPE, $two, 100, true)));
        $host->hide($three);
        self::assertSame([$two, $three], $uuids($host->list(self::SCOPE, null, 100, true)));
    }

    public function testAPushQueuedBeforeAHideOrARemovalIsDropped(): void
    {
        [$ana, $bob] = [$this->user('Ana'), $this->enablePush($this->user('Bob'))];
        $uuid        = $this->direct(self::KEY, [$ana, $bob]);
        $row         = $this->em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $uuid]) ?? self::fail('row');
        $chat        = $this->get(ChatService::class);
        $chat->participant($row->getConversation(), $bob);
        $this->em->flush();
        $message  = $this->em->getRepository(ChatMessage::class)->findOneBy(['conversation' => $row->getConversation()]) ?? self::fail('message');
        $sender   = $this->get(RecordingPushSender::class);
        $dispatch = $this->get(ChatPushDispatcher::class);
        $access   = $this->get(ChatAccess::class);
        $deliver  = static function () use ($sender, $dispatch, $access, &$message, $bob): array {
            $sender->sent = [];
            $access->reset();
            $dispatch(new DeliverChatPushMessage((int) $message->getId(), [(int) $bob->getId()]));

            return self::recipients($sender);
        };

        self::assertSame([$bob->getChatPublicId()], $deliver(), 'visible: delivered');
        $this->get(ChatImportedDirectChannelsInterface::class)->hide($uuid);
        self::assertSame([], $deliver(), 'hidden after it was queued: dropped');

        // A channel member removed after the push was queued.
        $channel = $this->createChannel($ana, 'ops', ChatChannelVisibility::Private, [$bob->getChatPublicId() => ChatChannelRole::Member]);
        $sent    = $chat->send($ana, $channel->getConversation(), 'for the team');
        $chat->participant($channel->getConversation(), $bob);
        $this->em->flush();
        $message = $sent;
        self::assertSame([$bob->getChatPublicId()], $deliver());
        $rule = array_values(array_filter($this->get(ChatChannelRuleRepository::class)->rulesOf($channel), static fn (ChatChannelRule $rule): bool => $rule->getRole() === ChatChannelRole::Member))[0];
        $this->manager()->removeRule($ana, $channel, $rule->getUuid(), ChatChannelOrigin::Web);
        self::assertSame([], $deliver(), 'removed after it was queued: dropped');
    }

    public function testTheDeliveryReadsAChannelsMembersOnceWhateverTheirNumber(): void
    {
        $ana     = $this->user('Ana');
        $counter = $this->get(QueryCounter::class);
        $sender  = $this->get(RecordingPushSender::class);
        $chat    = $this->get(ChatService::class);
        $reads   = [];
        foreach ([10, 40] as $size) {
            $people = [];
            foreach (range(1, $size) as $i) {
                $people[] = $this->enablePush($this->user('P' . $size . '-' . $i));
            }
            $channel = $this->createChannel($ana, 'team-' . $size, ChatChannelVisibility::Private, array_fill_keys(array_map(static fn (TestUser $user): string => $user->getChatPublicId(), $people), ChatChannelRole::Member));
            $message = $chat->send($ana, $channel->getConversation(), 'hello');
            foreach ($people as $person) {
                $chat->participant($channel->getConversation(), $person);
            }
            $this->em->flush();
            $ids = array_map(static fn (TestUser $user): int => (int) $user->getId(), $people);
            $this->em->clear();
            $this->get(ChatAccess::class)->reset();
            $sender->sent = [];
            $counter->clear();
            $this->get(ChatPushDispatcher::class)(new DeliverChatPushMessage((int) $message->getId(), $ids));
            self::assertCount($size, self::recipients($sender), 'every member is told');
            $reads[$size] = count(array_filter($counter->queries(), static fn (string $sql): bool => str_contains($sql, 'nowo_chat_channel_rule')));
        }

        self::assertGreaterThan(0, $reads[10]);
        self::assertSame($reads[10], $reads[40], 'the rules are read the same number of times for 10 and 40 members');
    }

    public function testMembersFindTheirOwnImportedDirectConversationByName(): void
    {
        [$ana, $bob, $eve, $mod] = [$this->user('Ana'), $this->user('Bob'), $this->user('Eve'), $this->user('Mod Mia')];
        $uuid                    = $this->direct(self::KEY, [$ana, $bob]);
        $facade                  = $this->get(ChatChannelsInterface::class);
        $found                   = static fn (TestUser $user, string $query): array => array_map(static fn (array $row): mixed => $row['uuid'], $facade->explore($user, $query)['channels']);

        self::assertSame([$uuid], $found($ana, 'mpdm-ana'));
        self::assertSame([$uuid], $found($bob, 'ANA--BOB'));
        self::assertSame([], $found($ana, 'nothing-like-it'));
        foreach ([$eve, $mod] as $stranger) {
            // The same answer as a name nothing has: no oracle.
            self::assertSame($facade->explore($stranger, 'zz-unknown-zz'), $facade->explore($stranger, 'mpdm-ana'));
            self::assertSame([], $found($stranger, 'mpdm-ana'));
        }
        $this->get(ChatImportedDirectChannelsInterface::class)->hide($uuid);
        $this->get(ChatAccess::class)->reset();
        self::assertSame([], $found($ana, 'mpdm-ana'), 'hidden: found by nobody');
    }

    /**
     * @param list<TestUser> $users
     */
    private function assertSeenByNobody(string $uuid, array $users): void
    {
        $facade = $this->get(ChatChannelsInterface::class);
        $access = $this->get(ChatAccess::class);
        $row    = $this->em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $uuid]) ?? self::fail('row');
        foreach ($users as $user) {
            $access->reset();
            self::assertSame([], $facade->channelsFor($user));
            self::assertSame([], $facade->channelRefsFor($user));
            self::assertFalse($access->canView($row->getConversation(), $user));
            self::assertSame('not_found', self::refusal(static fn (): mixed => $facade->get($user, $uuid)));
            self::assertSame([], $facade->explore($user, 'mpdm')['channels']);
        }
        self::assertSame([], $facade->channelsOf(self::SCOPE));
    }

    /**
     * @param list<TestUser> $members
     */
    private static function input(array $members, bool $held = false, string $key = self::KEY): ChatImportChannel
    {
        return new ChatImportChannel($key, 'mpdm-ana--bob', null, ChatChannelVisibility::Private, array_map(static fn (TestUser $user): ChatImportMember => new ChatImportMember($user), $members), direct: true, held: $held);
    }

    /**
     * A sealed imported direct conversation with one message; its uuid.
     *
     * @param list<TestUser> $members
     */
    private function direct(string $key, array $members, string $runKey = 'job-1', bool $held = false): string
    {
        $run  = $this->begin($members[0], $runKey);
        $view = $this->importer()->upsertChannel($run, self::input($members, $held, $key));
        $this->importer()->importMessages($run, $key, [self::text('1.0', $members[0], 'a private word', 1)]);
        $this->importer()->sealChannel($run, $key);
        $this->importer()->finish($run);

        return $view->channelUuid;
    }

    /**
     * @param list<ChatChannelChangedEvent> $events
     *
     * @return list<mixed> The `held` detail of the `imported` events
     */
    private static function importedHeld(array $events): array
    {
        return array_values(array_map(static fn (ChatChannelChangedEvent $event): mixed => $event->details['held'] ?? null, array_filter($events, static fn (ChatChannelChangedEvent $event): bool => $event->change->value === 'imported')));
    }

    /**
     * @return list<string> The public ids the sender pushed to
     */
    private static function recipients(RecordingPushSender $sender): array
    {
        return array_keys($sender->sent);
    }

    private function enablePush(TestUser $user): TestUser
    {
        $settings = $this->em->getRepository(ChatUserSettings::class)->forUser($user);
        $settings->setPushEnabled(true);
        $this->em->persist($settings);
        $this->em->flush();

        return $user;
    }

    private static function refusal(Closure $call): string
    {
        try {
            $call();
        } catch (ChatChannelActionException $refused) {
            return $refused->error;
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
