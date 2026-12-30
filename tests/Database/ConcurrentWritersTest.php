<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Database;

use Doctrine\DBAL\ParameterType;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Database\Support\LoadDatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use RuntimeException;

use function array_filter;
use function array_map;
use function array_unique;
use function is_resource;
use function json_decode;
use function microtime;
use function proc_close;
use function proc_open;
use function sort;
use function stream_get_contents;
use function substr;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * 1.30 (Beacon spec 239), ported from audit QD's stress run: two worker processes write one conversation at the same
 * time. On MySQL 1.29 lost about one send in fifteen to a deadlock (500) and left the worker with a closed entity
 * manager; 1.30 queues them on the conversation's row lock. Every call succeeds, and no worker is left with an open
 * transaction or a closed manager.
 */
final class ConcurrentWritersTest extends LoadDatabaseTestCase
{
    private const int CALLS = 60;

    public function testTwoSendersOnOneConversation(): void
    {
        $this->seed();
        [$a, $b] = $this->race('send');

        foreach ([$a, $b] as $writer) {
            self::assertSame(self::CALLS, $writer['ok'], 'failures: ' . json_encode($writer['failures']));
            self::assertSame(0, $writer['poisoned']);
            self::assertSame(0, $writer['closed']);
        }
        self::assertSame(1 + 2 * self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
    }

    public function testASenderAgainstReadsReactionsAndArchives(): void
    {
        $this->seed();
        [$a, $b] = $this->race('send', 'mixed');

        foreach ([$a, $b] as $writer) {
            self::assertSame(self::CALLS, $writer['ok'], 'failures: ' . json_encode($writer['failures']));
            self::assertSame(0, $writer['poisoned']);
            self::assertSame(0, $writer['closed']);
        }
    }

    /**
     * 1.35: the message menu's writes (save, unsave, mark unread, read with read times) against a sender of the same
     * conversation: every call succeeds, nothing is left open, and no message is saved twice.
     */
    public function testTheMessageMenuAgainstASender(): void
    {
        $this->seed();
        [$a, $b] = $this->race('send', 'menu');

        foreach ([$a, $b] as $writer) {
            self::assertSame(self::CALLS, $writer['ok'], 'failures: ' . json_encode($writer['failures']));
            self::assertSame(0, $writer['poisoned']);
            self::assertSame(0, $writer['closed']);
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM (SELECT message_id FROM nowo_chat_saved_message GROUP BY user_id, message_id HAVING COUNT(*) > 1) d'));
    }

    /**
     * 1.35 (audit TK I3): the same user saving the same message from two workers at the cap: one row, no failure.
     */
    public function testTwoSavesAtTheCap(): void
    {
        $this->seed();
        [$a, $b] = $this->race('savecap', 'savecap');
        $this->assertClean($a, $b);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_saved_message'));
    }

    /**
     * 1.35 (audit TK-7): "mark unread" in one tab against reads in another: no lost update, and the receipt other
     * people see is never behind the reader's own read cursor.
     */
    public function testMarkUnreadAgainstReads(): void
    {
        $this->seed();
        $this->moreMessages(3);
        [$a, $b] = $this->race('unread', 'readonly');
        $this->assertClean($a, $b);
        $row = $this->connection()->fetchAssociative('SELECT last_read_message_id, receipt_message_id FROM nowo_chat_participant WHERE user_id = (SELECT id FROM test_user WHERE name = ?)', ['luis']);
        self::assertIsArray($row);
        self::assertTrue($row['receipt_message_id'] === null || (int) $row['receipt_message_id'] >= (int) $row['last_read_message_id'], (string) json_encode($row));
    }

    /**
     * 1.35 (audit TK-4): "Share read times" turned off and on against reads: every call succeeds, nothing is left open.
     */
    public function testOptOutAgainstReads(): void
    {
        $this->seed();
        [$a, $b] = $this->race('optout', 'readonly');
        $this->assertClean($a, $b);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT share_read_times FROM nowo_chat_user_settings WHERE user_id = (SELECT id FROM test_user WHERE name = ?)', ['luis']));
    }

    /**
     * 1.36 (REQ-RUNTIME-003 rule 7): two workers send the same forward under one `Idempotency-Key`: one copy, and every
     * call answers (the second one with the first one's copy).
     */
    public function testOneForwardUnderOneKey(): void
    {
        $this->seed();
        [$a, $b] = $this->race('forward', 'forward');
        $this->assertClean($a, $b);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE forwarded = ?', [true], [ParameterType::BOOLEAN]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_idempotency'));
    }

