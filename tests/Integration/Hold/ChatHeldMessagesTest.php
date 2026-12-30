<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentObjects;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentsSweepCommand;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatMessageDeletedEvent;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\InMemoryStorage;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

use function array_map;
use function count;
use function json_encode;
use function preg_replace;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * 2.51 (spec 028, contract points 5 to 11 and 13): what a person deletes or edits under a hold looks exactly as without
 * one, its text and files stay stored where no reader of ChatKit looks, and they go when the hold ends or the person is
 * erased.
 */
final class ChatHeldMessagesTest extends HoldTestCase
{
    private const string SECRET = 'zebracorn';

    public function testADeletedMessageIsATombstoneAndItsTextStaysForTheHostOnly(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, self::SECRET . ' https://example.test/' . self::SECRET);
        $uuid         = $message->getUuid();
        $messaging    = $this->get(ChatMessagingInterface::class);
        self::assertNull($messaging->heldBody($uuid), 'a live message has nothing kept');

        $this->hold()->deleted = true;
        $messaging->delete($ana, $chat->getUuid(), $uuid);

        $row = $this->message($uuid) ?? self::fail('the tombstone stays');
        self::assertTrue($row->isDeleted());
        self::assertSame(['', ''], [$row->getBody(), $row->getBodyHtml()]);
        // No reader can show it: no other table of the database has the text any more.
        self::assertSame(['nowo_chat_message_held'], $this->tablesWith(self::SECRET));
        self::assertSame(self::SECRET . ' https://example.test/' . self::SECRET, $messaging->heldBody($uuid));
        self::assertNull($messaging->heldBody(strtoupper($uuid)), 'exact uuid only');
        self::assertNull($messaging->heldBody('unknown'));
        foreach ([$ana, $luis] as $viewer) {
            self::assertSame([], $this->get(ChatMessageSearch::class)->search($viewer, $this->get(ChatMessageSearch::class)->query(self::SECRET))->hits);
            self::assertStringNotContainsString(self::SECRET, json_encode($this->get(ChatPersonalData::class)->export($viewer), JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString(self::SECRET, json_encode($this->get(ChatPresenter::class)->message($row, $viewer), JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Point 13: the answer, the event and the hub payloads are the same with and without a hold.
     */
    public function testNothingAUserSeesTellsAHeldDeleteFromAnother(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $seen         = [];
        $events       = $this->record(ChatMessageDeletedEvent::class);
        foreach ([false, true] as $held) {
            $this->hold()->deleted = $held;
            $file                  = $this->attach($ana, $chat, 'bytes ' . ($held ? 'a' : 'b'));
            $uuid                  = $this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'same text', [$file])->uuid;
            $realtime              = $this->get(RecordingRealtime::class);
            $realtime->published   = [];
            $this->get(ChatMessagingInterface::class)->delete($ana, $chat->getUuid(), $uuid);
            $row = $this->message($uuid) ?? self::fail('row');
            try {
                $this->get(ChatAttachments::class)->visible($luis, $file);
                $answer = 'served';
            } catch (Throwable $refused) {
                $answer = $refused::class;
            }
            $seen[] = preg_replace(['/[0-9a-f]{8}-[0-9a-f-]{27}/', '/"id":\d+/', '/\d{4}-\d\d-\d\dT[\d:.+Z-]+/', '/#\d+|"\d+"/', '/:\d{2,}/'], '*', json_encode([
                $this->get(ChatPresenter::class)->message($row, $luis), $realtime->published, $answer,
            ], JSON_THROW_ON_ERROR));
            self::assertSame(ChatNotFoundException::class, $answer);
        }
        self::assertSame($seen[0], $seen[1]);
        self::assertCount(2, $events->events);
    }

    public function testTheFilesOfAHeldMessageStayStoredAndNobodyGetsThem(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $file         = $this->attach($ana, $chat, 'evidence');
        $message      = $this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'see file', [$file]);
        $objects      = $this->get(InMemoryStorage::class)->objects;
        self::assertNotSame([], $objects);

        $this->hold()->conversations = [$chat->getUuid()];
        $this->get(ChatMessagingInterface::class)->delete($ana, $chat->getUuid(), $message->uuid);

        self::assertSame('held', $this->fileState($file));
        foreach ([$ana, $luis] as $viewer) {
            try {
                $this->get(ChatAttachments::class)->visible($viewer, $file);
                self::fail('a held file was served');
            } catch (ChatNotFoundException) {
            }
        }
        // Every cleanup spares it, however old the row is.
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_attachment SET created_at = ?', ['2000-01-01 00:00:00']);
        $sweep = new CommandTester($this->get(ChatAttachmentsSweepCommand::class));
        self::assertSame(0, $sweep->execute([]));
        $this->get(ChatAttachmentObjects::class)->remove(null);
        self::assertSame('held', $this->fileState($file));
        self::assertEquals($objects, $this->get(InMemoryStorage::class)->objects);

        $kept = $this->get(ChatHeldContentInterface::class)->files($message->uuid);
        self::assertSame([[$file, 'f.txt', 8]], array_map(static fn (array $row): array => [$row['uuid'], $row['name'], $row['sizeBytes']], $kept));
        self::assertSame([], $this->get(ChatHeldContentInterface::class)->files('unknown'));

        // The hold ends: the next purge run clears the text and the file.
        $this->hold()->conversations = [];
        self::assertStringContainsString('Kept: 0.', $this->purge());
        self::assertSame('deleted', $this->fileState($file));
        self::assertNull($this->get(ChatMessagingInterface::class)->heldBody($message->uuid));
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
        $this->get(ChatAttachmentObjects::class)->remove(null);
        self::assertSame([], $this->get(InMemoryStorage::class)->objects);
    }

    public function testAFileRemovedFromAHeldMessageStaysStored(): void
    {
        [$ana, $luis]            = [$this->user('Ana'), $this->user('Luis')];
        $chat                    = $this->direct($ana, $luis);
        [$first, $second, $free] = [$this->attach($ana, $chat, 'one'), $this->attach($ana, $chat, 'two'), $this->attach($ana, $chat, 'three')];
        $attachments             = $this->get(ChatAttachments::class);
        $message                 = $attachments->send($ana, $chat->getUuid(), 'two files', [$first, $second, $free]);

        $attachments->remove($ana, $free);
        self::assertSame('deleted', $this->fileState($free));
        $this->hold()->deleted = true;
        $attachments->remove($ana, $first);
        self::assertSame(['held', 'clean'], [$this->fileState($first), $this->fileState($second)]);
        self::assertNull($this->get(ChatMessagingInterface::class)->heldBody($message->uuid), 'the message itself is live');

        // While something of it is kept, the retention leaves the message alone; afterwards only the removed file goes.
        $this->hold()->deleted = false;
        $this->purge();
        self::assertSame(['deleted', 'clean'], [$this->fileState($first), $this->fileState($second)]);
        self::assertFalse(($this->message($message->uuid) ?? self::fail('row'))->isDeleted());
    }

    public function testAnEditWithoutHistoryKeepsThePreviousTextWhileTheHoldLasts(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, 'first ' . self::SECRET);
        $messaging    = $this->get(ChatMessagingInterface::class);
        $kept         = $this->get(ChatHeldContentInterface::class);

        $this->hold()->authors = [$this->author($ana)];
        $messaging->edit($ana, $chat->getUuid(), $message->getUuid(), 'second');
        $messaging->edit($ana, $chat->getUuid(), $message->getUuid(), 'third');

        self::assertSame(['nowo_chat_message_held'], $this->tablesWith(self::SECRET));
        self::assertSame(['first ' . self::SECRET, 'second'], array_column($kept->previousTexts($message->getUuid()), 'text'));
        self::assertInstanceOf(DateTimeImmutable::class, $kept->previousTexts($message->getUuid())[0]['editedAt']);
        self::assertNull($messaging->heldBody($message->getUuid()), 'the text itself is live');

        $messaging->delete($ana, $chat->getUuid(), $message->getUuid());
        self::assertSame('third', $messaging->heldBody($message->getUuid()));
        self::assertCount(2, $kept->previousTexts($message->getUuid()));

        self::assertStringContainsString('Kept: 1.', $this->purge());
        $this->hold()->authors = [];
        $this->purge();
        self::assertSame([], $this->tablesWith(self::SECRET));
        self::assertNull($messaging->heldBody($message->getUuid()));
    }

    public function testWithoutAHoldNothingIsKept(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, 'first ' . self::SECRET);
        $messaging    = $this->get(ChatMessagingInterface::class);
        $messaging->edit($ana, $chat->getUuid(), $message->getUuid(), 'second ' . self::SECRET);
        $messaging->delete($ana, $chat->getUuid(), $message->getUuid());

        self::assertSame([], $this->tablesWith(self::SECRET));
        self::assertNull($messaging->heldBody($message->getUuid()));
        self::assertSame(2, $this->hold()->count('keepsDeletedBody'), 'asked each time, no answer is kept');
    }

    /**
     * Point 10: a hook that throws keeps what a person deletes, and the delete itself goes on.
     */
    public function testAThrowingHookKeepsTheTextOfADelete(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, self::SECRET);

        $this->hold()->failing = 'keepsDeletedBody';
        $this->get(ChatMessagingInterface::class)->delete($ana, $chat->getUuid(), $message->getUuid());

        self::assertTrue(($this->message($message->getUuid()) ?? self::fail('row'))->isDeleted());
        self::assertSame(self::SECRET, $this->get(ChatMessagingInterface::class)->heldBody($message->getUuid()));
        self::assertStringContainsString('warning ChatKit: the hold service failed', $this->log());
        self::assertStringNotContainsString(self::SECRET, $this->log());
        // While it fails, a purge run keeps the text; the run itself succeeds.
        self::assertStringContainsString('Kept: 1.', $this->purge());
        self::assertSame(self::SECRET, $this->get(ChatMessagingInterface::class)->heldBody($message->getUuid()));
    }

