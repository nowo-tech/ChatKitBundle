<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Hold\ChatHeldMessages;
use Nowo\ChatKitBundle\Hold\ChatHeldShelf;
use Nowo\ChatKitBundle\Hold\ChatHoldAwarePurge;
use Nowo\ChatKitBundle\Hold\ChatPurgeHolds;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\TransactionContract\TransactionRunnerInterface;
use ReflectionClass;
use RuntimeException;

use function array_column;
use function json_encode;

/**
 * 2.51 (spec 028): rules of the hold that each need a case of their own.
 */
final class ChatHoldRulesTest extends HoldTestCase
{
    /**
     * `ChatMessagingInterface` is implemented by hosts: what the host reads of a hold is an interface of its own.
     */
    public function testTheMessagingInterfaceDidNotGrow(): void
    {
        self::assertFalse((new ReflectionClass(ChatMessagingInterface::class))->hasMethod('heldBody'));
        self::assertTrue((new ReflectionClass(ChatHeldContentInterface::class))->hasMethod('heldBody'));
    }

    /**
     * A restore moves the texts of a dropped row to a message of somebody else: they stay the first person's, for their
     * hold, for the counts and for their erasure.
     */
    public function testWhatIsKeptOfADroppedRowStaysItsAuthors(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $file         = $this->attach($luis, $chat, 'evidence');
        $sent         = $this->get(ChatAttachments::class)->send($luis, $chat->getUuid(), 'zebracorn of Luis', [$file]);
        $dropped      = $this->sent($sent->uuid);
        $stays        = $this->say($ana, $chat, 'of Ana');
        $host         = $this->get(ChatHeldContentInterface::class);
        $drop         = fn () => $this->get(ChatHeldMessages::class)->beforeDrop([(int) $dropped->getId() => (int) $stays->getId()], (int) $chat->getId(), new DateTimeImmutable());

        $this->hold()->authors = [$this->author($luis)];
        $drop();
        self::assertSame(['zebracorn of Luis'], array_column($host->previousTexts($stays->getUuid()), 'text'));
        self::assertSame([$file], array_column($host->files($stays->getUuid()), 'uuid'), 'a clean file goes with its message under a hold');
        self::assertSame([1, 1], [$host->countsForAuthor($this->author($luis))->messages, $host->countsForAuthor($this->author($luis))->files]);
        self::assertSame([0, 0], [$host->countsForAuthor($this->author($ana))->messages, $host->countsForAuthor($this->author($ana))->files]);
        // Released by its own author, not by the message's.
        self::assertStringContainsString('Kept: 1.', $this->purge());
        self::assertCount(1, $host->previousTexts($stays->getUuid()));
        $this->hold()->authors = [$this->author($ana)];
        $this->purge();
        self::assertSame([], $host->previousTexts($stays->getUuid()));
        // A file waits for everybody it is of: its uploader and the author of its message.
        self::assertSame('held', $this->fileState($file));
        $this->hold()->authors = [];
        $this->purge();
        self::assertSame('deleted', $this->fileState($file));

        $this->hold()->authors = [$this->author($luis)];
        $drop();
        $this->em->clear();
        $this->get(ChatPersonalData::class)->erase($ana);
        self::assertContains('nowo_chat_message_held', $this->tablesWith('zebracorn of Luis'), 'the erasure of the other person');
        $this->get(ChatPersonalData::class)->erase($luis);
        self::assertSame([], $this->tablesWith('zebracorn'));
    }

