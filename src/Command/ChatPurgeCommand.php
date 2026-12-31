<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Command;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface;
use Nowo\ChatKitBundle\Hold\ChatHoldAwarePurge;
use Nowo\ChatKitBundle\Repository\ChatConversationLinkRepository;
use Nowo\ChatKitBundle\Repository\ChatIdempotencyKeyRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatReadMarkRepository;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Support\ChatRetention;
use Nowo\ChatKitBundle\Support\InvalidRetentionConfigurationException;
use Nowo\ChatKitBundle\Support\RetentionUnavailableException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function array_filter;
use function array_values;
use function count;
use function is_int;
use function sprintf;

use const DATE_ATOM;

/**
 * Deletes messages (and their reactions and link index rows) older than `retention_days`, and (1.19) pinned links not
 * changed within that window, in bounded batches. 2.40 (spec 025): first, the channels in the trash for
 * `channels.trash_days`, with their messages and files (ChatChannelTrash::purge(), bounded by `--max-batches`).
 * Schedule it daily.
 *
 * 2.51 (spec 028): with a hold service of the host, what it names stays. Without one, while anything a hold kept is still
 * stored, the run deletes nothing and fails: the service may be missing by mistake. `--without-holds` says that the holds
 * ended.
 */
#[AsCommand(name: 'nowo:chat:purge', description: 'Delete chat messages older than the retention window')]
final class ChatPurgeCommand extends Command
{
    public const int MIN_DAYS = ChatRetention::MIN_DAYS;
    private const int BATCH   = 1000;

