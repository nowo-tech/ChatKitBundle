<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Closure;
use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Channel\ChatImportedDirectChannels;
use Nowo\ChatKitBundle\Channel\ChatImportedDirectException;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatConversationDeletedEvent;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatImportedDirectDiscardResult;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatImportChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Symfony\Component\Uid\Uuid;

use function array_fill;
use function array_map;
use function sort;
use function str_repeat;

/**
 * 2.47: ChatImportedDirectChannelsInterface — the host hides an imported direct conversation from everyone, shows it
 * again and discards it for good (idempotent, resumable, audited), and marks the ones imported before 2.47.
 */
final class ChatImportedDirectChannelsTest extends ImportTestCase
{
    public function testHideAndUnhideAreIdempotentAndAudited(): void
    {
        [$ana, $bob]         = [$this->user('Ana'), $this->user('Bob')];
        $row                 = $this->direct('other_chat:T1:D1', [$ana, $bob]);
        $host                = $this->host();
        $facade              = $this->get(ChatChannelsInterface::class);
        $realtime            = $this->get(RecordingRealtime::class);
        $heard               = $this->record(ChatChannelChangedEvent::class);
        $realtime->published = [];

        self::assertTrue($host->hide($row->getUuid(), 'operator-7', 'consent_pending'));
        self::assertFalse($host->hide($row->getUuid()), 'hidden already: nothing changes');
        self::assertSame(['channel_deleted', 'list'], $realtime->types());
        self::assertCount(1, $heard->events);
        $event = $heard->events[0];
        self::assertSame(['hidden', 'operator-7', ChatChannelCapacity::System, ChatChannelOrigin::System, ['reason' => 'consent_pending', 'members' => 2]], [$event->change->value, $event->actorRef, $event->actorCapacity, $event->origin, $event->details]);

        // Gone for its members too, everywhere.
        $access = $this->get(ChatAccess::class);
        foreach ([$ana, $bob] as $member) {
            $access->reset();
            self::assertSame([], $facade->channelsFor($member));
            self::assertSame([], $facade->channelRefsFor($member));
            self::assertFalse($access->canView($row->getConversation(), $member));
            self::assertSame('not_found', self::refusal(static fn (): mixed => $facade->get($member, $row->getUuid())));
        }
        self::assertSame([], $facade->channelsOf(self::SCOPE));
        try {
            $this->get(ChatService::class)->send($ana, $row->getConversation(), 'still there?');
            self::fail('a message went into a hidden conversation');
        } catch (ChatNotFoundException) {
        }
        $view = $host->get($row->getUuid()) ?? self::fail('the host sees it');
        self::assertTrue($view->held);
        self::assertInstanceOf(DateTimeImmutable::class, $view->heldAt);
        self::assertFalse($view->discarding);
        self::assertSame('other_chat:T1:D1', $view->externalKey);
        $expected = [(string) ChatUserReferences::reference($ana), (string) ChatUserReferences::reference($bob)];
        sort($expected);
        self::assertSame($expected, $view->memberRefs);

        $realtime->published = [];
        self::assertTrue($host->unhide($row->getUuid(), null, 'consent_given'));
        self::assertFalse($host->unhide($row->getUuid()));
        self::assertSame(['list'], $realtime->types());
        self::assertSame(['hidden', 'unhidden'], array_map(static fn (ChatChannelChangedEvent $event): string => $event->change->value, $heard->events));
        $events = $heard->events;
        self::assertNull(end($events)->actorRef);
        $access->reset();
        self::assertSame($row->getUuid(), $facade->get($ana, $row->getUuid())['uuid']);
        $shownAgain = $host->get($row->getUuid());
        self::assertFalse($shownAgain->held);
    }

    public function testOnlyAnImportedDirectConversationIsTouched(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'ops', ChatChannelVisibility::Private);
        $host    = $this->host();
        $unknown = Uuid::v7()->toRfc4122();

        foreach ([$channel->getUuid(), $unknown] as $uuid) {
            self::assertSame('not_found', self::hostRefusal(static fn (): mixed => $host->hide($uuid)));
            self::assertSame('not_found', self::hostRefusal(static fn (): mixed => $host->unhide($uuid)));
            self::assertNull($host->get($uuid));
        }
        self::assertSame('not_found', self::hostRefusal(static fn (): mixed => $host->discard($channel->getUuid())));
        self::assertSame(ChatImportedDirectDiscardResult::GONE, $host->discard($unknown)->state);
        self::assertTrue($host->discard($unknown)->isDone());
        self::assertSame('not_found', self::hostRefusal(static fn (): mixed => $host->list(self::SCOPE, $channel->getUuid())));
        self::assertSame('not_found', self::hostRefusal(static fn (): mixed => $host->list(self::SCOPE, $unknown)));

