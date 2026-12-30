<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Closure;
use DateTimeImmutable;
use Nowo\ChatKitBundle\Command\ChatImportSweepCommand;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatImportFinishedEvent;
use Nowo\ChatKitBundle\Import\ChatImporter;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportSweeper;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Repository\ChatImportRepository;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use Nowo\TransactionContract\TransactionRunnerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_column;
use function array_map;
use function assert;

/**
 * 2.50 (CK-IMPORT-SWEEP), on every database of the CI matrix: `nowo:chat:import:sweep` finishes the running runs whose
 * actor lost the right or that had no call for `import.abandon_after_hours`, discarding their unsealed channels as
 * discardChannel() does (a new channel goes, a delta keeps its earlier history), never a sealed one; a live lease is
 * skipped and a facade call racing the sweep is refused, never mixed in; a second sweep does nothing; the event says
 * `swept`.
 */
final class ChatImporterSweepTest extends ImportTestCase
{
    /** @var list<ChatImportFinishedEvent> */
    private array $finished = [];

    protected function importConfig(): array
    {
        return ['abandon_after_hours' => 2];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatImportFinishedEvent::class, function (ChatImportFinishedEvent $event): void {
            $this->finished[] = $event;
        });
    }

    public function testAnAbandonedRunIsSweptAndASealedChannelIsKept(): void
    {
        $ana    = $this->user('Ana');
        $run    = $this->begin($ana);
        $sealed = $this->upsert($run, 'other_chat:T1:C1', 'kept');
        $this->importer()->importMessages($run, $sealed->channelKey, [self::text('1', $ana, 'Kept', 1)]);
        $this->importer()->sealChannel($run, $sealed->channelKey);
        $open = $this->upsert($run, 'other_chat:T1:C2', 'dropped');
        $this->importer()->importMessages($run, $open->channelKey, [self::text('2', $ana, 'Dropped', 2)]);

        // Fresh: nothing is due.
        self::assertSame([], $this->sweeper()->sweep());
        $this->age($run);
        // A dry run only reports.
        self::assertSame([['run' => $run, 'scope' => self::SCOPE, 'source' => 'other_chat', 'reason' => ChatImportSweeper::ABANDONED, 'outcome' => 'due', 'discarded' => 0]], $this->sweeper()->sweep(true));
        self::assertSame(ChatImport::RUNNING, $this->runRow($run)->getState());
        // Bounded: a sweep that may handle no run leaves a due one for the next sweep.
        self::assertSame([], $this->sweeper()->sweep(false, 1, 0));

        $report = $this->sweeper()->sweep();
        self::assertSame([['swept', 1]], [[$report[0]['outcome'], $report[0]['discarded']]]);
        $row = $this->runRow($run);
        self::assertSame(ChatImport::FINISHED, $row->getState());
        self::assertSame(1, $row->getCounts()['swept'] ?? null);
        self::assertSame(1, $row->getCounts()['messages'] ?? null, 'the sealed channel\'s totals');
        self::assertContains('Kept', array_map(static fn (ChatMessage $m): string => $m->getBody(), $this->messagesOf($sealed->channelKey)));
        self::assertNull($this->channelByName('dropped'), 'the new unsealed channel is gone');
        self::assertCount(1, $this->finished);
        self::assertTrue($this->finished[0]->swept);
        self::assertSame([1, 1, ChatImportSweeper::ABANDONED], [$this->finished[0]->channels, $this->finished[0]->discarded, $this->finished[0]->reason]);

        // A second sweep does nothing.
        self::assertSame([], $this->sweeper()->sweep());
        self::assertCount(1, $this->finished);
        self::assertSame(ChatImportException::RUN_FINISHED, self::refusedReason(fn (): mixed => $this->importer()->sealChannel($run, $open->channelKey)));
    }

    public function testARunWhoseActorLostTheRightIsSweptAtOnceAndADeltaKeepsItsHistory(): void
    {
        $ana   = $this->user('Ana');
        $first = $this->begin($ana);
        $view  = $this->upsert($first);
        $this->importer()->importMessages($first, $view->channelKey, [self::text('1', $ana, 'Earlier', 1)]);
        $this->importer()->sealChannel($first, $view->channelKey);
        $this->importer()->finish($first);
        $delta = $this->begin($ana, 'job-2');
        $this->upsert($delta);
        $this->importer()->importMessages($delta, $view->channelKey, [self::text('2', $ana, 'Delta', 2)]);

        $this->importPolicy()->allowed = false;
        $report                        = $this->sweeper()->sweep();
        self::assertSame([[ChatImportSweeper::ACTOR_FORBIDDEN, 'swept', 1]], [[$report[0]['reason'], $report[0]['outcome'], $report[0]['discarded']]]);
        $bodies = array_map(static fn (ChatMessage $m): string => $m->getBody(), $this->messagesOf($view->channelKey));
        self::assertContains('Earlier', $bodies);
        self::assertNotContains('Delta', $bodies);
        self::assertFalse($this->row($view->channelKey)->isImporting(), 'the delta channel is visible again');
        $this->importPolicy()->allowed = true;
        // The channel is free for a new run.
        $next = $this->begin($ana, 'job-3');
        self::assertSame($view->channelUuid, $this->upsert($next)->channelUuid);
    }

    public function testALiveLeaseIsSkippedAndARacingCallIsRefused(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $this->age($run);
        $runs = $this->get(ChatImportRepository::class);
        // A live call holds the lease: skipped, nothing touched.
        self::assertTrue($runs->claimLease($this->runRow($run), 'live-worker', new DateTimeImmutable(), new DateTimeImmutable('+1 minute')));
        self::assertSame([], $this->sweeper()->sweep(), 'a live lease is not due');
        $this->importPolicy()->allowed = false;
        self::assertSame(['skipped'], array_column($this->sweeper()->sweep(), 'outcome'), 'a forbidden actor with a live lease waits too');
        $this->importPolicy()->allowed = true;
        $runs->releaseLease($this->runRow($run), 'live-worker');
        self::assertTrue($this->row($view->channelKey)->isImporting());

        // A call of this process that runs after the sweep's read keeps the run: it is not due any more.
        $this->age($run);
        $this->importPolicy()->hook = function () use ($run, $ana): void {
            $policy       = $this->importPolicy();
            $policy->hook = null;
            $this->importer()->importMessages($run, $this->upsert($run)->channelKey, [self::text('9', $ana, 'Live', 9)]);
        };
        self::assertSame([], $this->sweeper()->sweep());
        // So does another process's call between the sweep's read and its lease (read again under the lease).
        $this->age($run);
        $this->importPolicy()->hook = function () use ($run): void {
            $this->importPolicy()->hook = null;
            $this->em->getConnection()->executeStatement('UPDATE nowo_chat_import SET last_call_at = ? WHERE uuid = ?', [(new DateTimeImmutable())->format('Y-m-d H:i:s'), $run]);
        };
        self::assertSame('skipped', $this->sweeper()->sweep()[0]['outcome']);
        self::assertSame(ChatImport::RUNNING, $this->runRow($run)->getState());

        // While the sweep holds the lease, a facade call is refused (here from the finished event, still under it).
        $this->age($run);
        $refused    = null;
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatImportFinishedEvent::class, function () use ($run, $view, &$refused): void {
            $refused = self::refusedReason(fn (): mixed => $this->importer()->sealChannel($run, $view->channelKey));
        });
        self::assertSame('swept', $this->sweeper()->sweep()[0]['outcome']);
        self::assertContains($refused, [ChatImportException::RUN_BUSY, ChatImportException::RUN_FINISHED]);
        self::assertNull($this->channelByName('general'));
    }

    public function testAFailingRunIsReportedAndTheCommandFails(): void
    {
        $ana = $this->user('Ana');
        $run = $this->begin($ana);
        $this->upsert($run);
        $this->age($run);
        $tester = new CommandTester($this->get(ChatImportSweepCommand::class));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('due ' . $run, $tester->getDisplay());
        self::assertStringContainsString('1 due run(s).', $tester->getDisplay());

        // The policy fails once the sweep holds the lease (its second question): the run is reported, the lease freed.
        $calls                      = 0;
        $this->importPolicy()->hook = static function () use (&$calls): void {
            if (++$calls === 2) {
                throw new RuntimeException('policy down');
            }
        };
        $this->importPolicy()->allowed = false;
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('failed ' . $run, $tester->getDisplay());
        $this->importPolicy()->hook    = null;
        $this->importPolicy()->allowed = true;
        self::assertSame(0, $tester->execute(['--batch' => '1', '--max' => '5']));
        self::assertStringContainsString('swept ' . $run, $tester->getDisplay());
        // Bounded: a sweep that may handle no run does nothing.
        self::assertSame([], $this->sweeper()->sweep(false, 1, 0));
    }

    /**
     * 2.50: a facade call after a run was finished is refused.
     */
    public function testACallAfterTheRunWasFinishedIsRefused(): void
    {
        $run  = $this->begin($this->user('Ana'));
        $held = $this->runRow($run);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_import SET state = ? WHERE uuid = ?', [ChatImport::FINISHED, $run]);
        self::assertFalse($held->isFinished());
        self::assertSame(ChatImportException::RUN_FINISHED, self::refusedReason(fn (): mixed => $this->upsert($run)));
        self::assertNull($this->channelByName('general'));
        $row = $this->runRow($run);
        self::assertNull($row->getLeaseUntil());
        self::assertFalse($this->get(ChatImportRepository::class)->claimLease($row, 'late', new DateTimeImmutable(), new DateTimeImmutable('+1 minute')));
    }

    /**
     * Audit ZRW-L3: a call took the lease over while the sweep worked: the sweep stops, and a later one goes on.
     */
    public function testASweepThatLostItsLeaseStopsBeforeTheNextChannel(): void
    {
        $run    = $this->begin($this->user('Ana'));
        $first  = $this->upsert($run);
        $second = $this->upsert($run, 'other_chat:T1:C2', 'second');
        $calls  = 0;

        $this->importPolicy()->allowed = false;
        $this->importPolicy()->hook    = function () use (&$calls, $run): void {
            // The second question is asked under the sweep's lease.
            if (++$calls === 2) {
                $this->em->getConnection()->executeStatement('UPDATE nowo_chat_import SET lease_owner = ? WHERE uuid = ?', ['live-worker', $run]);
            }
        };
        $report = $this->sweeper()->sweep();
        self::assertSame([['pending', 0]], [[$report[0]['outcome'], $report[0]['discarded']]]);
        self::assertTrue($this->row($first->channelKey)->isImporting());
        self::assertTrue($this->row($second->channelKey)->isImporting());
        self::assertSame(ChatImport::RUNNING, $this->runRow($run)->getState());
        self::assertSame([], $this->finished);

        // The live call ended: the next sweep renews its own lease from channel to channel and finishes the run.
        $this->importPolicy()->hook = null;
        $this->get(ChatImportRepository::class)->releaseLease($this->runRow($run), 'live-worker');
        $report = $this->sweeper()->sweep();
        self::assertSame([['swept', 2]], [[$report[0]['outcome'], $report[0]['discarded']]]);
    }

    /**
     * Audit ZRW-L4: a policy that throws for one run (its first question) does not stop the others.
     */
    public function testAPolicyFailureOnOneRunDoesNotStopTheOthers(): void
    {
        $ana    = $this->user('Ana');
        $broken = $this->begin($ana);
        $next   = $this->begin($ana, 'job-2');
        $calls  = 0;

        $this->importPolicy()->allowed = false;
        $this->importPolicy()->hook    = static function () use (&$calls): void {
            if (++$calls === 1) {
                throw new RuntimeException('policy down');
            }
        };
        $report = $this->sweeper()->sweep();
        self::assertSame([[$broken, 'unknown', 'failed'], [$next, ChatImportSweeper::ACTOR_FORBIDDEN, 'swept']], array_map(static fn (array $line): array => [$line['run'], $line['reason'], $line['outcome']], $report));
    }

    /**
     * Audit ZRW-v-L1: a run that detached the others (a storage failure replaces ChatKit's manager) does not fail them.
     */
    public function testARunThatDetachedTheOthersDoesNotFailThem(): void
    {
        $ana    = $this->user('Ana');
        $broken = $this->begin($ana);
        $next   = $this->begin($ana, 'job-2');
        $calls  = 0;

        $this->importPolicy()->allowed = false;
        $this->importPolicy()->hook    = function () use (&$calls): void {
            if (++$calls === 1) {
                $this->em->clear();

                throw new RuntimeException('policy down');
            }
        };
        $report = $this->sweeper()->sweep();
        self::assertSame([[$broken, 'failed'], [$next, 'swept']], array_map(static fn (array $line): array => [$line['run'], $line['outcome']], $report));
    }

    /**
     * Audit ZRW-v-L1: a host policy that clears ChatKit's manager does not break a facade call.
     */
    public function testAPolicyThatDetachesTheRunDoesNotBreakACall(): void
    {
        $run                        = $this->begin($this->user('Ana'));
        $this->importPolicy()->hook = fn () => $this->em->clear();
        self::assertNotSame('', $this->upsert($run)->channelKey);
        $this->importPolicy()->hook = null;
        self::assertFalse($this->runRow($run)->isFinished());
    }

    /**
     * Audit ZRW-v-L2: a call that outlived its lease writes nothing into a run that another call took or finished before
     * its unit of work.
     */
    public function testACallThatOutlivedItsLeaseWritesNothing(): void
    {
        $run   = $this->begin($this->user('Ana'));
        $table = 'UPDATE nowo_chat_import SET ';
        foreach ([
            [$table . "lease_owner = 'live-worker'", ChatImportException::RUN_BUSY],
            [$table . "lease_owner = NULL, lease_until = NULL, state = 'finished'", ChatImportException::RUN_FINISHED],
        ] as [$sql, $reason]) {
            foreach (['upsert', 'finish'] as $call) {
                $this->em->getConnection()->executeStatement($table . "lease_owner = NULL, lease_until = NULL, state = 'running'");
                $this->em->clear();
                $importer = $this->importerWithUnits(fn () => $this->em->getConnection()->executeStatement($sql . ' WHERE lease_owner IS NOT NULL'));
                self::assertSame($reason, self::refusedReason(static fn (): mixed => $call === 'upsert'
                    ? $importer->upsertChannel($run, new ChatImportChannel('other_chat:T1:C1', 'general', allowSuffix: true))
                    : $importer->finish($run)), $call . ' ' . $reason);
            }
        }
        foreach (['nowo_chat_channel', 'nowo_chat_import_channel', 'nowo_chat_conversation'] as $empty) {
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $empty), $empty);
        }
        // The sweep's own finish: another call took the lease between the renewal and the unit.
        $this->em->getConnection()->executeStatement($table . "lease_owner = NULL, lease_until = NULL, state = 'running'");
        $this->em->clear();
        $this->importPolicy()->allowed = false;
        $importer                      = $this->importerWithUnits(fn () => $this->em->getConnection()->executeStatement($table . "lease_owner = 'live-worker' WHERE lease_owner IS NOT NULL"));
        $report                        = (new ChatImportSweeper($importer, $this->get(ChatImportRepository::class), $this->importPolicy()))->sweep();
        self::assertSame([[$run, 'pending']], array_map(static fn (array $line): array => [$line['run'], $line['outcome']], $report));
        self::assertSame(ChatImport::RUNNING, $this->runRow($run)->getState());
        self::assertSame([], $this->finished);
    }

    /**
     * The bound counts the due runs: older runs that are not due never keep a due one from its sweep.
     */
    public function testTheBoundCountsDueRunsOnly(): void
    {
        $ana = $this->user('Ana');
        $this->begin($ana);
        $this->begin($ana, 'job-2');
        $due  = $this->begin($ana, 'job-3');
        $also = $this->begin($ana, 'job-4');
        $this->age($due);
        $this->age($also);
        self::assertSame([$due], array_column($this->sweeper()->sweep(false, 1, 1), 'run'));
        self::assertSame([$also], array_column($this->sweeper()->sweep(false, 1, 1), 'run'));
        self::assertSame([], $this->sweeper()->sweep());
    }

    /**
     * The importer with a runner that runs `$before` (another process, committed) before each of its units.
     */
    private function importerWithUnits(Closure $before): ChatImporter
    {
        $service = $this->get(ChatImporter::class);
        $class   = new ReflectionClass($service);
        $args    = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $args[$parameter->getName()] = $class->getProperty($parameter->getName())->getValue($service);
        }
        $args['transactions'] = new class($args['transactions'], $before) implements TransactionRunnerInterface {
            public function __construct(private readonly TransactionRunnerInterface $inner, private readonly Closure $before)
            {
            }

            public function run(callable $operation): mixed
            {
                ($this->before)();

                return $this->inner->run($operation);
            }
        };

        return $class->newInstanceArgs($args);
    }

    private function sweeper(): ChatImportSweeper
    {
        return $this->get(ChatImportSweeper::class);
    }

    /** No call for a long time (and no lease). */
    private function age(string $run): void
    {
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_import SET last_call_at = ?, started_at = ?, lease_until = NULL, lease_owner = NULL WHERE uuid = ?', ['2000-01-01 00:00:00', '2000-01-01 00:00:00', $run]);
        $this->em->clear();
    }

    private function runRow(string $run): ChatImport
    {
        $this->em->clear();

        return $this->get(ChatImportRepository::class)->findOneByUuid($run) ?? self::fail('run');
    }

    private function channelByName(string $name): ?ChatChannel
    {
        $this->em->clear();

        return $this->em->getRepository(ChatChannel::class)->findOneBy(['name' => $name]);
    }

    private static function refusedReason(callable $call): ?string
    {
        try {
            $call();
        } catch (ChatImportException $refused) {
            return $refused->reason;
        }

        return null;
    }
}