    /**
     * Builds the command from the message repository and the configured retention.
     *
     * @param ChatMessageRepository $messages Deletes the old messages in batches
     * @param int $retentionDays Configured retention window in days (never less than MIN_DAYS; the host's provider wins when it answers)
     * @param ClockInterface $clock Clock the cutoff is computed from
     * @param LoggerInterface $logger Start / end / failure of a purge run (counts only, never message content)
     * @param ChatConversationLinkRepository|null $links 1.19: pinned links not changed within the window go too (audit FZ-L3)
     * @param RetentionPolicyProviderInterface|null $retention 1.31: the host's retention, asked again on every run (null: `$retentionDays` only)
     * @param ChatReadMarkRepository|null $readMarks 1.35: read times older than the window go too (message info)
     * @param ChatIdempotencyKeyRepository|null $idempotencyKeys 1.36: `Idempotency-Key`s older than a day go too
     * @param ChatAttachmentCleanup|null $attachments 2.7 (spec 259): the files of purged messages go too
     * @param ChatChannelTrash|null $trash 2.40 (spec 025): channels in the trash for `channels.trash_days` go for good
     * @param ChatHoldAwarePurge|null $holds 2.51 (spec 028): the purge when the host has a hold service (ChatPurgeHoldInterface)
     */
    public function __construct(
        private readonly ChatMessageRepository $messages,
        private readonly int $retentionDays = 365,
        private readonly ClockInterface $clock = new Clock(),
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?ChatConversationLinkRepository $links = null,
        private readonly ?RetentionPolicyProviderInterface $retention = null,
        private readonly ?ChatReadMarkRepository $readMarks = null,
        private readonly ?ChatIdempotencyKeyRepository $idempotencyKeys = null,
        private readonly ?ChatAttachmentCleanup $attachments = null,
        private readonly ?ChatChannelTrash $trash = null,
        private readonly ?ChatHoldAwarePurge $holds = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('max-batches', null, InputOption::VALUE_REQUIRED, 'Stop after this many batches (one run stays bounded)', '100');
        $this->addOption('without-holds', null, InputOption::VALUE_NONE, 'Your legal holds have ended and no hold service is configured: delete what they kept, too');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deleted   = 0;
        $links     = 0;
        $readMarks = 0;
        $kept      = 0;
        $texts     = ['released' => 0, 'kept' => 0];
        $trashed   = ['channels' => 0, 'messages' => 0];
        $max       = max(1, (int) $input->getOption('max-batches'));
        $active    = $this->holds?->active() === true;
        $ended     = (bool) $input->getOption('without-holds');
        if ($ended && $active) {
            $this->logger->error('Chat purge aborted: --without-holds was given, but a hold service is configured.');
            (new SymfonyStyle($input, $output))->error('Nothing was deleted: --without-holds is only for an application without a hold service, and one is configured. Run the command without the option, or remove the service first.');

            return Command::INVALID;
        }
        try {
            if (!$active && !$ended && $this->holds?->traces() === true) {
                // Fail closed, before the trash: a hold service that is missing counts as one that fails.
                $this->logger->error('Chat purge aborted: no hold service is configured, but data that a hold kept is still stored. Nothing was deleted.', ['holds' => false]);
                (new SymfonyStyle($input, $output))->error(['Nothing was deleted: data that a legal hold kept is still stored, but no hold service is configured.', 'If the service is missing by mistake, alias ChatPurgeHoldInterface to it again. If your holds have ended, run this command once with --without-holds: it also deletes what they kept. If you never had a hold, read UPGRADING first.']);

                return Command::FAILURE;
            }
            if ($this->holds instanceof ChatHoldAwarePurge && ($active || $ended)) {
                // 2.51 (spec 028): first what a hold that ended still kept (it has no window of its own).
                $texts = $this->holds->release($this->clock->now(), $max);
            }
            // 2.40 (spec 025): then the trash (its own window, `channels.trash_days`; not the retention window), so an
            // invalid retention setting never keeps a deleted channel past its purge time.
            $trashed = $this->trash?->purge($max, $max, true) ?? $trashed;
            $days    = (new ChatRetention($this->retentionDays, $this->retention, $this->logger))->days();
            $now     = $this->clock->now();
            $cutoff  = $now->modify(sprintf('-%d days', $days));
            // Defence in depth: whatever the arithmetic gave, never delete anything newer than the minimum window.
            if ($cutoff > $now->modify(sprintf('-%d days', self::MIN_DAYS))) {
                $this->logger->error('Chat purge aborted: the cutoff is inside the minimum retention window.', ['retention_days' => $days, 'cutoff' => $cutoff->format(DATE_ATOM)]);

                return Command::FAILURE;
            }
            $this->logger->info('Chat purge started.', ['retention_days' => $days, 'cutoff' => $cutoff->format(DATE_ATOM), 'max_batches' => $max, 'holds' => $active] + ($ended ? ['without_holds' => true] : []));
            if ($this->holds instanceof ChatHoldAwarePurge && ($active || $ended)) {
                // 2.51 (spec 028): the host has a hold service: it is asked in every unit of work. Or its holds ended:
                // what is still hidden goes, whatever its age.
                $done      = $this->holds->messages($cutoff, $now, $max * self::BATCH);
                $deleted   = $done['deleted'];
                $kept      = $done['kept'];
                $links     = $this->holds->links($cutoff, $now, $max * self::BATCH)['deleted'];
                $readMarks = $this->holds->readMarks($cutoff, $now, $max * ChatReadMarkRepository::PURGE_BATCH)['deleted'];
                $this->holds->tidy();
            }
            if (!$active) {
                foreach ($this->purgeMessages($cutoff, $now, $max) as $count) {
                    $deleted += $count;
                }
                $links += $this->purgeLinks($cutoff, $max);
                $readMarks += $this->purgeReadMarks($cutoff, $max);
            }
            // 1.36: idempotency keys live a day, whatever the retention window.
            $keys = $this->idempotencyKeys?->purgeOlderThan($now->modify(sprintf('-%d hours', ChatIdempotency::TTL_HOURS))) ?? 0;
        } catch (InvalidRetentionConfigurationException $exception) {
            // Fail closed (1.31.1): nothing is deleted when the configured retention is not a positive number.
            $this->logger->error('Chat purge aborted: the configured retention_days is invalid (0 or negative).', ['configured_days' => $exception->days, 'minimum_days' => self::MIN_DAYS]);

            return Command::FAILURE;
        } catch (RetentionUnavailableException $exception) {
            // Fail closed (1.32): an invalid or unreadable runtime setting (`runtime.retention_days`) deletes nothing and
            // never falls back to the configured value, a default or "keep forever".
            $this->logger->error('Chat purge aborted: the runtime retention setting is invalid or unavailable.', ['setting' => $exception->setting, 'reason' => $exception->getMessage()]);
            (new SymfonyStyle($input, $output))->error($exception->getMessage());

            return Command::FAILURE;
        } catch (Throwable $exception) {
            $this->logger->error('Chat purge failed.', ['deleted' => $deleted, 'exception' => $exception::class, 'message' => $exception->getMessage()]);

            throw $exception;
        }
        $this->logger->info('Chat purge finished.', ['deleted' => $deleted, 'links' => $links, 'read_marks' => $readMarks, 'idempotency_keys' => $keys, 'retention_days' => $days, 'trashed_channels' => $trashed['channels'], 'trashed_messages' => $trashed['messages'], 'kept' => $kept, 'kept_channels' => $trashed['kept'] ?? 0, 'kept_texts' => $texts['kept'], 'released' => $texts['released']]);
        (new SymfonyStyle($input, $output))->success(sprintf('Deleted %d chat message(s) and %d pinned link(s) older than %d days.', $deleted, $links, $days) . ($trashed['channels'] > 0 ? sprintf(' Deleted %d channel(s) from the trash.', $trashed['channels']) : '')
            . sprintf(' Kept: %d.', $kept + $texts['kept'] + ($trashed['kept'] ?? 0)));

        if ($ended && $this->holds?->traces() === true) {
            // `--max-batches` ended the run, or files were kept and `attachments` is off now.
            (new SymfonyStyle($input, $output))->warning('Something a hold kept is still stored. Run the command with --without-holds again, with attachments enabled if files were kept.');
        }

        return Command::SUCCESS;
    }

