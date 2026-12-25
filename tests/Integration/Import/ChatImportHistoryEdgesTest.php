<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatImportChannel as RunChannel;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportHistory;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatReplaceDecision;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatDraft;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReplacePolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_filter;
use function array_map;
use function array_values;
use function count;

/**
 * 2.45: the checks every history step makes again under its locks (a seal, a discard or a chunk that committed
 * meanwhile), the snapshot restore's refusals and the service-level rules behind the 409 codes.
 */
final class ChatImportHistoryEdgesTest extends ImportTestCase
{
    protected function importConfig(): array
    {
        return ['replace_policy' => TestReplacePolicy::class, 'merge_batch' => 2];
    }

    public function testEveryStepReadsItsPhaseAgainUnderTheLocks(): void
    {
        [$ana, $target] = $this->channelWithNatives('founders');
        $run            = $this->begin($ana);
        $this->importer()->upsertChannel($run, $this->input('slack:T1:C1', $target, ChatImportNativeMode::Merge));
        $history = $this->get(ChatImportHistory::class);
        $row     = $this->runChannel($target);
        self::assertTrue($history->mergeStep($row), 'not merging: nothing to do');
        self::assertTrue($history->clearStep($row->getImport(), $row), 'not clearing');
        self::assertTrue($history->restoreStep($row), 'not restoring');
        $this->refused(ChatImportException::CHANNEL_SEALED, static fn () => $history->finishMerge($row->getImport(), $row, 'chat.import.line'));

        // A reply whose parent is not in the export: its placeholder root is history too.
        $this->importer()->importMessages($run, 'slack:T1:C1', [self::text('m1', $ana, 'first', 1), self::text('r1', $ana, 'orphan', 2, 'gone')]);
        $row = $this->runChannel($target);
        $history->beginMerge($row);
        $this->em->flush();
        self::assertFalse($history->finishMerge($row->getImport(), $this->runChannel($target), 'chat.import.line'), 'a chunk is still staged');
        self::assertSame(ChatImportChannelView::SEALED, $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($run, 'slack:T1:C1')->state);
        $placeholder = array_values(array_filter($this->messagesOf($target->getKey()), static fn (ChatMessage $message): bool => $message->isImportPlaceholder()));
        self::assertCount(1, $placeholder);
        self::assertTrue($placeholder[0]->isHistory());

        $row = $this->runChannel($target);
        $this->refused(ChatImportException::CHANNEL_SEALED, static fn () => $history->beginMerge($row));
        self::assertTrue($history->mergeStep($this->runChannel($target)), 'the staging channel is gone');
    }

    public function testTheSnapshotRestoreRefusals(): void
    {
        [$ana, $first] = $this->channelWithNatives('first');
        [, $second]    = $this->channelWithNatives('second', $ana);
        $snapshots     = [];
        foreach (['slack:T1:C1' => $first, 'slack:T1:C2' => $second] as $key => $channel) {
            $run = $this->begin($ana, 'job-' . $key);
            $this->importer()->upsertChannel($run, $this->input($key, $channel, ChatImportNativeMode::Replace));
            self::assertSame('importing', $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($run, $key)->phase);
            self::assertSame('importing', $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($run, $key)->phase, 'nothing pending: a no-op');
            $snapshots[$key] = (string) $this->importer()->sealChannel($run, $key)->snapshotUuid;
        }
        $channels = $this->get(ChatChannelHistoryInterface::class);
        $this->answers(404, static fn () => $channels->restoreHistory($ana, $second->getUuid(), $snapshots['slack:T1:C1']));

        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE uuid = ?', [(new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), $snapshots['slack:T1:C2']]);
        $this->em->clear();
        self::assertSame([], $channels->historySnapshots($ana, $second->getUuid()), 'past its purge date');

        // An import pending on the channel.
        $run = $this->begin($ana, 'job-3');
        $this->importer()->upsertChannel($run, $this->input('slack:T1:C1', $first, ChatImportNativeMode::Merge));
        $this->answers(409, static fn () => $channels->restoreHistory($ana, $first->getUuid(), $snapshots['slack:T1:C1']));
    }

