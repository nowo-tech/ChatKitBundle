<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\ClientApi;

use Nowo\ChatKitBundle\ClientApi\ChatClientDirectOpener;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatIdempotencyKey;
use Nowo\ChatKitBundle\Repository\ChatIdempotencyKeyRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Transaction\HookedTransactionRunner;
use Nowo\TransactionContract\TransactionRunnerInterface;
use ReflectionClass;
use ReflectionProperty;

/**
 * 2.28 (REQ-RUNTIME-003): the staged races of POST direct (tests/Database/ConcurrentWritersTest runs the real ones).
 */
final class ChatClientDirectOpenerTest extends DatabaseTestCase
{
    private HookedTransactionRunner $runner;

    private ChatClientDirectOpener $racing;

    protected function setUp(): void
    {
        parent::setUp();
        $chat  = $this->get(ChatService::class);
        $class = new ReflectionClass($chat);
        $inner = (new ReflectionProperty($chat, 'transactions'))->getValue($chat);
        self::assertInstanceOf(TransactionRunnerInterface::class, $inner);
        $this->runner = new HookedTransactionRunner($inner);
        $arguments    = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $arguments[$parameter->getName()] = $parameter->getName() === 'transactions' ? $this->runner : $class->getProperty($parameter->getName())->getValue($chat);
        }
        $this->racing = new ChatClientDirectOpener($this->get(ChatIdempotencyKeyRepository::class), $class->newInstanceArgs($arguments));
    }

    public function testTheLoserOfThePairRaceAnswersTheWinnersConversationAsExisting(): void
    {
        $ana                          = $this->user('Ana');
        $luis                         = $this->user('Luis');
        $winner                       = null;
        $this->runner->loseUniqueRace = true;
        $this->runner->before         = function () use ($ana, $luis, &$winner): void {
            $winner = $this->get(ChatClientDirectOpener::class)->open($luis, $ana, null, 'tok-luis', 'k-1');
        };

        $loser = $this->racing->open($ana, $luis, null, 'tok-ana', 'k-1');

        self::assertIsArray($winner);
        self::assertSame(['uuid' => $winner['uuid'], 'created' => true, 'replayed' => false], $winner);
        self::assertSame(['uuid' => $winner['uuid'], 'created' => false, 'replayed' => false], $loser);
        // Its replay stays "existing", the winner's "created".
        self::assertSame(['uuid' => $winner['uuid'], 'created' => false, 'replayed' => true], $this->racing->open($ana, $luis, null, 'tok-ana', 'k-1'));
        self::assertSame(['uuid' => $winner['uuid'], 'created' => true, 'replayed' => true], $this->racing->open($luis, $ana, null, 'tok-luis', 'k-1'));
        self::assertCount(1, $this->em->getRepository(ChatConversation::class)->findAll());
    }

    public function testTheSameRequestRacingItselfReplaysTheFirstAnswer(): void
    {
        $ana                  = $this->user('Ana');
        $luis                 = $this->user('Luis');
        $this->runner->before = function () use ($ana, $luis): void {
            $this->get(ChatClientDirectOpener::class)->open($ana, $luis, null, 'tok-ana', 'k-1');
        };

        $second = $this->racing->open($ana, $luis, null, 'tok-ana', 'k-1');

        self::assertSame([true, true], [$second['created'], $second['replayed']]);
        self::assertCount(1, $this->em->getRepository(ChatConversation::class)->findAll());
        self::assertCount(1, $this->em->getRepository(ChatIdempotencyKey::class)->findAll());
    }

    public function testAConversationFoundByTheAccessCheckIsNeverCreatedAgain(): void
    {
        $ana                  = $this->user('Ana');
        $luis                 = $this->user('Luis');
        $chat                 = $this->get(ChatService::class);
        $direct               = $chat->openDirect($ana, $luis);
        $uuid                 = $direct->getUuid();
        $this->runner->before = static function () use ($chat, $direct): void {
            $chat->dropEmptyDirect($direct);
        };

        self::assertSame(['uuid' => $uuid, 'created' => false, 'replayed' => false], $this->racing->open($ana, $luis, $direct, 'tok-ana', 'k-1'));
        self::assertSame([], $this->em->getRepository(ChatConversation::class)->findAll());
    }
}
