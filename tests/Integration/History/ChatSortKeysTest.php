<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\History;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Nowo\ChatKitBundle\Command\ChatSortKeyBackfillCommand;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\History\ChatSortKeys;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use ReflectionProperty;
use Symfony\Component\Console\Tester\CommandTester;

use function array_map;
use function count;
use function intval;
use function max;
use function sort;

use const PHP_INT_MAX;

/**
 * 2.45 (D1–D3, section 10): every native insert path stamps an increasing `sort_key` under the conversation's lock
 * (ChatMessageSortKeyListener), an imported row takes its original time, and `nowo:chat:sort-key-backfill` fills the rows
 * of older versions without changing any conversation's order.
 */
final class ChatSortKeysTest extends ImportTestCase
{
    public function testEveryNativePathStampsIncreasingKeysAndMovesTheConversationsLastKey(): void
    {
        $ana          = $this->user('Ana');
        $bob          = $this->user('Bob');
        $channel      = $this->createChannel($ana, 'general', people: [$bob->getChatPublicId() => ChatChannelRole::Member]);
        $chat         = $this->get(ChatService::class);
        $conversation = $channel->getConversation();
        $first        = $chat->send($ana, $conversation, 'one');
        $chat->buzz($bob, $conversation);
        $chat->pin($ana, $first, true);
        $chat->postSystemLine($conversation, 'A system line');
        $this->manager()->update($ana, $this->row($channel->getKey()), 'general-two', null, null, null, ChatChannelOrigin::Web);
        $chat->send($bob, $conversation, 'two');

        $rows = $this->messagesOf($channel->getKey());
        self::assertGreaterThanOrEqual(7, count($rows), 'created line, send, buzz, pin line, system line, rename line, send');
        $keys = array_map(static fn (ChatMessage $message): int => $message->getSortKey(), $rows);
        foreach ($keys as $index => $key) {
            self::assertGreaterThan(0, $key);
            if ($index > 0) {
                self::assertGreaterThan($keys[$index - 1], $key, 'natives: strictly increasing in id order');
            }
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE sort_key = 0'));
        $last = (int) $this->em->getConnection()->fetchOne('SELECT last_sort_key FROM nowo_chat_conversation WHERE id = ?', [$conversation->getId()]);
        self::assertSame(max($keys), $last);
        self::assertTrue(ChatSortKeyBackfillCommand::isFilled($this->em, (int) $conversation->getId()));
    }

    public function testTheSameTimeTwiceStillGivesTwoKeysAndANewConversationKeepsItsKeyInMemory(): void
    {
        $channel      = $this->createChannel($this->user('Ana'), 'general');
        $conversation = $this->em->find(ChatConversation::class, $channel->getConversation()->getId());
        self::assertInstanceOf(ChatConversation::class, $conversation);
        $at    = ChatSortKeys::of(new DateTimeImmutable('2030-01-01 00:00:00'));
        $one   = ChatSortKeys::next($this->em, $conversation, $at);
        $two   = ChatSortKeys::next($this->em, $conversation, $at);
        $older = ChatSortKeys::next($this->em, $conversation, 5);
        self::assertSame([$at, $at + 1, $at + 2], [$one, $two, $older], 'never below the last key');

        $fresh = ChatConversation::channel('chatkit:fresh', new DateTimeImmutable());
        self::assertSame(42, ChatSortKeys::next($this->em, $fresh, 42));
        self::assertSame(43, ChatSortKeys::next($this->em, $fresh, 10));
        self::assertSame(43, $fresh->getLastSortKey());
    }

    public function testImportedRowsTakeTheirOriginalTime(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('m2', $ana, 'second', 2), self::text('m1', $ana, 'first', 1), self::text('m3', $ana, 'reply', 3, 'p0')]);
        $this->importer()->sealChannel($run, $view->channelKey);