    /**
     * A refused delete keeps nothing and asks nothing.
     */
    public function testARefusedDeleteKeepsNothing(): void
    {
        [$ana, $luis]          = [$this->user('Ana'), $this->user('Luis')];
        $chat                  = $this->direct($ana, $luis);
        $message               = $this->say($ana, $chat, 'mine');
        $this->hold()->deleted = true;
        try {
            $this->get(ChatMessagingInterface::class)->delete($luis, $chat->getUuid(), $message->getUuid());
            self::fail('somebody else deleted it');
        } catch (ChatNotFoundException) {
        }
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
        // A second delete of a tombstone keeps no second (empty) text.
        $chatService = $this->get(ChatService::class);
        $row         = $this->message($message->getUuid()) ?? self::fail('row');
        $author      = $row->getAuthor() ?? self::fail('author');
        $chatService->delete($author, $row);
        $chatService->delete($author, $row);
        self::assertSame(1, $this->rowsOf('nowo_chat_message_held'));
        self::assertSame('mine', $this->get(ChatMessagingInterface::class)->heldBody($message->getUuid()));
    }

    /**
     * Point 9: the release works a page at a time and stops at the run's bound.
     */
    public function testTheReleaseOfManyTextsIsBounded(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, 'x');
        $rows         = 501;
        for ($i = 0; $i < $rows; ++$i) {
            $copy = new ChatMessage($this->em->contains($chat) ? $chat : $message->getConversation(), $message->getAuthor(), '', '');
            $this->em->persist($copy);
            $this->em->flush();
            $this->em->getConnection()->insert('nowo_chat_message_held', ['message_id' => $copy->getId(), 'kind' => 'body', 'body' => 'kept', 'author_key' => $this->author($ana), 'held_at' => '2026-01-01 00:00:00']);
        }
        self::assertSame($rows, $this->rowsOf('nowo_chat_message_held'));
        $this->purge(['--max-batches' => '1']);
        self::assertSame(1, $this->rowsOf('nowo_chat_message_held'));
        $this->purge(['--max-batches' => '1']);
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
    }

    /**
     * Point 11: an erasure is the host's decision: it takes the person's kept texts and files too.
     */
    public function testAnErasureTakesThePersonsKeptTextsAndFiles(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $file         = $this->attach($ana, $chat, 'evidence');
        $gone         = $this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), self::SECRET, [$file]);
        $named        = $this->say($luis, $chat, sprintf('ask @[Ana](%s) about it', $ana->getChatPublicId()));
        $messaging    = $this->get(ChatMessagingInterface::class);

        $this->hold()->conversations = [$chat->getUuid()];
        $messaging->delete($ana, $chat->getUuid(), $gone->uuid);
        $messaging->delete($luis, $chat->getUuid(), $named->getUuid());
        self::assertCount(2, array_filter([$messaging->heldBody($gone->uuid), $messaging->heldBody($named->getUuid())]));

        $this->get(ChatPersonalData::class)->erase($ana);

        self::assertNull($messaging->heldBody($gone->uuid));
        self::assertSame('deleted', $this->fileState($file));
        self::assertSame([], $this->tablesWith(self::SECRET));
        self::assertSame(1, $this->rowsOf('nowo_chat_message_held'), 'the other person\'s kept text stays');
        self::assertStringNotContainsString($ana->getChatPublicId(), (string) $messaging->heldBody($named->getUuid()));
        self::assertStringNotContainsString('Ana', (string) $messaging->heldBody($named->getUuid()));
        self::assertGreaterThan(0, count($this->hold()->asked));
    }
}
