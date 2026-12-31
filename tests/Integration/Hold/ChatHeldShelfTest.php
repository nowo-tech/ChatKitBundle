<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatMentionInboxInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitRowLock;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;

use function array_column;
use function array_filter;
use function array_map;
use function array_reverse;
use function array_values;
use function json_encode;
use function range;
use function str_contains;
use function str_starts_with;

/**
 * 2.51 (spec 028, D16): the hidden conversation of the expired rows a hold keeps: who reads it, when it goes, and what a
 * deletion or an erasure does to it. That no reader of ChatKit shows it is ChatHoldReadersTest.
 */
final class ChatHeldShelfTest extends HoldTestCase
{
    protected function menuConfig(): array
    {
        return ['edit_history' => ['enabled' => true, 'max_revisions' => 5]];
    }

    public function testTheHostReadsTheExpiredMessagesOfAHeldConversation(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $service      = $this->get(ChatService::class);
        $root         = $this->say($ana, $chat, 'root');
        [$reply]      = $this->get(ChatThreads::class)->reply($luis, $root, 'reply', 'k-1');
        $edited       = $this->say($luis, $chat, 'one');
        $service->edit($edited, 'two');
        $service->toggleReaction($ana, $edited, '👍');
        $gone                        = $this->say($ana, $chat, 'removed');
        $file                        = $this->attach($ana, $chat, 'evidence');
        $sent                        = $this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'with a file', [$file]);
        $this->hold()->conversations = [$chat->getUuid()];
        $this->get(ChatMessagingInterface::class)->delete($ana, $chat->getUuid(), $gone->getUuid());
        $live = $this->say($ana, $chat, 'live');
        $host = $this->get(ChatHeldContentInterface::class);
        self::assertSame([], $this->get(ChatHeldContentInterface::class)->expiredMessages($chat->getUuid()), 'nothing expired yet');
        $this->expire($root, $reply, $edited, $gone, $this->sent($sent->uuid));

        self::assertStringContainsString('Kept: 5.', $this->purge(), 'each message once, also the one with a kept text');

