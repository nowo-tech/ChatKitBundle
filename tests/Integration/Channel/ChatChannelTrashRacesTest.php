<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Import\ChatImportChunkWriter;
use Nowo\ChatKitBundle\Import\ChatImporter;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use Nowo\ChatKitBundle\Tests\Support\Transaction\HookedTransactionRunner;
use Nowo\TransactionContract\TransactionRunnerInterface;
use ReflectionClass;
use ReflectionProperty;

/**
 * 2.40 (spec 025, REQ-RUNTIME-003): the losing side of each race around a channel delete, staged with a runner that lets
 * another person's request commit first: a message, a settings change, an import or another delete that waited for a
 * delete takes nothing; a delete that waited for a message counts it; a delete that waited while the actor lost the
 * right, the channel became undeletable or an import began is refused; a restore whose name was taken meanwhile takes
 * the next free one, one that loses a unique-key race is retried, and a purge that waited for a restore leaves the
 * channel. On MySQL, MariaDB and PostgreSQL in the CI database matrix (filter `ChatChannelTrash`).
 */
final class ChatChannelTrashRacesTest extends ImportTestCase
{
    private HookedTransactionRunner $runner;

    private ChatChannelTrash $trash;

    protected function setUp(): void
    {
        parent::setUp();
        $real         = new ReflectionProperty(ChatChannelTrash::class, 'transactions');
        $this->runner = new HookedTransactionRunner(self::transactionsOf($real->getValue($this->get(ChatChannelTrash::class))));
        $this->trash  = self::rebuilt($this->get(ChatChannelTrash::class), ['transactions' => $this->runner]);
    }

    public function testAMessageThatWaitedForADeleteTakesNothing(): void
    {
        $ana                  = $this->user('Ana');
        $luis                 = $this->user('Luis');
        $channel              = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $chat                 = self::rebuilt($this->get(ChatService::class), ['transactions' => $this->runner]);
        $lines                = $this->messages($channel);
        $this->runner->before = function () use ($ana, $channel): void {
            $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        };

        try {
            $chat->send($luis, $channel->getConversation(), 'late');
            self::fail('a message went into a deleted channel');
        } catch (ChatNotFoundException) {
        }
        self::assertSame($lines, $this->messages($channel));
        $this->runner->before = function () use ($ana, $channel): void {
            $this->get(ChatChannelTrash::class)->restore($ana, $channel->getUuid(), ChatChannelOrigin::Web);
            $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        };
        try {
            $chat->buzz($luis, $channel->getConversation());
            self::fail('a buzz went into a deleted channel');
        } catch (ChatNotFoundException) {
        }
    }

    public function testADeleteThatWaitedForAMessageCountsIt(): void
    {
        $ana                  = $this->user('Ana');
        $luis                 = $this->user('Luis');
        $channel              = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $heard                = $this->record(ChatChannelChangedEvent::class);
        $this->runner->before = function () use ($luis, $channel): void {
            $this->get(ChatService::class)->send($luis, $channel->getConversation(), 'just in time');
        };

        $this->trash->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);