    /**
     * 1.36: concurrent replies in one thread (and a sender in the conversation): the root counts every reply.
     */
    public function testConcurrentRepliesKeepTheCount(): void
    {
        $this->seed();
        [$a, $b] = $this->race('thread', 'thread');
        $this->assertClean($a, $b);
        $root = $this->connection()->fetchAssociative('SELECT id, thread_reply_count FROM nowo_chat_message WHERE thread_root_id IS NULL ORDER BY id LIMIT 1');
        self::assertIsArray($root);
        self::assertSame(2 * self::CALLS, (int) $root['thread_reply_count']);
        self::assertSame(2 * self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id = ?', [$root['id']]));
    }

    /**
     * 2.42 (spec 027): two people broadcast (and reply) in one thread at once: the count holds, every broadcast reply
     * is flagged once and is in the timeline, the plain ones are not, and the reader's unread count is the timeline's.
     */
    public function testBroadcastRepliesOfTwoPeopleInOneThread(): void
    {
        $this->seed();
        [$a, $b] = $this->race('bcast', 'bcast');
        $this->assertClean($a, $b);
        $root = $this->connection()->fetchAssociative('SELECT id, conversation_id, thread_reply_count FROM nowo_chat_message WHERE thread_root_id IS NULL ORDER BY id LIMIT 1');
        self::assertIsArray($root);
        self::assertSame(2 * self::CALLS, (int) $root['thread_reply_count']);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id = ? AND thread_broadcast = ?', [$root['id'], true], [ParameterType::INTEGER, ParameterType::BOOLEAN]));
        $this->em->clear();
        $conversation = $this->em->find(ChatConversation::class, (int) $root['conversation_id']) ?? self::fail('conversation');
        $page         = $this->get(ChatMessageRepository::class)->findPage($conversation, 500);
        self::assertCount(1 + self::CALLS, $page, 'the root and every broadcast reply');
        // Ana's unread: Luis's broadcast replies after her own last broadcast (a broadcast moves its author's read cursor,
        // as a send does); her own and the plain replies never count.
        $ana      = $this->em->getRepository(TestUser::class)->findOneBy(['name' => 'ana']) ?? self::fail('ana');
        $luis     = $this->em->getRepository(TestUser::class)->findOneBy(['name' => 'luis']) ?? self::fail('luis');
        $cursor   = (int) $this->connection()->fetchOne('SELECT COALESCE(last_read_message_id, 0) FROM nowo_chat_participant WHERE conversation_id = ? AND user_id = ?', [$root['conversation_id'], ChatUserReferences::key($ana)]);
        $expected = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE conversation_id = ? AND thread_broadcast = ? AND author_id = ? AND id > ?', [$root['conversation_id'], true, ChatUserReferences::key($luis), $cursor], [ParameterType::INTEGER, ParameterType::BOOLEAN, ParameterType::STRING, ParameterType::INTEGER]);
        self::assertGreaterThan(0, $cursor);
        $unread = $this->get(ChatMessageRepository::class)->countUnreadByConversation((string) ChatUserReferences::key($ana), [(int) $root['conversation_id']]);
        self::assertSame($expected, $unread[(int) $root['conversation_id']] ?? 0);
    }

    /**
     * 2.42 (spec 027): two people broadcast in two conversations at once: neither waits for nor touches the other.
     */
    public function testBroadcastRepliesOfDifferentPeopleInDifferentConversations(): void
    {
        $this->seed();
        $ana  = $this->em->getRepository(TestUser::class)->findOneBy(['name' => 'ana']) ?? self::fail('ana');
        $bea  = $this->user('bea');
        $chat = $this->get(ChatService::class);
        $chat->send($ana, $chat->openDirect($ana, $bea), 'seed two');
        [$a, $b] = $this->race('bcastab', 'bcastab');
        $this->assertClean($a, $b);
        foreach ($this->connection()->fetchAllAssociative('SELECT id, thread_reply_count FROM nowo_chat_message WHERE thread_root_id IS NULL ORDER BY id') as $root) {
            self::assertSame(self::CALLS, (int) $root['thread_reply_count']);
            self::assertSame(self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id = ? AND thread_broadcast = ?', [$root['id'], true], [ParameterType::INTEGER, ParameterType::BOOLEAN]));
        }
        // Ana has read neither: each conversation counts its broadcast replies (the plain timeline rule plus branch B).
        $this->em->clear();
        $ids    = array_map('intval', $this->connection()->fetchFirstColumn("SELECT id FROM nowo_chat_conversation WHERE kind = 'direct' ORDER BY id"));
        $unread = $this->get(ChatMessageRepository::class)->countUnreadByConversation((string) ChatUserReferences::key($ana), $ids);
        foreach ($ids as $id) {
            self::assertSame(self::CALLS, $unread[$id] ?? 0);
        }
    }

    /**
     * 1.36: concurrent edits of one message: each previous text is kept once, none is lost.
     */
    public function testConcurrentEditsKeepEveryPreviousText(): void
    {
        $this->seed();
        [$a, $b] = $this->race('edit', 'edit');
        $this->assertClean($a, $b);
        $texts = $this->connection()->fetchFirstColumn('SELECT body FROM nowo_chat_message_revision ORDER BY id');
        $final = (string) $this->connection()->fetchOne('SELECT body FROM nowo_chat_message WHERE thread_root_id IS NULL ORDER BY id LIMIT 1');
        $all   = [...$texts, $final];
        sort($all);
        $expected = ['seed'];
        for ($i = 0; $i < self::CALLS; ++$i) {
            $expected[] = 'a edit ' . $i;
            $expected[] = 'b edit ' . $i;
        }
        sort($expected);
        self::assertSame($expected, $all);
    }

    /**
     * 1.36 (audit UB-4): two workers delete the same replies: each delete counts once on the root.
     */
    public function testTheSameRepliesDeletedTwice(): void
    {
        $this->seed();
        $this->replies(self::CALLS);
        [$a, $b] = $this->race('delreply', 'delreply');
        $this->assertClean($a, $b);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT thread_reply_count FROM nowo_chat_message WHERE thread_root_id IS NULL ORDER BY id LIMIT 1'));
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id IS NOT NULL AND deleted_at IS NOT NULL'));
    }

    /**
     * 1.36 (audit UB-4): replies racing the deletion of their root: none lands after it, and the count matches.
     */
    public function testRepliesAgainstTheDeletionOfTheirRoot(): void
    {
        $this->seed();
        [$a, $b] = $this->race('thread', 'delroot');
        $this->assertClean($a, $b);
        $root = $this->connection()->fetchAssociative('SELECT id, thread_reply_count, deleted_at FROM nowo_chat_message WHERE thread_root_id IS NULL ORDER BY id LIMIT 1');
        self::assertIsArray($root);
        self::assertNotNull($root['deleted_at']);
        self::assertSame((int) $root['thread_reply_count'], (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id = ?', [$root['id']]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id = ? AND created_at > ?', [$root['id'], $root['deleted_at']]));
    }

    /**
     * 2.42 (audit ZPN-5): broadcast replies racing the deletion of their root: none lands after it, the count matches,
     * and the timeline keeps exactly the live broadcast replies (their context row says the root is gone).
     */
    public function testBroadcastRepliesAgainstTheDeletionOfTheirRoot(): void
    {
        $this->seed();
        [$a, $b] = $this->race('bcast', 'delroot');
        $this->assertClean($a, $b);
        $root = $this->connection()->fetchAssociative('SELECT id, conversation_id, thread_reply_count, deleted_at FROM nowo_chat_message WHERE thread_root_id IS NULL ORDER BY id LIMIT 1');
        self::assertIsArray($root);
        self::assertNotNull($root['deleted_at']);
        self::assertSame((int) $root['thread_reply_count'], (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id = ?', [$root['id']]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id = ? AND created_at > ?', [$root['id'], $root['deleted_at']]));
        $live = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE thread_root_id = ? AND thread_broadcast = ? AND deleted_at IS NULL', [$root['id'], true], [ParameterType::INTEGER, ParameterType::BOOLEAN]);
        $this->em->clear();
        $conversation = $this->em->find(ChatConversation::class, (int) $root['conversation_id']) ?? self::fail('conversation');
        $page         = $this->get(ChatMessageRepository::class)->findPage($conversation, 500);
        self::assertCount($live, array_filter($page, static fn (ChatMessage $message): bool => $message->isThreadBroadcast()));
    }

    /**
     * 2.0 (REQ-RUNTIME-003): two workers purge the same channel conversations at the same moment
     * (ChatMessagingInterface::purgeChannel()): every call answers (one deletes, the other finds nothing), nothing is
     * left open, and nothing of the purged conversations is left behind.
     */
    public function testTheSameConversationsPurgedTwiceAtOnce(): void
    {
        $this->seed();
        $this->rooms(self::CALLS);
        [$a, $b] = $this->race('purge', 'purge');
        $this->assertClean($a, $b);
        $sql = $this->connection();
        self::assertSame(0, (int) $sql->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE channel_key LIKE 'room:race-%'"));
        self::assertSame(1, (int) $sql->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation'), 'the direct conversation stays');
        foreach (['nowo_chat_message' => 'conversation_id', 'nowo_chat_participant' => 'conversation_id'] as $table => $column) {
            self::assertSame(0, (int) $sql->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . ' NOT IN (SELECT id FROM nowo_chat_conversation)'), $table);
        }
        foreach (['nowo_chat_message_mention', 'nowo_chat_reaction'] as $table) {
            self::assertSame(0, (int) $sql->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE message_id NOT IN (SELECT id FROM nowo_chat_message)'), $table);
        }
        self::assertSame(1, (int) $sql->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'), 'the direct conversation keeps its message');
    }

    /**
     * 2.5 (client API v1 writes, REQ-RUNTIME-003): two workers send the same messages under the same Idempotency-Keys
     * (a client's retry racing its first attempt): one message per key, and every call answers (201 or the replay).
     */
    public function testClientApiDuplicateSendsUnderRetry(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capisend', 'capisend');
        $this->assertClean($a, $b);
        self::assertSame(1 + self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(DISTINCT body) FROM nowo_chat_message WHERE body LIKE 'same %'"));
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_idempotency WHERE idempotency_key LIKE 'client:%'"));
    }

    /**
     * 2.5: one person's reaction set from one worker and set and removed in turn from another (two devices): never two
     * rows, every call answers.
     */
    public function testClientApiConcurrentReactions(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capireact', 'capireact');
        $this->assertClean($a, $b);
        self::assertLessThanOrEqual(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_reaction'));
    }

    /**
     * 2.5: two people send to each other through the client API at the same moment: every message is stored, and each
     * sender's read cursor is at least at their own newest message (never set back by the other's commit), so the
     * unread counters count exactly the other person's newer messages.
     */
    public function testClientApiUnreadCountersOfTwoSenders(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capichat', 'capichat');
        $this->assertClean($a, $b);
        $sql = $this->connection();
        self::assertSame(1 + 2 * self::CALLS, (int) $sql->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
        foreach (['ana', 'luis'] as $name) {
            $user   = (int) $sql->fetchOne('SELECT id FROM test_user WHERE name = ?', [$name]);
            $own    = (int) $sql->fetchOne('SELECT MAX(id) FROM nowo_chat_message WHERE author_id = ?', [$user]);
            $cursor = (int) $sql->fetchOne('SELECT last_read_message_id FROM nowo_chat_participant WHERE user_id = ?', [$user]);
            self::assertGreaterThanOrEqual($own, $cursor, $name);
        }
    }

    /**
     * 2.28 (REQ-RUNTIME-003): two devices of one person open the same direct conversations at the same moment, each with its
     * own keys: one conversation (and two participants) per pair, every call answers, and exactly one 201 per pair.
     */
    public function testClientApiConcurrentOpensOfOnePair(): void
    {
        $this->seedPeople();
        [$a, $b] = $this->race('capidirect', 'capidirect');
        $this->assertOpenedOnce($a, $b);
        self::assertSame(self::CALLS, ($a['created'] ?? 0) + ($b['created'] ?? 0));
        self::assertSame(2 * self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_idempotency WHERE idempotency_key LIKE 'client:%'"));
    }

    /**
     * 2.28: the same opens under the same keys (a retry racing its first attempt): both attempts answer 201.
     */
    public function testClientApiConcurrentOpensUnderOneKey(): void
    {
        $this->seedPeople();
        [$a, $b] = $this->race('capidirectkey', 'capidirectkey');
        $this->assertOpenedOnce($a, $b);
        self::assertSame([self::CALLS, self::CALLS], [$a['created'] ?? 0, $b['created'] ?? 0]);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_idempotency WHERE idempotency_key LIKE 'client:%'"));
    }

    /**
     * 2.6 (spec 259): messages with typed cards sent while another worker deletes them: every call answers, a deleted
     * message keeps no card token (its tombstone holds no body), and every live card message is whole.
     */
    public function testCardSendsAgainstDeletes(): void
    {
        $this->seed();
        [$a, $b] = $this->race('cardsend', 'carddel');
        $this->assertClean($a, $b);
        $sql = $this->connection();
        self::assertSame(0, (int) $sql->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE deleted_at IS NOT NULL AND body LIKE '%(note:%'"));
        self::assertSame(self::CALLS, (int) $sql->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE body LIKE 'card %' OR deleted_at IS NOT NULL"));
        foreach ($sql->fetchFirstColumn("SELECT body FROM nowo_chat_message WHERE deleted_at IS NULL AND body LIKE 'card %'") as $body) {
            self::assertMatchesRegularExpression('/^card (\d+)\n\n#\[…\]\(note:n\1\)$/u', (string) $body);
        }
    }

    /**
     * 2.6 (spec 259): a reader renders the cards of the newest messages while another worker deletes them (render reads
     * lock nothing): every read answers, and a deleted message never shows a card.
     */
    public function testCardReadsAgainstDeletes(): void
    {
        $this->seed();
        // Readers against the sends first, then against the deletes of what was sent.
        [$a, $b] = $this->race('cardsend', 'cardread');
        $this->assertClean($a, $b);
        [$a, $b] = $this->race('cardread', 'carddel');
        $this->assertClean($a, $b);
    }

    /**
     * 2.30 (two devices): the client API's "mark unread" and reads on one device against reads on the other: every call
     * answers, nothing is left open, and the receipt other people see is never behind Luis's own read cursor.
     */
    public function testClientApiMarkUnreadAgainstReadsOnTwoDevices(): void
    {
        $this->seed();
        $this->moreMessages(3);
        [$a, $b] = $this->race('capiunread', 'capiread');
        $this->assertClean($a, $b);
        $row = $this->connection()->fetchAssociative('SELECT last_read_message_id, receipt_message_id FROM nowo_chat_participant WHERE user_id = (SELECT id FROM test_user WHERE name = ?)', ['luis']);
        self::assertIsArray($row);
        self::assertNotNull($row['last_read_message_id']);
        self::assertTrue($row['receipt_message_id'] === null || (int) $row['receipt_message_id'] >= (int) $row['last_read_message_id'], (string) json_encode($row));
    }

    /**
     * 2.30 (two devices): the client API's thread read marker from two workers, one over the replies oldest first, the
     * other newest first: one row, never moved back, ending on the newest reply.
     */
    public function testClientApiThreadReadOnTwoDevices(): void
    {
        $this->seed();
        $this->replies(6);
        [$a, $b] = $this->race('capithread', 'capithread');
        $this->assertClean($a, $b);
        // Luis's row (Ana, who wrote the replies, has her own).
        $luis = 'SELECT id FROM test_user WHERE name = ?';
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_thread_read WHERE user_id = (' . $luis . ')', ['luis']));
        self::assertSame(
            (int) $this->connection()->fetchOne('SELECT MAX(id) FROM nowo_chat_message WHERE thread_root_id IS NOT NULL'),
            (int) $this->connection()->fetchOne('SELECT last_read_reply_id FROM nowo_chat_thread_read WHERE user_id = (' . $luis . ')', ['luis']),
        );
    }

    /**
     * 2.32 (client API message tools): two workers pin the same messages at the same moment under their own
     * `Idempotency-Key`s: every message is pinned once, with one "pinned a message" line each (the message is read
     * again under the conversation's row lock).
     */
    public function testClientApiPinsOfTheSameMessagesAtOnce(): void
    {
        $this->seed();
        $this->moreMessages(self::CALLS);
        [$a, $b] = $this->race('capipin', 'capipin');
        $this->assertClean($a, $b);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE kind = 'pin'"));
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE pinned_at IS NOT NULL'));
        self::assertSame(2 * self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_idempotency WHERE idempotency_key LIKE 'client:%'"));
    }

    /**
     * 2.32: two workers save and unsave the same message for the same person: never two rows.
     */
    public function testClientApiSavesOfTheSameMessageAtOnce(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capisave', 'capisave');
        $this->assertClean($a, $b);
        self::assertLessThanOrEqual(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_saved_message'));
    }

    /**
     * 2.38.1 (audit ZPD-I4): both workers save and unsave the same message for the same person in turn, many times: every
     * save meets the rows the unsaves left (not purged yet on MySQL / MariaDB). Before 2.38.1 two such saves deadlocked
     * on their duplicate checks (409); now they queue on the conversation's row. Never two rows, every call answers.
     */
    public function testClientApiSavesAndUnsavesInTurn(): void
    {
        $this->seed();
        $calls   = 10 * self::CALLS;
        [$a, $b] = $this->race('capisaveflip', 'capisaveflip', $calls);
        foreach ([$a, $b] as $writer) {
            self::assertSame($calls, $writer['ok'], 'failures: ' . json_encode($writer['failures']));
            self::assertSame(0, $writer['poisoned']);
            self::assertSame(0, $writer['closed']);
        }
        self::assertLessThanOrEqual(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_saved_message'));
    }

    /**
     * 2.34 (the person): both workers add the same quick replies under the same keys at the same moment (a double tap,
     * a retry racing its first attempt): one row per key, never a duplicate.
     */
    public function testClientApiDoubleAddsOfAQuickReply(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capiqr', 'capiqr');
        $this->assertClean($a, $b);
        self::assertSame(40, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_quick_reply'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM (SELECT title FROM nowo_chat_quick_reply GROUP BY title HAVING COUNT(*) > 1) d'));
        self::assertSame(40, (int) ($a['created'] ?? 0) + (int) ($b['created'] ?? 0), 'one 201 per key');
    }

    /**
     * 2.34 (the person): two devices add quick replies past the cap at the same moment: the count runs under the
     * person's row lock, so the cap of 50 holds.
     */
    public function testClientApiQuickRepliesKeepTheCapUnderARace(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capiqrcap', 'capiqrcap');
        $this->assertClean($a, $b);
        self::assertSame(50, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_quick_reply'));
    }

    /**
     * 2.34 (the person): two devices change different settings at the same moment, starting without a settings row:
     * one row, and both last changes are kept.
     */
    public function testClientApiSettingsFromTwoDevicesLoseNothing(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capiset', 'capiset');
        $this->assertClean($a, $b);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_user_settings'));
        self::assertSame(['ctrl_enter', self::CALLS - 1], [(string) $this->connection()->fetchOne('SELECT send_key FROM nowo_chat_user_settings'), (int) $this->connection()->fetchOne('SELECT volume FROM nowo_chat_user_settings')]);
    }

    /**
     * 2.35 (pinned links): two devices pin links past `links.max_pinned` at the same moment, each with its own keys: the
     * count runs again under the conversation's row lock, so the cap of 20 holds.
     */
    public function testClientApiPinnedLinksKeepTheCapUnderARace(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capilinkcap', 'capilinkcap');
        $this->assertClean($a, $b);
        self::assertSame(20, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation_link'));
    }

    /**
     * 2.35 (pinned links): both workers pin the same links under the same keys at the same moment (a double tap, a retry
     * racing its first attempt): one link per key, one 201 per key.
     */
    public function testClientApiDoubleAddsOfAPinnedLink(): void
    {
        $this->seed();
        [$a, $b] = $this->race('capilinkkey', 'capilinkkey');
        $this->assertClean($a, $b);
        self::assertSame(15, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation_link'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM (SELECT url FROM nowo_chat_conversation_link GROUP BY url HAVING COUNT(*) > 1) d'));
        self::assertSame(15, (int) ($a['created'] ?? 0) + (int) ($b['created'] ?? 0), 'one 201 per key');
    }

    /**
     * 2.35 (pinned links): one device changes the pinned links while another removes them: every call answers (a change
     * after the removal is a 404, read again under the conversation's row lock), and every link ends removed.
     */
    public function testClientApiPinnedLinkChangesAgainstRemovals(): void
    {
        $this->seed();
        $this->pinnedLinks(20);
        [$a, $b] = $this->race('capilinkedit', 'capilinkdel');
        $this->assertClean($a, $b);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation_link'));
    }

    /**
     * 2.35 (audit ZOX-v-M1): two workers pin the first link of different new conversations at the same moment (their
     * index ranges are neighbours): no deadlock, every call answers 201.
     */
    public function testClientApiFirstPinnedLinksOfDifferentConversations(): void
    {
        $this->seedFresh(true);
        [$a, $b] = $this->race('capilinkfirst', 'capilinkfirst');
        $this->assertClean($a, $b);
        self::assertSame(2 * self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation_link'));
        self::assertSame(2 * self::CALLS, ($a['created'] ?? 0) + ($b['created'] ?? 0));
    }

    /**
     * 2.35 (audit ZOX-v-M1): two new people add their first quick reply at the same moment: no deadlock, every call
     * answers 201.
     */
    public function testClientApiFirstQuickRepliesOfDifferentPeople(): void
    {
        $this->seedFresh(false);
        [$a, $b] = $this->race('capiqrfirst', 'capiqrfirst');
        $this->assertClean($a, $b);
        self::assertSame(2 * self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_quick_reply'));
        self::assertSame(2 * self::CALLS, ($a['created'] ?? 0) + ($b['created'] ?? 0));
    }

    /**
     * 2.35 (audit ZOX-L3): the dock removes the pinned links while a device removes the same links through the client
     * API: both paths read the link again under the conversation's row lock, so every link is removed once (the loser
     * gets the 404) and every call answers.
     */
    public function testDockAndClientApiRemovalsOfAPinnedLink(): void
    {
        $this->seed();
        $this->pinnedLinks(20);
        [$a, $b] = $this->race('linkdockdel', 'capilinkdel');
        $this->assertClean($a, $b);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation_link'));
        self::assertLessThanOrEqual(20, (int) ($a['created'] ?? 0), 'the dock removed each link at most once');
    }

    /**
     * 2.36 (own support tickets): two workers open support and choose the topic for different new people at the same
     * moment (first drafts, participant rows and tickets into neighbouring index ranges, one ticket counter): no
     * deadlock, every call answers, every ticket has its own number and one "ticket opened" line.
     */
    public function testClientApiFirstTicketsOfDifferentPeople(): void
    {
        $this->seedFresh(false);
        [$a, $b] = $this->race('capisupfirst', 'capisupfirst');
        $this->assertClean($a, $b);
        $this->assertTickets(2 * self::CALLS);
        self::assertSame(2 * self::CALLS, ($a['created'] ?? 0) + ($b['created'] ?? 0), 'one new draft per person');
    }

    /**
     * 2.36: both workers open support and choose the topic for the same people under the same keys (a double tap, a
     * retry racing its first attempt): one draft and one ticket per person, one 201 per key.
     */
    public function testClientApiTicketsUnderOneKey(): void
    {
        $this->seedPeople();
        [$a, $b] = $this->race('capisupkey', 'capisupkey');
        $this->assertClean($a, $b);
        $this->assertTickets(self::CALLS);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support'"), 'one draft per person');
        self::assertSame(self::CALLS, ($a['created'] ?? 0) + ($b['created'] ?? 0), 'one 201 per key');
    }

    /**
     * 2.36 (Q4): a client chooses the topic of each person's draft while the dock chooses another one at the same moment:
     * the row is read again under its lock, so every draft is opened once (one number, one "ticket opened" line).
     */
    public function testClientApiAndDockTopicsOfOneDraft(): void
    {
        $this->seedSupport(false);
        [$a, $b] = $this->race('capisuptopic', 'supdocktopic');
        $this->assertClean($a, $b);
        $this->assertTickets(self::CALLS);
    }

    /**
     * 2.36 (Q5): each person reopens their resolved ticket from a client while an agent closes it: the read-only rule
     * runs again under the ticket's row lock, so every ticket ends closed (a reopen after the close is `422 read_only`).
     */
    public function testClientApiReopensAgainstAnAgentsClose(): void
    {
        $this->seedSupport(true);
        [$a, $b] = $this->race('capisupreopen', 'supclose');
        $this->assertClean($a, $b);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support' AND support_status = 'closed'"), 'no ticket reopened after its close');
    }

    /**
     * 2.36 (audit ZOY-L1): each person continues their resolved ticket from a client with their draft (which holds a
     * message) while the dock chooses a topic of that draft: the draft is read again under a shared lock after the
     * ticket's, so a draft opened meanwhile keeps its lines; every ticket holds exactly one "ticket opened" line.
     */
    public function testClientApiResumesAgainstATopicChoiceOfTheDraft(): void
    {
        $this->seedSupport(true, true);
        [$a, $b] = $this->race('capisupresume', 'supdocktopic');
        $this->assertClean($a, $b);
        $this->assertTickets(2 * self::CALLS);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE body LIKE 'typed %'"), 'every typed message is kept');
    }

    /**
     * 2.36 (audit ZOY-L1): people continue their tickets at once, each with a draft that holds a message (the move is
     * an UPDATE of message rows in neighbouring index ranges; worker a even, worker b odd people): no deadlock, every
     * draft emptied into its own ticket, every ticket open.
     */
    public function testClientApiResumesOfDifferentPeople(): void
    {
        $this->seedSupport(true, true);
        [$a, $b] = $this->race('capisupresumeab', 'capisupresumeab');
        $this->assertClean($a, $b);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support' AND ticket_number IS NOT NULL AND support_status = 'open'"), 'every ticket continued');
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message m JOIN nowo_chat_conversation c ON c.id = m.conversation_id WHERE c.kind = 'support' AND c.ticket_number IS NULL"), 'every draft emptied');
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message m JOIN nowo_chat_conversation c ON c.id = m.conversation_id WHERE m.body LIKE 'typed %' AND c.ticket_number IS NOT NULL"), 'each typed message in a ticket');
    }

    /**
     * 2.37 (the agents' inbox): two agents assign each ticket to the same agent at the same moment with their own keys:
     * the row is read again under its lock, so every ticket is assigned once (one "assigned" line, no deadlock).
     */
    public function testClientApiTwoAgentsAssignOneTicket(): void
    {
        $this->seedAgentTickets();
        [$a, $b] = $this->race('capiagassign', 'capiagassign');
        $this->assertClean($a, $b);
        $zed = $this->em->getRepository(TestUser::class)->findOneBy(['name' => 'Agent Zed']) ?? self::fail('Agent Zed');
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support' AND assignee_id = ?", [$zed->getId()]), 'every ticket assigned');
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE body = 'support.bot.assigned'"), 'one "assigned" line per ticket');
    }

    /**
     * 2.37: two agents assign different tickets to themselves at once (worker a the even people's, worker b the odd
     * ones; bot lines into neighbouring index ranges): no deadlock, every ticket assigned to its own agent once.
     */
    public function testClientApiAgentsAssignDifferentTickets(): void
    {
        $this->seedAgentTickets();
        [$a, $b] = $this->race('capiagassignab', 'capiagassignab');
        $this->assertClean($a, $b);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support' AND assignee_id IS NOT NULL"), 'every ticket assigned');
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE body = 'support.bot.assigned'"));
        foreach ($this->connection()->fetchAllAssociative("SELECT o.name AS owner, a.name AS agent FROM nowo_chat_conversation c JOIN test_user o ON o.id = c.support_owner_id JOIN test_user a ON a.id = c.assignee_id WHERE c.kind = 'support'") as $row) {
            self::assertSame((int) substr((string) $row['owner'], 6) % 2 === 0 ? 'Agent Zed' : 'Agent Yan', $row['agent'], 'each ticket assigned by its own worker');
        }
    }

    /**
     * 2.37: one agent closes each resolved ticket while another reopens it: both changes queue on the ticket's row lock,
     * every ticket gets exactly two status lines and ends in the status of its last one.
     */
    public function testClientApiCloseAgainstReopen(): void
    {
        $this->seedAgentTickets();
        [$a, $b] = $this->race('capiagclose', 'capiagreopen');
        $this->assertClean($a, $b);
        self::assertSame(2 * self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE body IN ('support.bot.status_closed', 'support.bot.status_open')"));
        $mismatched = (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM nowo_chat_conversation c WHERE c.kind = 'support' AND CONCAT('support.bot.status_', c.support_status) <> (SELECT m.body FROM nowo_chat_message m WHERE m.conversation_id = c.id AND m.body LIKE 'support.bot.status_%' ORDER BY m.id DESC LIMIT 1)",
        );
        self::assertSame(0, $mismatched, 'every ticket in the status of its last line');
    }

    /**
     * 2.37: one agent sets each ticket waiting while another assigns it: neither change is lost (the row is read again
     * under its lock before each change is written).
     */
    public function testClientApiStatusAgainstAssign(): void
    {
        $this->seedAgentTickets();
        [$a, $b] = $this->race('capiagstatus', 'capiagassign');
        $this->assertClean($a, $b);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support' AND support_status = 'waiting' AND assignee_id IS NOT NULL"), 'every ticket waiting and assigned');
    }

    /**
     * 2.37 (audit ZOZ-I6): one agent changes each ticket's topic while another sets it waiting: neither change is lost.
     */
    public function testClientApiTopicAgainstStatus(): void
    {
        $this->seedAgentTickets();
        [$a, $b] = $this->race('capiagtopic', 'capiagstatus');
        $this->assertClean($a, $b);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support' AND support_status = 'waiting' AND ticket_topic = 'incident'"), 'every ticket waiting with the new topic');
    }

    /**
     * 2.37 (audit ZOZ-L2): the dock's resolve button against an agent's close through the client API. The button decides
     * on the row read again under its lock and only resolves an open or waiting ticket: every ticket ends closed, in the
     * status of its last line.
     */
    public function testDockResolveAgainstClose(): void
    {
        $this->seedAgentTickets();
        $agent   = $this->em->getRepository(TestUser::class)->findOneBy(['name' => 'Agent Zed']) ?? self::fail('agent');
        $tickets = $this->get(ChatSupportTickets::class);
        foreach ($this->em->getRepository(ChatConversation::class)->findBy(['kind' => 'support']) as $ticket) {
            $tickets->changeStatus($agent, $ticket, SupportStatus::Open, true);
        }
        [$a, $b] = $this->race('dockresolve', 'capiagclose');
        $this->assertClean($a, $b);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support' AND support_status = 'closed'"), 'a close is never undone by the button');
        $mismatched = (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM nowo_chat_conversation c WHERE c.kind = 'support' AND CONCAT('support.bot.status_', c.support_status) <> (SELECT m.body FROM nowo_chat_message m WHERE m.conversation_id = c.id AND m.body LIKE 'support.bot.status_%' ORDER BY m.id DESC LIMIT 1)",
        );
        self::assertSame(0, $mismatched, 'every ticket in the status of its last line');
    }

    /**
     * 2.33 (client API forward): one worker forwards messages while the other deletes them. Every call answers (a
     * forward after the delete is a 404), no lock cycle forms (the source is locked after the conversation), and every
     * copy is one 201 answer.
     */
    public function testClientApiForwardsAgainstDeletesOfTheSource(): void
    {
        $this->seed();
        $this->moreMessages(self::CALLS);
        [$a, $b] = $this->race('capifwd', 'capifwddel');
        $this->assertClean($a, $b);
        self::assertSame(self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE forwarded = ? AND deleted_at IS NOT NULL', [false], [ParameterType::BOOLEAN]), 'every source was deleted');
        self::assertSame((int) ($a['created'] ?? 0), (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE forwarded = ?', [true], [ParameterType::BOOLEAN]));
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE forwarded = ? AND body NOT LIKE 'more %'", [true], [ParameterType::BOOLEAN]), 'no copy of a tombstone');
    }

    /**
     * 2.33 (audit ZOV-M1): two workers forward the same messages into two different conversations at the same moment.
     * Each copy's foreign key holds a shared lock on the source and the source is read again under a shared lock: no
     * deadlock, every forward writes its copy.
     */
    public function testClientApiForwardsOfOneSourceIntoDifferentConversations(): void
    {
        $this->seed();
        $this->moreMessages(self::CALLS);
        $chat = $this->get(ChatService::class);
        $ana  = $this->em->getRepository(TestUser::class)->findOneBy(['name' => 'ana']) ?? self::fail('ana');
        $chat->send($ana, $chat->openDirect($ana, $this->user('bea')), 'hi bea');
        [$a, $b] = $this->race('capifwd2', 'capifwd2');
        $this->assertClean($a, $b);
        self::assertSame(2 * self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message WHERE forwarded = ?', [true], [ParameterType::BOOLEAN]));
    }

    /**
     * @param array{ok: int, failures: array<string, int>, poisoned: int, closed: int, created?: int} ...$writers
     */
    private function assertClean(array ...$writers): void
    {
        foreach ($writers as $writer) {
            self::assertSame(self::CALLS, $writer['ok'], 'failures: ' . json_encode($writer['failures']));
            self::assertSame(0, $writer['poisoned']);
            self::assertSame(0, $writer['closed']);
        }
    }

    private function moreMessages(int $count): void
    {
        $chat  = $this->get(ChatService::class);
        $users = $this->em->getRepository(TestUser::class);
        $ana   = $users->findOneBy(['name' => 'ana']) ?? self::fail('ana');
        $luis  = $users->findOneBy(['name' => 'luis']) ?? self::fail('luis');
        for ($i = 0; $i < $count; ++$i) {
            $chat->send($ana, $chat->openDirect($ana, $luis), 'more ' . $i);
        }
    }

    /** Pinned links `seed <n>` of the seeded direct conversation. */
    private function pinnedLinks(int $count): void
    {
        $users = $this->em->getRepository(TestUser::class);
        $ana   = $users->findOneBy(['name' => 'ana']) ?? self::fail('ana');
        $luis  = $users->findOneBy(['name' => 'luis']) ?? self::fail('luis');
        $dm    = $this->get(ChatService::class)->openDirect($ana, $luis);
        $links = $this->get(ChatLinks::class);
        for ($i = 0; $i < $count; ++$i) {
            $links->add($ana, $dm, 'https://example.com/seed/' . $i, 'seed ' . $i);
        }
    }

    private function replies(int $count): void
    {
        $users   = $this->em->getRepository(TestUser::class);
        $ana     = $users->findOneBy(['name' => 'ana']) ?? self::fail('ana');
        $root    = $this->em->getRepository(ChatMessage::class)->findOneBy([], ['id' => 'ASC']) ?? self::fail('root');
        $threads = $this->get(ChatThreads::class);
        for ($i = 0; $i < $count; ++$i) {
            $threads->reply($ana, $root, 'reply ' . $i, 'seed-' . $i);
        }
    }

    /**
     * Channel conversations `room:race-<n>` with both people, a message, a mention of Luis and his reaction.
     */
    private function rooms(int $count): void
    {
        $chat  = $this->get(ChatService::class);
        $users = $this->em->getRepository(TestUser::class);
        $ana   = $users->findOneBy(['name' => 'ana']) ?? self::fail('ana');
        $luis  = $users->findOneBy(['name' => 'luis']) ?? self::fail('luis');
        for ($i = 0; $i < $count; ++$i) {
            $channel = new ChatChannel('room:race-' . $i, 'Room ' . $i);
            $room    = $chat->openChannel($ana, $channel);
            $chat->openChannel($luis, $channel);
            $message = $chat->send($ana, $room, 'hi luis');
            $chat->toggleReaction($luis, $message, '👍');
            // The race kernel has no channel source, so the mention row is written directly.
            $this->em->persist(new ChatMessageMention($message, $luis));
        }
        $this->em->flush();
        self::assertSame($count, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_mention'));
    }

    private function seed(): void
    {
        $ana  = $this->user('ana');
        $luis = $this->user('luis');
        $chat = $this->get(ChatService::class);
        $chat->send($ana, $chat->openDirect($ana, $luis), 'seed');
    }

    private function seedPeople(): void
    {
        $this->seed();
        for ($i = 0; $i < self::CALLS; ++$i) {
            $this->user('person' . $i);
        }
    }

    /**
     * 2.36: `person<n>` with a support draft each (`$resolved`: a billing ticket an agent resolved; `$draft`: and then
     * a new draft holding the message `typed <n>`), and the agent.
     */
    private function seedSupport(bool $resolved, bool $withDraft = false): void
    {
        $this->seedPeople();
        $agent   = $this->user('Agent Zed');
        $tickets = $this->get(ChatSupportTickets::class);
        $chat    = $this->get(ChatService::class);
        for ($i = 0; $i < self::CALLS; ++$i) {
            $person = $this->em->getRepository(TestUser::class)->findOneBy(['name' => 'person' . $i]) ?? self::fail('person' . $i);
            $draft  = $tickets->open($person);
            if ($resolved) {
                $tickets->chooseTopic($person, $draft, 'billing');
                $tickets->changeStatus($agent, $draft, SupportStatus::Resolved, true);
            }
            if ($withDraft) {
                $chat->send($person, $tickets->open($person), 'typed ' . $i);
            }
        }
    }

    /** 2.37: the resolved tickets of seedSupport() and a second agent, Agent Yan. */
    private function seedAgentTickets(): void
    {
        $this->seedSupport(true);
        $this->user('Agent Yan');
    }

    /** `$count` numbered tickets, each with its own number and exactly one "ticket opened" line. */
    private function assertTickets(int $count): void
    {
        self::assertSame($count, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_conversation WHERE kind = 'support' AND ticket_number IS NOT NULL"));
        self::assertSame($count, (int) $this->connection()->fetchOne("SELECT COUNT(DISTINCT ticket_number) FROM nowo_chat_conversation WHERE kind = 'support'"));
        self::assertSame($count, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_message WHERE body = 'support.bot.ticket_opened'"), 'one "ticket opened" line per ticket');
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM (SELECT conversation_id FROM nowo_chat_message WHERE body = 'support.bot.ticket_opened' GROUP BY conversation_id HAVING COUNT(*) > 1) d"));
    }

    /**
     * 2.35 (audit ZOX-v-M1): people `fresh<n>` (two per call) and, with `$conversations`, Ana's direct conversation with
     * each one, in order.
     */
    private function seedFresh(bool $conversations): void
    {
        $this->seed();
        $chat = $this->get(ChatService::class);
        $ana  = $this->em->getRepository(TestUser::class)->findOneBy(['name' => 'ana']) ?? self::fail('ana');
        for ($i = 0; $i < 2 * self::CALLS; ++$i) {
            $fresh = $this->user('fresh' . $i);
            if ($conversations) {
                $chat->openDirect($ana, $fresh);
            }
        }
    }

    /**
     * @param array{ok: int, failures: array<string, int>, poisoned: int, closed: int, created?: int} ...$writers
     */
    private function assertOpenedOnce(array ...$writers): void
    {
        $this->assertClean(...$writers);
        // The seeded conversation of Ana and Luis, and one per person.
        self::assertSame(1 + self::CALLS, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation'));
        self::assertSame(2 * (1 + self::CALLS), (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_participant'));
    }

    /**
     * @return array{array{ok: int, failures: array<string, int>, poisoned: int, closed: int, created?: int}, array{ok: int, failures: array<string, int>, poisoned: int, closed: int, created?: int}}
     */
    private function race(string $modeA, string $modeB = 'send', int $calls = self::CALLS): array
    {
        // YB-2: warm the shared kernel cache of each mode's config first, one process at a time.
        foreach (array_unique([$modeA, $modeB]) as $mode) {
            $this->finish($this->start(['warm-' . $mode, '0', 'w', '0']));
        }

        $start = (string) (microtime(true) + 2.0);
        $a     = $this->start([$modeA, (string) $calls, 'a', $start]);
        $b     = $this->start([$modeB, (string) $calls, 'b', $start]);

        return [$this->finish($a), $this->finish($b)];
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{handle: resource, stdout: resource}
     */
    private function start(array $arguments): array
    {
        $pipes = [];
        // Test-only helper process; the CI job has a timeout.
        // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout (test helper process, the CI job has a timeout)
        $handle = proc_open([PHP_BINARY, __DIR__ . '/../Database/Support/concurrent-writer.php', ...$arguments], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($handle)) {
            throw new RuntimeException('Could not start a writer.');
        }

        return ['handle' => $handle, 'stdout' => $pipes[1]];
    }

    /**
     * @param array{handle: resource, stdout: resource} $process
     *
     * @return array{ok: int, failures: array<string, int>, poisoned: int, closed: int, created?: int}
     */
    private function finish(array $process): array
    {
        $output = (string) stream_get_contents($process['stdout']);
        proc_close($process['handle']);
        /** @var array{ok: int, failures: array<string, int>, poisoned: int, closed: int, created?: int} $result */
        $result = json_decode($output, true, 8, JSON_THROW_ON_ERROR);

        return $result;
    }
}
