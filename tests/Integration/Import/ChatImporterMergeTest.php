<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatImportChannel as RunChannel;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\History\ChatSortKeys;
use Nowo\ChatKitBundle\Import\ChatImporter;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportHistory;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatThreadReadRepository;
use Nowo\ChatKitBundle\Service\ChatDraft;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function sort;

/**
 * 2.45 (section 6, FR-MG-101..106): a `merge` import into a live channel with native messages: chunks go to a hidden
 * staging channel, the seal moves them in by time, natives are never touched, history is never unread.
 */
final class ChatImporterMergeTest extends ImportTestCase
{
    private const string KEY = 'slack:T1:C9';

    protected function importConfig(): array
    {
        // Several steps per seal.
        return ['merge_batch' => 2];
    }

    public function testAMergePlacesHistoryAmongTheNativesByTimeAndLeavesThemUntouched(): void
    {
        [$ana, $bob, $target, $natives] = $this->liveChannel();
        $chat                           = $this->get(ChatService::class);
        $before                         = $this->unreadOf($ana, $target);
        $run                            = $this->begin($ana);

        $view = $this->importer()->upsertChannel($run, $this->input($target));
        self::assertSame([ChatImportChannelView::TARGET_EXISTING, 'merge', 'importing', ChatImportChannelView::IMPORTING], [$view->target, $view->nativeMode, $view->phase, $view->state]);
        self::assertFalse($this->row($target->getKey())->isImporting(), 'FR-MG-101: the channel stays visible and writable');
        $staging = $this->shadows();
        self::assertCount(1, $staging);
        self::assertSame([ChatChannel::SHADOW_STAGING, (int) $target->getId(), true], [$staging[0]->getShadowKind(), $staging[0]->getShadowOfId(), $staging[0]->isImporting()]);

        $chunk = $this->importer()->importMessages($run, $view->channelKey, [
            self::text('m1', $ana, 'first', 1),
            self::text('m3', $bob, 'third', 3),
            new ChatImportMessage('r1', self::text('x', $bob, '', 6)->author, 'a reply', self::at(6), threadParentExternalId: 'm1', broadcast: true),
            new ChatImportMessage('m5', self::text('x', $ana, '', 5)->author, 'fifth', self::at(5), pinned: true),
        ]);
        self::assertSame(4, $chunk->imported);
        self::assertCount(count($natives), $this->messagesOf($target->getKey()), 'FR-MG-102: nothing in the target before the seal');
        // A person writes during the run: never waits on a chunk, never reordered.
        $during = (int) $chat->send($bob, $this->conversation($target), 'during the run')->getId();

        $sealed = $this->importer()->sealChannel($run, $view->channelKey);
        self::assertSame([ChatImportChannelView::SEALED, 'sealed', 0, null], [$sealed->state, $sealed->phase, $sealed->remaining, $sealed->snapshotUuid]);
        self::assertSame(4, $sealed->count('merged'));
        self::assertSame(count($natives) + 1, $sealed->count('nativeKept'));
        self::assertSame([], $this->shadows(), 'FR-MG-104: the staging channel is gone');

        $rows   = $this->messagesOf($target->getKey());
        $byBody = [];
        foreach ($rows as $row) {
            $byBody[$row->getBody()] = $row;
        }
        foreach ($natives as $id => $body) {
            $native = $this->em->find(ChatMessage::class, $id);
            self::assertInstanceOf(ChatMessage::class, $native);
            self::assertSame([$body, false], [$native->getBody(), $native->isHistory()], 'FR-MG-003: natives untouched');
        }
        foreach (['first', 'third', 'a reply', 'fifth', 'chat.import.line'] as $body) {
            self::assertTrue($byBody[$body]->isHistory(), $body);
        }
        self::assertFalse($byBody['a reply']->isThreadBroadcast(), 'C5');
        self::assertSame(1, $byBody['first']->getThreadReplyCount(), 'FR-MG-007: counters of the moved threads');
        self::assertNotNull($byBody['fifth']->getPinnedAt());

        // The timeline: natives placed at 10:02 and 10:04 (see liveChannel()), history at 10:01, 10:03, 10:05.
        $timeline = array_map(static fn (ChatMessage $message): string => $message->getBody(), $this->repository()->findPage($this->conversation($target), 50));
        self::assertSame('created', $timeline[0], 'the channel\'s own lines first');
        self::assertSame(['first', 'native two', 'third', 'native four', 'fifth', 'during the run', 'chat.import.line'], array_values(array_filter($timeline, static fn (string $body): bool => $body !== 'created')));
        self::assertSame($before + 1, $this->unreadOf($ana, $target), 'D4: only the native sent during the run is new');
        $published = array_column($this->get(RecordingRealtime::class)->published, 'payload');
        self::assertContains(['type' => 'chat.history_reloaded', 'conversation' => $target->getConversation()->getUuid()], $published, 'C3');
        self::assertGreaterThan(0, $during);

        $report = $this->importer()->finish($run);
        self::assertSame(1, $report->count('channelsMerged'));
        self::assertSame(0, $report->count('channelsReplaced'));

        // A re-run with the same messages adds nothing (FR-MG-004).
        $again = $this->begin($ana, 'job-2');
        $this->importer()->upsertChannel($again, $this->input($target));
        $repeat = $this->importer()->importMessages($again, self::KEY, [self::text('m1', $ana, 'first', 1), self::text('r1', $bob, 'a reply', 6, 'm1')]);
        self::assertSame([0, 2], [$repeat->imported, $repeat->duplicates]);
        self::assertSame(ChatImportChannelView::SEALED, $this->importer()->sealChannel($again, self::KEY)->state);
        self::assertCount(count($rows) + 1, $this->messagesOf($target->getKey()), 'only the second import line');
    }

