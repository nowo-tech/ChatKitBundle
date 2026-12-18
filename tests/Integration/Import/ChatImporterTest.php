<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatImportedEvent;
use Nowo\ChatKitBundle\Event\ChatImportFinishedEvent;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReaction;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

/**
 * 2.25 (spec 011): the import facade end to end on SQLite.
 */
final class ChatImporterTest extends ImportTestCase
{
    public function testFullRunImportsHiddenThenSealsVisible(): void
    {
        $alice = $this->user('Alice');
        $bob   = $this->user('Bob');
        $run   = $this->begin($alice);
        $view  = $this->upsert($run, members: [new ChatImportMember($alice), new ChatImportMember($bob)]);
        self::assertSame('general', $view->name);
        self::assertSame('importing', $view->state);

        // Hidden while importing.
        self::assertSame([], $this->get(ChatChannelsInterface::class)->channelsFor($alice));

        $this->importer()->upsertGuests($run, [new ChatImportGuest('U9', 'María')]);
        $chunk = $this->importer()->importMessages($run, $view->channelKey, [
            self::text('1.0', $alice, 'Hello @[Bob](' . $bob->getChatPublicId() . ')', 1),
            self::text('2.0', 'U9', 'Hi from a guest', 2),
            self::text('3.0', $bob, 'A reply', 3, '1.0'),
            self::text('4.0', $bob, 'Reply to a missing root', 4, '0.5'),
        ]);
        self::assertSame(4, $chunk->imported);
        self::assertSame(1, $chunk->count('placeholders'));

        $again = $this->importer()->importMessages($run, 'other_chat:T1:C1', [self::text('1.0', $alice, 'Hello', 1)]);
        self::assertSame(0, $again->imported);
        self::assertSame(1, $again->duplicates);

        $imported = $this->record(ChatImportedEvent::class);
        $sealed   = $this->importer()->sealChannel($run, $view->channelKey);
        self::assertSame('sealed', $sealed->state);
        self::assertCount(1, $imported->events);
        self::assertSame([], $this->get(RecordingRealtime::class)->published);

        $channels = $this->get(ChatChannelsInterface::class)->channelsFor($alice);
        self::assertCount(1, $channels);

        $messages = $this->messagesOf($view->channelKey);
        self::assertCount(6, $messages);
        $line = $messages[5];
        self::assertTrue($line->isSystem());
        self::assertSame($line->getId(), $line->getConversation()->getImportFloorMessageId());

        // Nothing unread for anyone.
        $unread = $this->get(ChatMessageRepository::class)->countUnreadByConversation((int) $bob->getId(), [(int) $line->getConversation()->getId()]);
        self::assertSame(0, $unread[(int) $line->getConversation()->getId()] ?? 0);

        // Presenter: guest name, placeholder, line.
        $presenter = $this->get(ChatPresenter::class);
        $guestRow  = $this->em->getRepository(ChatMessage::class)->findOneBy(['body' => 'Hi from a guest']);
        self::assertNotNull($guestRow);
        $shown = $presenter->message($guestRow, $alice);
        self::assertSame('Guest U9 (Other chat)', $shown['authorName']);
        self::assertSame('other_chat', $shown['imported']['source']);
        $lineShown = $presenter->message($line, $alice);
        self::assertStringContainsString('Imported from Other chat on', $lineShown['html']);

        $finished = $this->record(ChatImportFinishedEvent::class);
        $report   = $this->importer()->finish($run);
        self::assertSame('finished', $report->state);
        self::assertSame(2, $report->count('messages'));
        self::assertSame(2, $report->count('replies'));
        self::assertCount(1, $finished->events);
        self::assertSame(1, $this->em->getRepository(ChatImport::class)->count([]));
        self::assertSame(1, $this->em->getRepository(ChatGuestAuthor::class)->count([]));

        $this->expectExceptionObject(new ChatImportException(ChatImportException::RUN_FINISHED));
        $this->importer()->sealChannel($run, $view->channelKey);
    }

    public function testBeginIsIdempotentAndPolicyAskedEveryCall(): void
    {
        $alice = $this->user('Alice');
        $one   = $this->importer()->begin(new ChatImportStart(self::SCOPE, 'other_chat', 'k', $alice));
        $two   = $this->importer()->begin(new ChatImportStart(self::SCOPE, 'other_chat', 'k', $alice));
        self::assertSame($one->uuid, $two->uuid);
        self::assertFalse($one->resumed);
        self::assertTrue($two->resumed);
        $this->upsert($one->uuid);
        self::assertCount(3, $this->importPolicy()->calls);
        $this->importPolicy()->allowed = false;
        $this->expectExceptionObject(new ChatImportException(ChatImportException::IMPORT_FORBIDDEN));
        $this->importer()->status($one->uuid);
    }

    public function testReactionsFromUnmappedAreDropped(): void
    {
        $alice = $this->user('Alice');
        $run   = $this->begin($alice);
        $view  = $this->upsert($run);
        $msg   = self::text('1.0', $alice, 'Hi', 1);
        $msg   = new ChatImportMessage($msg->externalId, $msg->author, $msg->body, $msg->createdAt, reactions: [new ChatImportReaction('👍', [$alice], 2), new ChatImportReaction(':custom:', [$alice])]);
        $chunk = $this->importer()->importMessages($run, $view->channelKey, [$msg]);
        self::assertSame(1, $chunk->count('reactions'));
        self::assertSame(2, $chunk->count('reactorsDropped'));
        self::assertSame(1, $chunk->count('reactionsDropped'));
    }
}
