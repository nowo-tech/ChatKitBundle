<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelImporter;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatChannelImport;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatIdempotencyKeyRepository;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelImportSource;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Transaction\HookedTransactionRunner;
use Nowo\TransactionContract\TransactionRunnerInterface;
use ReflectionClass;
use ReflectionProperty;

/**
 * 2.19 (spec 010, REQ-RUNTIME-003): the losing side of each channel race, staged with a runner that lets another
 * request commit first (or loses a unique-key race): an Idempotency-Key claimed meanwhile is a replay, a look-alike
 * name committed first is 409 `name_taken`, a right lost before the lock is 403, a scope lost before the lock leaves no
 * group membership to keep, and an import that loses its key is skipped (`concurrent_import`).
 */
final class ChatChannelRacesTest extends ChannelTestCase
{
    private HookedTransactionRunner $runner;

    private ChatChannelManager $racing;

    protected function chatKitConfig(): array
    {
        $config                                                     = self::channelsConfig();
        $config['profiles']['default']['channels']['import_source'] = TestChannelImportSource::class;

        return $config;
    }

    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $real         = new ReflectionProperty(ChatChannelManager::class, 'transactions');
        $this->runner = new HookedTransactionRunner(self::transactionsOf($real->getValue($this->manager())));
        $this->racing = self::rebuilt($this->manager(), ['transactions' => $this->runner]);
    }

    public function testAKeyClaimedMeanwhileReplaysTheWinnersChannel(): void
    {
        $ana                  = $this->user('Ana');
        $key                  = ChatChannelManager::idempotencyKey('web', 'race-1');
        $winner               = null;
        $this->runner->before = function () use ($ana, $key, &$winner): void {
            $winner = $this->manager()->create($ana, new ChatChannelDraft('Ops'), ChatChannelOrigin::Web, $key, 'hash')[0];
        };

        [$row, $replayed] = $this->racing->create($ana, new ChatChannelDraft('Ops'), ChatChannelOrigin::Web, $key, 'hash');

        self::assertTrue($replayed);
        self::assertNotNull($winner);
        self::assertSame($winner->getUuid(), $row->getUuid());
        self::assertCount(1, $this->get(ChatChannelRepository::class)->findAll());
    }

    public function testTheLoserOfANameRaceAnswersNameTaken(): void
    {
        $ana                          = $this->user('Ana');
        $channel                      = $this->createChannel($ana, 'Ops');
        $this->runner->loseUniqueRace = true;
        self::assertRefused('name_taken', 409, fn (): mixed => $this->racing->create($ana, new ChatChannelDraft('Design'), ChatChannelOrigin::Web));

        $this->runner->loseUniqueRace = true;
        self::assertRefused('name_taken', 409, fn (): mixed => $this->racing->update($ana, $channel, 'Support', false, null, null, ChatChannelOrigin::Web));
        self::assertSame('Ops', $channel->getName());
    }

    public function testAKeyClaimedMeanwhileReportsTheRulesUnchangedAsAReplay(): void
    {
        $ana                  = $this->user('Ana');
        $luis                 = $this->user('Luis');
        $channel              = $this->createChannel($ana, 'Ops');
        $this->runner->before = function () use ($ana): void {
            $this->manager()->write(fn (): bool => $this->get(ChatIdempotencyKeyRepository::class)->claim($ana, 'add-race', 'hash', new DateTimeImmutable()));
        };

        $lines = $this->em->getRepository(ChatMessage::class)->count(['conversation' => $channel->getConversation()]);
        $heard = $this->record(ChatChannelChangedEvent::class);

        $result = $this->racing->addRules($ana, $channel, [$luis->getChatPublicId() => ChatChannelRole::Member], [], ChatChannelOrigin::Web, 'add-race', 'hash');

        // The winner's request has not added Luis yet: the replay writes no rule, no line and no event (audit ZKF-L6).
        self::assertSame(['added' => [], 'unchanged' => [], 'replayed' => true], $result);
        self::assertFalse($this->get(ChatOwnedChannels::class)->isMember($luis, $channel));
        self::assertSame($lines, $this->em->getRepository(ChatMessage::class)->count(['conversation' => $channel->getConversation()]));
        self::assertSame([], $heard->events);
    }

    public function testARightLostBeforeTheLockIsForbidden(): void
    {
        $ana                  = $this->user('Ana');
        $luis                 = $this->user('Luis');
        $channel              = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Admin]);
        $anaRule              = $this->get(ChatChannelRuleRepository::class)->personRule($channel, $ana) ?? self::fail('no rule');
        $this->runner->before = function () use ($luis, $channel, $anaRule): void {
            $this->manager()->setRole($luis, $channel, $anaRule->getUuid(), ChatChannelRole::Member, ChatChannelOrigin::Web);
        };

        self::assertRefused('manage_forbidden', 403, fn (): mixed => $this->racing->update($ana, $channel, null, 'Changed', null, null, ChatChannelOrigin::Web));
        self::assertNull($channel->getDescription());
    }

    public function testAScopeLostBeforeTheLockLeavesNoGroupToStayThrough(): void
    {
        $ana                         = $this->user('Ana');
        $luis                        = $this->user('Luis');
        $this->policy()->extraScopes = ['Ana' => ['org:beta'], 'Luis' => ['org:beta']];
        $channel                     = $this->manager()->create($ana, new ChatChannelDraft('Beta', null, ChatChannelVisibility::Public, 'org:beta', [$luis->getChatPublicId() => ChatChannelRole::Member]), ChatChannelOrigin::Web)[0];
        $this->runner->before        = function (): void {
            $this->policy()->extraScopes = [];
            $this->get(ChatChannelRequestMemo::class)->reset();
        };

        $this->racing->leave($luis, $channel, ChatChannelOrigin::Web);

        self::assertFalse($this->get(ChatOwnedChannels::class)->isMember($luis, $channel));
    }

    /**
     * 2.21 (REQ-RUNTIME-003): a join retried with the same Idempotency-Key while the first attempt commits waits on the
     * channel lock, then replays (one rule, one line, one event).
     */
    public function testAJoinRetriedWithTheSameKeyReplays(): void
    {
        $ana                  = $this->user('Ana');
        $bea                  = $this->user('Bea');
        $channel              = $this->createChannel($ana, 'Ops');
        $key                  = ChatChannelManager::idempotencyKey('web', 'join-race');
        $this->runner->before = function () use ($bea, $channel, $key): void {
            $this->manager()->join($bea, $channel, ChatChannelOrigin::Web, $key, 'hash');
        };
        $heard = $this->record(ChatChannelChangedEvent::class);

        [, $replayed] = $this->racing->join($bea, $channel, ChatChannelOrigin::Web, $key, 'hash');

        self::assertTrue($replayed);
        self::assertCount(1, $heard->events, 'only the winner wrote the join');
        self::assertCount(2, $this->get(ChatChannelRuleRepository::class)->rulesOf($channel));
    }

    /**
     * 2.22: the explorable scopes are read again under the channel lock: a scope left out meanwhile is a 404.
     */
    public function testAScopeNoLongerExplorableBeforeTheLockIsNotFound(): void
    {
        $ana                  = $this->user('Ana');
        $bea                  = $this->user('Bea');
        $channel              = $this->createChannel($ana, 'Ops');
        $this->runner->before = function (): void {
            $this->policy()->explorable = ['Bea' => []];
        };

        self::assertRefused('not_found', 404, fn (): mixed => $this->racing->join($bea, $channel, ChatChannelOrigin::Web));
        self::assertFalse($this->get(ChatOwnedChannels::class)->isMember($bea, $channel));
    }

    /**
     * 2.22: the visibility rule is asked again under the channel lock.
     */
    public function testPublicForbiddenBeforeTheLockIsRefused(): void
    {
        $ana                  = $this->user('Ana');
        $channel              = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private);
        $this->runner->before = function (): void {
            $this->policy()->privateOnly = [TestChannelPolicy::SCOPE => true];
        };
        $denied = $this->record(ChatChannelDeniedEvent::class);

        self::assertRefused('visibility_forbidden', 403, fn (): mixed => $this->racing->update($ana, $channel, null, false, ChatChannelVisibility::Public, null, ChatChannelOrigin::Web));
        // Audit ZMI-L2: the refusal under the lock is audited too.
        self::assertSame([['visibility_forbidden', $channel->getUuid(), ChatChannelOrigin::Web]], array_map(static fn (ChatChannelDeniedEvent $event): array => [$event->error, $event->channelUuid, $event->origin], $denied->events));
        $this->em->clear();
        self::assertTrue($this->get(ChatChannelRepository::class)->findOneByKey($channel->getKey())?->isPrivate());
    }

    /**
     * 2.22.1: a PATCH refused for its visibility under the lock saves nothing — the rename and the description that
     * came with it are not written either (no line, no change event, the version unchanged).
     */
    public function testAPatchRefusedForItsVisibilityUnderTheLockSavesNothing(): void
    {
        $ana                  = $this->user('Ana');
        $channel              = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Private, [], [], 'Before');
        $version              = $channel->getVersion();
        $lines                = $this->em->getRepository(ChatMessage::class)->count(['conversation' => $channel->getConversation()]);
        $this->runner->before = function (): void {
            $this->policy()->privateOnly = [TestChannelPolicy::SCOPE => true];
        };
        $heard = $this->record(ChatChannelChangedEvent::class);

        self::assertRefused('visibility_forbidden', 403, fn (): mixed => $this->racing->update($ana, $channel, 'Ops room', 'After', ChatChannelVisibility::Public, null, ChatChannelOrigin::Web));
        self::assertSame(['Ops', 'Before', true], [$channel->getName(), $channel->getDescription(), $channel->isPrivate()]);
        self::assertSame([], $heard->events);
        $this->em->clear();
        $stored = $this->get(ChatChannelRepository::class)->findOneByKey($channel->getKey());
        self::assertSame(['Ops', 'Before', true, $version], [$stored?->getName(), $stored?->getDescription(), $stored?->isPrivate(), $stored?->getVersion()]);
        self::assertSame($lines, $this->em->getRepository(ChatMessage::class)->count(['conversation' => $stored?->getConversation()]));
    }

    public function testAJoinRacingAnotherJoinWithoutAKeyIsTheSameAnswer(): void
    {
        $ana                  = $this->user('Ana');
        $bea                  = $this->user('Bea');
        $channel              = $this->createChannel($ana, 'Ops');
        $this->runner->before = function () use ($bea, $channel): void {
            $this->manager()->join($bea, $channel, ChatChannelOrigin::ClientApi);
        };

        self::assertTrue($this->racing->join($bea, $channel, ChatChannelOrigin::Web)[1]);
        self::assertCount(2, $this->get(ChatChannelRuleRepository::class)->rulesOf($channel));
    }

    public function testAChannelArchivedBeforeTheJoinLockIsNotFound(): void
    {
        $ana                  = $this->user('Ana');
        $bea                  = $this->user('Bea');
        $channel              = $this->createChannel($ana, 'Ops');
        $this->runner->before = function () use ($ana, $channel): void {
            $this->manager()->archive($ana, $channel, true, ChatChannelOrigin::Web);
        };

        self::assertRefused('not_found', 404, fn (): mixed => $this->racing->join($bea, $channel, ChatChannelOrigin::Web));
        self::assertFalse($this->get(ChatOwnedChannels::class)->isMember($bea, $channel));
    }

    public function testAJoinKeyUsedForAnotherRequestIsRefused(): void
    {
        $ana     = $this->user('Ana');
        $bea     = $this->user('Bea');
        $channel = $this->createChannel($ana, 'Ops');
        $this->manager()->write(fn (): bool => $this->get(ChatIdempotencyKeyRepository::class)->claim($bea, 'used', 'other-hash', new DateTimeImmutable()));

        self::assertRefused('idempotency_mismatch', 422, fn (): mixed => $this->manager()->join($bea, $channel, ChatChannelOrigin::Web, 'used', 'hash'));
    }

    public function testAnImportThatLosesItsKeyIsSkipped(): void
    {
        $ana                                                 = $this->user('Ana');
        $at                                                  = new DateTimeImmutable('2026-01-02 03:04:05');
        $this->get(TestChannelImportSource::class)->channels = [
            new ChatChannelImport('chatkit:66666666-6666-4666-8666-666666666666', '66666666-6666-4666-8666-666666666666', 'org:acme', 'Racing', null, ChatChannelVisibility::Public, null, $ana, $ana, $at, []),
        ];
        $importer                     = self::rebuilt($this->get(ChatChannelImporter::class), ['manager' => $this->racing]);
        $this->runner->loseUniqueRace = true;

        self::assertSame([['key' => 'chatkit:66666666-6666-4666-8666-666666666666', 'action' => ChatChannelImporter::SKIPPED, 'name' => 'Racing', 'reason' => 'concurrent_import', 'madePrivate' => false]], $importer->page(null, 10, false));
        self::assertNull($this->get(ChatChannelRepository::class)->findOneByKey('chatkit:66666666-6666-4666-8666-666666666666'));
    }

    private static function transactionsOf(mixed $runner): TransactionRunnerInterface
    {
        self::assertInstanceOf(TransactionRunnerInterface::class, $runner);

        return $runner;
    }

    /**
     * The same service built again from its own constructor arguments, some replaced.
     *
     * @template T of object
     *
     * @param T $service
     * @param array<string, mixed> $replace Constructor arguments by name
     *
     * @return T
     */
    private static function rebuilt(object $service, array $replace): object
    {
        $class = new ReflectionClass($service);
        $args  = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name        = $parameter->getName();
            $args[$name] = $replace[$name] ?? $class->getProperty($name)->getValue($service);
        }

        return $class->newInstanceArgs($args);
    }

    /**
     * @param callable(): mixed $call
     */
    private static function assertRefused(string $error, int $status, callable $call): void
    {
        try {
            $call();
            self::fail('Expected ' . $error);
        } catch (ChatChannelActionException $refused) {
            self::assertSame([$error, $status], [$refused->error, $refused->status]);
        }
    }
}