    /**
     * The retention purge without a hold service, a batch at a time.
     *
     * @return iterable<int> The messages each batch deleted
     */
    private function purgeMessages(DateTimeImmutable $cutoff, DateTimeImmutable $now, int $max): iterable
    {
        for ($batch = 0; $batch < $max; ++$batch) {
            $files = false;
            $mark  = $this->attachments instanceof ChatAttachmentCleanup ? function (array $ids) use ($now, &$files): void {
                $files = $this->attachments?->forMessages(array_values(array_filter($ids, is_int(...))), $now) === true || $files;
            } : null;
            $count = $this->messages->purgeOlderThan($cutoff, self::BATCH, $mark);
            if ($files) {
                $this->attachments?->afterCommit();
            }
            yield $count;
            if ($count < self::BATCH) {
                break;
            }
        }
    }

    /**
     * 1.19: pinned links not changed within the window.
     */
    private function purgeLinks(DateTimeImmutable $cutoff, int $max): int
    {
        $links = 0;
        for ($batch = 0; $this->links instanceof ChatConversationLinkRepository && $batch < $max; ++$batch) {
            $count = $this->links->purgeOlderThan($cutoff, self::BATCH);
            $links += $count;
            if ($count < self::BATCH) {
                break;
            }
        }

        return $links;
    }

    /**
     * 1.35: read times (personal data) older than the window, in small units.
     */
    private function purgeReadMarks(DateTimeImmutable $cutoff, int $max): int
    {
        $readMarks = 0;
        for ($batch = 0; $this->readMarks instanceof ChatReadMarkRepository && $batch < $max; ++$batch) {
            $ids = $this->readMarks->idsBefore($cutoff);
            $this->readMarks->deleteIds($ids);
            $readMarks += count($ids);
            if (count($ids) < ChatReadMarkRepository::PURGE_BATCH) {
                break;
            }
        }

        return $readMarks;
    }
}
