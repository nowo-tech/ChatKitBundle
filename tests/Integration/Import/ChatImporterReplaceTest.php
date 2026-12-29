<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Import\ChatImporter;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportSweeper;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatReplaceDecision;
use Nowo\ChatKitBundle\Repository\ChatImportRepository;
use Nowo\ChatKitBundle\Service\ChatDraft;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReplacePolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function array_values;
use function count;

/**
 * 2.45 (section 7, FR-MG-201..208): a `replace` import puts the channel's history into a trashed snapshot (resumable
 * clearing steps), imports over it, and the snapshot can be restored (or is purged after `channels.trash_days`).
 */
final class ChatImporterReplaceTest extends ImportTestCase
{
    private const string KEY = 'slack:T1:C7';

    protected function importConfig(): array
    {
        return ['replace_policy' => TestReplacePolicy::class, 'merge_batch' => 2];
    }

    public function testAReplaceClearsImportsAndTheSnapshotComesBack(): void
    {
        [$ana, $target, $natives] = $this->channelWithHistory();
        $events                   = [];
        $this->get(EventDispatcherInterface::class)->addListener(ChatChannelChangedEvent::class, static function (ChatChannelChangedEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $run  = $this->begin($ana);
        $view = $this->importer()->upsertChannel($run, $this->input($target));
        self::assertSame(['replace', 'clearing', count($natives)], [$view->nativeMode, $view->phase, $view->remaining]);
        self::assertNotNull($view->snapshotUuid);
        self::assertTrue($this->row($target->getKey())->isImporting(), 'FR-MG-201: hidden during the swap');
        try {
            $this->importer()->importMessages($run, self::KEY, [self::text('i1', $ana, 'imported one', 1)]);
            self::fail('clearing');
        } catch (ChatImportException $refused) {
            self::assertSame(ChatImportException::CHANNEL_CLEARING, $refused->reason);
        }
        $cleared = $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($run, self::KEY);
        self::assertSame(['importing', 0], [$cleared->phase, $cleared->remaining]);
        self::assertSame(count($natives), $cleared->count('cleared'));
        self::assertSame(1, $cleared->count('clearedThreads'));
        self::assertSame([], $this->messagesOf($target->getKey()));
        self::assertNull($this->row($target->getKey())->getConversation()->getImportFloorMessageId());

        $this->importer()->importMessages($run, self::KEY, [self::text('i1', $ana, 'imported one', 1), self::text('i2', $ana, 'imported two', 2)]);
        $sealed = $this->importer()->sealChannel($run, self::KEY);
        self::assertSame(ChatImportChannelView::SEALED, $sealed->state);
        self::assertSame($view->snapshotUuid, $sealed->snapshotUuid);
        self::assertFalse($this->row($target->getKey())->isImporting());
        $rows = $this->messagesOf($target->getKey());
        self::assertSame(['imported one', 'imported two', 'chat.import.replaced_line', 'chat.import.line'], array_map(static fn (ChatMessage $message): string => $message->getBody(), $rows));
        foreach ($rows as $row) {
            self::assertTrue($row->isHistory(), 'Q-MG-9: never unread, never notified');
        }
        // A JSON column: MySQL keeps its own key order.
        self::assertEquals(['source' => 'other_chat', 'date' => $rows[2]->getCreatedAt()->format('Y-m-d'), 'purgeAt' => $rows[2]->getCreatedAt()->modify('+30 days')->format('Y-m-d'), 'cleared' => (string) count($natives), 'imported' => '2'], $rows[2]->getMeta()['params'] ?? null);
        $replaced = array_values(array_filter($events, static fn (ChatChannelChangedEvent $event): bool => $event->change === ChatChannelChange::HistoryReplaced));
        self::assertCount(1, $replaced);
        self::assertSame(['cleared' => count($natives), 'imported' => 2, 'snapshotUuid' => $view->snapshotUuid], $replaced[0]->details);
        self::assertSame(1, $this->importer()->finish($run)->count('channelsReplaced'));

        // FR-MG-207: never a channel of the trash list nor restorable as one; listed in the channel's histories.
        $channels = $this->get(ChatChannelsInterface::class);
        self::assertSame([], $channels->trashedChannels($ana));
        $history = $this->get(ChatChannelHistoryInterface::class);
        try {
            $channels->restoreChannel($ana, (string) $view->snapshotUuid);
            self::fail('not a channel');
        } catch (ChatChannelActionException $refused) {
            self::assertSame(404, $refused->status);
        }
        $listed = $history->historySnapshots($ana, $target->getUuid());
        self::assertSame([[(string) $view->snapshotUuid, count($natives)]], array_map(static fn (array $row): array => [$row['uuid'], $row['messages']], $listed));
        self::assertSame([], $history->historySnapshots($this->user('Eve'), $target->getUuid()), 'not Eve\'s to restore');

        $restored = $history->restoreHistory($ana, $target->getUuid(), (string) $view->snapshotUuid);
        self::assertSame(['restored' => count($natives), 'skipped' => 0], $restored);
        $after = $this->messagesOf($target->getKey());
        foreach ($natives as $id => $body) {
            $back = array_values(array_filter($after, static fn (ChatMessage $message): bool => (int) $message->getId() === $id));
            self::assertCount(1, $back, 'FR-MG-003: the same row, the same id');
            self::assertSame([$body, false], [$back[0]->getBody(), $back[0]->isHistory()]);
        }
        self::assertCount(count($natives) + 5, $after, 'both histories and the restored line');
        self::assertSame('chat.import.restored_line', $after[count($after) - 1]->getBody());
        self::assertSame([], $history->historySnapshots($ana, $target->getUuid()));
        $root = array_values(array_filter($after, static fn (ChatMessage $message): bool => $message->getBody() === 'native one'))[0];
        self::assertSame(1, $root->getThreadReplyCount());
        try {
            $history->restoreHistory($ana, $target->getUuid(), (string) $view->snapshotUuid);
            self::fail('gone');
        } catch (ChatChannelActionException $refused) {
            self::assertSame(404, $refused->status);
        }
    }

    public function testTheHostsPortDecidesAndIsAskedAgainOnTheFirstStep(): void
    {
        [$ana, $target]  = $this->channelWithHistory();
        $policy          = $this->get(TestReplacePolicy::class);
        $policy->refusal = ChatReplaceDecision::LEGAL_HOLD;
        $run             = $this->begin($ana);
        try {
            $this->importer()->upsertChannel($run, $this->input($target));
            self::fail('refused');
        } catch (ChatImportException $refused) {
            self::assertSame([ChatImportException::REPLACE_FORBIDDEN, 'legal_hold'], [$refused->reason, $refused->hostReason]);
            self::assertSame(['reason' => 'replace_forbidden', 'hostReason' => 'legal_hold'], $refused->details());
        }
        self::assertFalse($this->row($target->getKey())->isImporting());

        $policy->refusal = null;
        $this->importer()->upsertChannel($run, $this->input($target));
        $policy->refusal = 'retention_lock';
        try {
            $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($run, self::KEY);
            self::fail('a hold placed in between wins');
        } catch (ChatImportException $refused) {
            self::assertSame([ChatImportException::REPLACE_FORBIDDEN, 'retention_lock'], [$refused->reason, $refused->hostReason]);
        }
        self::assertGreaterThan(0, count($this->messagesOf($target->getKey())), 'nothing moved');
        self::assertCount(3, $policy->calls);
    }

    public function testADiscardRestoresTheHistoryAndDropsTheImport(): void
    {
        [$ana, $target, $natives] = $this->channelWithHistory();
        $run                      = $this->begin($ana);
        $view                     = $this->importer()->upsertChannel($run, $this->input($target));
        $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($run, self::KEY);
        $this->importer()->importMessages($run, self::KEY, [self::text('i1', $ana, 'imported one', 1)]);

        $this->importer()->discardChannel($run, self::KEY);
        $status = $this->importer()->status($run)->channels[0];
        self::assertSame([ChatImportChannelView::DISCARDED, 'discarded', null], [$status->state, $status->phase, $status->snapshotUuid]);
        self::assertSame($natives, $this->bodies($target));
        self::assertFalse($this->row($target->getKey())->isImporting());
        self::assertNull($this->em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $view->snapshotUuid]));
    }