    public function testTheSealMovesInStepsAndAdvanceResumesIt(): void
    {
        [$ana, , $target] = $this->liveChannel();
        $run              = $this->begin($ana);
        $view             = $this->importer()->upsertChannel($run, $this->input($target));
        $messages         = [];
        for ($n = 0; $n < 7; ++$n) {
            $messages[] = self::text('s' . $n, $ana, 'step ' . $n, 10 + $n);
        }
        $messages[] = self::text('sr', $ana, 'reply of step 0', 30, 's0');
        $this->importer()->importMessages($run, $view->channelKey, $messages);

        // The seal's first unit, then one step by hand: a killed worker after one step.
        $history = $this->get(ChatImportHistory::class);
        $row     = $this->runChannel($target);
        $history->beginMerge($row);
        $this->em->flush();
        $status = $this->importer()->status($run)->channels[0];
        self::assertSame([ChatImportChannelView::SEALING, 'merging', 8], [$status->state, $status->phase, $status->remaining], 'seven roots and a reply');
        try {
            $this->importer()->importMessages($run, self::KEY, [self::text('late', $ana, 'late', 40)]);
            self::fail('sealing');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_SEALED, $refused->reason);
        }
        try {
            $this->importer()->discardChannel($run, self::KEY);
            self::fail('FR-MG-105');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_BUSY, $refused->reason);
        }
        try {
            $this->get(ChatChannelTrash::class)->delete($ana, $this->row($target->getKey()), 'founders', ChatChannelOrigin::Web);
            self::fail('FR-MG-106');
        } catch (ChatChannelActionException $refused) {
            self::assertSame(['channel_busy', 409], [$refused->getMessage(), $refused->status]);
        }
        $advance = $this->get(ChatImportChannelAdvanceInterface::class);
        self::assertInstanceOf(ChatImporter::class, $advance);
        $view = $advance->advanceChannel($run, self::KEY);
        self::assertSame([ChatImportChannelView::SEALED, 0], [$view->state, $view->remaining]);
        self::assertSame(8, $view->count('merged'));
        $keys   = array_map(static fn (ChatMessage $message): int => $message->getSortKey(), $this->repository()->findPage($this->conversation($target), 50));
        $sorted = $keys;
        sort($sorted);
        self::assertSame($sorted, $keys);
        // Nothing pending: a no-op.
        self::assertSame(ChatImportChannelView::SEALED, $advance->advanceChannel($run, self::KEY)->state);
    }

    public function testADiscardBeforeTheSealDropsOnlyTheStaging(): void
    {
        [$ana, , $target, $natives] = $this->liveChannel();
        $run                        = $this->begin($ana);
        $view                       = $this->importer()->upsertChannel($run, $this->input($target));
        $this->importer()->importMessages($run, $view->channelKey, [self::text('d1', $ana, 'dropped', 1)]);
        $this->importer()->discardChannel($run, self::KEY);

        self::assertSame([], $this->shadows());
        self::assertSame(array_values($natives), array_map(static fn (ChatMessage $message): string => $message->getBody(), $this->messagesOf($target->getKey())));
        self::assertSame(ChatImportChannelView::DISCARDED, $this->importer()->status($run)->channels[0]->state);
        // The key is free again: another run may merge.
        $next = $this->begin($ana, 'job-2');
        self::assertSame('merge', $this->importer()->upsertChannel($next, $this->input($target))->nativeMode);
    }

    public function testOneRunAtATimeTheModeStaysAndTheBackfillGates(): void
    {
        [$ana, , $target] = $this->liveChannel();
        $run              = $this->begin($ana);
        $this->importer()->upsertChannel($run, $this->input($target));
        try {
            $this->importer()->upsertChannel($run, $this->input($target, ChatImportNativeMode::Refuse));
            self::fail('mode_changed');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::MODE_CHANGED, $refused->reason);
        }
        $other = $this->begin($ana, 'job-2');
        try {
            $this->importer()->upsertChannel($other, $this->input($target));
            self::fail('busy');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_BUSY, $refused->reason, 'the run-channel row is the marker');
        }
        $this->importer()->discardChannel($run, self::KEY);

        // Q-MG-17: a row without its timeline position (before the backfill) refuses merge and replace.
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET sort_key = 0 WHERE conversation_id = ?', [$target->getConversation()->getId()]);
        foreach ([ChatImportNativeMode::Merge, ChatImportNativeMode::Replace] as $mode) {
            try {
                $this->importer()->upsertChannel($other, $this->input($target, $mode));
                self::fail('gate');
            } catch (ChatImportException $refused) {
                self::assertSame(ChatImportException::IMPORT_DISABLED, $refused->reason);
            }
        }
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET sort_key = id WHERE conversation_id = ?', [$target->getConversation()->getId()]);
        try {
            $this->importer()->upsertChannel($other, $this->input($target, ChatImportNativeMode::Replace));
            self::fail('no replace port in this kernel');
        } catch (ChatImportException $refused) {
            self::assertSame([ChatImportException::REPLACE_FORBIDDEN, null], [$refused->reason, $refused->hostReason]);
        }
        // `refuse` keeps its refusal byte for byte (FR-MG-001).
        try {
            $this->importer()->upsertChannel($other, $this->input($target, ChatImportNativeMode::Refuse));
            self::fail('natives');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_HAS_NATIVE_MESSAGES, $refused->reason);
        }
    }

    public function testImportedPinsAboveTheCapGoNativePinsStayAndANativeReplyNotifiesOnlyNatives(): void
    {
        [$ana, $bob, $target] = $this->liveChannel();
        $chat                 = $this->get(ChatService::class);
        $conversation         = $this->conversation($target);
        $pinned               = [];
        for ($n = 0; $n < 19; ++$n) {
            $message = $chat->send($ana, $conversation, 'native pin ' . $n);
            $chat->pin($ana, $message, true);
            $pinned[] = (int) $message->getId();
        }
        $run      = $this->begin($ana);
        $view     = $this->importer()->upsertChannel($run, $this->input($target));
        $messages = [];
        for ($n = 0; $n < 3; ++$n) {
            $messages[] = new ChatImportMessage('p' . $n, self::text('x', $bob, '', 1)->author, 'imported pin ' . $n, self::at(1 + $n), pinned: true);
        }
        $this->importer()->importMessages($run, $view->channelKey, $messages);
        $sealed = $this->importer()->sealChannel($run, $view->channelKey);
        self::assertSame(2, $sealed->count('pinsDroppedImported'), 'max_pins 20: 19 natives + the newest imported pin');
        $pins = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $this->repository()->findPinned($this->conversation($target)));
        foreach ($pinned as $id) {
            self::assertContains($id, $pins);
        }

        // Q-MG-21: a native reply under an imported root never makes its imported author a follower.
        $root = array_values(array_filter($this->messagesOf($target->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'imported pin 0'))[0];
        $chat->post($ana, [new ChatDraft($this->conversation($target), 'a native reply', $root)]);
        $followers = array_map(static fn (ChatUserInterface $user): string => $user->getChatDisplayName(), $this->get(ChatThreadReadRepository::class)->followers($root));
        self::assertSame(['Ana'], $followers);
    }

    /**
     * A public channel of Ana with Bob, its lines and two natives placed at 10:02 and 10:04 of the import's day.
     *
     * @return array{TestUser, TestUser, ChatChannel, array<int, string>}
     */
    private function liveChannel(): array
    {
        $ana        = $this->user('Ana');
        $bob        = $this->user('Bob');
        $target     = $this->createChannel($ana, 'founders', ChatChannelVisibility::Public, [$bob->getChatPublicId() => ChatChannelRole::Member]);
        $chat       = $this->get(ChatService::class);
        $two        = $chat->send($ana, $target->getConversation(), 'native two');
        $four       = $chat->send($ana, $target->getConversation(), 'native four');
        $connection = $this->em->getConnection();
        $connection->executeStatement('UPDATE nowo_chat_message SET sort_key = ? WHERE conversation_id = ? AND id < ?', [ChatSortKeys::of(self::at(0)), $target->getConversation()->getId(), $two->getId()]);
        $connection->executeStatement('UPDATE nowo_chat_message SET body = ? WHERE conversation_id = ? AND id < ?', ['created', $target->getConversation()->getId(), $two->getId()]);
        $connection->executeStatement('UPDATE nowo_chat_message SET sort_key = ? WHERE id = ?', [ChatSortKeys::of(self::at(2)), $two->getId()]);
        $connection->executeStatement('UPDATE nowo_chat_message SET sort_key = ? WHERE id = ?', [ChatSortKeys::of(self::at(4)), $four->getId()]);
        $natives = [];
        foreach ($this->messagesOf($target->getKey()) as $message) {
            $natives[(int) $message->getId()] = $message->getBody();
        }

        return [$ana, $bob, $this->row($target->getKey()), $natives];
    }

    private function input(ChatChannel $target, ChatImportNativeMode $mode = ChatImportNativeMode::Merge): ChatImportChannel
    {
        return new ChatImportChannel(self::KEY, 'founders', null, ChatChannelVisibility::Public, targetChannelUuid: $target->getUuid(), nativeMode: $mode);
    }

    /**
     * @return list<ChatChannel>
     */
    private function shadows(): array
    {
        $this->em->clear();

        return array_values(array_filter($this->em->getRepository(ChatChannel::class)->findAll(), static fn (ChatChannel $channel): bool => $channel->isShadow()));
    }

    private function runChannel(ChatChannel $target): RunChannel
    {
        $this->em->clear();
        $row = $this->em->getRepository(RunChannel::class)->findOneBy(['channel' => $target->getId()], ['id' => 'DESC']);
        self::assertInstanceOf(RunChannel::class, $row);

        return $row;
    }

    private function conversation(ChatChannel $target): ChatConversation
    {
        $found = $this->em->find(ChatConversation::class, $target->getConversation()->getId());
        self::assertInstanceOf(ChatConversation::class, $found);

        return $found;
    }

    private function unreadOf(TestUser $user, ChatChannel $target): int
    {
        return $this->repository()->countUnreadByConversation((int) $user->getId(), [(int) $target->getConversation()->getId()])[(int) $target->getConversation()->getId()] ?? 0;
    }

    private function repository(): ChatMessageRepository
    {
        $repository = $this->em->getRepository(ChatMessage::class);
        self::assertInstanceOf(ChatMessageRepository::class, $repository);

        return $repository;
    }
}
