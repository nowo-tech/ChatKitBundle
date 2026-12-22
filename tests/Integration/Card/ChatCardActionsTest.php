<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Card;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Nowo\ChatKitBundle\Card\ChatCardActionRefused;
use Nowo\ChatKitBundle\Card\ChatCardActions;
use Nowo\ChatKitBundle\Card\ChatCards;
use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Contract\ChatCardActionHandlerInterface;
use Nowo\ChatKitBundle\Contract\ChatCardUpdatesInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatCardActionOption;
use Nowo\ChatKitBundle\Model\ChatCardActionResult;
use Nowo\ChatKitBundle\Model\ChatCardScope;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Repository\ChatIdempotencyKeyRepository;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Nowo\TransactionContract\TransactionRunnerInterface;
use RuntimeException;
use stdClass;

use function assert;
use function implode;

/**
 * 2.16 (Beacon spec 275): ChatCardActions with odd handlers — repeated types fail loudly, an isAllowed() that throws
 * refuses, options are deduplicated, capped and dropped when one is not an option, and a run without a key calls the
 * handler directly.
 */
final class ChatCardActionsTest extends DatabaseTestCase
{
    protected function cardProviders(): bool
    {
        return true;
    }

    protected function botCards(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['bots' => ['alerts' => ['name' => 'Beacon alerts', 'card_types' => ['alert']]]]]];
    }

    public function testRepeatedHandlerTypesFailLoudly(): void
    {
        $actions = $this->actions([$this->handler(), $this->handler()]);
        $this->expectException(LogicException::class);
        $actions->isEnabled();
    }

    public function testOddHandlersAreRefusalsAndOptionsAreCleanedUp(): void
    {
        [$ana, $message] = $this->alert();
        $options         = [];
        for ($i = 0; $i < 120; ++$i) {
            $options[] = new ChatCardActionOption('v' . ($i % 110), 'Value ' . $i);
        }
        $handler = $this->handler(options: $options);
        $actions = $this->actions([$handler]);
        self::assertTrue($actions->isEnabled());
        $listed = $actions->options($ana, $message, 'alert', 'a1', 'assign');
        self::assertCount(ChatCardActions::MAX_OPTIONS, $listed, 'repeated values dropped, then capped');
        self::assertSame('Value 0', $listed[0]->label);

        // Without a key the handler runs at once.
        self::assertSame(['notice' => 'done', 'replayed' => false], $actions->run($ana, $message, 'alert', 'a1', 'assign', 'v3'));

        // A yielded value that is not an option fails the whole list (logged by class name).
        $logger  = new RecordingLogger();
        $actions = $this->actions([$this->handler(options: [new ChatCardActionOption('v1', 'One'), new stdClass()])], $logger);
        self::assertSame([], $actions->options($ana, $message, 'alert', 'a1', 'assign'));
        self::assertStringContainsString('UnexpectedValueException', implode("\n", $logger->lines));

        // An isAllowed() that throws is a refusal.
        $actions = $this->actions([$this->handler(allowed: static fn (): bool => throw new RuntimeException('down'))], $logger);
        try {
            $actions->run($ana, $message, 'alert', 'a1', 'resolve', null);
            self::fail('allowed');
        } catch (ChatCardActionRefused $refused) {
            self::assertSame(ChatCardActions::FORBIDDEN, $refused->error);
        }
        // A malformed card id is not found.
        try {
            $this->actions([$this->handler()])->run($ana, $message, 'alert', 'a 1', 'resolve', null);
            self::fail('id');
        } catch (ChatCardActionRefused $refused) {
            self::assertSame(ChatCardActions::NOT_FOUND, $refused->error);
        }
    }

    public function testAKeyClaimedByAnotherRequestMeanwhileIsAReplay(): void
    {
        [$ana, $message] = $this->alert();
        $keys            = $this->get(ChatIdempotencyKeyRepository::class);
        $hash            = ChatIdempotency::hash(['card_action', $message->getUuid(), 'alert', 'a1', 'resolve', null]);
        // The other request claims the key after this one found it free, before this one claims it.
        $runner = new class($keys, $ana, $hash) implements TransactionRunnerInterface {
            public function __construct(private readonly ChatIdempotencyKeyRepository $keys, private readonly TestUser $user, private readonly string $hash)
            {
            }

            public function run(callable $operation): mixed
            {
                $this->keys->claim($this->user, 'card-race', $this->hash, new DateTimeImmutable());

                return $operation();
            }
        };
        $handler = $this->handler(allowed: static fn (): bool => true);
        $updates = new class implements ChatCardUpdatesInterface {
            /** @var list<string> */
            public array $changed = [];

            public function changed(string $type, string $id, string $conversationUuid): int
            {
                $this->changed[] = $type . ':' . $id;

                return 1;
            }
        };
        $actions = $this->actions([$handler], null, $runner, $updates);
        self::assertSame(['notice' => '', 'replayed' => true], $actions->run($ana, $message, 'alert', 'a1', 'resolve', null, 'card-race'));
        // Audit ZOR-I1: a replay changed nothing, so no reader is told the card changed.
        self::assertSame([], $updates->changed);
    }

    public function testOnlyARunThatRanTellsTheReaders(): void
    {
        [$ana, $message] = $this->alert();
        $updates         = new class implements ChatCardUpdatesInterface {
            /** @var list<string> */
            public array $changed = [];

            public function changed(string $type, string $id, string $conversationUuid): int
            {
                $this->changed[] = $type . ':' . $id;

                return 1;
            }
        };
        $actions = $this->actions([$this->handler(allowed: static fn (): bool => true)], null, null, $updates);
        self::assertFalse($actions->run($ana, $message, 'alert', 'a1', 'resolve', null, 'card-once')['replayed']);
        self::assertTrue($actions->run($ana, $message, 'alert', 'a1', 'resolve', null, 'card-once')['replayed']);
        self::assertSame(['alert:a1'], $updates->changed);
    }

    /**
     * @return array{TestUser, ChatMessage}
     */
    private function alert(): array
    {
        $ana                                                              = $this->user('Ana');
        $channel                                                          = $this->get(ChatService::class)->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $this->get(TestAlertStore::class)->roles[$ana->getChatPublicId()] = 'triage';
        $uuid                                                             = $this->get(ChatBotCardsInterface::class)->post($channel->getUuid(), 'alerts', 'alert', 'a1')->uuid;
        $message                                                          = $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $uuid]);
        assert($message instanceof ChatMessage);

        return [$ana, $message];
    }

    /**
     * @param list<ChatCardActionHandlerInterface> $handlers
     */
    private function actions(array $handlers, ?RecordingLogger $logger = null, ?TransactionRunnerInterface $runner = null, ?ChatCardUpdatesInterface $updates = null): ChatCardActions
    {
        $em = $this->kernel->getContainer()->get(TestKernel::ENTITY_MANAGER_ALIAS);
        assert($em instanceof EntityManagerInterface);

        return new ChatCardActions($this->get(ChatCards::class), $this->get(ChatReferences::class), $this->get(ChatIdempotency::class), $updates ?? $this->get(ChatCardUpdatesInterface::class), $em, $handlers, $runner, $logger);
    }

    /**
     * @param list<mixed> $options
     * @param (callable(): bool)|null $allowed
     */
    private function handler(array $options = [], ?callable $allowed = null): ChatCardActionHandlerInterface
    {
        return new class($options, $allowed) implements ChatCardActionHandlerInterface {
            /**
             * @param list<mixed> $options
             * @param (callable(): bool)|null $allowed
             */
            public function __construct(private readonly array $options, private $allowed)
            {
            }

            public function cardType(): string
            {
                return 'alert';
            }

            public function isAllowed(ChatCardScope $scope, string $id, string $action): bool
            {
                return $this->allowed === null ? true : ($this->allowed)();
            }

            public function options(ChatCardScope $scope, string $id, string $action): iterable
            {
                yield from $this->options;
            }

            public function handle(ChatCardScope $scope, string $id, string $action, ?string $value): ChatCardActionResult
            {
                return new ChatCardActionResult($value === 'v3' ? 'done' : 'other');
            }
        };
    }
}