    public function testASnapshotRowTheNewerImportBroughtAgainIsNotRestored(): void
    {
        $ana = $this->user('Ana');
        $run = $this->begin($ana);
        $this->upsert($run, 'slack:T1:C1', 'imported', [new ChatImportMember($ana, ChatChannelRole::Admin)]);
        $this->importer()->importMessages($run, 'slack:T1:C1', [self::text('m1', $ana, 'from the first export', 1)]);
        $channel = $this->row($this->importer()->sealChannel($run, 'slack:T1:C1')->channelKey);
        $this->importer()->finish($run);
        // A native reply under the imported message, and a native message of its own.
        $old = array_values(array_filter($this->messagesOf($channel->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'from the first export'))[0];
        $this->get(ChatService::class)->post($ana, [new ChatDraft($old->getConversation(), 'a native reply', $old)]);
        $native = $this->get(ChatService::class)->send($ana, $old->getConversation(), 'a native message');

        $again = $this->begin($ana, 'job-2');
        $this->importer()->upsertChannel($again, $this->input('slack:T1:C1', $channel, ChatImportNativeMode::Replace));
        $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($again, 'slack:T1:C1');
        $this->importer()->importMessages($again, 'slack:T1:C1', [self::text('m1', $ana, 'from the second export', 1)]);
        $snapshot = (string) $this->importer()->sealChannel($again, 'slack:T1:C1')->snapshotUuid;

        // The import line and the two natives come back; the first export's m1 does not (the channel has m1).
        self::assertSame(['restored' => 3, 'skipped' => 1], $this->get(ChatChannelHistoryInterface::class)->restoreHistory($ana, $channel->getUuid(), $snapshot));
        $bodies = array_map(static fn (ChatMessage $message): string => $message->getBody(), $this->messagesOf($channel->getKey()));
        self::assertNotContains('from the first export', $bodies);
        self::assertCount(1, array_filter($bodies, static fn (string $body): bool => $body === 'from the second export'), 'no duplicate');
        self::assertContains($native->getId(), array_map(static fn (ChatMessage $message): ?int => $message->getId(), $this->messagesOf($channel->getKey())));
        $refs    = $this->get(ChatImportRefRepository::class);
        $targets = $refs->targets(self::SCOPE, 'message', (int) $this->row($channel->getKey())->getConversation()->getId(), ['m1']);
        self::assertCount(1, $targets, 'one mapping: the second export\'s row');
        $mapped = $this->em->find(ChatMessage::class, $targets['m1']);
        self::assertSame('from the second export', $mapped?->getBody());
        $reply = array_values(array_filter($this->messagesOf($channel->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'a native reply'));
        self::assertCount(1, $reply);
        self::assertSame($targets['m1'], $reply[0]->getThreadRoot()?->getId(), 'its thread follows the same source message');
        self::assertSame(1, $mapped->getThreadReplyCount());
    }

    public function testMoreReimportedRowsThanABatchAreNeverRestoredAndWhatHangsOnThemMoves(): void
    {
        $ana  = $this->user('Ana');
        $bob  = $this->user('Bob');
        $chat = $this->get(ChatService::class);
        $run  = $this->begin($ana);
        $this->upsert($run, 'slack:T1:C1', 'imported', [new ChatImportMember($ana, ChatChannelRole::Admin), new ChatImportMember($bob)]);
        // Six source messages (merge_batch is 2): three batches of duplicates.
        $first = [];
        for ($n = 1; $n <= 6; ++$n) {
            $first[] = self::text('m' . $n, $ana, 'old m' . $n, $n);
        }
        $this->importer()->importMessages($run, 'slack:T1:C1', $first);
        $channel = $this->row($this->importer()->sealChannel($run, 'slack:T1:C1')->channelKey);
        $this->importer()->finish($run);
        $old = [];
        foreach ($this->messagesOf($channel->getKey()) as $message) {
            $old[$message->getBody()] = $message;
        }
        // On the old rows: Bob's reaction on m3 (and Ana's, which the new m3 has too), Bob's save of m3, a pin on m4,
        // a native reply under m5 and one under m6 (a top-level row in the first export, a reply in the second).
        $chat->toggleReaction($bob, $old['old m3'], '👍');
        $chat->toggleReaction($ana, $old['old m3'], '🎉');
        $this->get(ChatMessageActions::class)->markSaved($bob, $old['old m3'], true);
        $chat->pin($ana, $old['old m4'], true);
        $chat->post($ana, [new ChatDraft($old['old m5']->getConversation(), 'reply to m5', $old['old m5'])]);
        $chat->post($ana, [new ChatDraft($old['old m6']->getConversation(), 'reply to m6', $old['old m6'])]);

        $again = $this->begin($ana, 'job-2');
        $this->importer()->upsertChannel($again, $this->input('slack:T1:C1', $channel, ChatImportNativeMode::Replace));
        $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($again, 'slack:T1:C1');
        $second = [];
        for ($n = 1; $n <= 6; ++$n) {
            $second[] = self::text('m' . $n, $ana, 'new m' . $n, $n, $n === 6 ? 'm5' : null);
        }
        $this->importer()->importMessages($again, 'slack:T1:C1', $second);
        $snapshot = (string) $this->importer()->sealChannel($again, 'slack:T1:C1')->snapshotUuid;
        $new      = [];
        foreach ($this->messagesOf($channel->getKey()) as $message) {
            $new[$message->getBody()] = $message;
        }
        $chat->toggleReaction($ana, $new['new m3'], '🎉');

        // The first import line, the "pinned a message" line and the two native replies come back; none of the six old
        // rows does.
        self::assertSame(['restored' => 4, 'skipped' => 6], $this->get(ChatChannelHistoryInterface::class)->restoreHistory($ana, $channel->getUuid(), $snapshot));
        $rows   = $this->messagesOf($channel->getKey());
        $bodies = array_map(static fn (ChatMessage $message): string => $message->getBody(), $rows);
        for ($n = 1; $n <= 6; ++$n) {
            self::assertNotContains('old m' . $n, $bodies);
            self::assertCount(1, array_filter($bodies, static fn (string $body): bool => $body === 'new m' . $n));
        }
        $byBody = [];
        foreach ($rows as $message) {
            $byBody[$message->getBody()] = $message;
        }
        self::assertSame($byBody['new m5']->getId(), $byBody['reply to m5']->getThreadRoot()?->getId());
        self::assertSame($byBody['new m5']->getId(), $byBody['reply to m6']->getThreadRoot()?->getId(), 'under the kept reply\'s root');
        self::assertSame(3, $byBody['new m5']->getThreadReplyCount(), 'new m6 and both native replies');
        self::assertNotNull($byBody['new m4']->getPinnedAt(), 'the pin moved');
        $pinLine = array_values(array_filter($rows, static fn (ChatMessage $message): bool => $message->isPinLine()));
        self::assertCount(1, $pinLine);
        self::assertSame($byBody['new m4']->getUuid(), $pinLine[0]->getMeta()['message'] ?? null, 'the line names the kept row');
        $connection = $this->em->getConnection();
        $reactions  = $connection->fetchAllNumeric('SELECT emoji FROM nowo_chat_reaction WHERE message_id = ? ORDER BY emoji', [$byBody['new m3']->getId()]);
        self::assertCount(2, $reactions, 'Bob\'s reaction moved, Ana\'s duplicate dropped');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_saved_message WHERE message_id = ?', [$byBody['new m3']->getId()]));
    }

    public function testTheServicesRefuseHistoryRows(): void
    {
        [$ana, $target] = $this->channelWithNatives('founders');
        $message        = $this->messagesOf($target->getKey())[1];
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET history = ? WHERE id = ?', [true, $message->getId()], ['boolean', 'integer']);
        $this->em->clear();
        $message = $this->em->find(ChatMessage::class, $message->getId());
        self::assertInstanceOf(ChatMessage::class, $message);
        try {
            $this->get(ChatService::class)->edit($message, 'changed');
            self::fail('C6');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('history_immutable', $refused->getMessage());
        }
        try {
            $this->get(ChatMessageActions::class)->markUnreadFrom($this->user('Bob'), $message);
            self::fail('C7');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('history_not_markable', $refused->getMessage());
        }
        // An anchor that is gone: the id bound.
        $repository = $this->em->getRepository(ChatMessage::class);
        self::assertInstanceOf(ChatMessageRepository::class, $repository);
        self::assertNotNull($repository->findIdBefore($message->getConversation(), 1_000_000));
        // An imported row of any mode (a mapping, no history flag) is never the cursor before a message.
        $rows = $this->messagesOf($target->getKey());
        $last = $rows[count($rows) - 1];
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET history = ? WHERE id = ?', [false, $message->getId()], ['boolean', 'integer']);
        $this->em->persist(new ChatImportRef(null, self::SCOPE, ChatImportRef::MESSAGE, (int) $target->getConversation()->getId(), 'x1', (int) $message->getId(), new DateTimeImmutable()));
        $this->em->flush();
        self::assertSame($rows[0]->getId(), $repository->findIdBefore($last->getConversation(), (int) $last->getId()), 'the channel line, not the imported row');

        $this->expectException(InvalidArgumentException::class);
        ChatReplaceDecision::refuse('Not a code');
    }

    /**
     * @return array{TestUser, ChatChannel}
     */
    private function channelWithNatives(string $name, ?TestUser $ana = null): array
    {
        $ana ??= $this->user('Ana');
        $target = $this->createChannel($ana, $name, ChatChannelVisibility::Public);
        $chat   = $this->get(ChatService::class);
        $chat->send($ana, $target->getConversation(), $name . ' one');
        $chat->send($ana, $target->getConversation(), $name . ' two');

        return [$ana, $this->row($target->getKey())];
    }

    private function input(string $key, ChatChannel $target, ChatImportNativeMode $mode): ChatImportChannel
    {
        return new ChatImportChannel($key, $target->getName(), null, ChatChannelVisibility::Public, targetChannelUuid: $target->getUuid(), nativeMode: $mode);
    }

    private function runChannel(ChatChannel $target): RunChannel
    {
        $this->em->clear();
        $row = $this->em->getRepository(RunChannel::class)->findOneBy(['channel' => $target->getId()], ['id' => 'DESC']);
        self::assertInstanceOf(RunChannel::class, $row);

        return $row;
    }

    private function refused(string $reason, callable $call): void
    {
        try {
            $call();
            self::fail($reason);
        } catch (ChatImportException $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }

    private function answers(int $status, callable $call): void
    {
        try {
            $call();
            self::fail((string) $status);
        } catch (ChatChannelActionException $refused) {
            self::assertSame($status, $refused->status);
        }
    }
}