    /**
     * The kept text of a deleted row is a previous text of the message it moves to, which is not deleted.
     */
    public function testTheKeptTextOfADroppedTombstoneBecomesAPreviousOne(): void
    {
        [$ana, $luis]          = [$this->user('Ana'), $this->user('Luis')];
        $chat                  = $this->direct($ana, $luis);
        [$dropped, $stays]     = [$this->say($ana, $chat, 'removed'), $this->say($ana, $chat, 'stays')];
        $this->hold()->deleted = true;
        $messaging             = $this->get(ChatMessagingInterface::class);
        $messaging->delete($ana, $chat->getUuid(), $dropped->getUuid());

        $this->get(ChatHeldMessages::class)->beforeDrop([(int) $dropped->getId() => (int) $stays->getId()], (int) $chat->getId(), new DateTimeImmutable());
        $this->em->clear();
        self::assertNull($this->heldBody($stays->getUuid()));
        $messaging->delete($ana, $chat->getUuid(), $stays->getUuid());
        self::assertSame('stays', $this->heldBody($stays->getUuid()));
        self::assertSame(['removed'], array_column($this->get(ChatHeldContentInterface::class)->previousTexts($stays->getUuid()), 'text'));
    }

    /**
     * A file the scanner blocked goes with its deleted message under a hold as without one; a kept file is in no export.
     */
    public function testTheExportTellsNothingOfTheFilesOfADeletedMessage(): void
    {
        [$ana, $luis]      = [$this->user('Ana'), $this->user('Luis')];
        $chat              = $this->direct($ana, $luis);
        [$clean, $blocked] = [$this->attach($ana, $chat, 'one'), $this->attach($ana, $chat, 'two')];
        $sent              = $this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'files', [$clean, $blocked]);
        $this->em->getConnection()->executeStatement("UPDATE nowo_chat_attachment SET state = 'blocked' WHERE uuid = ?", [$blocked]);
        $this->em->clear();
        $export = fn (): string => (string) json_encode($this->get(ChatPersonalData::class)->export($ana));
        self::assertStringContainsString($clean, $export());

        $this->hold()->deleted = true;
        $this->get(ChatMessagingInterface::class)->delete($ana, $chat->getUuid(), $sent->uuid);