    /**
     * 2.50 (CK-IMPORT-SWEEP): a swept replace restores its snapshot like discardChannel(), in steps: with steps left the
     * run stays running (`pending`) and the next sweep goes on until the history is back and the run is finished.
     */
    public function testASweptReplaceRestoresTheHistoryInSteps(): void
    {
        [$ana, $target] = $this->channelWithHistory();
        foreach (['native three', 'native four', 'native five'] as $body) {
            $this->get(ChatService::class)->send($ana, $target->getConversation(), $body);
        }
        $natives = $this->bodies($target);
        $run     = $this->begin($ana);
        $this->importer()->upsertChannel($run, $this->input($target));
        $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($run, self::KEY);
        $this->importer()->importMessages($run, self::KEY, [self::text('i1', $ana, 'imported one', 1)]);
        $this->em->clear();
        $row = $this->get(ChatImportRepository::class)->findOneByUuid($run);
        self::assertInstanceOf(DateTimeImmutable::class, $row?->getLastCallAt(), 'a call records its time');
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_import SET last_call_at = ? WHERE uuid = ?', ['2000-01-01 00:00:00', $run]);
        $this->em->clear();

        // One step per call (a budget already spent): the restore needs more than one sweep.
        $importer = self::rebuilt($this->get(ChatImporter::class), ['stepBudgetMs' => 0]);
        $sweeper  = new ChatImportSweeper($importer, $this->get(ChatImportRepository::class), null, 1);
        $outcomes = [];
        for ($i = 0; $i < 10 && ($outcomes === [] || $outcomes[count($outcomes) - 1] !== 'swept'); ++$i) {
            $this->em->clear();
            $outcomes[] = $sweeper->sweep()[0]['outcome'] ?? 'none';
        }
        self::assertSame('pending', $outcomes[0]);
        self::assertSame('swept', $outcomes[count($outcomes) - 1]);
        self::assertSame($natives, $this->bodies($target));
        self::assertFalse($this->row($target->getKey())->isImporting());
        // Bounded: a sweep that may look at no run leaves the next one alone.
        self::assertSame([], $sweeper->sweep(false, 1, 0));
    }

