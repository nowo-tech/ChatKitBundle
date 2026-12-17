<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Command;

use Nowo\ChatKitBundle\Channel\ChatChannelImporter;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_map;
use function count;
use function end;
use function is_string;
use function max;
use function min;
use function sprintf;

/**
 * 2.19 (spec 010): imports the host's channels (`channels.import_source`) into ChatKit, keeping their keys and uuids.
 * Idempotent (a second run skips what ChatKit holds); `--dry-run` reports what would be added, renamed, skipped or
 * refused without writing; `--after-key` resumes. Exit code 1 when a channel was refused.
 */
#[AsCommand(name: 'nowo:chat:channels:import', description: 'Import host channels into ChatKit-owned channels (keeps keys and uuids)')]
final class ChatChannelsImportCommand extends Command
{
    /** Largest `--batch`. */
    public const int MAX_BATCH = 1000;

    /**
     * @param ChatChannelImporter $importer Imports one page of host channels
     * @param ChatOwnedChannels $channels Whether ChatKit-owned channels are enabled
     */
    public function __construct(
        private readonly ChatChannelImporter $importer,
        private readonly ChatOwnedChannels $channels,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report only, write nothing')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Channels per page (at most 1000)', '100')
            ->addOption('after-key', null, InputOption::VALUE_REQUIRED, 'Start after this channel key (resume)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->channels->enabled()) {
            $io->error('ChatKit-owned channels are off (nowo_chat_kit channels.enabled: false).');

            return Command::FAILURE;
        }
        if (!$this->importer->hasSource()) {
            $io->error('No import source (nowo_chat_kit channels.import_source).');

            return Command::FAILURE;
        }
        $dryRun = (bool) $input->getOption('dry-run');
        $batch  = min(self::MAX_BATCH, max(1, (int) $input->getOption('batch')));
        $after  = $input->getOption('after-key');
        $after  = is_string($after) && $after !== '' ? $after : null;
        $rows   = [];
        $taken  = [];
        do {
            $page = $this->importer->page($after, $batch, $dryRun, $taken);
            $rows = [...$rows, ...$page];
            if ($page !== []) {
                $last  = end($page);
                $after = $last['key'];
            }
        } while (count($page) === $batch);

        $counts  = [ChatChannelImporter::ADDED => 0, ChatChannelImporter::RENAMED => 0, ChatChannelImporter::SKIPPED => 0, ChatChannelImporter::REFUSED => 0];
        $private = 0;
        foreach ($rows as $row) {
            ++$counts[$row['action']];
            $private += $row['madePrivate'] ? 1 : 0;
        }
        $io->table(['Key', 'Action', 'Name', 'Reason', 'Made private'], array_map(static fn (array $row): array => [$row['key'], $row['action'], $row['name'] ?? '', $row['reason'] ?? '', $row['madePrivate'] ? 'yes' : ''], $rows));
        $io->writeln(sprintf('%s: %d added, %d renamed, %d skipped, %d refused.', $dryRun ? 'Dry run' : 'Import', $counts[ChatChannelImporter::ADDED], $counts[ChatChannelImporter::RENAMED], $counts[ChatChannelImporter::SKIPPED], $counts[ChatChannelImporter::REFUSED]));
        // 2.22: public channels of a scope that may not hold public channels (ChatChannelVisibilityPolicyInterface).
        $io->writeln(sprintf('%d made private (public channels are not allowed in their scope).', $private));

        return $counts[ChatChannelImporter::REFUSED] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
