<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReaction;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_map;
use function range;

/**
 * 2.25 (spec 011): channels of a run — create, update, names, members, seal, delta, discard, finish, status.
 */
final class ChatImporterChannelsTest extends ImportTestCase
{
    public function testNamesAreSuffixedOrFallBack(): void
    {
        $ana = $this->user('Ana');
        $this->createChannel($ana, 'general');
        $run = $this->begin();

        $taken = $this->upsert($run, 'other_chat:T1:C1', 'general');
        self::assertSame('general-2', $taken->name);
        self::assertTrue($taken->renamed);

        $fallback = $this->upsert($run, 'other_chat:T1:C2', '!!!');
        self::assertSame('import-C2', $fallback->name);
        self::assertTrue($fallback->renamed);

        // The same key again: the stored suffixed name stays.
        $again = $this->upsert($run, 'other_chat:T1:C1', 'general');
        self::assertSame('general-2', $again->name);
        self::assertSame($taken->channelUuid, $again->channelUuid);
    }

    public function testAnUpdateRenamesDescribesAndChangesVisibilityAndRoles(): void
    {
        $ana      = $this->user('Ana');
        $bob      = $this->user('Bob');
        $stranger = $this->user('Stranger');
        $disabled = $this->user('Disabled');
        $run      = $this->begin($ana);
        $first    = $this->upsert($run, members: [new ChatImportMember($bob), new ChatImportMember($stranger), new ChatImportMember($disabled)]);
        self::assertSame(2, $first->count('membersSkipped'));
        self::assertFalse($first->renamed);

        $second = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'random', 'New topic', ChatChannelVisibility::Private, [new ChatImportMember($bob, ChatChannelRole::Admin), new ChatImportMember($ana)], archived: true));
        self::assertSame('random', $second->name);
        self::assertSame($first->channelUuid, $second->channelUuid);
        self::assertSame(2, $second->count('membersSkipped'));

        $row = $this->row($first->channelKey);
        self::assertSame('random', $row->getName());
        self::assertSame('New topic', $row->getDescription());
        self::assertSame(ChatChannelVisibility::Private, $row->getVisibility());
        self::assertTrue($row->isArchived());
        self::assertTrue($row->isImporting());
        $roles = array_map(static fn (ChatChannelRule $rule): string => $rule->getRole()->value, $this->em->getRepository(ChatChannelRule::class)->findBy(['channel' => $row], ['id' => 'ASC']));
        self::assertSame(['admin', 'member'], $roles);

        // Same values again: nothing changes.
        $third = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'random', 'New topic', ChatChannelVisibility::Private, [new ChatImportMember($bob)], archived: true));
        self::assertSame('random', $third->name);
    }

    public function testTooManyMembersAreRefused(): void
    {
        $run    = $this->begin();
        $ana    = $this->user('Ana');
        $people = array_map(static fn (): ChatImportMember => new ChatImportMember($ana), range(0, 5000));
        $this->expectExceptionObject(new ChatImportException(ChatImportException::CHUNK_TOO_LARGE));
        $this->upsert($run, members: $people);
    }

    public function testSealRecomputesThreadsKeepsNewestPinsAndSetsActivity(): void
    {
        $ana      = $this->user('Ana');
        $run      = $this->begin($ana);
        $view     = $this->upsert($run, members: [new ChatImportMember($ana)]);
        $messages = [];
        for ($i = 0; $i < 22; ++$i) {
            $messages[] = new ChatImportMessage('p' . $i, ChatImportAuthor::user($ana), 'Pinned ' . $i, self::at($i), pinned: true, pinnedBy: $ana);
        }
        $messages[] = self::text('r1', $ana, 'Reply 1', 30, 'p0');
        $messages[] = self::text('r2', $ana, 'Reply 2', 31, 'p0');
        $chunk      = $this->importer()->importMessages($run, $view->channelKey, $messages);
        self::assertSame(22, $chunk->count('pins'));

        $events = $this->record(ChatChannelChangedEvent::class);
        $sealed = $this->importer()->sealChannel($run, $view->externalKey);
        self::assertSame(2, $sealed->count('pinsDropped'));
        self::assertSame(0, $sealed->count('placeholdersEmpty'));
        self::assertSame('other_chat:T1:C1', $sealed->externalKey);
        self::assertSame('imported', $events->events[0]->change->value);

        $this->em->clear();
        $root = $this->em->getRepository(ChatMessage::class)->findOneBy(['body' => 'Pinned 0']);
        self::assertNotNull($root);
        self::assertSame(2, $root->getThreadReplyCount());
        self::assertNull($root->getPinnedAt(), 'the two oldest pins went');
        self::assertSame(20, (int) $this->em->createQuery('SELECT COUNT(m.id) FROM ' . ChatMessage::class . ' m WHERE m.pinnedAt IS NOT NULL')->getSingleScalarResult());
        self::assertEquals(self::at(21), $root->getConversation()->getLastMessageAt());
        self::assertFalse($this->row($view->channelKey)->isImporting());
    }

    public function testDeltaImportAndItsRefusalAfterANativeMessage(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($ana)]);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', $ana, 'Old', 50)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        // The same run: sealed.
        try {
            $this->upsert($run);
            self::fail('sealed');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_SEALED, $refused->reason);
        }
        $this->importer()->finish($run);

        // A second run brings the newer messages (no native message yet).
        $delta = $this->begin($ana, 'job-2');
        $again = $this->upsert($delta);
        self::assertSame($view->channelUuid, $again->channelUuid);
        self::assertTrue($this->row($view->channelKey)->isImporting());
        $chunk = $this->importer()->importMessages($delta, $view->channelKey, [self::text('1', $ana, 'Old', 50), self::text('2', $ana, 'Older', 10)]);
        self::assertSame([1, 1], [$chunk->imported, $chunk->duplicates]);
        $this->importer()->sealChannel($delta, $view->channelKey);
        $this->em->clear();
        $conversation = $this->row($view->channelKey)->getConversation();
        self::assertEquals(self::at(50), $conversation->getLastMessageAt(), 'an older delta keeps the activity time');
        $this->importer()->finish($delta);

        // A native message follows: a third run is refused.
        $this->get(ChatService::class)->send($ana, $conversation, 'Native');
        $third = $this->begin($ana, 'job-3');
        $this->expectExceptionObject(new ChatImportException(ChatImportException::CHANNEL_HAS_NATIVE_MESSAGES));
        $this->upsert($third);
    }

    public function testDiscardOfANewChannelRemovesEverything(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($ana)]);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', $ana, 'Hi', 1), self::text('2', $ana, 'Reply', 2, '1')]);

        $this->importer()->discardChannel($run, $view->externalKey);

        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(ChatMessage::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatImportRef::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatConversation::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatChannelRule::class)->count([]));
        try {
            $this->importer()->sealChannel($run, $view->channelKey);
            self::fail('gone');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_NOT_FOUND, $refused->reason);
        }
        // The key can be imported again in the same run.
        $fresh = $this->upsert($run);
        self::assertNotSame($view->channelUuid, $fresh->channelUuid);
        self::assertSame('general', $fresh->name);
    }

    public function testDiscardOfADeltaKeepsTheHistory(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', $ana, 'Old', 1)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);

        $delta = $this->begin($ana, 'job-2');
        $this->upsert($delta);
        $this->importer()->importMessages($delta, $view->channelKey, [new ChatImportMessage('2', ChatImportAuthor::user($ana), 'New https://example.com', self::at(2), reactions: [new ChatImportReaction('👍', [$ana])]), self::text('3', $ana, 'Reply', 3, '2')]);
        $this->importer()->discardChannel($delta, $view->channelKey);

        $bodies = array_map(static fn (ChatMessage $message): string => $message->getBody(), $this->messagesOf($view->channelKey));
        self::assertSame(['Old', 'chat.import.line'], $bodies);
        self::assertFalse($this->row($view->channelKey)->isImporting());
        $report = $this->importer()->status($delta);
        self::assertSame(ChatImportChannelView::DISCARDED, $report->channels[0]->state);
        self::assertSame([], $report->counts);

        // A discarded channel of the run is not found any more, even by its key.
        try {
            $this->upsert($delta);
            self::fail('discarded');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_NOT_FOUND, $refused->reason);
        }
        self::assertSame('finished', $this->importer()->finish($delta)->state);
    }

    public function testFinishNeedsEverySealedAndUnknownKeysAreNotFound(): void
    {
        $run  = $this->begin();
        $view = $this->upsert($run);
        try {
            $this->importer()->finish($run);
            self::fail('unsealed');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNELS_NOT_SEALED, $refused->reason);
        }
        foreach (['other_chat:T1:C9', 'chatkit:00000000-0000-7000-8000-000000000000', "bad\x00"] as $key) {
            try {
                $this->importer()->sealChannel($run, $key);
                self::fail('not found');
            } catch (ChatImportException $refused) {
                self::assertSame(ChatImportException::CHANNEL_NOT_FOUND, $refused->reason);
            }
        }
        // Another run's channel is not this run's.
        $other = $this->begin(null, 'job-2');
        try {
            $this->importer()->importMessages($other, $view->channelKey, []);
            self::fail('other run');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_NOT_FOUND, $refused->reason);
        }
        $this->importer()->sealChannel($run, $view->channelKey);
        try {
            $this->importer()->discardChannel($run, $view->channelKey);
            self::fail('sealed');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_SEALED, $refused->reason);
        }
        $report = $this->importer()->finish($run);
        self::assertSame('sealed', $report->channels[0]->state);
        self::assertSame('finished', $this->importer()->status($run)->state);
        self::assertTrue($this->importer()->begin(new ChatImportStart(self::SCOPE, 'other_chat', 'job-1'))->resumed);
        self::assertInstanceOf(DateTimeImmutable::class, $this->em->getRepository(ChatImport::class)->findOneBy(['runKey' => 'job-1'])?->getFinishedAt());
    }

    public function testUnknownRunsAreNotFound(): void
    {
        $this->expectExceptionObject(new ChatImportException(ChatImportException::RUN_NOT_FOUND));
        $this->importer()->status('0190a000-0000-7000-8000-000000000000');
    }
}