        $byBody = [];
        foreach ($this->messagesOf($view->channelKey) as $message) {
            $byBody[$message->getBody()] = $message->getSortKey();
        }
        self::assertSame(ChatSortKeys::of(self::at(1)), $byBody['first']);
        self::assertSame(ChatSortKeys::of(self::at(2)), $byBody['second']);
        self::assertSame(ChatSortKeys::of(self::at(3)->modify('-1 second')), $byBody[''], 'the placeholder, one second before its reply');
        self::assertGreaterThan($byBody['reply'], $byBody['chat.import.line'], 'the import line is a native line (now)');
        self::assertSame(ChatSortKeys::of(new DateTimeImmutable('2020-01-01')), ChatSortKeys::imported(new DateTimeImmutable('2020-01-01'), new DateTimeImmutable('2021-01-01')));
        self::assertSame(ChatSortKeys::of(new DateTimeImmutable('2021-01-01')), ChatSortKeys::imported(new DateTimeImmutable('2030-01-01'), new DateTimeImmutable('2021-01-01')), 'never in the future');
        self::assertSame(1, ChatSortKeys::of(new DateTimeImmutable('@0')), '0 stays the "not filled" mark');
    }

    public function testTheBackfillKeepsEveryConversationsOrderAndResumes(): void
    {
        $ana          = $this->user('Ana');
        $chat         = $this->get(ChatService::class);
        $channel      = $this->createChannel($ana, 'general');
        $other        = $this->createChannel($ana, 'random');
        $conversation = $channel->getConversation();
        for ($n = 1; $n <= 7; ++$n) {
            $chat->send($ana, $conversation, 'm' . $n);
            $chat->send($ana, $other->getConversation(), 'o' . $n);
        }
        $connection = $this->em->getConnection();
        $ids        = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $this->messagesOf($channel->getKey()));
        // A version before 2.45: no keys, and a clock that went back (row 3 older than row 2), and one row far in the past.
        $connection->executeStatement('UPDATE nowo_chat_message SET sort_key = 0');
        $connection->executeStatement('UPDATE nowo_chat_conversation SET last_sort_key = 0');
        $connection->executeStatement('UPDATE nowo_chat_message SET created_at = ? WHERE id = ?', ['2024-01-01 10:00:00', $ids[2]]);
        $connection->executeStatement('UPDATE nowo_chat_message SET created_at = ? WHERE id = ?', ['2024-01-01 09:00:00', $ids[3]]);
        // A native row written by 2.45 before the backfill ran (it has its key): the old rows stay below it.
        $chat->send($ana, $conversation, 'after the upgrade');
        self::assertFalse(ChatSortKeyBackfillCommand::isFilled($this->em, (int) $conversation->getId()));
        // Before the backfill the order is the id order already (0 first, by id).
        self::assertSame([...$ids, $ids[count($ids) - 1] + 2], $this->timelineIds((int) $conversation->getId()));

        $tester = new CommandTester(new ChatSortKeyBackfillCommand($this->em));
        self::assertSame(0, $tester->execute(['--batch' => '3']));
        self::assertStringContainsString('Filled the timeline position of 16 chat message(s)', $tester->getDisplay());
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE sort_key = 0'));
        $timeline = $this->timelineIds((int) $conversation->getId());
        $sorted   = $timeline;
        sort($sorted);
        self::assertSame($sorted, $timeline, 'the id order, exactly');
        self::assertTrue(ChatSortKeyBackfillCommand::isFilled($this->em, (int) $conversation->getId()));
        self::assertGreaterThanOrEqual((int) $connection->fetchOne('SELECT MAX(sort_key) FROM nowo_chat_message WHERE conversation_id = ?', [$other->getConversation()->getId()]), (int) $connection->fetchOne('SELECT last_sort_key FROM nowo_chat_conversation WHERE id = ?', [$other->getConversation()->getId()]));

        // Again: nothing to do; a later native message sorts last.
        self::assertSame(0, $tester->execute(['--after-conversation' => '0']));
        self::assertStringContainsString('Filled the timeline position of 0 chat message(s)', $tester->getDisplay());
        $chat->send($ana, $other->getConversation(), 'newest');
        $others = $this->timelineIds((int) $other->getConversation()->getId());
        self::assertNotSame([], $others);
        self::assertSame(max($others), $others[count($others) - 1]);
    }

    public function testARowA244WorkerWroteAfterTheBackfillLandsBetweenItsNeighbours(): void
    {
        $ana          = $this->user('Ana');
        $chat         = $this->get(ChatService::class);
        $channel      = $this->createChannel($ana, 'general');
        $conversation = $channel->getConversation();
        for ($n = 1; $n <= 6; ++$n) {
            $chat->send($ana, $conversation, 'm' . $n);
        }
        $ids        = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $this->messagesOf($channel->getKey()));
        $count      = count($ids);
        $connection = $this->em->getConnection();
        // Rolling deploy: two rows written by 2.44 workers after the first backfill (no key), one of them with a clock
        // that went back a year; the rows around them have their keys.
        $connection->executeStatement('UPDATE nowo_chat_message SET sort_key = 0 WHERE id IN (?, ?)', [$ids[$count - 3], $ids[$count - 2]], [ParameterType::INTEGER, ParameterType::INTEGER]);
        $connection->executeStatement('UPDATE nowo_chat_message SET created_at = ? WHERE id = ?', ['2025-01-01 10:00:00', $ids[$count - 2]]);
        $keys   = static fn (): array => array_map(intval(...), $connection->fetchAllKeyValue('SELECT id, sort_key FROM nowo_chat_message WHERE conversation_id = ? ORDER BY id', [$conversation->getId()]));
        $before = $keys();

        $tester = new CommandTester(new ChatSortKeyBackfillCommand($this->em));
        self::assertSame(0, $tester->execute(['--batch' => '1']));
        self::assertStringContainsString('Filled the timeline position of 2 chat message(s)', $tester->getDisplay());
        $after = $keys();
        $low   = $after[$ids[$count - 4]];
        self::assertGreaterThan($low, $after[$ids[$count - 3]]);
        self::assertGreaterThan($after[$ids[$count - 3]], $after[$ids[$count - 2]], 'strict: above its neighbour below, even with an old clock');
        self::assertLessThan($after[$ids[$count - 1]], $after[$ids[$count - 2]], 'below its neighbour above');
        foreach ($before as $id => $value) {
            if ($value > 0) {
                self::assertSame($value, $after[$id], 'filled rows untouched');
            }
        }
        $timeline = $this->timelineIds((int) $conversation->getId());
        $sorted   = $timeline;
        sort($sorted);
        self::assertSame($sorted, $timeline, 'the id order, exactly');
    }

    public function testAConversationNotStoredYetNeverGivesKeyZero(): void
    {
        // An id given at persist time (a sequence, as on PostgreSQL) while the insert still waits for the flush.
        $pending = ChatConversation::channel('chatkit:pending');
        $this->em->persist($pending);
        (new ReflectionProperty(ChatConversation::class, 'id'))->setValue($pending, 987_654);
        self::assertSame(1_000, ChatSortKeys::next($this->em, $pending, 1_000));
        self::assertSame(1_001, ChatSortKeys::next($this->em, $pending, 1_000), 'strictly increasing in memory');
        self::assertSame(1_001, $pending->getLastSortKey(), 'inserted with the row');
        $this->em->detach($pending);

        // An id whose row is not there (yet): never 0.
        $missing = ChatConversation::channel('chatkit:missing');
        (new ReflectionProperty(ChatConversation::class, 'id'))->setValue($missing, 987_655);
        self::assertSame(2_000, ChatSortKeys::next($this->em, $missing, 2_000));
    }

    public function testHistoryRowsAreNeverTheBackfillsBounds(): void
    {
        $ana          = $this->user('Ana');
        $chat         = $this->get(ChatService::class);
        $channel      = $this->createChannel($ana, 'general');
        $conversation = $channel->getConversation();
        for ($n = 1; $n <= 5; ++$n) {
            $chat->send($ana, $conversation, 'm' . $n);
        }
        $ids        = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $this->messagesOf($channel->getKey()));
        $count      = count($ids);
        $connection = $this->em->getConnection();
        // A late native row (no key) with, right above it by id, a history row whose key is a source time years ago,
        // and right below it another one with a key in the future of every native row.
        $connection->executeStatement('UPDATE nowo_chat_message SET sort_key = 0 WHERE id = ?', [$ids[$count - 3]], [ParameterType::INTEGER]);
        $connection->executeStatement('UPDATE nowo_chat_message SET history = ?, sort_key = 5 WHERE id = ?', [true, $ids[$count - 2]], [ParameterType::BOOLEAN, ParameterType::INTEGER]);
        $connection->executeStatement('UPDATE nowo_chat_message SET history = ?, sort_key = ? WHERE id = ?', [true, PHP_INT_MAX - 10, $ids[$count - 4]], [ParameterType::BOOLEAN, ParameterType::INTEGER, ParameterType::INTEGER]);
        $keys = static fn (): array => array_map(intval(...), $connection->fetchAllKeyValue('SELECT id, sort_key FROM nowo_chat_message WHERE conversation_id = ? ORDER BY id', [$conversation->getId()]));

        $tester = new CommandTester(new ChatSortKeyBackfillCommand($this->em));
        self::assertSame(0, $tester->execute([]));
        $after = $keys();
        self::assertGreaterThan($after[$ids[$count - 5]], $after[$ids[$count - 3]], 'above its native neighbour below');
        self::assertLessThan($after[$ids[$count - 1]], $after[$ids[$count - 3]], 'below its native neighbour above, not below the history row');
        self::assertSame(5, $after[$ids[$count - 2]]);
    }

    /**
     * @return list<int> The conversation's message ids in timeline order
     */
    private function timelineIds(int $conversationId): array
    {
        return array_map(intval(...), $this->em->getConnection()->fetchFirstColumn('SELECT id FROM nowo_chat_message WHERE conversation_id = ? ORDER BY sort_key, id', [$conversationId]));
    }
}