        $rows = $host->expiredMessages($chat->getUuid());
        self::assertSame(['root', 'reply', 'two', '', 'with a file'], array_column($rows, 'text'));
        self::assertSame([null, $root->getUuid(), null, null, null], array_column($rows, 'threadRoot'));
        self::assertSame([$this->author($ana), $this->author($luis)], [$rows[0]['author'], $rows[1]['author']]);
        self::assertSame([['emoji' => '👍', 'author' => $this->author($ana)]], $rows[2]['reactions']);
        self::assertInstanceOf(DateTimeImmutable::class, $rows[2]['editedAt']);
        self::assertInstanceOf(DateTimeImmutable::class, $rows[3]['deletedAt']);
        self::assertSame('removed', $host->heldBody($gone->getUuid()));
        self::assertSame(['one'], array_column($host->previousTexts($edited->getUuid()), 'text'), 'the edit history of a hidden message');
        self::assertSame([$file], array_column($host->files($sent->uuid), 'uuid'));
        // Pages.
        self::assertSame(['root', 'reply'], array_column($host->expiredMessages($chat->getUuid(), 2), 'text'));
        self::assertSame(['two', ''], array_column($host->expiredMessages($chat->getUuid(), 2, $reply->getUuid()), 'text'));
        self::assertSame([], $host->expiredMessages($chat->getUuid(), 2, $live->getUuid()), 'not one of them');
        self::assertSame([], $host->expiredMessages('unknown'));
        // Counted for the host: Ana's root, the removed one and the one with the file; Luis's two.
        self::assertSame([[3, 1], [2, 0]], array_map(static fn (string $key): array => [$host->countsForAuthor($key)->messages, $host->countsForAuthor($key)->files], [$this->author($ana), $this->author($luis)]));
    }

    public function testPinnedLinksAndReadTimesAreHiddenAndGoWithTheHold(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $chat         = $this->em->find(ChatConversation::class, $chat->getId()) ?? self::fail('chat');
        $participant  = $this->em->getRepository(ChatParticipant::class)->findOneBy(['conversation' => $chat]) ?? self::fail('participant');
        $old          = new DateTimeImmutable('2000-01-01');
        $this->em->persist(new ChatConversationLink($chat, $participant->getUser(), 'https://example.test/x', 'example.test', 'title', $old));
        $this->em->persist(new ChatReadMark($participant, 1, $old));
        $this->em->flush();
        $host = $this->get(ChatHeldContentInterface::class);
        self::assertSame([], $host->expiredLinks($chat->getUuid()));

        $this->hold()->conversations = [$chat->getUuid()];
        $this->purge();
        self::assertSame(0, $this->em->getRepository(ChatConversationLink::class)->count(['conversation' => $chat->getId()]));
        self::assertSame(['https://example.test/x'], array_column($host->expiredLinks($chat->getUuid()), 'url'));
        self::assertSame([1, 2, 3], [$this->rowsOf('nowo_chat_read_mark'), $this->rowsOf('nowo_chat_conversation'), $this->rowsOf('nowo_chat_participant')]);
        $export = $this->get(ChatPersonalData::class)->export($participant->getUser());
        self::assertSame([[], []], [$export['links'], $export['read_marks']]);
        self::assertSame([$chat->getUuid()], array_map(static fn (ChatConversation $place): string => $place->getUuid(), $this->get(ChatConversationRepository::class)->findParticipating($participant->getUser(), 50)));
        // The next run finds them hidden and leaves them there.
        $this->purge();
        self::assertSame([1, 1], [$this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark')]);

        $this->hold()->conversations = [];
        $this->purge();
        self::assertSame([0, 0, 1, 2], [$this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark'), $this->rowsOf('nowo_chat_conversation'), $this->rowsOf('nowo_chat_participant')], 'the hidden conversation goes once it is empty');
    }

    /**
     * A forward of a message that is hidden loses its source, as when the source is deleted.
     */
    public function testAForwardLosesItsHiddenSource(): void
    {
        [$ana, $luis]   = [$this->user('Ana'), $this->user('Luis')];
        $chat           = $this->direct($ana, $luis);
        [$source, $row] = [$this->say($ana, $chat, 'source'), $this->say($ana, $this->direct($ana, $this->user('Eve')), 'copy')];
        $this->expire($source);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET forwarded_from_message_id = ? WHERE id = ?', [$source->getId(), $row->getId()]);
        self::assertNotNull($this->message($row->getUuid())?->getForwardedFrom());
        $this->hold()->conversations = [$chat->getUuid()];
        $this->purge();
        self::assertTrue($this->isHidden($source->getUuid()));
        self::assertNull($this->sent($row->getUuid())->getForwardedFrom());
    }

    /**
     * What is hidden never comes back: once its hold ended it goes, whatever the retention is by then.
     */
    public function testHiddenMessagesGoWhenTheirHoldEndsWhateverTheRetentionIs(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        [$hers, $his] = [$this->say($ana, $chat, 'hers'), $this->say($luis, $chat, 'his')];
        $this->expire($hers, $his);
        $this->hold()->conversations = [$chat->getUuid()];
        $this->purge();
        self::assertSame([true, true], [$this->isHidden($hers->getUuid()), $this->isHidden($his->getUuid())]);

        // The host keeps messages for longer from now on: these would be recent enough again.
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET created_at = ?', [(new DateTimeImmutable())->format('Y-m-d H:i:s')]);
        self::assertStringContainsString('Kept: 2.', $this->purge());
        self::assertTrue($this->isHidden($hers->getUuid()));
        // A question that fails keeps them; then only one person is held any more.
        $this->hold()->failing = 'heldAuthors';
        self::assertStringContainsString('Kept: 2.', $this->purge());
        [$this->hold()->failing, $this->hold()->conversations, $this->hold()->authors] = [null, [], [$this->author($ana)]];
        self::assertStringContainsString('Deleted 1 chat message(s)', $this->purge());
        self::assertSame([true, null], [$this->isHidden($hers->getUuid()), $this->message($his->getUuid())]);

        $this->hold()->authors = [];
        $this->purge();
        self::assertSame([0, 1], [$this->rowsOf('nowo_chat_message'), $this->rowsOf('nowo_chat_conversation')]);
    }

    /**
     * A hidden message with a kept text stays as long as the host keeps that text, although nothing else holds it.
     */
    public function testAKeptTextKeepsItsHiddenMessage(): void
    {
        [$ana, $luis]          = [$this->user('Ana'), $this->user('Luis')];
        $chat                  = $this->direct($ana, $luis);
        $message               = $this->say($ana, $chat, 'evidence');
        $this->hold()->deleted = true;
        $this->get(ChatMessagingInterface::class)->delete($ana, $chat->getUuid(), $message->getUuid());
        $this->expire($message);

        foreach ([1, 2] as $run) {
            self::assertStringContainsString('Kept: 1.', $this->purge(), 'run ' . $run);
            self::assertTrue($this->isHidden($message->getUuid()));
            self::assertSame('evidence', $this->heldBody($message->getUuid()));
        }
        $this->hold()->deleted = false;
        $this->purge();
        self::assertSame([0, 0], [$this->rowsOf('nowo_chat_message'), $this->rowsOf('nowo_chat_message_held')]);
    }

    /**
     * An open tab: the person edits or deletes a message the purge has just hidden. They get what they would get for a
     * message that is gone, and the host keeps the text.
     */
    public function testAHiddenMessageIsNeitherEditedNorDeleted(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, 'evidence');
        $this->expire($message);
        $stale  = $this->message($message->getUuid()) ?? self::fail('row');
        $author = $stale->getAuthor() ?? self::fail('author');
        self::assertFalse($stale->getConversation()->isShelf());
        $this->hold()->conversations = [$chat->getUuid()];
        $service                     = $this->get(ChatService::class);
        // Hidden by another process: this one's manager still holds the row as it was.
        $shelf = ChatConversation::shelf($chat->getUuid());
        $this->em->persist($shelf);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET conversation_id = ?', [$shelf->getId()]);

        foreach ([static fn () => $service->edit($stale, 'other'), static fn () => $service->delete($author, $stale)] as $attempt) {
            try {
                $attempt();
                self::fail('a hidden message was changed');
            } catch (ChatNotFoundException) {
            }
        }
        $row = $this->message($message->getUuid()) ?? self::fail('row');
        self::assertSame(['evidence', false], [$row->getBody(), $row->isDeleted()]);
    }

    public function testAWholeDeletionTakesTheHiddenMessagesWithIt(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $channel      = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $place        = $channel->getConversation();
        $file         = $this->attach($ana, $chat, 'evidence');
        $this->expire($this->sent($this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'x', [$file])->uuid), $this->say($luis, $place, 'y'));
        $this->hold()->conversations = [$chat->getUuid(), $place->getUuid()];
        $this->purge();
        self::assertSame('held', $this->fileState($file));

        // Held by one of its hidden authors only: still refused.
        $this->hold()->conversations = [];
        $this->hold()->authors       = [$this->author($ana), $this->author($luis)];
        self::assertFalse($this->get(ChatMessagingInterface::class)->deleteConversation($chat->getUuid()));
        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ?', ['2024-01-01 00:00:00']);
        $this->em->clear();
        self::assertSame(1, $this->get(ChatChannelTrash::class)->purge()['kept'] ?? null);

        $this->hold()->authors = [];
        self::assertTrue($this->get(ChatMessagingInterface::class)->deleteConversation($chat->getUuid()));
        self::assertSame(1, $this->get(ChatChannelTrash::class)->purge()['channels']);
        self::assertSame([0, 0, 0, 'deleted'], [$this->rowsOf('nowo_chat_message'), $this->rowsOf('nowo_chat_conversation'), $this->rowsOf('nowo_chat_participant'), $this->fileState($file)]);
    }

    public function testAnErasureReachesTheHiddenMessages(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $ticket       = $this->get(ChatService::class)->openSupport($ana);
        $hers         = $this->say($ana, $chat, 'zebracorn');
        $his          = $this->say($luis, $chat, 'of Luis');
        $asked        = $this->say($ana, $ticket, 'zebracorn in the ticket');
        $this->expire($hers, $his, $asked);
        $this->hold()->conversations = [$chat->getUuid(), $ticket->getUuid()];
        $this->purge();
        self::assertSame([true, true, true], array_map($this->isHidden(...), [$hers->getUuid(), $his->getUuid(), $asked->getUuid()]));
        self::assertStringNotContainsString('zebracorn', (string) json_encode($this->get(ChatPersonalData::class)->export($ana)));

        $this->get(ChatPersonalData::class)->erase($ana);

        self::assertSame([], $this->tablesWith('zebracorn'));
        self::assertNull($this->message($asked->getUuid()), 'the ticket goes whole');
        self::assertSame(['', 'of Luis'], array_column($this->get(ChatHeldContentInterface::class)->expiredMessages($chat->getUuid()), 'text'));
        self::assertSame(2, $this->rowsOf('nowo_chat_conversation'), 'the direct conversation and its hidden one');
    }

    /**
     * An author held in a thread: the held reply is hidden with its root, the others go, and a root that is not expired
     * counts what it still has.
     */
    public function testAThreadIsHiddenWithItsRootOnly(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $threads      = $this->get(ChatThreads::class);
        $root         = $this->say($ana, $chat, 'root');
        [$held]       = $threads->reply($luis, $root, 'held', 'k-1');
        [$free]       = $threads->reply($ana, $root, 'free', 'k-2');
        $this->expire($held);
        $this->hold()->authors = [$this->author($luis)];

        $this->purge();
        self::assertSame([true, false, false], array_map($this->isHidden(...), [$held->getUuid(), $root->getUuid(), $free->getUuid()]));
        self::assertSame(1, $this->message($root->getUuid())?->getThreadReplyCount());

        $this->expire($root);
        $this->purge();
        self::assertSame([true, true, null], [$this->isHidden($held->getUuid()), $this->isHidden($root->getUuid()), $this->message($free->getUuid())]);
        self::assertSame(['root', 'held'], array_column($this->get(ChatHeldContentInterface::class)->expiredMessages($chat->getUuid()), 'text'));
    }

    public function testNothingOpensAHiddenConversation(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($luis, $chat, '@[Ana](' . $ana->getChatPublicId() . ') look');
        $mention      = (int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_message_mention');
        $this->expire($message);
        $this->hold()->conversations = [$chat->getUuid()];
        $this->purge();

        $key = ChatChannelKey::SHELF . $chat->getUuid();
        self::assertFalse(ChatChannelKey::isValid($key));
        $rows  = $this->em->getRepository(ChatConversation::class);
        $shelf = $rows->findOneBy(['channelKey' => $key]) ?? self::fail('no hidden conversation');
        self::assertInstanceOf(ChatConversationRepository::class, $rows);
        self::assertTrue($shelf->isShelf());
        self::assertNull($rows->findOneByUuid($shelf->getUuid()));
        self::assertSame([], $rows->findByUuids([$shelf->getUuid()]));
        self::assertNull($rows->findChannel($key));
        self::assertSame([], array_filter($rows->findParticipating($ana, 50), static fn (ChatConversation $place): bool => $place->isShelf()));
        self::assertSame(0, $this->get(ChatMentionInboxInterface::class)->markMentionsRead($ana, [$mention]));
        self::assertFalse($this->get(ChatMentionInboxInterface::class)->markMentionRead($ana, $mention));
    }

    /**
     * Locks by id go by the primary key, in id order, whatever the table's size is.
     */
    public function testRowLocksGoByThePrimaryKey(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $author       = $this->em->find(TestUser::class, $ana->getId());
        $place        = $this->em->find(ChatConversation::class, $chat->getId()) ?? self::fail('chat');
        foreach (range(1, 20) as $i) {
            $this->em->persist(new ChatMessage($place, $author, 'm' . $i, 'm'));
        }
        $this->em->flush();
        $messages   = $this->em->getRepository(ChatMessage::class);
        $connection = $this->em->getConnection();
        $ids        = array_map(intval(...), $connection->fetchFirstColumn('SELECT id FROM nowo_chat_message ORDER BY id'));
        self::assertInstanceOf(ChatMessageRepository::class, $messages);
        self::assertSame([], $messages->lockIds([]));
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        $connection->beginTransaction();
        self::assertSame([$ids[0], $ids[1], $ids[5]], $messages->lockIds([$ids[5], $ids[1], 0, $ids[0], $ids[1]]));
        self::assertSame($ids, ChatKitRowLock::ids($connection, 'nowo_chat_message', [...array_reverse($ids), ...range(1_000_000, 1_000_600)]));
        $connection->rollBack();
        $locks = array_values(array_filter($counter->queries(), static fn (string $sql): bool => str_contains($sql, 'ORDER BY id')));
        self::assertCount(3, $locks, 'pages of 500 ids');
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        self::assertSame($mysql, str_contains($locks[0], 'FORCE INDEX (PRIMARY)'));
        if ($mysql) {
            // More ids than rows: without the hint the optimizer reads all of the table.
            $few  = $connection->fetchAssociative('EXPLAIN FORMAT=TRADITIONAL ' . $locks[0], [$ids[0], $ids[1], $ids[5], 0]) ?: [];
            $many = $connection->fetchAssociative('EXPLAIN FORMAT=TRADITIONAL ' . $locks[1], [...$ids, ...range(1_000_000, 1_000_479)]) ?: [];
            self::assertSame([['range', 'PRIMARY'], ['range', 'PRIMARY']], [[$few['type'] ?? null, $few['key'] ?? null], [$many['type'] ?? null, $many['key'] ?? null]]);
        }
    }

    /**
     * On MySQL and MariaDB a delete that finds no row locks the gap where it looked: with nothing kept, nothing is
     * written to the table of the kept texts.
     */
    public function testNothingKeptMeansNoWriteToTheKeptTexts(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $ticket       = $this->get(ChatService::class)->openSupport($ana);
        $old          = $this->say($luis, $chat, 'old');
        $this->expire($old);
        $this->say($ana, $chat, 'one');
        $this->say($ana, $ticket, 'two');
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        $this->purge();
        $this->get(ChatPersonalData::class)->erase($ana);
        $this->get(ChatMessagingInterface::class)->deleteConversation($chat->getUuid());
        self::assertSame([], array_values(array_filter($counter->queries(), static fn (string $sql): bool => str_contains($sql, 'nowo_chat_message_held') && !str_starts_with($sql, 'SELECT'))));
    }

    public function testAKeptRowOfAnErasedPersonIsFoundByItsExactKey(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $message      = $this->say($ana, $this->direct($ana, $luis), 'x');
        $row          = $this->em->find(ChatMessage::class, $message->getId()) ?? self::fail('row');
        foreach (['Key', 'key'] as $key) {
            $this->em->persist(new ChatMessageHeld($row, ChatMessageHeld::PREVIOUS, $key, null, $key, new DateTimeImmutable()));
        }
        $this->em->flush();
        $kept = $this->em->getRepository(ChatMessageHeld::class);
        self::assertSame(1, $kept->deleteOfAuthor('key'));
        self::assertSame(['Key'], array_column($this->get(ChatHeldContentInterface::class)->previousTexts($message->getUuid()), 'text'));
    }
}
