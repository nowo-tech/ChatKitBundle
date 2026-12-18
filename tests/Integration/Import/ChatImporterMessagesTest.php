<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Import\ChatImportChunkWriter;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportFile;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReaction;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_fill;
use function array_map;
use function array_slice;
use function count;
use function range;
use function str_repeat;

/**
 * 2.25 (spec 011): what a chunk stores, skips and counts, and the side effects it never has.
 */
final class ChatImporterMessagesTest extends ImportTestCase
{
    public function testSkipsAreListedAndCounted(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $now  = new DateTimeImmutable();

        $chunk = $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('bad-utf8', ChatImportAuthor::user($ana), "\xff", self::at(1)),
            new ChatImportMessage('future', ChatImportAuthor::user($ana), 'x', $now->modify('+1 hour')),
            new ChatImportMessage('ancient', ChatImportAuthor::user($ana), 'x', new DateTimeImmutable('1999-12-31')),
            new ChatImportMessage('edit-future', ChatImportAuthor::user($ana), 'x', self::at(1), $now->modify('+1 day')),
            new ChatImportMessage('old', ChatImportAuthor::user($ana), 'x', new DateTimeImmutable('2005-01-01')),
            new ChatImportMessage('ghost', ChatImportAuthor::guest('U404'), 'x', self::at(1)),
            new ChatImportMessage('ok', ChatImportAuthor::user($ana), 'Fine', self::at(2), self::at(3), files: [new ChatImportFile('F1', null, 'a.png')]),
            new ChatImportMessage('ok', ChatImportAuthor::user($ana), 'Fine again', self::at(2)),
        ]);

        self::assertSame([1, 1], [$chunk->imported, $chunk->duplicates]);
        self::assertSame([
            ['externalId' => 'bad-utf8', 'reason' => 'invalid_body'],
            ['externalId' => 'future', 'reason' => 'invalid_timestamp'],
            ['externalId' => 'ancient', 'reason' => 'invalid_timestamp'],
            ['externalId' => 'edit-future', 'reason' => 'invalid_timestamp'],
            ['externalId' => 'old', 'reason' => 'retention'],
            ['externalId' => 'ghost', 'reason' => 'unknown_guest'],
            ['externalId' => 'F1', 'reason' => 'files_not_supported'],
        ], $chunk->skipped);
        self::assertSame(5, $chunk->count('skippedInvalid'));
        self::assertSame(1, $chunk->count('skippedRetention'));
        self::assertSame(1, $chunk->count('filesRefused'));
        $message = $this->messagesOf($view->channelKey)[0];
        self::assertEquals(self::at(3), $message->getEditedAt());
        self::assertTrue($message->isImported());
    }

    public function testBodiesAreNeutralisedMentionsKeptOnlyForMentionablePeopleAndCut(): void
    {
        $ana      = $this->user('Ana');
        $bob      = $this->user('Bob');
        $stranger = $this->user('Stranger');
        $run      = $this->begin($ana);
        $view     = $this->upsert($run);
        $body     = 'Hi @[Bob](' . $bob->getChatPublicId() . ') and @[Stranger](' . $stranger->getChatPublicId() . ")\r\nsee !link[Docs](https://example.com/docs) and #[Spec](task:12)";

        $chunk = $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('1', ChatImportAuthor::user($ana), $body, self::at(1), mentionable: [$bob, $stranger]),
            new ChatImportMessage('2', ChatImportAuthor::user($ana), str_repeat('long ', 1000), self::at(2)),
            new ChatImportMessage('3', ChatImportAuthor::user($ana), "  \n ", self::at(3)),
        ]);

        self::assertSame([1, 1, 1], [$chunk->count('mentions'), $chunk->count('mentionsPlain'), $chunk->count('truncated')]);
        [$first, $long, $empty] = $this->messagesOf($view->channelKey);
        self::assertSame('Hi @[Bob](' . $bob->getChatPublicId() . ") and @Stranger\nsee [Docs](https://example.com/docs) and #Spec", $first->getBody());
        self::assertStringEndsWith('(shortened on import)', $long->getBody());
        self::assertSame(['', ''], [$empty->getBody(), $empty->getBodyHtml()]);
        // The Links tab row is written; no mention row, no participant, no realtime, no push.
        self::assertSame(1, $this->em->getRepository(ChatMessageLink::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatMessageMention::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ChatParticipant::class)->count([]));
        self::assertSame([], $this->get(RecordingRealtime::class)->published);
        self::assertSame([], $this->get(RecordingPushSender::class)->sent);
    }

    public function testMoreThanTwentyMentionsAreDowngraded(): void
    {
        $ana    = $this->user('Ana');
        $run    = $this->begin($ana);
        $view   = $this->upsert($run);
        $tokens = str_repeat('@[Ana](' . $ana->getChatPublicId() . ') ', 21);
        $chunk  = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::user($ana), $tokens, self::at(1), mentionable: [$ana])]);
        self::assertSame([20, 1], [$chunk->count('mentions'), $chunk->count('mentionsPlain')]);
    }

    public function testGuestsAreCreatedRenamedAndReused(): void
    {
        $run  = $this->begin();
        $view = $this->upsert($run);
        $ids  = $this->importer()->upsertGuests($run, [new ChatImportGuest('U1', 'One'), new ChatImportGuest('U2', 'Two')]);
        self::assertCount(2, $ids);
        $again = $this->importer()->upsertGuests($run, [new ChatImportGuest('U1', 'One renamed')]);
        self::assertSame($ids['U1'], $again['U1']);

        $chunk = $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('1', ChatImportAuthor::guest('U1'), 'a', self::at(1)),
            new ChatImportMessage('2', ChatImportAuthor::guest('U3', 'Three'), 'b', self::at(2)),
            new ChatImportMessage('3', ChatImportAuthor::guest('U3', 'Three later'), 'c', self::at(3)),
            new ChatImportMessage('4', ChatImportAuthor::guest('U2', 'Two renamed'), 'd', self::at(4)),
        ]);
        self::assertSame(4, $chunk->imported);
        self::assertSame(1, $chunk->count('guests'));
        $this->em->clear();
        $names = array_map(static fn (ChatGuestAuthor $guest): string => $guest->getDisplayName(), $this->em->getRepository(ChatGuestAuthor::class)->findBy([], ['id' => 'ASC']));
        self::assertSame(['One renamed', 'Two renamed', 'Three later'], $names);

        $this->expectExceptionObject(new ChatImportException(ChatImportException::CHUNK_TOO_LARGE));
        $this->importer()->upsertGuests($run, array_map(static fn (int $i): ChatImportGuest => new ChatImportGuest('G' . $i, 'G'), range(0, 500)));
    }

    public function testPlaceholderRootsAreFilledLaterAndOrderIsCounted(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);

        $first = $this->importer()->importMessages($run, $view->channelKey, [
            self::text('5', $ana, 'Later', 5),
            self::text('2', $ana, 'Earlier', 2),
            self::text('r1', $ana, 'Reply first', 6, 'root'),
            self::text('r2', $ana, 'Reply second', 7, 'root'),
            self::text('self', $ana, 'Own parent', 8, 'self'),
        ]);
        self::assertSame(1, $first->count('outOfOrder'));
        self::assertSame(1, $first->count('placeholders'));
        self::assertSame(2, $first->count('replies'));
        self::assertSame(3, $first->count('messages'));

        $second = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('root', ChatImportAuthor::guest('U7'), 'The root', self::at(4))]);
        self::assertSame(0, $second->imported, 'unknown guest');
        $this->importer()->upsertGuests($run, [new ChatImportGuest('U7', 'Seven')]);
        $third = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('root', ChatImportAuthor::guest('U7'), 'The root', self::at(4))]);
        self::assertSame(1, $third->count('placeholdersFilled'));

        $root = $this->em->getRepository(ChatMessage::class)->findOneBy(['body' => 'The root']);
        self::assertNotNull($root);
        self::assertFalse($root->isImportPlaceholder());
        self::assertSame('Seven', $root->getGuestAuthor()?->getDisplayName());
        $sealed = $this->importer()->sealChannel($run, $view->channelKey);
        self::assertSame(0, $sealed->count('placeholdersEmpty'));
        $this->em->clear();
        self::assertSame(2, $this->em->getRepository(ChatMessage::class)->findOneBy(['body' => 'The root'])?->getThreadReplyCount());
    }

    public function testReactionsKeepMappedPeopleAndAcceptedEmojiOnly(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        /** @var list<string> $accepted */
        $accepted = $this->kernel->getContainer()->getParameter('nowo_chat_kit.accepted_reactions');
        // One person per emoji: a MySQL/MariaDB collation that weighs every emoji the same (utf8mb4_unicode_ci) would
        // otherwise see one person's two emoji as the same reaction row.
        $reactions = [];
        foreach (array_slice($accepted, 0, ChatImportChunkWriter::MAX_EMOJI + 1) as $i => $emoji) {
            $reactions[] = new ChatImportReaction($emoji, [$i === 0 ? $ana : $this->user('R' . $i)]);
        }
        $reactions[] = new ChatImportReaction(':party_parrot:', [$ana], 4);
        $chunk       = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::user($ana), 'Hi', self::at(1), reactions: $reactions)]);

        $kept = min(count($accepted), ChatImportChunkWriter::MAX_EMOJI);
        self::assertSame($kept, $chunk->count('reactions'));
        self::assertSame(count($reactions) - $kept, $chunk->count('reactionsDropped'));
        self::assertSame(4, $chunk->count('reactorsDropped'));
        self::assertSame($kept, $this->em->getRepository(ChatReaction::class)->count([]));
    }

    public function testReactorsAreDedupedAndCapped(): void
    {
        $ana    = $this->user('Ana');
        $people = [];
        for ($i = 0; $i <= ChatImportChunkWriter::MAX_REACTORS; ++$i) {
            $people[] = $person = new TestUser('P' . $i, 'p' . $i . '@example.test');
            $this->em->persist($person);
        }
        $this->em->flush();
        $run   = $this->begin($ana);
        $view  = $this->upsert($run);
        $chunk = $this->importer()->importMessages($run, $view->channelKey, [new ChatImportMessage('1', ChatImportAuthor::user($ana), 'Hi', self::at(1), reactions: [new ChatImportReaction('👍', [...$people, $people[0]])])]);
        self::assertSame(ChatImportChunkWriter::MAX_REACTORS, $chunk->count('reactions'));
        self::assertSame(1, $chunk->count('reactorsDropped'));
    }

    public function testOversizedChunksAreRefused(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $this->expectExceptionObject(new ChatImportException(ChatImportException::CHUNK_TOO_LARGE));
        $this->importer()->importMessages($run, $view->channelKey, array_fill(0, 201, self::text('1', $ana, 'x', 1)));
    }
}
