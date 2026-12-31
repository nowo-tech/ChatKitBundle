<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatAttachment;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageRevision;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Enum\ChatRefusalReason;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatGuestErasedEvent;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportHistory;
use Nowo\ChatKitBundle\Model\ChatImportedDirectDiscardResult;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPurgeHold;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReplacePolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function str_repeat;

/**
 * 2.51 (spec 028): holds and imported content. An imported direct conversation under a hold is not discarded, a history
 * snapshot follows the hold of its channel, a restore loses nothing a hold keeps, and a discarded import (nobody ever
 * saw it) asks nothing.
 */
final class ChatHoldImportTest extends ImportTestCase
{
    protected function purgeHolds(): bool
    {
        return true;
    }

    protected function importConfig(): array
    {
        return ['replace_policy' => TestReplacePolicy::class, 'merge_batch' => 2];
    }

    public function testAHeldImportedDirectConversationIsNotDiscarded(): void
    {
        [$ana, $bob] = [$this->user('Ana'), $this->user('Bob')];
        $run         = $this->begin($ana);
        $view        = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:D1', 'mpdm', null, ChatChannelVisibility::Private, [new ChatImportMember($ana), new ChatImportMember($bob)], direct: true));
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1.0', $bob, 'evidence', 1)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);
        $host    = $this->get(ChatImportedDirectChannelsInterface::class);
        $uuid    = $this->row($view->channelKey)->getUuid();
        $changes = $this->record(ChatChannelChangedEvent::class);

        $this->hold()->authors = [(string) ChatUserReferences::key($bob)];
        $result                = $host->discard($uuid);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, 0, false, ChatRefusalReason::Held], [$result->state, $result->messages, $result->isDone(), $result->reason]);
        self::assertFalse(($host->get($uuid) ?? self::fail('gone'))->discarding, 'nothing changed: the purge did not begin');
        self::assertCount(2, $this->messagesOf($view->channelKey));
        self::assertSame([], $changes->events);

        // The hold ends, the discard begins; one placed in between stops the rest.
        $this->hold()->authors = [];
        $unfinished            = $host->discard($uuid, maxBatches: 1);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, null], [$unfinished->state, $unfinished->reason], 'only out of batches: call again');
        $this->hold()->conversations = [$this->row($view->channelKey)->getConversation()->getUuid()];
        $stopped                     = $host->discard($uuid);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, ChatRefusalReason::Held], [$stopped->state, $stopped->reason]);
        $this->hold()->conversations = [];
        $done                        = $host->discard($uuid);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDED, null], [$done->state, $done->reason]);
        self::assertNull($host->discard($uuid)->reason, 'gone');
    }

    /**
     * A question that fails refuses like a hold and says so, before the discard began and in the middle of it. The files
     * a hold still keeps of deleted messages are not in the counts of the discard.
     */
    public function testADiscardThatCannotAskIsRefusedAsHeld(): void
    {
        [$ana, $bob] = [$this->user('Ana'), $this->user('Bob')];
        $run         = $this->begin($ana);
        $view        = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:D1', 'mpdm', null, ChatChannelVisibility::Private, [new ChatImportMember($ana), new ChatImportMember($bob)], direct: true));
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1.0', $bob, 'one', 1), self::text('2.0', $bob, 'two', 2)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);
        $host    = $this->get(ChatImportedDirectChannelsInterface::class);
        $row     = $this->row($view->channelKey);
        $message = $this->messagesOf($view->channelKey)[0];
        foreach ([ChatAttachmentState::Held, ChatAttachmentState::Clean] as $i => $state) {
            $this->em->persist($file = new ChatAttachment($message->getConversation(), $bob = $this->em->find(TestUser::class, $bob->getId()) ?? self::fail('bob'), '0190a1b2-0000-7000-8000-00000000000' . $i, 'f.txt', 'txt', 'text/plain', 'file', 1, str_repeat('0', 64), null, null, new DateTimeImmutable()));
            $this->em->flush();
            $this->em->getConnection()->executeStatement('UPDATE nowo_chat_attachment SET state = ?, message_id = ? WHERE id = ?', [$state->value, $message->getId(), $file->getId()]);
        }
        $this->em->clear();
        $changes = $this->record(ChatChannelChangedEvent::class);

        $this->hold()->failing = 'heldConversations';
        $refused               = $host->discard($row->getUuid());
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, ChatRefusalReason::Held], [$refused->state, $refused->reason]);
        self::assertSame([], $changes->events);

        $this->hold()->failing = null;
        $begun                 = $this->record(ChatChannelChangedEvent::class);
        self::assertNull($host->discard($row->getUuid(), maxBatches: 1)->reason);
        self::assertSame(1, $begun->events[0]->details['attachments'] ?? null, 'the clean file only');
        $this->hold()->failing = 'heldAuthors';
        $stopped               = $host->discard($row->getUuid());
        self::assertContains($stopped->state, [ChatImportedDirectDiscardResult::DISCARDING, ChatImportedDirectDiscardResult::DISCARDED]);
        self::assertSame($stopped->state === ChatImportedDirectDiscardResult::DISCARDING ? ChatRefusalReason::Held : null, $stopped->reason);
    }

    /**
     * With only one of its authors held, a history snapshot keeps its whole channel in the trash: without the channel the
     * host could not recognise it any more.
     */
    public function testAHeldAuthorOfASnapshotKeepsItsChannel(): void
    {
        [$ana, $channel, , $first] = $this->replaced();
        $bob                       = $this->user('Bob');
        $connection                = $this->em->getConnection();
        $connection->executeStatement('UPDATE nowo_chat_message SET author_id = ? WHERE id = ?', [$bob->getId(), $first]);
        $this->get(ChatChannelTrash::class)->delete($ana, $this->row($channel->getKey()), $channel->getName(), ChatChannelOrigin::Web);
        $connection->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ?', ['2024-01-01 00:00:00']);
        $this->em->clear();

        $this->hold()->authors = [(string) ChatUserReferences::key($bob)];
        self::assertSame(0, $this->get(ChatChannelTrash::class)->purge()['channels']);
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_channel'));

        $this->hold()->authors = [];
        $this->get(ChatChannelTrash::class)->purge();
        $this->get(ChatChannelTrash::class)->purge();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_channel'));
    }

    /**
     * The next export has a reply to a thread root the retention took: deleted or hidden, the reply gets a placeholder
     * root, and the hidden root stays as it is.
     */
    #[DataProvider('heldOrNot')]
    public function testALaterExportAnswersAnExpiredRoot(bool $held): void
    {
        $ana = $this->user('Ana');
        $run = $this->begin($ana);
        $this->upsert($run, 'other_chat:T1:C1', 'imported', [new ChatImportMember($ana, ChatChannelRole::Admin)]);
        $this->importer()->importMessages($run, 'other_chat:T1:C1', [self::text('m1', $ana, 'the root', 1)]);
        $channel = $this->row($this->importer()->sealChannel($run, 'other_chat:T1:C1')->channelKey);
        $this->importer()->finish($run);
        $root = array_values(array_filter($this->messagesOf($channel->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'the root'))[0];
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET created_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $root->getId()]);
        $this->em->clear();
        $this->hold()->conversations = $held ? [$channel->getConversation()->getUuid()] : [];
        self::assertSame(0, (new CommandTester($this->get(ChatPurgeCommand::class)))->execute([]));
        $this->em->clear();

        $again = $this->begin($ana, 'job-2');
        $this->importer()->upsertChannel($again, new ChatImportChannel('other_chat:T1:C1', $channel->getName(), null, ChatChannelVisibility::Public));
        $chunk = $this->importer()->importMessages($again, 'other_chat:T1:C1', [self::text('m2', $ana, 'late reply', 2, 'm1')]);

        self::assertSame([1, 1], [$chunk->imported, $chunk->counts['placeholders'] ?? null]);
        $reply = array_values(array_filter($this->messagesOf($channel->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'late reply'))[0];
        self::assertTrue($reply->getThreadRoot()?->isImportPlaceholder());
        self::assertSame($held ? 'the root' : null, $this->em->find(ChatMessage::class, $root->getId())?->getBody());
        // The same chunk again writes nothing.
        self::assertSame(0, $this->importer()->importMessages($again, 'other_chat:T1:C1', [self::text('m2', $ana, 'late reply', 2, 'm1')])->imported);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function heldOrNot(): iterable
    {
        yield 'deleted' => [false];
        yield 'hidden' => [true];
    }

    public function testAHistorySnapshotFollowsTheHoldOfItsChannel(): void
    {
        [$ana, $channel, $snapshot] = $this->replaced();
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE uuid = ?', [(new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), $snapshot]);

        $this->hold()->conversations = [$channel->getConversation()->getUuid()];
        self::assertSame(['channels' => 0, 'messages' => 0, 'kept' => 1], $this->get(ChatChannelTrash::class)->purge());
        $asked = $this->hold()->asked[0][1];
        self::assertSame([['conversation' => $channel->getConversation()->getUuid(), 'scope' => self::SCOPE, 'channel' => $channel->getUuid()]], $asked, 'described as the channel it belongs to');
        self::assertSame('Ana', $ana->getChatDisplayName());

        $this->hold()->conversations = [];
        self::assertSame(1, $this->get(ChatChannelTrash::class)->purge()['channels']);
    }

    /**
     * The restore drops the first export's row of a message the second export brought again: under a hold its text stays
     * with the row that stays.
     */
    public function testARestoreUnderAHoldLosesNoText(): void
    {
        [$ana, $channel, $snapshot, $edited] = $this->replaced(true);
        $this->hold()->deleted               = true;

        $this->get(ChatChannelHistoryInterface::class)->restoreHistory($ana, $channel->getUuid(), $snapshot);

        $bodies = array_map(static fn (ChatMessage $message): string => $message->getBody(), $this->messagesOf($channel->getKey()));
        self::assertNotContains('from the first export', $bodies);
        $stays = array_values(array_filter($this->messagesOf($channel->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'from the second export'))[0];
        self::assertSame(['before an edit', 'from the first export'], array_column($this->get(ChatHeldContentInterface::class)->previousTexts($stays->getUuid()), 'text'));
        self::assertNull($this->em->find(ChatMessage::class, $edited));
    }

    /**
     * Another restore of the same snapshot ended while this one waited for its locks: nothing is left to restore.
     */
    public function testARestoreOfASnapshotThatIsGoneIsRefused(): void
    {
        [, $channel, $uuid] = $this->replaced();
        $snapshot           = $this->em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $uuid]);
        self::assertInstanceOf(ChatChannel::class, $snapshot);
        $this->em->getConnection()->executeStatement('DELETE FROM nowo_chat_channel WHERE id = ?', [$snapshot->getId()]);
        $this->expectExceptionObject(new ChatImportException(ChatImportException::CHANNEL_NOT_FOUND));
        $this->em->wrapInTransaction(fn (): array => $this->get(ChatImportHistory::class)->restoreHistoryStep($channel, $snapshot, true, 0, new DateTimeImmutable()));
    }

    public function testARestoreWithoutAHoldKeepsNothing(): void
    {
        [$ana, $channel, $snapshot] = $this->replaced();
        $this->get(ChatChannelHistoryInterface::class)->restoreHistory($ana, $channel->getUuid(), $snapshot);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_held'));
    }

    public function testADiscardedImportAsksNothing(): void
    {
        $ana                   = $this->user('Ana');
        $this->hold()->deleted = true;
        $this->hold()->authors = [(string) ChatUserReferences::key($ana)];
        $run                   = $this->begin($ana);
        $view                  = $this->upsert($run);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', $ana, 'never seen', 1)]);
        $this->importer()->discardChannel($run, $view->channelKey);

        self::assertSame([], $this->hold()->asked);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
    }

    /**
     * Point 11 for a guest author.
     */
    public function testAGuestsErasureTakesTheirKeptTexts(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($ana, ChatChannelRole::Admin)]);
        $this->importer()->upsertGuests($run, [new ChatImportGuest('U9', 'Guest')]);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', 'U9', 'zebracorn', 1)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $message = array_values(array_filter($this->messagesOf($view->channelKey), static fn (ChatMessage $row): bool => $row->getBody() === 'zebracorn'))[0];
        $guest   = $message->getGuestAuthor()?->getUuid() ?? self::fail('no guest');

        $this->hold()->deleted = true;
        $this->get(ChatService::class)->delete($ana, $message);
        self::assertSame('zebracorn', $this->get(ChatHeldContentInterface::class)->heldBody($message->getUuid()));
        $counts = $this->get(ChatHeldContentInterface::class)->countsForGuest($guest);
        self::assertSame([1, 0], [$counts?->messages, $counts?->files]);

        $this->get(ChatPersonalData::class)->eraseGuest($guest);
        self::assertNull($this->get(ChatHeldContentInterface::class)->heldBody($message->getUuid()));
    }

    /**
     * The hidden messages of a guest are in no export and in no event, and an erasure reaches them.
     */
    public function testNothingTellsTheHiddenMessagesOfAGuest(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($ana, ChatChannelRole::Admin)]);
        $this->importer()->upsertGuests($run, [new ChatImportGuest('U9', 'Guest')]);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', 'U9', 'expired', 1), self::text('2', 'U9', 'recent', 2)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        [$expired, $recent] = array_values(array_filter($this->messagesOf($view->channelKey), static fn (ChatMessage $row): bool => $row->getGuestAuthor() instanceof ChatGuestAuthor));
        $guest              = $expired->getGuestAuthor()?->getUuid() ?? self::fail('no guest');
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET created_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $expired->getId()]);
        $this->hold()->conversations = [$expired->getConversation()->getUuid()];
        self::assertSame(0, (new CommandTester($this->get(ChatPurgeCommand::class)))->execute([]));
        $this->em->clear();
        self::assertSame(1, $this->get(ChatHeldContentInterface::class)->countsForGuest($guest)?->messages);

        $privacy = $this->get(ChatPersonalData::class);
        self::assertSame(['recent'], array_column($privacy->exportGuest($guest)['messages'] ?? [], 'text'));
        $heard = $this->record(ChatGuestErasedEvent::class);
        self::assertTrue($privacy->eraseGuest($guest));
        self::assertSame([[(int) $recent->getId()]], array_map(static fn (ChatGuestErasedEvent $event): array => $event->messageIds, $heard->events));
        self::assertSame('', $this->em->find(ChatMessage::class, $expired->getId())?->getBody());
    }

    private function hold(): TestPurgeHold
    {
        return $this->get(TestPurgeHold::class);
    }

    /**
     * A channel whose first import was replaced by a second one that brought the same message again.
     *
     * @return array{TestUser, ChatChannel, string, int} Ana, the channel, the snapshot's uuid, the first export's message id
     */
    private function replaced(bool $edited = false): array
    {
        $ana = $this->user('Ana');
        $run = $this->begin($ana);
        $this->upsert($run, 'other_chat:T1:C1', 'imported', [new ChatImportMember($ana, ChatChannelRole::Admin)]);
        $this->importer()->importMessages($run, 'other_chat:T1:C1', [self::text('m1', $ana, 'from the first export', 1)]);
        $channel = $this->row($this->importer()->sealChannel($run, 'other_chat:T1:C1')->channelKey);
        $this->importer()->finish($run);
        $first = array_values(array_filter($this->messagesOf($channel->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'from the first export'))[0];
        if ($edited) {
            $this->em->persist(new ChatMessageRevision($first, 'before an edit', new DateTimeImmutable()));
            $this->em->flush();
        }
        $again = $this->begin($ana, 'job-2');
        $this->importer()->upsertChannel($again, new ChatImportChannel('other_chat:T1:C1', $channel->getName(), null, ChatChannelVisibility::Public, targetChannelUuid: $channel->getUuid(), nativeMode: ChatImportNativeMode::Replace));
        $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($again, 'other_chat:T1:C1');
        $this->importer()->importMessages($again, 'other_chat:T1:C1', [self::text('m1', $ana, 'from the second export', 1)]);
        $snapshot = (string) $this->importer()->sealChannel($again, 'other_chat:T1:C1')->snapshotUuid;

        return [$ana, $this->row($channel->getKey()), $snapshot, (int) $first->getId()];
    }
}
