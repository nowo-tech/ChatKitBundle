<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\ChatImportPolicyInterface;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Repository\ChatImportRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Throwable;

use function count;
use function max;

/**
 * 2.50 (CK-IMPORT-SWEEP, Beacon D-20261218-15): finishes the import runs nobody will finish. A run is due when it is
 * `running` and either its actor no longer passes {@see ChatImportPolicyInterface::mayImport()} for the run's scope and
 * source (`actor_forbidden`), or its lease is free or expired and it had no call for longer than
 * `import.abandon_after_hours` (`abandoned`). Each due run goes through {@see ChatImporter::sweepRun()}: its unsealed
 * channels are discarded as `discardChannel()` does, it is finished marked as swept, and ChatImportFinishedEvent says
 * so. A run whose lease a live call holds is skipped. Sealed channels are never touched.
 *
 * Bounded (pages of `$batch`, at most `$max` due runs per sweep) and idempotent (a finished run is never a candidate); a dry
 * run only reports. Stateless (worker-safe): every sweep reads what it needs.
 */
final readonly class ChatImportSweeper
{
    public const string ACTOR_FORBIDDEN = 'actor_forbidden';

    public const string ABANDONED = 'abandoned';

    /**
     * @param ChatImporter $importer The facade (its lease and discard steps)
     * @param ChatImportRepository $runs The runs
     * @param ChatImportPolicyInterface|null $policy The host's policy (null: only abandoned runs are due)
     * @param int $abandonAfterHours `import.abandon_after_hours`
     * @param ClockInterface $clock The clock
     * @param LoggerInterface $logger A run whose sweep failed (ids and the reason only)
     */
    public function __construct(
        private ChatImporter $importer,
        private ChatImportRepository $runs,
        private ?ChatImportPolicyInterface $policy = null,
        private int $abandonAfterHours = 24,
        private ClockInterface $clock = new Clock(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Sweeps the due runs.
     *
     * @param bool $dryRun Only report what would be swept
     * @param int $batch Runs read per page
     * @param int $max Most due runs handled in this sweep (runs not due are passed over and not counted)
     *
     * @return list<array{run: string, scope: string, source: string, reason: string, outcome: string, discarded: int}> One
     *                                                                                                                  line per due run; `outcome` is `swept`, `pending`, `skipped`, `failed` or (dry run) `due`; a run whose
     *                                                                                                                  policy question failed is `failed` with the reason `unknown`
     */
    public function sweep(bool $dryRun = false, int $batch = 100, int $max = 1000): array
    {
        $batch  = max(1, $batch);
        $report = [];
        $after  = 0;
        $due    = 0;
        do {
            $page = $this->runs->runningAfter($after, $batch);
            foreach ($page as $run) {
                $after = (int) $run->getId();
                $line  = ['run' => $run->getUuid(), 'scope' => $run->getScopeKey(), 'source' => $run->getSource(), 'reason' => 'unknown', 'outcome' => 'due', 'discarded' => 0];
                try {
                    $reason = $this->reason($run, $this->clock->now());
                    if ($reason === null) {
                        continue;
                    }
                    // I1: `$max` bounds the due runs handled (the runs not due are passed over, never counted).
                    if (++$due > $max) {
                        break 2;
                    }
                    $line['reason'] = $reason;
                    if (!$dryRun) {
                        $done              = $this->importer->sweepRun($run, $reason, fn (ChatImport $fresh): bool => $this->reason($fresh, $this->clock->now(), true) !== null);
                        $line['outcome']   = $done['state'];
                        $line['discarded'] = $done['discarded'];
                    }
                } catch (Throwable $failure) {
                    // Audit ZRW-L4: one failing run (its policy question included) is reported; the others go on.
                    $this->logger->warning('nowo_chat_kit: the import sweep could not finish run {run} ({reason}).', ['run' => $run->getUuid(), 'reason' => $failure instanceof ChatImportException ? $failure->reason : $failure::class]);
                    $line['outcome'] = 'failed';
                }
                $report[] = $line;
            }
        } while (count($page) === $batch);

        return $report;
    }

    /**
     * Why a running run is due, or null.
     *
     * @param bool $leased Asked under the sweep's own lease (the lease is then not a live call's)
     */
    private function reason(ChatImport $run, DateTimeImmutable $now, bool $leased = false): ?string
    {
        if ($this->policy instanceof ChatImportPolicyInterface && !$this->policy->mayImport($run->getStartedBy(), $run->getScopeKey(), $run->getSource())) {
            return self::ACTOR_FORBIDDEN;
        }
        $lease = $run->getLeaseUntil();
        if (($leased || !$lease instanceof DateTimeImmutable || $lease < $now) && $run->getLastActivityAt() < $now->modify('-' . $this->abandonAfterHours . ' hours')) {
            return self::ABANDONED;
        }

        return null;
    }
}
