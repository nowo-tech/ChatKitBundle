<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Hold\ChatHeldMessages;
use Nowo\ChatKitBundle\Hold\ChatHeldShelf;
use Nowo\ChatKitBundle\Hold\ChatHoldAwarePurge;
use Nowo\ChatKitBundle\Hold\ChatPurgeHolds;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\TransactionContract\TransactionRunnerInterface;

use function array_column;
use function array_unique;
use function count;

/**
 * 2.51 (spec 028): the edges of the hold: no host service, more authors than a page, a row that changes before the unit,
 * something kept already when a restore drops its row.
 */
final class ChatHoldEdgesTest extends HoldTestCase
{
    /**
     * FR-001: without a host service nothing is held and not even the database is asked.
     */
    public function testWithoutAHostServiceNothingIsAsked(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method(self::anything());
        $holds = new ChatPurgeHolds($em, $this->get(ChatMessageHeldRepository::class));

        self::assertFalse($holds->active());
        self::assertSame([], $holds->conversations([1]));
        self::assertSame([], $holds->authors(['1']));
        self::assertFalse($holds->keepsDeleted(1, '1'));
        self::assertSame([], $holds->authorsOf(1));
        self::assertFalse($holds->keepsWhole(1, ['1']));
        $kept = $this->get(ChatMessageHeldRepository::class);
        self::assertSame([[], [], 0], [$kept->among([]), $kept->authorsIn([]), $kept->deleteFor([])]);
        self::assertSame([], $this->get(ChatConversationRepository::class)->lockIds([]));
    }

    /**
     * Point 3: the authors of a channel are read and asked in pages of distinct keys.
     */
    public function testAnAuthorBehindTheFirstPageStillHoldsTheChannel(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Big');
        $last    = null;
        for ($i = 0; $i <= ChatPurgeHolds::AUTHORS; ++$i) {
            $last = new TestUser('U' . $i, 'u' . $i . '@example.test');
            $this->em->persist($last);
            $this->em->persist(new ChatMessage($channel->getConversation(), $last, 'm', 'm'));
        }
        $this->em->flush();
        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Big', ChatChannelOrigin::Web);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ?', ['2024-01-01 00:00:00']);
        $this->em->clear();

        $this->hold()->authors = [$this->author($last)];
        self::assertSame(['channels' => 0, 'messages' => 0, 'kept' => 1], $this->get(ChatChannelTrash::class)->purge());
        $asked = [];
        foreach ($this->hold()->asked as [$question, $about]) {
            if ($question === 'heldAuthors') {
                self::assertIsArray($about);
                self::assertLessThanOrEqual(ChatPurgeHolds::AUTHORS, count($about));
                $asked = [...$asked, ...$about];
            }
        }
        self::assertCount(ChatPurgeHolds::AUTHORS + 2, array_unique($asked), 'everybody who wrote, once');
    }

    public function testTheTrashStillDeletesAtMostTheAskedChannels(): void
    {
        $ana = $this->user('Ana');
        foreach (['One', 'Two'] as $name) {
            $this->get(ChatChannelTrash::class)->delete($ana, $this->createChannel($ana, $name), $name, ChatChannelOrigin::Web);
        }
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ?', ['2024-01-01 00:00:00']);
        $this->em->clear();
        self::assertSame(1, $this->get(ChatChannelTrash::class)->purge(1)['channels']);
        self::assertSame(1, $this->get(ChatChannelTrash::class)->purge(1)['channels']);
    }

    /**
     * Point 14: another run deleted the page before this one got the locks.
     */
    public function testAPageThatAnotherRunDeletedMeanwhileIsPassedOver(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $message      = $this->say($ana, $this->direct($ana, $luis), 'x');
        $this->expire($message);
        $runner = new class(new ChatKitTransactionRunner($this->em), fn () => $this->em->getConnection()->executeStatement('DELETE FROM nowo_chat_message')) implements TransactionRunnerInterface {
            public function __construct(private readonly TransactionRunnerInterface $inner, private readonly Closure $before)
            {
            }

            public function run(callable $operation): mixed
            {
                ($this->before)();

                return $this->inner->run($operation);
            }
        };
        $purge = new ChatHoldAwarePurge($this->em, $runner, $this->get(ChatPurgeHolds::class), $this->get(ChatConversationRepository::class), $this->get(ChatMessageRepository::class), $this->get(ChatMessageHeldRepository::class), $this->get(ChatHeldShelf::class));
        self::assertSame(['deleted' => 0, 'kept' => 0], $purge->messages(new DateTimeImmutable(), new DateTimeImmutable(), 10));
        self::assertSame(0, $this->hold()->count('heldConversations'));
    }

    /**
     * What a dropped row had kept already goes with the row that stays, also once the hold ended.
     */
    public function testWhatIsKeptOfADroppedRowMovesToTheOneThatStays(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $file         = $this->attach($ana, $chat, 'evidence');
        $sent         = $this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'dropped', [$file]);
        $stays        = $this->say($ana, $chat, 'stays');
        $dropped      = $this->message($sent->uuid) ?? self::fail('row');
        $this->em->persist(new ChatMessageHeld($dropped, ChatMessageHeld::PREVIOUS, 'older', null, $this->author($ana), new DateTimeImmutable()));
        $this->em->flush();
        $this->em->getConnection()->executeStatement("UPDATE nowo_chat_attachment SET state = 'held'");

        $this->get(ChatHeldMessages::class)->beforeDrop([(int) $dropped->getId() => (int) $stays->getId()], (int) $chat->getId(), new DateTimeImmutable());

        $kept = $this->get(ChatHeldContentInterface::class);
        self::assertSame(['older'], array_column($kept->previousTexts($stays->getUuid()), 'text'));
        self::assertSame([$file], array_column($kept->files($stays->getUuid()), 'uuid'));
        self::assertSame([], $kept->previousTexts($sent->uuid));
        self::assertSame(1, $this->em->getRepository(ChatConversation::class)->count([]));
    }

    public function testTheKeptRowTellsItsFields(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $message      = $this->say($ana, $this->direct($ana, $luis), 'x');
        $now          = new DateTimeImmutable('2026-01-02 03:04:05');
        $row          = new ChatMessageHeld($message, ChatMessageHeld::BODY, 'x', null, '7', $now);
        self::assertNull($row->getId());
        self::assertSame([ChatMessageHeld::BODY, 'x', '7', $now, null], [$row->getKind(), $row->getBody(), $row->getAuthorKey(), $row->getHeldAt(), $row->getEditedAt()]);
    }
}
