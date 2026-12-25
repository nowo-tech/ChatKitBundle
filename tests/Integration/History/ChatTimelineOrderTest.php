<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\History;

use Doctrine\DBAL\ArrayParameterType;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatDraft;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_map;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function intval;

/**
 * 2.45 (D1, D4, C1, FR-MG-002, FR-MG-006): every read orders and bounds by `(sort_key, id)`; history rows sit among the
 * natives by their time, page boundaries never skip nor repeat a row, and history is never unread, never "after", never
 * the newest of the list, never a "mark unread" cursor.
 */
final class ChatTimelineOrderTest extends ImportTestCase
{
    public function testPagingWalksTheTimelineOrderWithoutSkipsOrRepeats(): void
    {
        [$conversation, $natives, $history] = $this->interleaved(9, 8);
        $repository                         = $this->messages();
        $expected                           = $this->timeline($conversation);
        self::assertCount(count($natives) + count($history) + 1, $expected, 'with the channel line');

        foreach ([1, 2, 3, 4, 7] as $limit) {
            $seen   = [];
            $before = null;
            do {
                $page   = $repository->findPage($conversation, $limit, $before);
                $ids    = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $page);
                $seen   = array_merge($ids, $seen);
                $before = $ids[0] ?? null;
                $this->em->clear();
                $conversation = $this->reload($conversation);
            } while (count($page) === $limit);
            self::assertSame($expected, $seen, "limit {$limit}: every row once, in timeline order");
            self::assertSame($seen, array_values(array_unique($seen)));
        }
    }

    public function testCatchUpIsArrivalAndNeverHistory(): void
    {
        [$conversation, $natives] = $this->interleaved(4, 3);
        $after                    = $this->messages()->findPage($conversation, 50, null, $natives[0]);
        self::assertSame(array_slice($natives, 1), array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $after));
    }

    public function testHistoryIsNeverUnreadNorTheNewestNorAMarkUnreadCursor(): void
    {
        [$conversation, $natives, $history] = $this->interleaved(3, 4);
        $repository                         = $this->messages();
        $bob                                = $this->user('Bob');
        // Bob wrote nothing: the three natives of Ana and the channel line (no author) count, the history rows never.
        $unread = $repository->countUnreadByConversation((int) $bob->getId(), [(int) $conversation->getId()]);
        self::assertSame([(int) $conversation->getId() => 4], $unread);

        $latest = $repository->findLatestByConversationIds([(int) $conversation->getId()]);
        self::assertSame($natives[2], (int) $latest[(int) $conversation->getId()]->getId(), 'the newest native, not the history row with a higher id');
        self::assertSame($natives[2], (int) $repository->findLatest($conversation)?->getId());

        // "Mark unread from here" on the second native: the cursor is the first native, whatever history lies between.
        self::assertSame($natives[0], $repository->findIdBefore($conversation, $natives[1]));
        $timeline = $this->timeline($conversation);
        self::assertNull($repository->findIdBefore($conversation, $timeline[0]));
        // A history row as the anchor: the newest native before it in timeline order (C7 refuses it earlier).
        self::assertNotNull($repository->findIdBefore($conversation, $history[count($history) - 1]));
    }

    public function testThreadsOrderImportedRepliesByTimeAndKeepTheReadCursorOnNatives(): void
    {
        $ana          = $this->user('Ana');
        $channel      = $this->createChannel($ana, 'general');
        $chat         = $this->get(ChatService::class);
        $conversation = $channel->getConversation();
        $root         = $chat->send($ana, $conversation, 'root');
        $replies      = [];
        for ($n = 0; $n < 5; ++$n) {
            $replies[] = (int) $chat->post($ana, [new ChatDraft($conversation, 'r' . $n, $root)])[0]->getId();
        }
        $connection = $this->em->getConnection();
        $rootKey    = (int) $connection->fetchOne('SELECT sort_key FROM nowo_chat_message WHERE id = ?', [$root->getId()]);
        // Two imported replies placed before the natives (a merge moved them in after).
        $connection->executeStatement('UPDATE nowo_chat_message SET history = ?, sort_key = ? WHERE id = ?', [true, $rootKey + 1, $replies[3]]);
        $connection->executeStatement('UPDATE nowo_chat_message SET history = ?, sort_key = ? WHERE id = ?', [true, $rootKey + 2, $replies[4]]);
        $this->em->clear();
        $root = $this->em->find(ChatMessage::class, $root->getId());
        self::assertInstanceOf(ChatMessage::class, $root);
        $repository = $this->messages();
        $all        = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $repository->findReplies($root, 10));
        self::assertSame([$replies[3], $replies[4], $replies[0], $replies[1], $replies[2]], $all);
        $older = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $repository->findReplies($root, 10, $replies[0]));
        self::assertSame([$replies[3], $replies[4]], $older);
        self::assertSame([$replies[1], $replies[2]], array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $repository->findReplies($root, 10, null, $replies[0])));
        self::assertSame([(int) $root->getId() => $replies[2]], $repository->latestReplyIds([(int) $root->getId()]));
        self::assertSame([], $repository->findReplies($root, 10, null, $replies[2]));
    }

    /**
     * A channel with natives of Ana, then history rows (written after them, so higher ids) spread among them by time.
     *
     * @return array{ChatConversation, list<int>, list<int>}
     */
    private function interleaved(int $natives, int $history): array
    {
        $ana     = $this->user('Ana');
        $bob     = $this->user('Bob');
        $channel = $this->createChannel($ana, 'general', people: [$bob->getChatPublicId() => ChatChannelRole::Member]);
        $chat    = $this->get(ChatService::class);
        $ids     = [];
        for ($n = 0; $n < $natives; ++$n) {
            $ids[] = (int) $chat->send($ana, $channel->getConversation(), 'n' . $n)->getId();
        }
        $connection = $this->em->getConnection();
        $keys       = array_map(intval(...), $connection->fetchFirstColumn('SELECT sort_key FROM nowo_chat_message WHERE id IN (?) ORDER BY id', [$ids], [ArrayParameterType::INTEGER]));
        $rows       = [];
        for ($n = 0; $n < $history; ++$n) {
            $row = (int) $chat->send($ana, $channel->getConversation(), 'h' . $n)->getId();
            // Between two natives (or before the first), some with the same key as a native (ties go by id).
            $key = $n % 3 === 0 ? $keys[$n % count($keys)] : $keys[$n % count($keys)] - 1 - $n;
            $connection->executeStatement('UPDATE nowo_chat_message SET history = ?, sort_key = ? WHERE id = ?', [true, $key, $row]);
            $rows[] = $row;
        }
        $this->em->clear();

        return [$this->reload($channel->getConversation()), $ids, $rows];
    }

    /**
     * @return list<int> Top-level ids in timeline order
     */
    private function timeline(ChatConversation $conversation): array
    {
        return array_map(intval(...), $this->em->getConnection()->fetchFirstColumn('SELECT id FROM nowo_chat_message WHERE conversation_id = ? AND thread_root_id IS NULL ORDER BY sort_key, id', [$conversation->getId()]));
    }

    private function reload(ChatConversation $conversation): ChatConversation
    {
        $found = $this->em->find(ChatConversation::class, $conversation->getId());
        self::assertInstanceOf(ChatConversation::class, $found);

        return $found;
    }

    private function messages(): ChatMessageRepository
    {
        $repository = $this->em->getRepository(ChatMessage::class);
        self::assertInstanceOf(ChatMessageRepository::class, $repository);

        return $repository;
    }
}