        $row = $this->direct('other_chat:T1:D1', [$ana]);
        foreach ([[null, 'Consent'], [null, str_repeat('a', 41)], [null, ''], ['', null], [str_repeat('x', 192), null], ["op\u{202E}", null]] as [$operator, $reason]) {
            self::assertSame('invalid_argument', self::hostRefusal(static fn (): mixed => $host->hide($row->getUuid(), $operator, $reason)));
            self::assertSame('invalid_argument', self::hostRefusal(static fn (): mixed => $host->discard($row->getUuid(), $operator, $reason)));
        }
        self::assertSame('invalid_argument', self::hostRefusal(static fn (): mixed => $host->markImportedDirect(self::SCOPE, array_fill(0, ChatImportedDirectChannelsInterface::MARK_MAX + 1, 'other_chat:T1:D1'))));
    }

    public function testAConversationAnImportIsWritingIsBusy(): void
    {
        $ana  = $this->user('Ana');
        $row  = $this->direct('other_chat:T1:D1', [$ana]);
        $host = $this->host();
        $run  = $this->begin($ana, 'job-2');
        $this->importer()->upsertChannel($run, self::input('other_chat:T1:D1', [$ana]));

        self::assertSame('channel_busy', self::hostRefusal(static fn (): mixed => $host->hide($row->getUuid())));
        self::assertSame('channel_busy', self::hostRefusal(static fn (): mixed => $host->discard($row->getUuid())));
        $this->importer()->sealChannel($run, 'other_chat:T1:D1');
        self::assertTrue($host->hide($row->getUuid()));
    }

    public function testADiscardIsResumableIdempotentAndAudited(): void
    {
        [$ana, $bob]         = [$this->user('Ana'), $this->user('Bob')];
        $row                 = $this->direct('other_chat:T1:D1', [$ana, $bob]);
        $uuid                = $row->getUuid();
        $id                  = (int) $row->getId();
        $host                = $this->host();
        $changes             = $this->record(ChatChannelChangedEvent::class);
        $deleted             = $this->record(ChatConversationDeletedEvent::class);
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];

        $first = $host->discard($uuid, 'operator-7', 'consent_refused', 1);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, 2], [$first->state, $first->messages]);
        self::assertFalse($first->isDone());
        self::assertSame(['channel_deleted', 'list'], $realtime->types());
        self::assertSame(['discarded'], array_map(static fn (ChatChannelChangedEvent $event): string => $event->change->value, $changes->events));
        self::assertSame(['reason' => 'consent_refused', 'messages' => 2, 'members' => 2, 'attachments' => 0], $changes->events[0]->details);
        self::assertSame('operator-7', $changes->events[0]->actorRef);

        // Out of everyone's sight at once, never restorable, its key a tombstone; the host still sees it going.
        $this->em->clear();
        $trashed = $this->em->find(ChatChannel::class, $id) ?? self::fail('still there');
        self::assertTrue($trashed->isDeleted() && $trashed->isPurging());
        self::assertSame('not_found', self::refusal(fn (): mixed => $this->get(ChatChannelsInterface::class)->restoreChannel($ana, $uuid)));
        self::assertSame('not_found', self::hostRefusal(static fn (): mixed => $host->hide($uuid)));
        self::assertTrue(($host->get($uuid) ?? self::fail('listed'))->discarding);
        self::assertSame([$uuid], array_map(static fn ($view): string => $view->uuid, $host->list(self::SCOPE)));
        self::assertTrue($this->get(ChatImportRefRepository::class)->isGone(self::SCOPE, 'other_chat:T1:D1'));
        self::assertFalse($this->get(ChatImportRefRepository::class)->isGone(self::SCOPE, 'other_chat:T1:D2'));

        $second = $host->discard($uuid, 'operator-7', 'consent_refused', 1);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDED, 0], [$second->state, $second->messages]);
        self::assertTrue($second->isDone());
        self::assertSame(['discarded', 'purged'], array_map(static fn (ChatChannelChangedEvent $event): string => $event->change->value, $changes->events), 'one discard event, whatever the calls');
        self::assertCount(1, $deleted->events);
        self::assertSame(ChatImportedDirectDiscardResult::GONE, $host->discard($uuid)->state);
        self::assertNull($host->get($uuid));

        $this->em->clear();
        self::assertNull($this->em->find(ChatChannel::class, $id));
        self::assertSame(0, $this->em->getRepository(ChatChannelRule::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatMessage::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatConversation::class)->count([]));
        self::assertSame([ChatImportRef::CHANNEL_GONE], array_map(static fn (ChatImportRef $ref): string => $ref->getKind(), $this->em->getRepository(ChatImportRef::class)->findBy(['externalId' => 'other_chat:T1:D1'])));
    }

    public function testADiscardWithShadowRowsAndAHiddenOneAndTheTrashPurgeFinishesIt(): void
    {
        $ana  = $this->user('Ana');
        $row  = $this->direct('other_chat:T1:D1', [$ana]);
        $host = $this->host();
        $host->hide($row->getUuid());
        // A history snapshot left from before 2.47 (an import never targets an imported direct conversation now).
        $now          = new DateTimeImmutable();
        $conversation = ChatConversation::channel('chatkit:' . Uuid::v7()->toRfc4122(), $now);
        $this->em->persist($conversation);
        $snapshot = ChatChannel::snapshot($row, $conversation, $now);
        $this->em->persist($snapshot);
        $this->em->flush();
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];

        // The shadow row takes the one unit: the channel waits for the next call.
        self::assertSame(ChatImportedDirectDiscardResult::DISCARDING, $host->discard($row->getUuid(), maxBatches: 1)->state);
        self::assertSame([], $realtime->published, 'hidden already: nobody to tell');
        $this->em->clear();
        self::assertNull($this->em->find(ChatChannel::class, $snapshot->getId()));
        // The trash purge finishes a discard that began, whatever `channels.trash_days` says.
        $this->get(ChatChannelTrash::class)->purge();
        $this->em->clear();
        self::assertNull($this->em->find(ChatChannel::class, $row->getId()));
    }

    public function testADiscardBegunByAConcurrentCallIsNotBegunTwice(): void
    {
        $ana     = $this->user('Ana');
        $row     = $this->direct('other_chat:T1:D1', [$ana]);
        $host    = $this->host();
        $changes = $this->record(ChatChannelChangedEvent::class);
        // Another call began it after this one read the row.
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ?, purge_started_at = ? WHERE id = ?', ['2024-01-01 00:00:00', '2024-01-01 00:00:00', $row->getId()]);

        self::assertSame(ChatImportedDirectDiscardResult::DISCARDED, $host->discard($row->getUuid())->state);
        self::assertSame(['purged'], array_map(static fn (ChatChannelChangedEvent $event): string => $event->change->value, $changes->events));
    }

    public function testMarkSkipsChannelsItMayNotLock(): void
    {
        [$ana, $eve] = [$this->user('Ana'), $this->user('Eve')];
        $host        = $this->host();

        // Only imported into: a channel people made.
        $native = $this->createChannel($ana, 'ops', ChatChannelVisibility::Private);
        $run    = $this->begin($ana, 'job-target');
        $target = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C5', 'ops', targetChannelUuid: $native->getUuid()));
        $this->importer()->sealChannel($run, $target->channelKey);
        // A group rule (a group could widen it).
        $run   = $this->begin($ana, 'job-group');
        $group = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:G1', 'mpdm-group', null, ChatChannelVisibility::Private, [new ChatImportMember($ana)]));
        $this->importer()->sealChannel($run, $group->channelKey);
        $this->em->persist(ChatChannelRule::group($this->row($group->channelKey), new ChatGroupRef('user_group', 'design'), null, new DateTimeImmutable()));
        $this->em->flush();
        // An import writing it now.
        $run  = $this->begin($ana, 'job-open');
        $open = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:G2', 'mpdm-open', null, ChatChannelVisibility::Private, [new ChatImportMember($ana)]));

        self::assertSame(0, $host->markImportedDirect(self::SCOPE, ['other_chat:T1:C5', 'other_chat:T1:G1', 'other_chat:T1:G2']));
        foreach ([$native->getKey(), $group->channelKey, $open->channelKey] as $key) {
            self::assertFalse($this->row($key)->isImportedDirect(), $key);
        }

        // Once sealed it is marked, and its name stops holding a name.
        $this->importer()->sealChannel($run, $open->channelKey);
        self::assertSame(1, $host->markImportedDirect(self::SCOPE, ['other_chat:T1:G2']));
        $marked = $this->row($open->channelKey);
        self::assertSame(ChatChannel::DIRECT_NAME_KEY_PREFIX . $marked->getUuid(), $marked->getNameKey());
        self::assertSame('mpdm-open', $this->createChannel($eve, 'mpdm-open', ChatChannelVisibility::Private)->getName());
    }

    public function testTheHostListsAndMarksTheConversationsOfAScope(): void
    {
        [$ana, $bob] = [$this->user('Ana'), $this->user('Bob')];
        $one         = $this->direct('other_chat:T1:D1', [$ana]);
        $two         = $this->direct('other_chat:T1:D2', [$bob], 'job-2');
        $host        = $this->host();

        self::assertSame([$one->getUuid()], array_map(static fn ($view): string => $view->uuid, $host->list(self::SCOPE, null, 1)));
        self::assertSame([$two->getUuid()], array_map(static fn ($view): string => $view->uuid, $host->list(self::SCOPE, $one->getUuid(), 0)));
        self::assertSame([], $host->list('org:other'));

        // A channel imported before 2.47 from a direct conversation (public in the source, everyone could join).
        $run  = $this->begin($ana, 'job-3');
        $view = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:G9', 'mpdm-ana--bob', null, ChatChannelVisibility::Public, [new ChatImportMember($ana), new ChatImportMember($bob)]));
        $this->importer()->sealChannel($run, $view->channelKey);
        $plain   = $this->createChannel($ana, 'ops');
        $changes = $this->record(ChatChannelChangedEvent::class);

        // @phpstan-ignore argument.type (a host passing a value that is not a string: skipped)
        self::assertSame(1, $host->markImportedDirect(self::SCOPE, ['other_chat:T1:G9', 'other_chat:T1:G9', 'other_chat:T1:D1', 'other_chat:T1:none', 'not a key', 7]));
        self::assertSame(0, $host->markImportedDirect(self::SCOPE, ['other_chat:T1:G9']));
        self::assertSame(0, $host->markImportedDirect('org:other', ['other_chat:T1:G9']));
        $marked = $this->row($view->channelKey);
        self::assertTrue($marked->isImportedDirect());
        self::assertTrue($marked->isPrivate());
        self::assertSame(['visibility_changed'], array_map(static fn (ChatChannelChangedEvent $event): string => $event->change->value, $changes->events));
        self::assertSame(['old' => 'public', 'new' => 'private'], $changes->events[0]->details);
        self::assertFalse($this->row($plain->getKey())->isImportedDirect());
        self::assertCount(3, $host->list(self::SCOPE));
        $eve = $this->user('Eve');
        self::assertSame('not_found', self::refusal(fn (): mixed => $this->get(ChatChannelsInterface::class)->join($eve, $marked->getUuid())));

        // A private one is marked without a visibility change; one in the trash is skipped.
        $run  = $this->begin($ana, 'job-4');
        $view = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:G8', 'mpdm-ana', null, ChatChannelVisibility::Private, [new ChatImportMember($ana)]));
        $this->importer()->sealChannel($run, $view->channelKey);
        $view7 = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:G7', 'mpdm-bob', null, ChatChannelVisibility::Private, [new ChatImportMember($ana)]));
        $this->importer()->sealChannel($run, $view7->channelKey);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE uuid = ?', ['2024-01-01 00:00:00', $view7->channelUuid]);
        $changes = $this->record(ChatChannelChangedEvent::class);
        self::assertSame(1, $host->markImportedDirect(self::SCOPE, ['other_chat:T1:G8', 'other_chat:T1:G7']));
        self::assertSame([], $changes->events);
    }

    public function testARowGoneOrChangedBeforeTheUnitIsReadAgainUnderTheLock(): void
    {
        $ana  = $this->user('Ana');
        $row  = $this->direct('other_chat:T1:D1', [$ana]);
        $sql  = $this->em->getConnection();
        $id   = (int) $row->getId();
        $gone = static function () use ($sql, &$id): void {
            $sql->executeStatement('DELETE FROM nowo_chat_channel_rule WHERE channel_id = ?', [$id]);
            $sql->executeStatement('DELETE FROM nowo_chat_import_channel WHERE channel_id = ?', [$id]);
            $sql->executeStatement('DELETE FROM nowo_chat_channel WHERE id = ?', [$id]);
        };

        // Put in the trash by another call after this one read it.
        $trashed = $this->hostWith(static fn () => $sql->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE id = ?', ['2024-01-01 00:00:00', $id]));
        self::assertSame('not_found', self::hostRefusal(static fn (): mixed => $trashed->hide($row->getUuid())));
        $sql->executeStatement('UPDATE nowo_chat_channel SET deleted_at = NULL WHERE id = ?', [$id]);
        // Marked by another call: nothing to mark.
        $run  = $this->begin($ana, 'job-9');
        $view = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:G9', 'mpdm-x', null, ChatChannelVisibility::Private, [new ChatImportMember($ana)]));
        $this->importer()->sealChannel($run, $view->channelKey);
        $marked = $this->hostWith(static fn () => $sql->executeStatement("UPDATE nowo_chat_channel SET kind = 'imported_direct' WHERE uuid = ?", [$view->channelUuid]));
        self::assertSame(0, $marked->markImportedDirect(self::SCOPE, ['other_chat:T1:G9']));

        // Gone for good after this call read it.
        $this->em->clear();
        self::assertSame('not_found', self::hostRefusal(fn (): mixed => $this->hostWith($gone)->hide($row->getUuid())));
        $this->em->clear();
        $other = $this->direct('other_chat:T1:D2', [$ana], 'job-10');
        $id    = (int) $other->getId();
        self::assertSame(ChatImportedDirectDiscardResult::GONE, $this->hostWith($gone)->discard($other->getUuid())->state);
        $this->em->clear();
        $third = $this->direct('other_chat:T1:D3', [$ana], 'job-11');
        $id    = (int) $third->getId();
        $sql->executeStatement("UPDATE nowo_chat_channel SET kind = 'channel' WHERE id = ?", [$id]);
        $this->em->clear();
        $refs = $this->em->getRepository(ChatImportRef::class)->findBy(['externalId' => 'other_chat:T1:D3']);
        self::assertNotSame([], $refs);
        self::assertSame(0, $this->hostWith($gone)->markImportedDirect(self::SCOPE, ['other_chat:T1:D3']));

        // A purge asked for a channel that is gone already is done.
        self::assertSame(['done' => true, 'messages' => 0, 'batches' => 1], $this->get(ChatChannelTrash::class)->purgeStarted($id + 1000, 5));
    }

    /**
     * The port with a runner that runs `$before` (another request's write, committed) before the first unit.
     */
    private function hostWith(Closure $before): ChatImportedDirectChannels
    {
        $inner  = new ChatKitTransactionRunner($this->em);
        $runner = new class($inner, $before) implements TransactionRunnerInterface {
            private bool $ran = false;

            public function __construct(private readonly TransactionRunnerInterface $inner, private readonly Closure $before)
            {
            }

            public function run(callable $operation): mixed
            {
                if (!$this->ran) {
                    $this->ran = true;
                    ($this->before)();
                }

                return $this->inner->run($operation);
            }
        };

        return new ChatImportedDirectChannels(
            $this->em,
            $this->get(ChatOwnedChannels::class),
            $this->get(ChatChannelRepository::class),
            $this->get(ChatChannelRuleRepository::class),
            $this->get(ChatConversationRepository::class),
            $this->get(ChatImportRefRepository::class),
            $this->get(ChatImportChannelRepository::class),
            $this->get(ChatChannelTrash::class),
            $this->get(ChatChannelRequestMemo::class),
            transactions: $runner,
        );
    }

    private function host(): ChatImportedDirectChannelsInterface
    {
        return $this->get(ChatImportedDirectChannelsInterface::class);
    }

    /**
     * @param list<TestUser> $members
     */
    private static function input(string $key, array $members): ChatImportChannel
    {
        return new ChatImportChannel($key, 'mpdm-' . $key, null, ChatChannelVisibility::Private, array_map(static fn (TestUser $user): ChatImportMember => new ChatImportMember($user), $members), direct: true);
    }

    /**
     * A sealed imported direct conversation with one message (and the import's line).
     *
     * @param list<TestUser> $members
     */
    private function direct(string $key, array $members, string $runKey = 'job-1'): ChatChannel
    {
        $run  = $this->begin($members[0], $runKey);
        $view = $this->importer()->upsertChannel($run, self::input($key, $members));
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1.0', $members[0], 'a private word', 1)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);
        self::assertCount(2, $this->messagesOf($view->channelKey));

        return $this->row($view->channelKey);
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

    private static function hostRefusal(Closure $call): string
    {
        try {
            $call();
        } catch (ChatImportedDirectException $refused) {
            return $refused->reason;
        }
        self::fail('Expected a refusal');
    }
}