        self::assertSame(['held', 'deleted'], [$this->fileState($clean), $this->fileState($blocked)]);
        self::assertStringNotContainsString($clean, $export());
        self::assertStringNotContainsString($blocked, $export());
    }

    /**
     * A deadlock or a lost connection while the host answers: the server has rolled back and dropped the locks, so the
     * unit of work ends instead of taking the answer for a "keep" and writing on.
     */
    public function testALostTransactionEndsTheUnit(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $message      = $this->say($ana, $this->direct($ana, $luis), 'x');
        $this->expire($message);
        $this->hold()->hook = static function (): never {
            throw new RuntimeException('wrapped by the host', 0, new DeadlockException(new class('deadlock', '40001', 1213) extends AbstractException { }, null));
        };
        try {
            $this->get(ChatHoldAwarePurge::class)->messages(new DateTimeImmutable(), new DateTimeImmutable(), 10);
            self::fail('the unit went on');
        } catch (RuntimeException $lost) {
            self::assertStringContainsString('wrapped by the host', (string) $lost);
        }
        self::assertStringNotContainsString('hold service failed', $this->log());
        $this->hold()->hook = null;
        self::assertFalse($this->isHidden($message->getUuid()));
        self::assertInstanceOf(ChatMessage::class, $this->message($message->getUuid()));
    }

    /**
     * One lock order: the conversation, then the message, before anything is written, with and without a hold.
     */
    public function testAnEditAndADeleteLockTheMessageBeforeTheyWrite(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->get(ChatService::class);
        $place        = $this->direct($ana, $luis);
        $counter      = $this->get(QueryCounter::class);
        foreach ([false, true] as $held) {
            $this->hold()->deleted = $held;
            $message               = $this->say($ana, $place, 'text');
            foreach (['edit' => static fn () => $chat->edit($message, 'edited'), 'delete' => static fn () => $chat->delete($ana, $message)] as $name => $act) {
                $counter->clear();
                $act();
                $lock  = array_key_first(array_filter($counter->queries(), static fn (string $sql): bool => str_starts_with($sql, 'SELECT id, uuid FROM nowo_chat_message') && str_contains($sql, 'ORDER BY id')));
                $write = array_key_first(array_filter($counter->queries(), static fn (string $sql): bool => preg_match('/^(INSERT INTO|UPDATE|DELETE FROM) nowo_chat_message/', $sql) === 1));
                self::assertNotNull($lock, $name);
                self::assertNotNull($write, $name);
                self::assertLessThan($write, $lock, $name);
            }
        }
    }

    /**
     * Between the reading of a page and its locks, somebody changed a pinned link: it is not expired any more.
     */
    public function testALinkChangedMeanwhileStays(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->em->find(ChatConversation::class, $this->direct($ana, $luis)->getId()) ?? self::fail('chat');
        $participant  = $this->em->getRepository(ChatParticipant::class)->findOneBy(['conversation' => $chat]) ?? self::fail('participant');
        $this->em->persist(new ChatConversationLink($chat, $participant->getUser(), 'https://example.test/', 'example.test', 'title', new DateTimeImmutable('2000-01-01')));
        $this->em->flush();
        $purge = $this->purgeAfter(fn () => $this->em->getConnection()->executeStatement('UPDATE nowo_chat_conversation_link SET updated_at = ?', [(new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s')]));

        self::assertSame(0, $purge->links(new DateTimeImmutable(), new DateTimeImmutable(), 10)['deleted']);
        self::assertSame(1, $this->rowsOf('nowo_chat_conversation_link'));
    }

    /**
     * Between the reading of a page and its locks, an import moved the message to a conversation whose row this unit does
     * not lock: the next run asks about it there.
     */
    public function testAMessageMovedMeanwhileIsLeftForTheNextRun(): void
    {
        [$ana, $luis, $eve] = [$this->user('Ana'), $this->user('Luis'), $this->user('Eve')];
        $message            = $this->say($ana, $this->direct($ana, $luis), 'x');
        $other              = $this->direct($ana, $eve);
        $this->expire($message);
        $moved = false;
        $purge = $this->purgeAfter(function () use (&$moved, $other): void {
            if (!$moved) {
                $moved = true;
                $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET conversation_id = ?', [$other->getId()]);
            }
        });

        self::assertSame(0, $purge->messages(new DateTimeImmutable(), new DateTimeImmutable(), 10)['deleted']);
        self::assertFalse($this->isHidden($message->getUuid()));
        self::assertSame((int) $other->getId(), (int) $this->message($message->getUuid())?->getConversation()->getId());
        self::assertSame(1, $this->get(ChatHoldAwarePurge::class)->messages(new DateTimeImmutable(), new DateTimeImmutable(), 10)['deleted']);
    }

    public function testAKeptTextWithoutAnAuthorIsAskedByItsMessages(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $message      = $this->say($ana, $this->direct($ana, $luis), 'x');
        $row          = $this->em->find(ChatMessage::class, $message->getId()) ?? self::fail('row');
        $this->em->persist(new ChatMessageHeld($row, ChatMessageHeld::PREVIOUS, 'older', null, null, new DateTimeImmutable()));
        $this->em->flush();
        $this->hold()->authors = [$this->author($ana)];
        self::assertStringContainsString('Kept: 1.', $this->purge());
        $this->hold()->authors = [];
        $this->purge();
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
    }

    /**
     * The purge with something that happens after it read a page and before it locks its rows.
     */
    private function purgeAfter(Closure $meanwhile): ChatHoldAwarePurge
    {
        $runner = new class(new ChatKitTransactionRunner($this->em), $meanwhile) implements TransactionRunnerInterface {
            public function __construct(private readonly TransactionRunnerInterface $inner, private readonly Closure $before)
            {
            }

            public function run(callable $operation): mixed
            {
                ($this->before)();

                return $this->inner->run($operation);
            }
        };

        return new ChatHoldAwarePurge($this->em, $runner, $this->get(ChatPurgeHolds::class), $this->get(ChatConversationRepository::class), $this->get(ChatMessageRepository::class), $this->get(ChatMessageHeldRepository::class), $this->get(ChatHeldShelf::class));
    }
}
