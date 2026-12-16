<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Transaction;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Event\ChatAttachmentDownloadedEvent;
use Nowo\ChatKitBundle\Event\ChatAttachmentScanOverdueEvent;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Event\ChatClientApiDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatConversationMarkedUnreadEvent;
use Nowo\ChatKitBundle\Event\ChatImmediateEventInterface;
use Nowo\ChatKitBundle\Event\ChatMessageForwardingEvent;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Transaction\ChatAfterCommit;
use Nowo\ChatKitBundle\Transaction\ChatAfterCommitEventDispatcher;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function class_implements;
use function count;
use function implode;
use function str_contains;

/**
 * 2.20 (CK-MCP-ORIGIN): the bookkeeping of held side effects by nesting level — savepoints rolled back and released,
 * the outermost commit and rollback, unseen ends, the safe points, worker-mode resets — and the dispatcher that holds
 * only ChatKit's report events.
 */
final class ChatAfterCommitTest extends TestCase
{
    private int $level = 0;

    /** @var list<string> */
    private array $ran = [];

    private RecordingLogger $logger;

    private ChatAfterCommit $afterCommit;

    protected function setUp(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturnCallback(fn (): int => $this->level);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $this->logger      = new RecordingLogger();
        $this->afterCommit = new ChatAfterCommit($manager, $this->logger);
    }

    public function testOutsideATransactionItRunsAtOnceAndAFailureReachesTheCaller(): void
    {
        $this->hold('now');
        self::assertSame(['now'], $this->ran);
        $this->expectException(RuntimeException::class);
        $this->afterCommit->defer(static function (): void {
            throw new RuntimeException('down');
        });
    }

    public function testSavepointLevels(): void
    {
        $this->level = 1;
        $this->hold('outer');
        $this->level = 2;
        $this->hold('savepoint 2');
        $this->level = 3;
        $this->hold('savepoint 3');
        // ROLLBACK TO DOCTRINE_3: only what was held at 3.
        $this->afterCommit->rolledBack(3);
        // RELEASE DOCTRINE_2: level 2 now belongs to level 1.
        $this->afterCommit->released(2);
        $this->level = 2;
        $this->afterCommit->rolledBack(2);
        $this->afterCommit->rolledBack(5);
        $this->afterCommit->committed();
        $this->level = 0;
        self::assertTrue($this->afterCommit->hasPending());
        $this->afterCommit->flush();

        self::assertSame(['outer', 'savepoint 2'], $this->ran);
        self::assertSame(1, $this->logged('side effects of a rolled-back savepoint'));
    }

    public function testAnUnknownSavepointOrTheOuterRollbackDropsEverything(): void
    {
        $this->level = 2;
        $this->hold('a');
        $this->afterCommit->rolledBack(null);
        $this->hold('b');
        $this->afterCommit->rolledBack(1);
        $this->afterCommit->committed();
        $this->level = 0;
        $this->afterCommit->flush();

        self::assertSame([], $this->ran);
        self::assertSame(2, $this->logged('a rolled-back transaction'));
    }

    public function testNoFlushInsideATransactionAndUnseenEndsAreDropped(): void
    {
        $this->level = 1;
        $this->hold('committed');
        $this->afterCommit->committed();
        $this->hold('next transaction');
        $this->afterCommit->flush();
        self::assertSame([], $this->ran, 'never while a transaction is open');
        $this->afterCommit->begun();
        self::assertSame(1, $this->logged('ended without a commit'));
        $this->level = 0;
        $this->afterCommit->begun();
        $this->afterCommit->flush();
        self::assertSame(['committed'], $this->ran);
    }

    public function testAFailingHeldEffectIsLoggedAndEffectsAddedWhileRunningRunToo(): void
    {
        $this->level = 1;
        $this->afterCommit->defer(static function (): void {
            throw new RuntimeException('secret detail');
        });
        $this->afterCommit->defer(function (): void {
            $this->ran[] = 'second';
            // An effect that writes in its own transaction and causes ChatKit effects (held, then ready).
            $this->level = 1;
            $this->hold('caused');
            $this->afterCommit->committed();
            $this->level = 0;
            // A ChatKit effect outside a transaction while the loop runs: at once.
            $this->hold('immediate');
        });
        $this->afterCommit->committed();
        $this->level = 0;
        $this->afterCommit->onKernelResponse(new ResponseEvent($this->kernel(), Request::create('/'), HttpKernelInterface::SUB_REQUEST, new Response()));
        self::assertSame([], $this->ran, 'a sub-request is no safe point');
        $this->afterCommit->onKernelResponse(new ResponseEvent($this->kernel(), Request::create('/'), HttpKernelInterface::MAIN_REQUEST, new Response()));

        self::assertSame(['second', 'immediate', 'caused'], $this->ran);
        self::assertSame(1, $this->logged('a side effect after the commit failed'));
        self::assertStringNotContainsString('secret detail', implode("\n", $this->logger->lines), 'the class only, never the message');
    }

