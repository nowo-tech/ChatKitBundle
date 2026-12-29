<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Command;

use Nowo\ChatKitBundle\Import\ChatImportSweeper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function count;
use function sprintf;

/**
 * 2.50 (CK-IMPORT-SWEEP): finishes the import runs nobody will finish — the actor lost the right, or no call for
 * `import.abandon_after_hours` — discarding their unsealed channels ({@see ChatImportSweeper}). Schedule it hourly.
 * `--dry-run` lists the due runs and changes nothing. Fails when a run could not be swept (a later run goes on).
 */
#[AsCommand(name: 'nowo:chat:import:sweep', description: 'Finish abandoned chat import runs and discard their unsealed channels')]
final class ChatImportSweepCommand extends Command
{
    /**
     * @param ChatImportSweeper $sweeper The sweep
     */
    public function __construct(private readonly ChatImportSweeper $sweeper)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the due runs; change nothing')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Runs read per page', '100')
            ->addOption('max', null, InputOption::VALUE_REQUIRED, 'Most due runs handled in one sweep (runs not due are not counted)', '1000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = $this->sweeper->sweep((bool) $input->getOption('dry-run'), (int) $input->getOption('batch'), (int) $input->getOption('max'));
        $failed = false;
        foreach ($report as $line) {
            $output->writeln(sprintf('%s %s %s/%s: %s (%d discarded)', $line['outcome'], $line['run'], $line['scope'], $line['source'], $line['reason'], $line['discarded']));
            $failed = $failed || $line['outcome'] === 'failed';
        }
        $output->writeln(sprintf('%d due run(s).', count($report)));

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