        self::assertSame(['messages' => 2, 'members' => 2, 'attachments' => 0], $heard->events[0]->details);
    }

    public function testASettingsChangeOrAnotherDeleteThatWaitedForADeleteIsNotFound(): void
    {
        $ana           = $this->user('Ana');
        $luis          = $this->user('Luis');
        $mod           = $this->user('Mod Mia');
        $channel       = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Admin]);
        $real          = new ReflectionProperty(ChatChannelManager::class, 'transactions');
        $manager       = self::rebuilt($this->manager(), ['transactions' => new HookedTransactionRunner(self::transactionsOf($real->getValue($this->manager())))]);
        $managerRunner = (new ReflectionProperty(ChatChannelManager::class, 'transactions'))->getValue($manager);
        self::assertInstanceOf(HookedTransactionRunner::class, $managerRunner);
        $managerRunner->before = function () use ($ana, $channel): void {
            $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        };

        self::assertRefused('not_found', 404, static fn (): mixed => $manager->update($luis, $channel, null, 'On call', null, null, ChatChannelOrigin::Web));

        $other                = $this->createChannel($ana, 'Design');
        $this->runner->before = function () use ($mod, $other): void {
            $this->get(ChatChannelTrash::class)->delete($mod, $other, 'Design', ChatChannelOrigin::Web);
        };
        self::assertRefused('not_found', 404, fn (): mixed => $this->trash->delete($ana, $other, 'Design', ChatChannelOrigin::Web));
    }

    public function testADeleteIsRefusedWhenTheRightTheMarkOrTheImportChangedWhileItWaited(): void
    {
        $ana                  = $this->user('Ana');
        $luis                 = $this->user('Luis');
        $channel              = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Admin]);
        $luisRule             = $this->get(ChatChannelRuleRepository::class)->personRule($channel, $luis) ?? self::fail('no rule');
        $this->runner->before = function () use ($ana, $channel, $luisRule): void {
            $this->manager()->setRole($ana, $channel, $luisRule->getUuid(), ChatChannelRole::Member, ChatChannelOrigin::Web);
        };
        self::assertRefused('manage_forbidden', 403, fn (): mixed => $this->trash->delete($luis, $channel, 'Ops', ChatChannelOrigin::Web));

        // The same demotion committed by another process: this manager still holds Luis's rule as an admin.
        $bea = $this->user('Bea');
        $this->manager()->addRules($ana, $channel, [$bea->getChatPublicId() => ChatChannelRole::Admin], [], ChatChannelOrigin::Web);
        $beaRule              = $this->get(ChatChannelRuleRepository::class)->personRule($channel, $bea) ?? self::fail('no rule');
        $this->runner->before = function () use ($beaRule): void {
            $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel_rule SET role = ? WHERE id = ?', [ChatChannelRole::Member->value, $beaRule->getId()]);
        };
        self::assertRefused('manage_forbidden', 403, fn (): mixed => $this->trash->delete($bea, $channel, 'Ops', ChatChannelOrigin::Web));

        $this->runner->before = function () use ($channel): void {
            $this->policy()->undeletable[$channel->getUuid()] = true;
        };
        self::assertRefused('channel_undeletable', 409, fn (): mixed => $this->trash->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web));
        $this->policy()->undeletable = [];

        $this->runner->before = function () use ($channel): void {
            $this->manager()->write(function () use ($channel): void {
                $row = $this->get(ChatChannelRepository::class)->find($channel->getId()) ?? self::fail('gone');
                $row->importing(true);
            });
        };
        self::assertRefused('channel_busy', 409, fn (): mixed => $this->trash->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web));
        self::assertFalse($this->fresh($channel)->isDeleted());
    }

    public function testARestoreTakesTheNextFreeNameWhenTheOldOneWasTakenWhileItWaited(): void
    {
        $ana     = $this->user('Ana');
        $bea     = $this->user('Bea');
        $mod     = $this->user('Mod Mia');
        $channel = $this->createChannel($ana, 'Ops');
        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $this->runner->before = function () use ($bea): void {
            $this->createChannel($bea, 'ops');
        };

        $restored = $this->trash->restore($mod, $channel->getUuid(), ChatChannelOrigin::Web);

        self::assertTrue($restored['renamed']);
        self::assertSame('Ops-2', $this->fresh($channel)->getName());
    }

    public function testARestoreThatLosesAUniqueRaceIsRetriedAndGivesUpAfterThreeAttempts(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $this->runner->loseUniqueRace = true;

        self::assertFalse($this->trash->restore($ana, $channel->getUuid(), ChatChannelOrigin::Web)['renamed']);
        self::assertFalse($this->fresh($channel)->isDeleted());

        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $lose = function () use (&$lose): void {
            $this->runner->loseUniqueRace = true;
            $this->runner->before         = $lose;
        };
        $this->runner->before = $lose;
        self::assertRefused('channel_conflict', 409, fn (): mixed => $this->trash->restore($ana, $channel->getUuid(), ChatChannelOrigin::Web));
        $this->runner->before = null;
        self::assertTrue($this->fresh($channel)->isDeleted());
    }

    public function testARestoreThatWaitedForAnotherRestoreGivesTheSameAnswer(): void
    {
        $ana     = $this->user('Ana');
        $mod     = $this->user('Mod Mia');
        $channel = $this->createChannel($ana, 'Ops');
        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $lines                = $this->messages($channel);
        $this->runner->before = function () use ($mod, $channel): void {
            $this->get(ChatChannelTrash::class)->restore($mod, $channel->getUuid(), ChatChannelOrigin::Web);
        };

        self::assertFalse($this->trash->restore($ana, $channel->getUuid(), ChatChannelOrigin::Web)['renamed']);
        self::assertSame($lines + 1, $this->messages($channel), 'one "restored" line');
    }

    public function testAPurgeThatWaitedForARestoreLeavesTheChannel(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE id = ?', [(new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), $channel->getId()]);
        $this->runner->before = function () use ($channel): void {
            // A restore that committed while the purge waited for the row (its state as the lock reads it).
            $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = NULL WHERE id = ?', [$channel->getId()]);
        };

        self::assertSame(['channels' => 0, 'messages' => 0], $this->trash->purge(10, 10));
        self::assertNotNull($this->em->find(ChatChannel::class, $channel->getId()));
    }

    public function testARestoreIsNotFoundWhenTheRightWasLostWhileItWaited(): void
    {
        $ana      = $this->user('Ana');
        $luis     = $this->user('Luis');
        $channel  = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Admin]);
        $luisRule = $this->get(ChatChannelRuleRepository::class)->personRule($channel, $luis) ?? self::fail('no rule');
        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $this->runner->before = function () use ($luisRule): void {
            // A demotion that committed while the restore waited for the row (an admin's rule kept in the trash).
            $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel_rule SET role = ? WHERE id = ?', [ChatChannelRole::Member->value, $luisRule->getId()]);
        };

        self::assertRefused('not_found', 404, fn (): mixed => $this->trash->restore($luis, $channel->getUuid(), ChatChannelOrigin::Web));
        self::assertTrue($this->fresh($channel)->isDeleted());
    }

    public function testAPurgeThatWaitedForAnotherPurgeFindsNothingLeft(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE id = ?', [(new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), $channel->getId()]);
        $this->runner->before = function (): void {
            // The daily purge of another worker committed first.
            $this->get(ChatChannelTrash::class)->purge(10, 10);
        };

        self::assertSame(['channels' => 0, 'messages' => 0], $this->trash->purge(10, 10));
        $this->em->clear();
        self::assertNull($this->em->find(ChatChannel::class, $channel->getId()));
    }

    public function testAnImportIntoAChannelDeletedWhileItWaitedIsRefusedAndItsKeyIsFreeAgain(): void
    {
        $ana            = $this->user('Ana');
        $target         = $this->createChannel($ana, 'founders');
        $importer       = $this->get(ChatImporter::class);
        $runner         = new HookedTransactionRunner(self::transactionsOf((new ReflectionProperty(ChatImporter::class, 'transactions'))->getValue($importer)));
        $writer         = self::rebuilt($this->get(ChatImportChunkWriter::class), ['transactions' => $runner]);
        $racing         = self::rebuilt($importer, ['transactions' => $runner, 'writer' => $writer]);
        $run            = $this->begin($ana);
        $runner->before = function () use ($ana, $target): void {
            $this->get(ChatChannelTrash::class)->delete($ana, $target, 'founders', ChatChannelOrigin::Web);
        };

        try {
            $racing->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'founders', targetChannelUuid: $target->getUuid()));
            self::fail('imported into a deleted channel');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_NOT_FOUND, $refused->reason);
        }
        // Afterwards the target is not found either, before any lock.
        try {
            $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'founders', targetChannelUuid: $target->getUuid()));
            self::fail('imported into a deleted channel');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_NOT_FOUND, $refused->reason);
        }

        // A key mapped to a channel that is then deleted: the next run creates a new channel under the freed name.
        $view    = $this->upsert($run, 'other_chat:T1:C2', 'design');
        $created = $this->row($view->channelKey);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);
        $this->get(ChatChannelTrash::class)->delete($this->user('Mod Mia'), $created, 'design', ChatChannelOrigin::Web);
        $again = $this->upsert($this->begin($ana, 'job-2'), 'other_chat:T1:C2', 'design');
        self::assertSame(ChatImportChannelView::TARGET_CREATED, $again->target);
        self::assertSame('design', $again->name);
        self::assertNotSame($view->channelKey, $again->channelKey);
    }

    public function testAMappedChannelDeletedWhileTheImportWaitedIsAConflictToRetry(): void
    {
        $ana      = $this->user('Ana');
        $run      = $this->begin($ana);
        $view     = $this->upsert($run, 'other_chat:T1:C1', 'design');
        $created  = $this->row($view->channelKey);
        $importer = $this->get(ChatImporter::class);
        $runner   = new HookedTransactionRunner(self::transactionsOf((new ReflectionProperty(ChatImporter::class, 'transactions'))->getValue($importer)));
        $racing   = self::rebuilt($importer, ['transactions' => $runner, 'writer' => self::rebuilt($this->get(ChatImportChunkWriter::class), ['transactions' => $runner])]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);
        $next           = $this->begin($ana, 'job-2');
        $mod            = $this->user('Mod Mia');
        $runner->before = function () use ($mod, $created): void {
            $this->get(ChatChannelTrash::class)->delete($mod, $created, 'design', ChatChannelOrigin::Web);
        };

        try {
            $racing->upsertChannel($next, new ChatImportChannel('other_chat:T1:C1', 'design', allowSuffix: true));
            self::fail('wrote into a deleted channel');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CONFLICT, $refused->reason);
        }
        // The retry finds the key free.
        self::assertSame(ChatImportChannelView::TARGET_CREATED, $this->importer()->upsertChannel($next, new ChatImportChannel('other_chat:T1:C1', 'design', allowSuffix: true))->target);
    }

    private function messages(ChatChannel $channel): int
    {
        return $this->em->getRepository(ChatMessage::class)->count(['conversation' => $channel->getConversation()->getId()]);
    }

    private function fresh(ChatChannel $channel): ChatChannel
    {
        $this->em->clear();

        return $this->em->find(ChatChannel::class, $channel->getId()) ?? self::fail('gone');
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
