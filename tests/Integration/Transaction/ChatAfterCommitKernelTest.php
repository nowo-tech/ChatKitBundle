<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Transaction;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\ChatKitBundle\Contract\ChatMessagingWithOriginInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Event\ChatMentionEvent;
use Nowo\ChatKitBundle\Event\ChatMessageEditedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageSentEvent;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Transaction\ChatAfterCommit;
use PDO;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

use function array_map;
use function is_array;

/**
 * 2.20 (CK-MCP-ORIGIN, `defer_side_effects_to_commit: true`) on the real kernel: a ChatKit write inside the
 * application's transaction notifies nobody (no event, no realtime publish, no Web Push) until that transaction commits,
 * and nobody at all when it rolls back — the outer transaction, a savepoint around the write, a failed commit, and a
 * transaction that ended unseen (the lost-savepoint repair closes the connection). Outside a transaction nothing
 * changes. REQ-RUNTIME-003 / REQ-RUNTIME-002.
 */
final class ChatAfterCommitKernelTest extends DatabaseTestCase
{
    /** @var list<string> */
    private array $events = [];

    private TestUser $ana;

    private TestUser $luis;

    private ChatConversation $dm;

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['defer_side_effects_to_commit' => true, 'push' => true]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->dm   = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $push       = $this->em->getRepository(ChatUserSettings::class)->forUser($this->luis);
        $push->setPushEnabled(true);
        $this->em->persist($push);
        $this->em->flush();
        $dispatcher = $this->dispatcher();
        foreach ([ChatMessageSentEvent::class, ChatMessageEditedEvent::class, ChatMentionEvent::class] as $event) {
            $dispatcher->addListener($event, function (object $fired): void {
                $this->events[] = $fired::class;
            });
        }
        $this->realtime()->published = [];
    }

    public function testOutsideATransactionEverythingRunsAtOnce(): void
    {
        $this->get(ChatService::class)->send($this->ana, $this->dm, 'hello');

        self::assertSame([ChatMessageSentEvent::class], $this->events);
        self::assertSame(['message'], $this->realtime()->types());
        self::assertArrayHasKey($this->luis->getChatPublicId(), $this->push()->sent);
        self::assertFalse($this->afterCommit()->hasPending());
    }

    public function testTheOuterCommitReleasesThemAtTheNextSafePoint(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->get(ChatService::class)->send($this->ana, $this->dm, 'held');
        self::assertSame([], $this->events, 'no event inside the application\'s transaction');
        self::assertSame([], $this->realtime()->published, 'no publish');
        self::assertSame([], $this->push()->sent, 'no push');
        $connection->commit();
        self::assertSame([], $this->events, 'never from inside DBAL\'s commit()');
        self::assertTrue($this->afterCommit()->hasPending());

        $this->response();

        self::assertSame([ChatMessageSentEvent::class], $this->events);
        self::assertSame(['message'], $this->realtime()->types());
        self::assertArrayHasKey($this->luis->getChatPublicId(), $this->push()->sent);
        self::assertFalse($this->afterCommit()->hasPending());
    }

    public function testTheNextChatKitEffectOutsideATransactionRunsTheReadyOnesFirst(): void
    {
        $chat       = $this->get(ChatService::class);
        $connection = $this->connection();
        $connection->beginTransaction();
        $first = $chat->send($this->ana, $this->dm, 'first');
        $connection->commit();
        $chat->edit($first, 'first, edited');

        self::assertSame([ChatMessageSentEvent::class, ChatMessageEditedEvent::class], $this->events, 'in order');
        self::assertSame(['message', 'message_updated'], $this->realtime()->types());
    }

    public function testARollbackSendsNothing(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->get(ChatService::class)->send($this->ana, $this->dm, 'undone @[Luis](' . $this->luis->getChatPublicId() . ')');
        $connection->rollBack();
        $this->response();
        $this->afterCommit()->flush();

        self::assertSame([], $this->events);
        self::assertSame([], $this->realtime()->published);
        self::assertSame([], $this->push()->sent);
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(ChatMessage::class)->count([]), 'the message is gone too');
    }

    public function testASavepointRolledBackDropsOnlyItsOwnEffects(): void
    {
        $chat       = $this->get(ChatService::class);
        $connection = $this->connection();
        $connection->beginTransaction();
        $chat->send($this->ana, $this->dm, 'kept');
        $connection->beginTransaction();
        $chat->send($this->ana, $this->dm, 'undone');
        $connection->rollBack();
        $connection->commit();
        $this->response();

        self::assertSame([ChatMessageSentEvent::class], $this->events, 'only the message that was committed');
        self::assertSame(['message'], $this->realtime()->types());
        self::assertSame('kept', $this->em->getRepository(ChatMessage::class)->findOneBy([])?->getBody());
    }

    public function testAReleasedSavepointHandsItsEffectsToTheParent(): void
    {
        $chat       = $this->get(ChatService::class);
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->beginTransaction();
        $chat->send($this->ana, $this->dm, 'inner');
        $connection->commit();
        // A new savepoint at the same level, rolled back: the released one's effects belong to level 1 now.
        $connection->beginTransaction();
        $connection->rollBack();
        $connection->commit();
        $this->response();
        self::assertSame([ChatMessageSentEvent::class], $this->events);

        $this->events = [];
        $connection->beginTransaction();
        $connection->beginTransaction();
        $chat->send($this->ana, $this->dm, 'inner, then the outer rolled back');
        $connection->commit();
        $connection->rollBack();
        $this->response();
        self::assertSame([], $this->events, 'the parent rolled back: dropped with it');
    }

    public function testAFailedCommitSendsNothing(): void
    {
        $connection = $this->connection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite\'s deferred foreign keys make the COMMIT itself fail.');
        }
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        $connection->executeStatement('CREATE TEMP TABLE ck_parent (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('CREATE TEMP TABLE ck_child (parent_id INTEGER REFERENCES ck_parent (id) DEFERRABLE INITIALLY DEFERRED)');
        $connection->beginTransaction();
        $this->get(ChatService::class)->send($this->ana, $this->dm, 'never committed');
        $connection->executeStatement('INSERT INTO ck_child (parent_id) VALUES (42)');
        try {
            $connection->commit();
            self::fail('the deferred foreign key fails the commit');
        } catch (DriverException) {
            // SQLite keeps the transaction open after a failed COMMIT: the application rolls it back.
            $native = $connection->getNativeConnection();
            self::assertInstanceOf(PDO::class, $native);
            $native->exec('ROLLBACK');
        }
        $this->response();

        self::assertSame([], $this->events);
        self::assertSame([], $this->realtime()->published);
        self::assertSame([], $this->push()->sent);
        self::assertFalse($this->afterCommit()->hasPending());
    }

    public function testATransactionThatEndedUnseenDropsItsEffects(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->get(ChatService::class)->send($this->ana, $this->dm, 'lost');
        // The lost-savepoint repair (a deadlock inside a nested flush): the connection is closed, the server rolled back.
        $connection->close();
        $this->response();

        self::assertSame([], $this->events);
        self::assertSame([], $this->realtime()->published);
        self::assertFalse($this->afterCommit()->hasPending());
    }

    public function testANewTransactionAfterAnUnseenEndDropsTheOldEffects(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->get(ChatService::class)->send($this->ana, $this->dm, 'lost');
        $connection->close();
        $connection->beginTransaction();
        $connection->commit();
        $this->response();

        self::assertSame([], $this->events, 'the commit of the next transaction never sends the effects of the lost one');
    }

    public function testAFailingEffectAfterTheCommitIsLoggedAndTheOthersRun(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->addListener(ChatMessageSentEvent::class, static function (): void {
            throw new RuntimeException('listener down');
        }, 100);
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->get(ChatService::class)->send($this->ana, $this->dm, 'held');
        $connection->commit();
        $this->response();

        self::assertSame(['message'], $this->realtime()->types(), 'the publish still went out');
    }

    public function testANewRequestStartsWithNothingHeld(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->get(ChatService::class)->send($this->ana, $this->dm, 'left over');
        // FrankenPHP worker: the request died with its transaction open; the next request begins on the same kernel.
        $listeners = array_map(static fn (mixed $listener): mixed => is_array($listener) ? $listener[1] : null, $this->dispatcher()->getListeners(KernelEvents::REQUEST));
        self::assertContains('onKernelRequest', $listeners, 'registered on kernel.request');
        $this->afterCommit()->onKernelRequest(new RequestEvent($this->kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST));
        self::assertFalse($this->afterCommit()->hasPending());
        $connection->commit();
        $this->response();
        self::assertSame([], $this->events);
    }

    public function testAnOriginRoundTripsThroughTheHeldWrite(): void
    {
        $messaging  = $this->get(ChatMessagingWithOriginInterface::class);
        $connection = $this->connection();
        $connection->beginTransaction();
        $view = $messaging->send($this->ana, $this->dm->getUuid(), 'via MCP', 'mcp');
        $connection->commit();
        $this->response();

        self::assertSame('mcp', $view->origin);
        self::assertSame('mcp', $this->realtime()->published[0]['payload']['message']['origin'] ?? null);
    }

    private function response(): void
    {
        $this->dispatcher()->dispatch(new ResponseEvent($this->kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, new Response()), KernelEvents::RESPONSE);
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }

    private function afterCommit(): ChatAfterCommit
    {
        return $this->get(ChatAfterCommit::class);
    }

    private function realtime(): RecordingRealtime
    {
        return $this->get(RecordingRealtime::class);
    }

    private function push(): RecordingPushSender
    {
        return $this->get(RecordingPushSender::class);
    }
}