    /**
     * @param array<string, mixed> $replace
     */
    private static function rebuilt(ChatImporter $service, array $replace): ChatImporter
    {
        $class = new ReflectionClass($service);
        $args  = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name        = $parameter->getName();
            $args[$name] = $replace[$name] ?? $class->getProperty($name)->getValue($service);
        }

        return $class->newInstanceArgs($args);
    }

    public function testAnExpiredSnapshotIsPurgedUnlessTheHostHoldsIt(): void
    {
        [$ana, $target] = $this->channelWithHistory();
        $run            = $this->begin($ana);
        $view           = $this->importer()->upsertChannel($run, $this->input($target));
        $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($run, self::KEY);
        $this->importer()->sealChannel($run, self::KEY);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE uuid = ?', [(new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), $view->snapshotUuid]);

        $policy       = $this->get(TestReplacePolicy::class);
        $policy->held = true;
        $trash        = $this->get(ChatChannelTrash::class);
        self::assertSame(0, $trash->purge()['channels'], 'FR-MG-208: held');
        $policy->held = false;
        self::assertSame(1, $trash->purge()['channels']);
        self::assertNull($this->em->getRepository(ChatChannel::class)->findOneBy(['uuid' => $view->snapshotUuid]));
        self::assertNotSame([], $this->messagesOf($target->getKey()), 'the channel keeps its new history');
    }

    /**
     * A channel of Ana with a thread and a few messages.
     *
     * @return array{TestUser, ChatChannel, array<int, string>}
     */
    private function channelWithHistory(): array
    {
        $ana    = $this->user('Ana');
        $target = $this->createChannel($ana, 'founders', ChatChannelVisibility::Public);
        $chat   = $this->get(ChatService::class);
        $root   = $chat->send($ana, $target->getConversation(), 'native one');
        $chat->post($ana, [new ChatDraft($target->getConversation(), 'native reply', $root)]);
        $chat->send($ana, $target->getConversation(), 'native two');

        return [$ana, $this->row($target->getKey()), $this->bodies($target)];
    }

    /**
     * @return array<int, string> Body by id
     */
    private function bodies(ChatChannel $target): array
    {
        $bodies = [];
        foreach ($this->messagesOf($target->getKey()) as $message) {
            $bodies[(int) $message->getId()] = $message->getBody();
        }

        return $bodies;
    }

    private function input(ChatChannel $target): ChatImportChannel
    {
        return new ChatImportChannel(self::KEY, 'founders', null, ChatChannelVisibility::Public, targetChannelUuid: $target->getUuid(), nativeMode: ChatImportNativeMode::Replace);
    }
}