    public function testRequestBoundariesForgetEverything(): void
    {
        $this->level = 1;
        $this->hold('left');
        $this->afterCommit->onKernelRequest(new RequestEvent($this->kernel(), Request::create('/'), HttpKernelInterface::SUB_REQUEST));
        self::assertTrue($this->afterCommit->hasPending(), 'a sub-request keeps its main request\'s');
        $this->afterCommit->onKernelRequest(new RequestEvent($this->kernel(), Request::create('/'), HttpKernelInterface::MAIN_REQUEST));
        self::assertFalse($this->afterCommit->hasPending());
        self::assertSame(1, $this->logged('left at a request boundary'));
        $this->afterCommit->reset();
        self::assertSame(1, $this->logged('left at a request boundary'), 'nothing to log when empty');
    }

    public function testTheEndOfAMainRequestAfterTheResponseIsASafePoint(): void
    {
        $this->level = 1;
        $this->hold('post-response');
        $this->afterCommit->committed();
        $this->level = 0;
        $this->afterCommit->onKernelTerminate(new TerminateEvent($this->kernel(), Request::create('/'), new Response()));

        self::assertSame(['post-response'], $this->ran);
    }

    public function testTheDispatcherHoldsOnlyChatKitReportEvents(): void
    {
        $inner = $this->createStub(EventDispatcherInterface::class);
        $inner->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->ran[] = $event::class;

            return $event;
        });
        $dispatcher  = new ChatAfterCommitEventDispatcher($inner, $this->afterCommit);
        $this->level = 1;
        $report      = (new ReflectionClass(ChatConversationMarkedUnreadEvent::class))->newInstanceWithoutConstructor();
        $opening     = (new ReflectionClass(ChatChannelOpeningEvent::class))->newInstanceWithoutConstructor();
        $forwarding  = (new ReflectionClass(ChatMessageForwardingEvent::class))->newInstanceWithoutConstructor();
        $foreign     = new stdClass();
        $denied      = (new ReflectionClass(ChatChannelDeniedEvent::class))->newInstanceWithoutConstructor();
        $apiDenied   = (new ReflectionClass(ChatClientApiDeniedEvent::class))->newInstanceWithoutConstructor();

        self::assertSame($report, $dispatcher->dispatch($report));
        self::assertSame($opening, $dispatcher->dispatch($opening));
        self::assertSame($forwarding, $dispatcher->dispatch($forwarding));
        self::assertSame($foreign, $dispatcher->dispatch($foreign, 'host.event'));
        self::assertSame($denied, $dispatcher->dispatch($denied));
        self::assertSame($apiDenied, $dispatcher->dispatch($apiDenied));
        self::assertSame([ChatChannelOpeningEvent::class, ChatMessageForwardingEvent::class, stdClass::class, ChatChannelDeniedEvent::class, ChatClientApiDeniedEvent::class], $this->ran, 'decisions, refusals and foreign events at once');
        $this->afterCommit->committed();
        $this->level = 0;
        $this->afterCommit->flush();
        self::assertSame([ChatChannelOpeningEvent::class, ChatMessageForwardingEvent::class, stdClass::class, ChatChannelDeniedEvent::class, ChatClientApiDeniedEvent::class, ChatConversationMarkedUnreadEvent::class], $this->ran, 'the report event after the commit');
    }

    public function testTheDownloadAuditAndTheScanAlertAreNeverHeld(): void
    {
        $inner = $this->createStub(EventDispatcherInterface::class);
        $inner->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->ran[] = $event::class;

            return $event;
        });
        $dispatcher  = new ChatAfterCommitEventDispatcher($inner, $this->afterCommit);
        $this->level = 1;
        $download    = new ChatAttachmentDownloadedEvent('a', 'c', 'u', false);
        $overdue     = new ChatAttachmentScanOverdueEvent(1, 2, 3);

        self::assertContains(ChatImmediateEventInterface::class, class_implements($download));
        self::assertContains(ChatImmediateEventInterface::class, class_implements($overdue));
        self::assertSame($download, $dispatcher->dispatch($download));
        self::assertSame($overdue, $dispatcher->dispatch($overdue));
        self::assertSame([ChatAttachmentDownloadedEvent::class, ChatAttachmentScanOverdueEvent::class], $this->ran, 'at once, inside the open transaction');
        $this->level = 0;
        $this->afterCommit->flush();
        self::assertSame([ChatAttachmentDownloadedEvent::class, ChatAttachmentScanOverdueEvent::class], $this->ran, 'nothing replayed later');
    }

    private function hold(string $name): void
    {
        $this->afterCommit->defer(function () use ($name): void {
            $this->ran[] = $name;
        });
    }

    private function kernel(): HttpKernelInterface
    {
        return $this->createStub(HttpKernelInterface::class);
    }

    private function logged(string $part): int
    {
        return count(array_filter($this->logger->lines, static fn (string $line): bool => str_contains($line, $part)));
    }
}
