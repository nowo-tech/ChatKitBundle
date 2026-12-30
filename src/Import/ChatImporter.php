<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Import;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Channel\ChatChannelName;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Channel\ChatChannelRowMap;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Contract\ChatImportPolicyInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatImportChannel;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatImportedEvent;
use Nowo\ChatKitBundle\Event\ChatImportFinishedEvent;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel as ChannelInput;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportChunkView;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportReport;
use Nowo\ChatKitBundle\Model\Import\ChatImportRunView;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Realtime\ChatPublisher;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatGuestAuthorRepository;
use Nowo\ChatKitBundle\Repository\ChatImportChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;
use Nowo\ChatKitBundle\Repository\ChatImportRepository;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Service\ChatConversationPurger;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_slice;
use function bin2hex;
use function count;
use function in_array;
use function ksort;
use function mb_strlen;
use function mb_substr;
use function random_bytes;
use function str_starts_with;
use function strrpos;
use function substr;

/**
 * 2.25 (spec 011): the import facade (ChatImportInterface). Framework-free for its caller; no HTTP, no MCP.
 *
 * - **Policy**: every call asks ChatImportPolicyInterface::mayImport() with the run's actor (never remembered).
 * - **Lease**: every call of a run takes the run's lease (one short UPDATE) and frees it when it returns; a second call
 *   of the same run at the same time gets `run_busy`. A killed worker frees it after `import.lease_seconds`.
 * - **Idempotency**: channels, messages and guests are found by external id within the run's scope (unique keys;
 *   a duplicate key from a racing run rolls the unit back and the call is retried once under the locks, then `conflict`).
 * - **Hidden while importing**: a channel being imported has `import_state = importing`: no listing, search, client API
 *   answer, realtime recipient or write but the import's until sealChannel().
 * - **No side effect**: no notification, push, unread, mention row, realtime hint, digest, unfurl or message event;
 *   only ChatImportedEvent / ChatChannelChangedEvent(imported) at seal and ChatImportFinishedEvent at finish.
 *
 * Stateless (FrankenPHP worker mode without a kernel reset): every call reads the run, the policy and the rows again.
 */
final readonly class ChatImporter implements ChatImportInterface, ChatImportChannelAdvanceInterface
{
    /** Most members per upsertChannel() call. */
    public const int MAX_MEMBERS = 5000;

    /** The system line posted at seal. */
    public const string LINE_KEY = 'chat.import.line';

    /**
     * @param EntityManagerInterface $entityManager ChatKit's entity manager
     * @param TransactionRunnerInterface $transactions ChatKit's runner
     * @param ChatOwnedChannels $owned The owned channels (prefix, scopes, reachability)
     * @param ChatChannelRepository $channels Channel rows
     * @param ChatChannelRuleRepository $rules Channel rules
     * @param ChatConversationRepository $conversations Conversation rows
     * @param ChatImportRepository $runs Runs
     * @param ChatImportChannelRepository $runChannels Channels of runs
     * @param ChatImportRefRepository $refs Mappings
     * @param ChatGuestAuthorRepository $guests Guest authors
     * @param ChatImportChunkWriter $writer The chunk unit
     * @param ChatChannelRequestMemo $memo The request memo (emptied on every call: no answer outlives a call)
     * @param ChatChannelRowMap $rowMap The request's channel rows (emptied after every channel write)
     * @param ChatConversationPurger $purger Deletes a discarded channel's conversation
     * @param ChatImportPolicyInterface|null $policy The host's policy (required when enabled)
     * @param EventDispatcherInterface|null $events The audit events
     * @param ClockInterface $clock The clock
     * @param bool $enabled `import.enabled`
     * @param int $leaseSeconds `import.lease_seconds`
     * @param int $maxGuests `import.max_guests`
     * @param int $maxPins `max_pins`
     * @param ChatChannelVoter|null $voter 2.39 (spec 024): decides whether the actor sees the channel holding a clashing name
     * @param ChatImportHistory|null $history 2.45: the merge / replace steps (null: both refused `import_disabled`)
     * @param int $stepBudgetMs 2.45: `import.step_budget_ms`
     * @param ChatPublisher|null $publisher 2.45 (C3): the `chat.history_reloaded` hint after a merge or replace seal
     * @param ChatRecipients|null $recipients 2.45 (C3): the hint's audience, the one of the channel's realtime events
     *                                        (null: the members)
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TransactionRunnerInterface $transactions,
        private ChatOwnedChannels $owned,
        private ChatChannelRepository $channels,
        private ChatChannelRuleRepository $rules,
        private ChatConversationRepository $conversations,
        private ChatImportRepository $runs,
        private ChatImportChannelRepository $runChannels,
        private ChatImportRefRepository $refs,
        private ChatGuestAuthorRepository $guests,
        private ChatImportChunkWriter $writer,
        private ChatChannelRequestMemo $memo,
        private ChatChannelRowMap $rowMap,
        private ChatConversationPurger $purger,
        private ?ChatImportPolicyInterface $policy = null,
        private ?EventDispatcherInterface $events = null,
        private ClockInterface $clock = new Clock(),
        private bool $enabled = false,
        private int $leaseSeconds = 120,
        private int $maxGuests = 500,
        private int $maxPins = 20,
        private ?ChatChannelVoter $voter = null,
        private ?ChatImportHistory $history = null,
        private int $stepBudgetMs = 20000,
        private ?ChatPublisher $publisher = null,
        private ?ChatRecipients $recipients = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function begin(ChatImportStart $start): ChatImportRunView
    {
        $this->allow($start->actor, $start->scopeKey, $start->source);
        $run = $this->runs->findRun($start->scopeKey, $start->source, $start->runKey);
        if ($run instanceof ChatImport) {
            return new ChatImportRunView($run->getUuid(), $run->getState(), true);
        }
        try {
            // @igor-ignore - The runner calls the closure once, now, and keeps nothing (stateless, per call).
            $run = $this->write(function () use ($start): ChatImport {
                $run = new ChatImport($start->scopeKey, $start->source, $start->runKey, $start->actor, $start->label, $this->clock->now());
                $this->entityManager->persist($run);

                return $run;
            });
        } catch (UniqueConstraintViolationException) {
            // A parallel begin() with the same key won: that run is the handle.
            $run = $this->runs->findRun($start->scopeKey, $start->source, $start->runKey) ?? throw new ChatImportException(ChatImportException::CONFLICT, 1);

            return new ChatImportRunView($run->getUuid(), $run->getState(), true);
        }

        return new ChatImportRunView($run->getUuid(), $run->getState());
    }

    /**
     * {@inheritDoc}
     */
    public function upsertChannel(string $runUuid, ChannelInput $channel): ChatImportChannelView
    {
        if (count($channel->members) > self::MAX_MEMBERS) {
            throw new ChatImportException(ChatImportException::CHUNK_TOO_LARGE);
        }
        if ($channel->createdAt instanceof DateTimeImmutable && !ChatImportRules::inTimeRange($channel->createdAt, $this->clock->now())) {
            // Audit ZMP-L8: the message bounds; never a far-future activity time or a driver's range error.
            throw new ChatImportException(ChatImportException::INVALID_TIMESTAMP);
        }

        return $this->leased($runUuid, function (ChatImport $run, string $token) use ($channel): ChatImportChannelView {
            $heldNow    = false;
            $runChannel = $this->retrying(function () use ($run, $token, $channel, &$heldNow): ChatImportChannel {
                // Audit ZPE-L1: the rows are found before the transaction; the unit starts with their locks.
                [$target, $ref, $mapped, $kept] = $this->resolve($run, $channel);
                $heldNow                        = false;

                return $this->write(function () use ($run, $token, $channel, $target, $ref, $mapped, $kept, &$heldNow): ChatImportChannel {
                    return $this->upsertUnit($run, $token, $channel, $target, $ref, $mapped, $kept, $heldNow);
                });
            });
            $this->rowMap->reset();
            if ($heldNow) {
                // 2.48: created hidden (after the commit, as ChatImportedDirectChannelsInterface::hide(); no realtime hint:
                // nobody ever saw it).
                $row = $runChannel->getChannel();
                $this->events?->dispatch(new ChatChannelChangedEvent(ChatChannelChange::Hidden, $row->getUuid(), $row->getConversation()->getUuid(), $row->getScopeKey(), null, ChatChannelCapacity::System, ChatChannelOrigin::System, ['reason' => null, 'members' => $this->rules->countRules($row)]));
            }

            return $this->view($runChannel, $channel->externalKey);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function upsertGuests(string $runUuid, array $guests): array
    {
        if (count($guests) > $this->maxGuests) {
            throw new ChatImportException(ChatImportException::CHUNK_TOO_LARGE);
        }

        return $this->leased($runUuid, fn (ChatImport $run): array => $this->retrying(fn (): array => $this->write(function () use ($run, $guests): array {
            $now   = $this->clock->now();
            $ids   = [];
            $names = [];
            foreach ($guests as $guest) {
                /* @var ChatImportGuest $guest */
                $ids[]                     = $guest->externalId;
                $names[$guest->externalId] = $guest->displayName;
            }
            $rows = $this->guests->findByExternalIds($run->getScopeKey(), $run->getSource(), $ids);
            foreach ($names as $externalId => $name) {
                $externalId = (string) $externalId;
                if (isset($rows[$externalId])) {
                    $rows[$externalId]->rename($name, $now);

                    continue;
                }
                $rows[$externalId] = new ChatGuestAuthor($run->getScopeKey(), $run->getSource(), $externalId, $name, $now);
                $this->entityManager->persist($rows[$externalId]);
            }
            $this->entityManager->flush();
            $uuids = [];
            foreach ($names as $externalId => $name) {
                $uuids[(string) $externalId] = $rows[(string) $externalId]->getUuid();
            }

            return $uuids;
        })));
    }

    /**
     * {@inheritDoc}
     */
    public function importMessages(string $runUuid, string $channelKey, array $messages): ChatImportChunkView
    {
        $this->writer->assertSize($messages);

        return $this->leased($runUuid, function (ChatImport $run) use ($channelKey, $messages): ChatImportChunkView {
            $runChannel = $this->importing($run, $channelKey);
            $this->assertWritable($runChannel);

            return $this->retrying(fn (): ChatImportChunkView => $this->writer->write($run, $runChannel, $messages));
        });
    }

    /**
     * {@inheritDoc}
     */
    public function sealChannel(string $runUuid, string $channelKey): ChatImportChannelView
    {
        return $this->leased($runUuid, function (ChatImport $run) use ($channelKey): ChatImportChannelView {
            $runChannel = $this->importing($run, $channelKey);
            if ($runChannel->getNativeMode() === ChatImportNativeMode::Merge->value) {
                // 2.45 (FR-MG-103): the seal moves the staged history in steps; `sealing` while rows remain.
                $runChannel = $this->retrying(fn (): ChatImportChannel => $this->write(fn (): ChatImportChannel => $this->historySteps()->beginMerge($runChannel)));

                return $this->advance($run, $runChannel);
            }
            $this->assertWritable($runChannel);
            $runChannel = $this->retrying(fn (): ChatImportChannel => $this->write(fn (): ChatImportChannel => $this->sealUnit($run, $runChannel)));

            return $this->sealed($run, $runChannel);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function advanceChannel(string $runUuid, string $channelKey): ChatImportChannelView
    {
        return $this->leased($runUuid, function (ChatImport $run) use ($channelKey): ChatImportChannelView {
            // A sealed or discarded channel has nothing pending: its view (a host's loop may ask once more).
            $runChannel = $this->importing($run, $channelKey, true);

            return $runChannel->isImporting() ? $this->advance($run, $runChannel) : $this->view($runChannel, null);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function finish(string $runUuid): ChatImportReport
    {
        return $this->leased($runUuid, function (ChatImport $run, string $token): ChatImportReport {
            $rows   = $this->runChannels->findByRun($run);
            $totals = [];
            $sealed = 0;
            foreach ($rows as $row) {
                if ($row->isImporting()) {
                    throw new ChatImportException(ChatImportException::CHANNELS_NOT_SEALED);
                }
                if ($row->getState() === ChatImportChannel::SEALED) {
                    ++$sealed;
                    $totals = $this->total($totals, $row);
                }
            }
            $this->write(function () use ($run, $token, $totals): void {
                $this->assertLeased($run, $token);
                ChatKitWrites::attach($this->entityManager, $run)->finish($totals, $this->clock->now());
            });
            $this->events?->dispatch(new ChatImportFinishedEvent($run->getUuid(), $run->getScopeKey(), $run->getSource(), $run->getStartedByReference(), $sealed, $totals));

            return $this->report($run);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function status(string $runUuid): ChatImportReport
    {
        $this->memo->reset();

        return $this->report($this->run($runUuid));
    }

    /**
     * {@inheritDoc}
     */
    public function discardChannel(string $runUuid, string $channelKey): void
    {
        $this->leased($runUuid, function (ChatImport $run) use ($channelKey): void {
            $runChannel   = $this->importing($run, $channelKey);
            $conversation = $this->retrying(fn (): ?string => $this->write(fn (): ?string => $this->discardUnit($runChannel)));
            if ($conversation !== null) {
                $this->purger->purgeDiscarded($conversation);
            }
            $this->rowMap->reset();
            if ($runChannel->getPhase() === ChatImportChannel::RESTORING) {
                // 2.45 (FR-MG-206): the snapshot's rows move back (advanceChannel() goes on until `discarded`).
                $this->advance($run, $runChannel);
            }
        });
    }

    /**
     * 2.50 (CK-IMPORT-SWEEP), for {@see ChatImportSweeper} only: discards every unsealed channel of a running run exactly
     * as {@see self::discardChannel()} does (a new channel goes, a delta keeps its earlier history, a replace restores its
     * snapshot in steps), then finishes the run marked as swept and dispatches {@see ChatImportFinishedEvent} with
     * `swept`. The policy is not asked (it only removes what the import wrote and never made visible). The run's lease is
     * taken first, with the same statement as the facade's calls (it does not count as a call): a run whose lease is held
     * by a live call is left alone, and while the sweep holds it every facade call is `run_busy`. Sealed channels are
     * never touched. `$stillDue` is asked again once the lease is held (a call that ran in between keeps the run).
     *
     * @param ChatImport $run The run (running)
     * @param string $reason Why (`actor_forbidden` | `abandoned`), for the event
     * @param Closure(ChatImport): bool $stillDue Whether the run is still to be swept, read again under the lease
     *
     * @throws ChatImportException A failing step (the lease is freed; a later sweep goes on)
     *
     * @return array{state: string, discarded: int, pending: int} `swept`, `pending` (a restore has steps left, or the
     *                                                            lease was lost; the next sweep goes on) or `skipped`
     *                                                            (busy or no longer due)
     *
     * @internal
     */
    public function sweepRun(ChatImport $run, string $reason, Closure $stillDue): array
    {
        $this->memo->reset();
        $token = bin2hex(random_bytes(16));
        $now   = $this->clock->now();
        if ($run->isFinished() || !$this->runs->claimLease($run, $token, $now, $now->modify('+' . $this->leaseSeconds . ' seconds'), false)) {
            return ['state' => 'skipped', 'discarded' => 0, 'pending' => 0];
        }
        try {
            // 2.51 (audit ZRW-v-L1): a storage failure in another run of the sweep replaced ChatKit's manager.
            $run = ChatKitWrites::attach($this->entityManager, $run);
            $this->entityManager->refresh($run);
            if ($run->isFinished() || !$stillDue($run)) {
                return ['state' => 'skipped', 'discarded' => 0, 'pending' => 0];
            }
            $discarded = 0;
            foreach ($this->runChannels->findByRun($run) as $runChannel) {
                $this->entityManager->refresh($runChannel);
                if (!$runChannel->isImporting()) {
                    continue;
                }
                // Audit ZRW-L3: the lease is renewed before each channel; once lost (it expired and a call took it) the
                // sweep stops here and a later one asks again.
                if (!$this->runs->renewLease($run, $token, $this->clock->now()->modify('+' . $this->leaseSeconds . ' seconds'))) {
                    return ['state' => 'pending', 'discarded' => $discarded, 'pending' => 1];
                }
                $conversation = $this->retrying(fn (): ?string => $this->write(fn (): ?string => $this->discardUnit($runChannel)));
                if ($conversation !== null) {
                    $this->purger->purgeDiscarded($conversation);
                }
                $this->rowMap->reset();
                if ($runChannel->getPhase() === ChatImportChannel::RESTORING) {
                    $this->advance($run, $runChannel);
                }
                ++$discarded;
            }
            // Read again: a restore with steps left keeps its channel importing until the next sweep.
            $totals  = [];
            $sealed  = 0;
            $pending = 0;
            foreach ($this->runChannels->findByRun($run) as $row) {
                $this->entityManager->refresh($row);
                if ($row->isImporting()) {
                    ++$pending;
                } elseif ($row->getState() === ChatImportChannel::SEALED) {
                    ++$sealed;
                    $totals = $this->total($totals, $row);
                }
            }
            // Finished only while the lease is still this sweep's (a channel may have taken longer than the lease).
            if ($pending > 0 || !$this->runs->renewLease($run, $token, $this->clock->now()->modify('+' . $this->leaseSeconds . ' seconds'))) {
                return ['state' => 'pending', 'discarded' => $discarded, 'pending' => $pending];
            }
            $totals['swept'] = 1;
            try {
                $this->write(function () use ($run, $token, $totals): void {
                    $this->assertLeased($run, $token);
                    ChatKitWrites::attach($this->entityManager, $run)->finish($totals, $this->clock->now());
                });
            } catch (ChatImportException) {
                // Lost between the renewal and the unit: as above, a later sweep asks again.
                return ['state' => 'pending', 'discarded' => $discarded, 'pending' => 0];
            }
            $this->events?->dispatch(new ChatImportFinishedEvent($run->getUuid(), $run->getScopeKey(), $run->getSource(), $run->getStartedByReference(), $sealed, $totals, true, $discarded, $reason));

            return ['state' => 'swept', 'discarded' => $discarded, 'pending' => 0];
        } finally {
            $this->runs->releaseLease($run, $token);
        }
    }

    /**
     * 2.45 (D7): runs the pending phase's steps for at most `import.step_budget_ms`; a merge whose rows all moved runs
     * its last unit and is sealed (with its events and the reload hint).
     *
     * @throws ChatImportException
     */
    private function advance(ChatImport $run, ChatImportChannel $runChannel): ChatImportChannelView
    {
        $until = $this->clock->now()->modify('+' . $this->stepBudgetMs . ' milliseconds');
        do {
            $phase = $runChannel->getPhase();
            $done  = match ($phase) {
                ChatImportChannel::MERGING   => $this->retrying(fn (): bool => $this->write(fn (): bool => $this->historySteps()->mergeStep($runChannel))),
                ChatImportChannel::CLEARING  => $this->retrying(fn (): bool => $this->write(fn (): bool => $this->historySteps()->clearStep($run, $runChannel))),
                ChatImportChannel::RESTORING => $this->retrying(fn (): bool => $this->write(fn (): bool => $this->restoreStep($runChannel))),
                default                      => true,
            };
            if ($done && $phase === ChatImportChannel::MERGING) {
                if ($this->retrying(fn (): bool => $this->write(fn (): bool => $this->historySteps()->finishMerge($run, $runChannel, self::LINE_KEY)))) {
                    return $this->sealed($run, $runChannel);
                }
                $done = false;
            }
        } while (!$done && $this->clock->now() < $until);
        $this->rowMap->reset();

        return $this->view($runChannel, null);
    }

    /**
     * One restoring step; with the last one (the run's channel discarded) the external key is released, in the same unit.
     */
    private function restoreStep(ChatImportChannel $runChannel): bool
    {
        if (!$this->historySteps()->restoreStep($runChannel)) {
            return false;
        }
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        if ($runChannel->getState() === ChatImportChannel::DISCARDED) {
            $this->releaseKey($runChannel->getChannel(), $runChannel);
        }

        return true;
    }

    /**
     * After a seal's commit: the audit events and, for a merge or a replace (C3), the reload hint to the members.
     */
    private function sealed(ChatImport $run, ChatImportChannel $runChannel): ChatImportChannelView
    {
        $this->rowMap->reset();
        $channel = $runChannel->getChannel();
        $mode    = $runChannel->getNativeMode();
        $this->events?->dispatch(new ChatImportedEvent($run->getUuid(), $run->getScopeKey(), $run->getSource(), $channel->getUuid(), $channel->getConversation()->getUuid(), $run->getStartedByReference(), $runChannel->getCounts(), $mode, $channel->isHeld()));
        // Q-I-14: no realtime hint; members see the channel on their next listing.
        $this->events?->dispatch(new ChatChannelChangedEvent(ChatChannelChange::Imported, $channel->getUuid(), $channel->getConversation()->getUuid(), $channel->getScopeKey(), $run->getStartedByReference(), ChatChannelCapacity::System, ChatChannelOrigin::Import, ['renamed' => false, 'madePrivate' => false, 'held' => $channel->isHeld()]));
        if ($mode === ChatImportNativeMode::Replace->value) {
            $counts = $runChannel->getCounts();
            $this->events?->dispatch(new ChatChannelChangedEvent(ChatChannelChange::HistoryReplaced, $channel->getUuid(), $channel->getConversation()->getUuid(), $channel->getScopeKey(), $run->getStartedByReference(), ChatChannelCapacity::System, ChatChannelOrigin::Import, [
                'cleared'      => $counts['cleared'] ?? 0,
                'imported'     => ($counts['messages'] ?? 0) + ($counts['replies'] ?? 0),
                'snapshotUuid' => $this->historySteps()->shadowOf($runChannel)?->getUuid(),
            ]));
        }
        if ($mode !== ChatImportNativeMode::Refuse->value) {
            // C3: open docks load the page again (no notification, no push).
            // The audience of the channel's own realtime events (whoever may be viewing it), computed afresh.
            $this->recipients?->forget($channel->getConversation());
            $this->publisher?->publish('chat.history_reloaded', ['conversation' => $channel->getConversation()->getUuid()], $this->recipients?->of($channel->getConversation()) ?? $this->owned->members($channel));
        }

        return $this->view($runChannel, null);
    }

    /**
     * 2.45: the merge / replace steps (wired by the container; a hand-built facade without them refuses both modes).
     *
     * @throws ChatImportException `import_disabled`
     */
    private function historySteps(): ChatImportHistory
    {
        return $this->history ?? throw new ChatImportException(ChatImportException::IMPORT_DISABLED);
    }

    /**
     * 2.45: chunks and the seal of a `replace` wait for its clear (`channel_clearing`); a merge whose seal started, or a
     * restore, takes no more chunks (`channel_sealed`).
     *
     * @throws ChatImportException
     */
    private function assertWritable(ChatImportChannel $runChannel): void
    {
        $phase = $runChannel->getPhase();
        if ($phase === ChatImportChannel::CLEARING) {
            throw new ChatImportException(ChatImportException::CHANNEL_CLEARING);
        }
        if ($phase === ChatImportChannel::MERGING || $phase === ChatImportChannel::RESTORING) {
            throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
        }
    }

    /**
     * The open run of a uuid, allowed by the policy (status() reads finished runs too).
     *
     * @throws ChatImportException
     */
    private function run(string $runUuid): ChatImport
    {
        if (!$this->enabled) {
            throw new ChatImportException(ChatImportException::IMPORT_DISABLED);
        }
        $run = $this->runs->findOneByUuid($runUuid) ?? throw new ChatImportException(ChatImportException::RUN_NOT_FOUND);
        $this->allow($run->getStartedBy(), $run->getScopeKey(), $run->getSource());

        return $run;
    }

    /**
     * Runs `$work` holding the run's lease (taken here, freed when it returns or throws).
     *
     * @template T
     *
     * @param Closure(ChatImport, string): T $work With the lease's token
     *
     * @throws ChatImportException
     *
     * @return T
     */
    private function leased(string $runUuid, Closure $work): mixed
    {
        $this->memo->reset();
        $run = $this->run($runUuid);
        if ($run->isFinished()) {
            throw new ChatImportException(ChatImportException::RUN_FINISHED);
        }
        $token   = bin2hex(random_bytes(16));
        $now     = $this->clock->now();
        $until   = $now->modify('+' . $this->leaseSeconds . ' seconds');
        $claimed = $this->runs->claimLease($run, $token, $now, $until);
        try {
            // 2.50: the run's row is read again under the lease (2.51: attached again, a host policy may have detached it).
            $run = ChatKitWrites::attach($this->entityManager, $run);
            $this->entityManager->refresh($run);
            if ($run->isFinished()) {
                throw new ChatImportException(ChatImportException::RUN_FINISHED);
            }
            if (!$claimed) {
                throw new ChatImportException(ChatImportException::RUN_BUSY, $this->leaseSeconds);
            }

            return $work($run, $token);
        } finally {
            $this->runs->releaseLease($run, $token);
        }
    }

    /**
     * Inside a unit: locks the run's row and checks that the run still runs under this call's lease.
     *
     * @throws ChatImportException `run_finished`, or `run_busy` when another call took the lease
     */
    private function assertLeased(ChatImport $run, string $token): void
    {
        $state = $this->runs->lockLeased($run, $token);
        if ($state !== null) {
            throw $state === ChatImport::RUNNING ? new ChatImportException(ChatImportException::RUN_BUSY, $this->leaseSeconds) : new ChatImportException(ChatImportException::RUN_FINISHED);
        }
    }

    /**
     * @throws ChatImportException `import_disabled`, `import_forbidden`
     */
    private function allow(?ChatUserInterface $actor, string $scopeKey, string $source): void
    {
        if (!$this->enabled || !$this->policy instanceof ChatImportPolicyInterface) {
            throw new ChatImportException(ChatImportException::IMPORT_DISABLED);
        }
        if (!$this->policy->mayImport($actor, $scopeKey, $source)) {
            throw new ChatImportException(ChatImportException::IMPORT_FORBIDDEN);
        }
    }

    /**
     * Runs a unit once more after a duplicate key (a racing run inserted the same keys first: the retry reads them under
     * the locks and only inserts what is missing); a second failure, or a transient storage failure, is `conflict`.
     *
     * @template T
     *
     * @param Closure(): T $unit
     *
     * @return T
     */
    private function retrying(Closure $unit): mixed
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $unit();
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 2) {
                    throw new ChatImportException(ChatImportException::CONFLICT, 1, $exception);
                }
            } catch (TransientStorageFailure $exception) {
                throw new ChatImportException(ChatImportException::CONFLICT, $exception->retryAfterSeconds() ?? 1, $exception);
            }
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function write(callable $work): mixed
    {
        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, $work);
    }

    /**
     * The importing channel of a key (ChatKit key or external key) in the run.
     *
     * @param bool $any 2.45: a sealed or discarded channel too (advanceChannel())
     *
     * @throws ChatImportException `channel_not_found`, `channel_sealed`
     */
    private function importing(ChatImport $run, string $channelKey, bool $any = false): ChatImportChannel
    {
        $row = $this->owned->owns($channelKey) ? $this->channels->findOneByKey($channelKey) : null;
        if (!$row instanceof ChatChannel) {
            $id  = ChatImportRules::isExternalId($channelKey) ? $this->refs->targets($run->getScopeKey(), ChatImportRef::CHANNEL, 0, [$channelKey])[$channelKey] ?? null : null;
            $row = $id === null ? null : $this->channels->find($id);
        }
        $runChannel = $row instanceof ChatChannel && $row->getScopeKey() === $run->getScopeKey() ? $this->runChannels->findFor($run, $row) : null;
        if (!$runChannel instanceof ChatImportChannel || (!$any && $runChannel->getState() === ChatImportChannel::DISCARDED)) {
            throw new ChatImportException(ChatImportException::CHANNEL_NOT_FOUND);
        }
        if ($any) {
            return $runChannel;
        }
        if (!$runChannel->isImporting()) {
            throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
        }

        return $runChannel;
    }

    /**
     * Inside the unit of work: the channel of the external key created or brought up to date, hidden, with its rules.
     *
     * 2.39 (spec 024): with a target (or a key mapped to a channel no import created) the channel is kept as it is:
     * {@see self::keptUnit()}. Without a target, a name clash is `channel_conflict` unless the input allows a suffix.
     *
     * @throws ChatImportException
     */
    private function upsertUnit(ChatImport $run, string $token, ChannelInput $input, ?ChatChannel $target, ?ChatImportRef $ref, ?ChatChannel $mapped, bool $kept, bool &$heldNow = false): ChatImportChannel
    {
        // Audit ZPE-L1: the first statements are the locks (channel rows in id order, then the conversation written
        // into), so every read below sees what committed while the unit waited (MySQL / MariaDB REPEATABLE READ take
        // their snapshot at the first plain read); the rows found before the transaction are read again under them.
        $rows = [];
        foreach ([$target, $mapped] as $row) {
            if ($row instanceof ChatChannel) {
                $rows[(int) $row->getId()] = $row;
            }
        }
        $locked = $this->channels->lockIds(array_keys($rows));
        if (count($locked) !== count($rows)) {
            // Deleted since it was found: the target is gone; a mapped channel gone meanwhile is found again on retry.
            throw $target instanceof ChatChannel && !in_array((int) $target->getId(), $locked, true) ? new ChatImportException(ChatImportException::CHANNEL_NOT_FOUND) : new ChatImportException(ChatImportException::CONFLICT, 1);
        }
        $main = $target ?? $mapped;
        if ($main instanceof ChatChannel) {
            $this->conversations->lockActivity($main->getConversation());
        }
        // Audit ZRW-v-L2: the run's row last (the order of the units that count on it): a call that outlived its lease
        // writes nothing into a run that another call or the sweep took or finished meanwhile.
        $this->assertLeased($run, $token);
        ksort($rows);
        foreach ($rows as $row) {
            $this->entityManager->refresh($row);
        }
        // 2.40 (spec 025): a channel put in the trash meanwhile: the target is gone; a mapped one had its mapping parked
        // (the retry finds the key free).
        if ($target instanceof ChatChannel && $target->isDeleted()) {
            throw new ChatImportException(ChatImportException::CHANNEL_NOT_FOUND);
        }
        if ($mapped instanceof ChatChannel && $mapped->isDeleted()) {
            throw new ChatImportException(ChatImportException::CONFLICT, 1);
        }
        if ($main instanceof ChatChannel) {
            $this->entityManager->refresh($main->getConversation());
        }
        $this->assertMapped($ref, $mapped);
        if ($ref instanceof ChatImportRef) {
            $this->entityManager->refresh($ref);
        }
        $run   = ChatKitWrites::attach($this->entityManager, $run);
        $now   = $this->clock->now();
        $scope = $run->getScopeKey();
        if ($target instanceof ChatChannel) {
            return $this->keptUnit($run, $input, $target, $ref, $mapped, $now);
        }
        if ($mapped instanceof ChatChannel && $kept) {
            // The key was imported into an existing channel before: it stays as it is, whoever asks again.
            return $this->keptUnit($run, $input, $mapped, $ref, $mapped, $now);
        }
        $base = $this->baseName($input);
        if ($mapped instanceof ChatChannel) {
            if ($mapped->isImportedDirect() !== $input->direct) {
                // 2.47: a key keeps its kind (an imported direct conversation never becomes a channel, nor the reverse).
                throw new ChatImportException(ChatImportException::KIND_CHANGED);
            }
            $row        = $mapped;
            $runChannel = $this->fresh($this->runChannels->findFor($run, $row));
            if ($row->isHeld() && (!$runChannel instanceof ChatImportChannel || $runChannel->getTarget() !== ChatImportChannel::TARGET_CREATED)) {
                // Hidden by the host: no later run writes into it (2.48: the run that created it hidden goes on).
                throw new ChatImportException(ChatImportException::CHANNEL_HELD);
            }
            if ($runChannel instanceof ChatImportChannel && !$runChannel->isImporting()) {
                throw new ChatImportException($runChannel->getState() === ChatImportChannel::SEALED ? ChatImportException::CHANNEL_SEALED : ChatImportException::CHANNEL_NOT_FOUND);
            }
            if (!$runChannel instanceof ChatImportChannel) {
                if ($row->isImporting()) {
                    // Audit ZMP-L4: another run is importing this channel; one run at a time.
                    throw new ChatImportException(ChatImportException::CHANNEL_BUSY);
                }
                // A delta import (Q-I-4): only while no native message follows the imported history.
                if ($this->hasNativeMessages($row->getConversation())) {
                    throw new ChatImportException(ChatImportException::CHANNEL_HAS_NATIVE_MESSAGES);
                }
                // Audit ZPE-L2: the floor moves above every row there now (channel lines included), on the run's
                // first upsert; a discard deletes only the rows this run mapped.
                $row->getConversation()->raiseImportFloor($this->newestMessageId($row->getConversation()));
                $runChannel = new ChatImportChannel($run, $row, ChatImportChannel::TARGET_EXISTING);
                $this->entityManager->persist($runChannel);
            }
            $row->importing(true);
            $renamed = false;
            if ($row->isImportedDirect()) {
                // 2.47: its name holds no name (DIRECT_NAME_KEY_PREFIX): never suffixed, never in a clash.
                if ($row->getName() !== $base) {
                    $row->rename($base, $now);
                }
            } elseif ($row->getName() !== $base && !str_starts_with($row->getName(), $base . '-')) {
                [$name, $renamed] = $this->freeName($run, $input, $base, $row);
                $row->rename($name, $now);
            } else {
                $renamed = $row->getName() !== $input->name;
            }
            $description = ChatImportRules::plain($input->topic, ChatChannel::DESCRIPTION_MAX_LENGTH);
            if ($description !== $row->getDescription()) {
                $row->describe($description, $now);
            }
            // Audit ZMP-L3: visibility and members are the source's only in the run that created the channel (until its
            // seal); a later run never undoes what the channel's admins changed since (a private channel stays private,
            // a removed person stays out). 2.47: decided by the run, not by the read floor (an empty conversation has
            // none).
            $first = $runChannel->getTarget() === ChatImportChannel::TARGET_CREATED;
            if ($first && self::visibilityOf($input) !== $row->getVisibility()) {
                $row->changeVisibility(self::visibilityOf($input), $now);
            }
        } else {
            $first = true;
            // 2.47: an imported direct conversation's name holds no name (DIRECT_NAME_KEY_PREFIX).
            [$name, $renamed] = $input->direct ? [$base, false] : $this->freeName($run, $input, $base, null);
            $created          = $input->createdAt ?? $now;
            // Audit ZMP-L2: a creator outside the run's scope (or unreachable) is not written.
            $creator      = $input->createdBy instanceof ChatUserInterface && $this->owned->inScope($input->createdBy, $scope) && $this->owned->isReachable($input->createdBy) ? $input->createdBy : null;
            $uuid         = Uuid::v7()->toRfc4122();
            $conversation = ChatConversation::channel($this->owned->prefix() . $uuid, $created);
            $this->entityManager->persist($conversation);
            $row = new ChatChannel($conversation, $scope, $name, ChatImportRules::plain($input->topic, ChatChannel::DESCRIPTION_MAX_LENGTH), self::visibilityOf($input), $creator, $created, $uuid);
            if ($input->direct) {
                $row->markImportedDirect($created);
                if ($input->held) {
                    // 2.48: hidden from the insert on (the same unit): never visible to anyone, no hint ever sent.
                    $row->hold($now, $now);
                    $heldNow = true;
                }
            }
            $row->importing(true);
            $this->entityManager->persist($row);
            $this->entityManager->flush();
            if ($ref instanceof ChatImportRef) {
                // The mapping outlived its channel: it points at the new one.
                $ref->repoint($run, (int) $row->getId());
            } else {
                $this->entityManager->persist(new ChatImportRef($run, $scope, ChatImportRef::CHANNEL, 0, $input->externalKey, (int) $row->getId(), $now));
            }
            $runChannel = new ChatImportChannel($run, $row, ChatImportChannel::TARGET_CREATED);
            $this->entityManager->persist($runChannel);
        }
        $renamed = $renamed || $row->getName() !== $input->name;
        if ($input->archived && !$row->isArchived()) {
            $row->archive(null, false, $now, $now);
        }
        [$added, $skipped] = $first ? $this->members($row, $input, $scope, $now, null) : [0, 0];
        $runChannel->count(['membersAdded' => $added, 'membersSkipped' => $skipped]);
        $runChannel->renamed($renamed);

        return $runChannel;
    }

    /**
     * 2.39 (spec 024): inside the unit of work, the import into a channel that existed before (a target, or a key a
     * previous run imported into one). The channel keeps its name, description, visibility, admins and archive state;
     * the source's members join only with `addMembers`, as `member`; the run's actor is never added. The first time, the
     * read floor moves above the channel's own lines, so a discard drops only what the import wrote.
     *
     * @param ChatChannel $target The channel imported into (its scope and ownership checked by the caller)
     * @param ChatImportRef|null $ref The key's mapping, if any
     * @param ChatChannel|null $mapped The channel the mapping points at now
     *
     * @throws ChatImportException `channel_busy`, `channel_conflict`, `target_forbidden`, `channel_sealed`,
     *                             `channel_has_native_messages`
     */
    private function keptUnit(ChatImport $run, ChannelInput $input, ChatChannel $target, ?ChatImportRef $ref, ?ChatChannel $mapped, DateTimeImmutable $now): ChatImportChannel
    {
        $scope = $run->getScopeKey();
        if ($input->direct) {
            // 2.47: a direct conversation is never imported into an existing channel (a key imported into one keeps
            // that kind).
            throw new ChatImportException(ChatImportException::KIND_CHANGED);
        }
        // The caller holds the locks (the channels, then the target's conversation) and read the rows again under them.
        $this->rules->freshRulesOf($target);
        $this->assertMayTarget($run, $target);
        $runChannel = $this->fresh($this->runChannels->findFor($run, $target));
        if (!$runChannel instanceof ChatImportChannel && ($target->isImporting() || $this->runChannels->hasOpenRun($target))) {
            // Audit ZMP-L4: another run is importing this channel; one run at a time (2.45: a merge too, though the
            // channel stays visible).
            throw new ChatImportException(ChatImportException::CHANNEL_BUSY);
        }
        // One external key per channel: a channel another key imports into is not shared.
        $holder = $this->refs->channelRef($scope, ['targetId' => (int) $target->getId()]);
        if ($holder instanceof ChatImportRef && $holder->getExternalId() !== $input->externalKey) {
            throw new ChatImportException(ChatImportException::CHANNEL_CONFLICT, conflictReason: ChatImportException::CONFLICT_KEY_IN_USE);
        }
        if ($mapped instanceof ChatChannel && $mapped !== $target && $mapped->isImporting()) {
            // The key is being imported into another channel (this run or another): discard it there first.
            throw new ChatImportException(ChatImportException::CHANNEL_CONFLICT, conflictReason: ChatImportException::CONFLICT_KEY_IMPORTING);
        }
        if ($runChannel instanceof ChatImportChannel && !$runChannel->isImporting()) {
            throw new ChatImportException($runChannel->getState() === ChatImportChannel::SEALED ? ChatImportException::CHANNEL_SEALED : ChatImportException::CHANNEL_NOT_FOUND);
        }
        if ($runChannel instanceof ChatImportChannel && $runChannel->getNativeMode() !== $input->nativeMode->value) {
            throw new ChatImportException(ChatImportException::MODE_CHANGED);
        }
        if (!$runChannel instanceof ChatImportChannel && $input->nativeMode !== ChatImportNativeMode::Refuse) {
            // 2.45: `merge` (a staging channel; the channel stays live, its floor and natives untouched) or `replace` (the
            // host's allow, the channel hidden, its history moved into a trashed snapshot first).
            $runChannel = $this->historySteps()->start($run, $target, $input->nativeMode, $now);
        }
        if (!$runChannel instanceof ChatImportChannel) {
            $conversation = $target->getConversation();
            if ($this->hasNativeMessages($conversation)) {
                throw new ChatImportException(ChatImportException::CHANNEL_HAS_NATIVE_MESSAGES);
            }
            // The channel's own lines ("created the channel" …) stay below the imported history and read; audit ZPE-L2:
            // on every run's first upsert, not only the first import.
            $conversation->raiseImportFloor($this->newestMessageId($conversation));
            $runChannel = new ChatImportChannel($run, $target, ChatImportChannel::TARGET_EXISTING);
            $this->entityManager->persist($runChannel);
        }
        if ($runChannel->getNativeMode() !== ChatImportNativeMode::Merge->value) {
            $target->importing(true);
        }
        if (!$ref instanceof ChatImportRef) {
            $this->entityManager->persist(new ChatImportRef($run, $scope, ChatImportRef::CHANNEL, 0, $input->externalKey, (int) $target->getId(), $now));
        } elseif ($ref->getTargetId() !== (int) $target->getId()) {
            // Q-024-5: the key moves to the new target; the previous channel keeps what it holds, and its messages are
            // never written again into the new one (`duplicatesElsewhere`).
            // Audit ZPE-L4: the `channel_was` row names this run, so discarding the new target points the key back.
            if ($mapped instanceof ChatChannel) {
                $was = $this->refs->findOneBy(['scopeKey' => $scope, 'kind' => ChatImportRef::CHANNEL_WAS, 'containerId' => (int) $mapped->getId(), 'externalId' => $input->externalKey]);
                if ($was instanceof ChatImportRef) {
                    $was->repoint($run, (int) $mapped->getId());
                } else {
                    $this->entityManager->persist(new ChatImportRef($run, $scope, ChatImportRef::CHANNEL_WAS, (int) $mapped->getId(), $input->externalKey, (int) $mapped->getId(), $now));
                }
            }
            $ref->repoint($run, (int) $target->getId());
        }
        [$added, $skipped] = $input->addMembers ? $this->members($target, $input, $scope, $now, $run->getStartedBy()) : [0, 0];
        $runChannel->count(['membersAdded' => $added, 'membersSkipped' => $skipped]);
        $runChannel->renamed($target->getName() !== $input->name);

        return $runChannel;
    }

    /**
     * 2.39 (spec 024, audit ZPE-L1): before the transaction, the rows the upsert works on: the target (checked to be a
     * ChatKit-owned channel of the run's scope), the key's mapping and the channel it points at, and whether that
     * channel is kept as it is (an import did not create it). The unit locks them first and reads them again.
     *
     * @throws ChatImportException `channel_not_found`
     *
     * @return array{ChatChannel|null, ChatImportRef|null, ChatChannel|null, bool}
     */
    private function resolve(ChatImport $run, ChannelInput $input): array
    {
        $scope  = $run->getScopeKey();
        $ref    = $this->refs->channelRef($scope, ['externalId' => $input->externalKey]);
        $mapped = $ref instanceof ChatImportRef ? $this->channels->find($ref->getTargetId()) : null;
        $target = null;
        if ($input->targetChannelUuid !== null) {
            $target = $this->channels->findOneBy(['uuid' => $input->targetChannelUuid]);
            // A direct, support or project conversation has no channel row: not found, like another scope's channel.
            // 2.40 (spec 025): a channel in the trash is not found either.
            if (!$target instanceof ChatChannel || $target->getUuid() !== $input->targetChannelUuid || $target->getScopeKey() !== $scope || !$this->owned->owns($target->getKey()) || $target->isDeleted()) {
                throw new ChatImportException(ChatImportException::CHANNEL_NOT_FOUND);
            }
        }
        if (!$ref instanceof ChatImportRef && $this->refs->isGone($scope, $input->externalKey)) {
            // 2.47: a discarded imported direct conversation never comes back.
            throw new ChatImportException(ChatImportException::CHANNEL_DISCARDED);
        }

        return [$target, $ref, $mapped, $mapped instanceof ChatChannel && !$this->runChannels->wasCreatedByImport($mapped)];
    }

    /**
     * A run's channel row read again (under the caller's locks), or null.
     */
    private function fresh(?ChatImportChannel $runChannel): ?ChatImportChannel
    {
        if ($runChannel instanceof ChatImportChannel) {
            $this->entityManager->refresh($runChannel);
        }

        return $runChannel;
    }

    /**
     * The mapping read before the locks still points at the same channel (a racing run moved it: `conflict`, retried by
     * the host).
     *
     * @throws ChatImportException `conflict`
     */
    private function assertMapped(?ChatImportRef $ref, ?ChatChannel $mapped): void
    {
        if (!$ref instanceof ChatImportRef) {
            return;
        }
        $current = $this->refs->lockTarget($ref);
        if ($current !== ($mapped instanceof ChatChannel ? (int) $mapped->getId() : $ref->getTargetId())) {
            throw new ChatImportException(ChatImportException::CONFLICT, 1);
        }
    }

    /**
     * 2.39 (spec 024): may the run's actor import into this existing channel now (read under the channel's lock)? A
     * console run (no actor) never may; the actor must be in the channel's scope and reachable, an admin of the channel
     * or the scope's moderator, and a member of a private channel (even a moderator); an archived channel is refused.
     *
     * @throws ChatImportException `target_forbidden`
     */
    private function assertMayTarget(ChatImport $run, ChatChannel $row): void
    {
        $actor = $run->getStartedBy();
        $this->rowMap->reset();
        $allowed = $actor instanceof ChatUserInterface
            && $this->owned->inScope($actor, $row->getScopeKey())
            && $this->owned->isReachable($actor)
            && (!$row->isPrivate() || $this->owned->isMember($actor, $row))
            && ($this->owned->isAdmin($actor, $row) || $this->owned->isModerator($actor, $row))
            && !$row->isArchived()
            // 2.47: nothing is imported into an imported direct conversation.
            && !$row->isImportedDirect();
        if (!$allowed) {
            throw new ChatImportException(ChatImportException::TARGET_FORBIDDEN);
        }
    }

    /**
     * Adds the person rules (only added). Unreachable or out-of-scope people are skipped and counted. On a channel the
     * import created an existing rule keeps its role unless the call says admin; on a kept channel (`$actor` given, 2.39)
     * every new rule is `member`, existing rules never change and the run's actor is never added.
     *
     * @param ChatUserInterface|null $actor The run's actor on a kept channel; null on a channel the import created
     *
     * @return array{int, int} Added and skipped
     */
    private function members(ChatChannel $row, ChannelInput $input, string $scope, DateTimeImmutable $now, ?ChatUserInterface $actor): array
    {
        if ($input->members === []) {
            return [0, 0];
        }
        $kept = $actor instanceof ChatUserInterface;
        // 2.47: an imported direct conversation has members only (nobody manages it).
        $plain    = $kept || $row->isImportedDirect();
        $existing = [];
        foreach ($row->getId() === null ? [] : $this->rules->rulesOf($row) as $rule) {
            if ($rule->isPerson()) {
                $existing[(string) $rule->getUserReference()] = $rule;
            }
        }
        $self    = $actor instanceof ChatUserInterface ? (string) ChatUserReferences::reference($actor) : null;
        $added   = 0;
        $skipped = 0;
        foreach ($input->members as $member) {
            if (!$this->owned->inScope($member->user, $scope) || !$this->owned->isReachable($member->user)) {
                ++$skipped;

                continue;
            }
            $ref = (string) ChatUserReferences::reference($member->user);
            if ($ref === $self) {
                continue;
            }
            $rule = $existing[$ref] ?? null;
            if ($rule instanceof ChatChannelRule) {
                if (!$plain && $member->role === ChatChannelRole::Admin && !$rule->isAdmin()) {
                    $rule->changeRole(ChatChannelRole::Admin);
                }

                continue;
            }
            $existing[$ref] = ChatChannelRule::person($row, $member->user, $plain ? ChatChannelRole::Member : $member->role, null, $now);
            $this->entityManager->persist($existing[$ref]);
            ++$added;
        }

        return [$added, $skipped];
    }

    /**
     * The normalised source name; a refused one falls back to `<source>-<last part of the key>`, then `channel-<hash>`.
     */
    private function baseName(ChannelInput $input): string
    {
        $name = ChatChannelName::normalise($input->name)['name'];
        if ($name !== null) {
            return $name;
        }
        $cut = strrpos($input->externalKey, ':');

        return ChatChannelName::normalise(mb_substr('import-' . substr($input->externalKey, $cut === false ? 0 : $cut + 1), 0, ChatChannelName::MAX_LENGTH))['name']
            ?? 'channel-' . substr(bin2hex($input->externalKey), 0, 8);
    }

    /**
     * The name to store. 2.39 (spec 024): a base no other channel of the scope holds is stored as is; a clash is
     * `channel_conflict` (with the holder's uuid when the run's actor may choose it as the target), unless the input
     * allows a suffix: then `-2`, `-3` … until free, but never a public channel next to a private one of the same name.
     *
     * @throws ChatImportException `channel_conflict`
     *
     * @return array{string, bool} The name and whether it was suffixed
     */
    private function freeName(ChatImport $run, ChannelInput $input, string $base, ?ChatChannel $except): array
    {
        $scope  = $run->getScopeKey();
        $holder = $this->channels->findNameHolder($scope, ChatChannelName::skeleton($base), $except);
        if (!$holder instanceof ChatChannel) {
            return [$base, false];
        }
        $visibility = $except instanceof ChatChannel && $except->getConversation()->getImportFloorMessageId() !== null ? $except->getVisibility() : self::visibilityOf($input);
        if (!$input->allowSuffix || ($holder->isPrivate() && $visibility === ChatChannelVisibility::Public)) {
            // `archived` follows the channel settings' `details.archived`: only for a holder the actor can see or choose.
            $choosable = $this->choosable($run, $holder);
            $actor     = $run->getStartedBy();
            $visible   = $choosable || ($actor instanceof ChatUserInterface && $this->voter?->decide(ChatChannelVoter::SEE, $holder, $actor) === true);
            throw new ChatImportException(ChatImportException::CHANNEL_CONFLICT, null, null, $choosable ? $holder->getUuid() : null, ChatImportException::CONFLICT_NAME_TAKEN, $visible ? $holder->isArchived() : null);
        }
        $name = $base;
        for ($n = 2; $this->channels->findNameHolder($scope, ChatChannelName::skeleton($name), $except) instanceof ChatChannel; ++$n) {
            $suffix = '-' . $n;
            $name   = mb_substr($base, 0, ChatChannelName::MAX_LENGTH - mb_strlen($suffix)) . $suffix;
        }

        return [$name, true];
    }

    /**
     * Whether the run's actor could choose the channel as the target (its uuid is then given with `channel_conflict`).
     */
    private function choosable(ChatImport $run, ChatChannel $row): bool
    {
        try {
            $this->assertMayTarget($run, $row);
        } catch (ChatImportException) {
            return false;
        }

        return !$row->isImporting();
    }

    /**
     * Whether a message follows the imported history (Q-I-4): any row above the read floor. 2.39 (spec 024): channel and
     * system lines ("created the channel", "made the channel private", the import's own line) do not count; people's
     * messages, bot cards and buzzes do.
     */
    private function hasNativeMessages(ChatConversation $conversation): bool
    {
        $metadata = $this->entityManager->getClassMetadata(ChatMessage::class);

        return $this->entityManager->getConnection()->createQueryBuilder()
            ->select('1')->from($metadata->getTableName())
            ->where('conversation_id = :c AND id > :floor AND kind <> :system')
            ->setParameter('c', $conversation->getId(), ParameterType::INTEGER)
            ->setParameter('floor', (int) $conversation->getImportFloorMessageId(), ParameterType::INTEGER)
            ->setParameter('system', ChatMessage::KIND_SYSTEM)
            ->setMaxResults(1)
            ->executeQuery()->fetchOne() !== false;
    }

    /**
     * 2.39 (spec 024): the newest message id of a conversation (0 when it has none).
     */
    private function newestMessageId(ChatConversation $conversation): int
    {
        $metadata = $this->entityManager->getClassMetadata(ChatMessage::class);

        return (int) $this->entityManager->getConnection()->createQueryBuilder()
            ->select('MAX(id)')->from($metadata->getTableName())
            ->where('conversation_id = :c')
            ->setParameter('c', $conversation->getId(), ParameterType::INTEGER)
            ->executeQuery()->fetchOne();
    }

    /**
     * Inside the unit of work: thread counters, pins, the system line, the read floor, the activity time, visible.
     *
     * @throws ChatImportException `channel_sealed` when sealed or discarded meanwhile
     */
    private function sealUnit(ChatImport $run, ChatImportChannel $runChannel): ChatImportChannel
    {
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        $row        = ChatKitWrites::attach($this->entityManager, $runChannel->getChannel());
        $this->channels->lock($row);
        $conversation = $row->getConversation();
        $stored       = $this->conversations->lockActivity($conversation);
        $this->entityManager->refresh($runChannel);
        $this->entityManager->refresh($conversation);
        if (!$runChannel->isImporting()) {
            throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
        }
        $this->assertWritable($runChannel);
        $replace    = $runChannel->getNativeMode() === ChatImportNativeMode::Replace->value;
        $now        = $this->clock->now();
        $connection = $this->entityManager->getConnection();
        $table      = $this->entityManager->getClassMetadata(ChatMessage::class)->getTableName();
        $id         = (int) $conversation->getId();

        // Thread counters of every root, recomputed (a resumed run cannot leave them wrong).
        $threads = $connection->fetchAllAssociative('SELECT thread_root_id AS root_id, COUNT(id) AS reply_count, MAX(created_at) AS last_reply FROM ' . $table . ' WHERE conversation_id = ? AND thread_root_id IS NOT NULL GROUP BY thread_root_id', [$id], [ParameterType::INTEGER]);
        foreach ($threads as $thread) {
            $connection->executeStatement('UPDATE ' . $table . ' SET thread_reply_count = ?, thread_last_reply_at = ? WHERE id = ?', [(int) $thread['reply_count'], $thread['last_reply'], (int) $thread['root_id']], [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER]);
        }
        // Q-I-13: the newest `max_pins` pins stay.
        $pinned  = $connection->fetchFirstColumn('SELECT id FROM ' . $table . ' WHERE conversation_id = ? AND pinned_at IS NOT NULL ORDER BY pinned_at DESC, id DESC', [$id], [ParameterType::INTEGER]);
        $dropped = array_slice($pinned, $this->maxPins);
        if ($dropped !== []) {
            $connection->executeStatement('UPDATE ' . $table . ' SET pinned_at = NULL, pinned_by_id = NULL WHERE id IN (?)', [$dropped], [ArrayParameterType::INTEGER]);
        }
        $placeholders = ($runChannel->getCounts()['placeholders'] ?? 0) - ($runChannel->getCounts()['placeholdersFilled'] ?? 0);
        $runChannel->count(['pinsDropped' => count($dropped), 'placeholdersEmpty' => $placeholders]);

        // Q-I-17: "Imported from <source> on <date>", rendered per reader; below the read floor.
        $line = ChatMessage::importLine($conversation, self::LINE_KEY, NowoChatKitBundle::TRANSLATION_DOMAIN, $run->getSource(), $now);
        if ($replace) {
            // 2.45 (FR-MG-204, Q-MG-9): both lines are history (never unread nor notified).
            $line->markHistory();
            $this->historySteps()->replacedLine($run, $runChannel, $now);
        }
        $this->entityManager->persist($line);
        $this->entityManager->flush();
        $delta = $conversation->getImportFloorMessageId() !== null;
        $conversation->raiseImportFloor((int) $line->getId());
        // Q-I-14: the list sorts the channel by its real last activity, not by the seal.
        $newest = $runChannel->getNewestCreatedAt();
        // 2.45: a `replace` never moves it back (the channel's own activity stays the newest it had).
        if ($newest instanceof DateTimeImmutable && ((!$delta && !$replace) || !$stored instanceof DateTimeImmutable || $newest > $stored)) {
            $conversation->touch($newest);
        }
        $row->importing(false);
        $runChannel->seal($now);
        ChatKitManagedRows::refresh($this->entityManager, ChatMessage::class, $pinned);

        return $runChannel;
    }

    /**
     * Inside the unit of work: drops what the run imported into the channel. A new channel goes with its rows (its
     * conversation is purged after the commit; returned); a delta keeps the history below the read floor. 2.39 (spec
     * 024): an existing channel this run mapped its key to loses that mapping again (the channel itself stays).
     *
     * @return string|null The conversation uuid to purge; null for a delta
     */
    private function discardUnit(ChatImportChannel $runChannel): ?string
    {
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        $row        = ChatKitWrites::attach($this->entityManager, $runChannel->getChannel());
        if ($runChannel->getNativeMode() === ChatImportNativeMode::Merge->value) {
            // 2.45 (FR-MG-105): the target and the staging channel, then the staging conversation; the target's history
            // was never touched.
            $history = $this->historySteps();
            $shadow  = $history->shadowOf($runChannel);
            $this->channels->lockIds([(int) $row->getId(), ...($shadow instanceof ChatChannel ? [(int) $shadow->getId()] : [])]);
            if ($shadow instanceof ChatChannel) {
                $this->conversations->lockActivity($shadow->getConversation());
            }
            $this->entityManager->refresh($runChannel);
            if (!$runChannel->isImporting()) {
                throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
            }

            $this->releaseKey($row, $runChannel);

            return $history->discardMerge($runChannel);
        }
        $this->channels->lock($row);
        $conversation = $row->getConversation();
        $this->conversations->lockActivity($conversation);
        $this->entityManager->refresh($runChannel);
        if (!$runChannel->isImporting()) {
            throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
        }
        $id    = (int) $conversation->getId();
        $floor = $conversation->getImportFloorMessageId();
        $qb    = $this->entityManager->createQueryBuilder(...);
        if ($runChannel->getNativeMode() === ChatImportNativeMode::Replace->value) {
            if ($runChannel->getPhase() !== ChatImportChannel::RESTORING) {
                // 2.45 (FR-MG-206): this run's rows go, then the snapshot's rows move back in steps (the key stays
                // mapped until the last one, so a resumed run still finds the channel).
                $this->historySteps()->beginRestore($runChannel, $this->refs->messagesWrittenBy($runChannel->getImport(), $id));
            }

            return null;
        }
        if ($floor === null) {
            $this->refs->deleteContainer(ChatImportRef::MESSAGE, $id);
            $this->refs->deleteTargets(ChatImportRef::CHANNEL, [(int) $row->getId()]);
            // Audit ZMP-L4: only this run's row (another run never imports the channel at the same time).
            $qb()->delete(ChatImportChannel::class, 'ic')->where('ic.channel = :ch AND ic.import = :run')->setParameter('ch', $row)->setParameter('run', $runChannel->getImport())->getQuery()->execute();
            $qb()->delete(ChatChannelRule::class, 'r')->where('r.channel = :ch')->setParameter('ch', $row)->getQuery()->execute();
            $qb()->delete(ChatChannel::class, 'ch')->where('ch.id = :ch')->setParameter('ch', $row->getId())->getQuery()->execute();
            ChatKitManagedRows::forgetGone($this->entityManager, [ChatChannel::class, ChatChannelRule::class, ChatImportChannel::class]);

            return $conversation->getUuid();
        }
        // A delta (audit ZPE-L2): only the rows this run wrote go (its own mappings, placeholders included); a channel
        // line or another writer's message stays, wherever it is.
        $ids = $this->refs->messagesWrittenBy($runChannel->getImport(), $id);
        if ($ids !== []) {
            $this->refs->deleteTargets(ChatImportRef::MESSAGE, $ids);
            foreach ([ChatReaction::class, ChatMessageLink::class] as $class) {
                $qb()->delete($class, 'x')->where('IDENTITY(x.message) IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
            }
            $qb()->delete(ChatMessage::class, 'm')->where('m.id IN (:ids) AND m.threadRoot IS NOT NULL')->setParameter('ids', $ids)->getQuery()->execute();
            $qb()->delete(ChatMessage::class, 'm')->where('m.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
            ChatKitManagedRows::forgetGone($this->entityManager, [ChatMessage::class, ChatReaction::class, ChatMessageLink::class]);
        }
        $this->releaseKey($row, $runChannel);
        $runChannel->discard();
        $row->importing(false);

        return null;
    }

    /**
     * Audit ZPE-L4: on a discard, a key this run moved to the kept channel points back at the channel it left; a key it
     * mapped first goes.
     */
    private function releaseKey(ChatChannel $row, ChatImportChannel $runChannel): void
    {
        $ref = $this->refs->channelRef($row->getScopeKey(), ['targetId' => (int) $row->getId()]);
        if (!$ref instanceof ChatImportRef || $ref->getImport() !== $runChannel->getImport() || $runChannel->getTarget() !== ChatImportChannel::TARGET_EXISTING) {
            return;
        }
        $was = $this->refs->movedBy($row->getScopeKey(), $ref->getExternalId(), $runChannel->getImport());
        if ($was instanceof ChatImportRef) {
            $ref->repoint(null, $was->getTargetId());
            $this->entityManager->remove($was);

            return;
        }
        $this->entityManager->remove($ref);
    }

    /**
     * The view of a run's channel.
     */
    private function view(ChatImportChannel $runChannel, ?string $externalKey): ChatImportChannelView
    {
        $row   = $runChannel->getChannel();
        $phase = $runChannel->getPhase();
        // 2.45: the pending phase's rows and the snapshot of a `replace`.
        $shadow = $phase === null ? null : $this->history?->shadowOf($runChannel);

        return new ChatImportChannelView(
            $row->getKey(),
            $externalKey ?? $this->externalKey($row, $runChannel->getImport()->getScopeKey()),
            $row->getUuid(),
            $row->getConversation()->getUuid(),
            $row->getName(),
            $phase === ChatImportChannel::MERGING ? ChatImportChannelView::SEALING : $runChannel->getState(),
            $runChannel->wasRenamed(),
            $runChannel->getLastExternalId(),
            $runChannel->getCounts(),
            $runChannel->getTarget(),
            $runChannel->getNativeMode(),
            $phase ?? $runChannel->getState(),
            $phase === null ? 0 : ($this->history?->remaining($runChannel) ?? 0),
            $shadow instanceof ChatChannel && $shadow->getShadowKind() === ChatChannel::SHADOW_HISTORY ? $shadow->getUuid() : null,
            $row->getKind()->value,
        );
    }

    /**
     * 2.47: the visibility the input asks for (an imported direct conversation is always private).
     */
    private static function visibilityOf(ChannelInput $input): ChatChannelVisibility
    {
        return $input->direct ? ChatChannelVisibility::Private : $input->visibility;
    }

    /**
     * The external key a channel was imported from (one query; empty once the mappings were forgotten).
     */
    private function externalKey(ChatChannel $row, string $scope): string
    {
        $ref = $this->refs->channelRef($scope, ['targetId' => (int) $row->getId()]);

        return $ref instanceof ChatImportRef ? $ref->getExternalId() : '';
    }

    /**
     * The totals with a channel's counts added; 2.45 (Q-MG-19): a sealed `merge` / `replace` channel counts in
     * `channelsMerged` / `channelsReplaced`.
     *
     * @param array<string, int> $totals
     *
     * @return array<string, int>
     */
    private function total(array $totals, ChatImportChannel $row): array
    {
        foreach ($row->getCounts() as $name => $amount) {
            $totals[$name] = ($totals[$name] ?? 0) + $amount;
        }
        $mode = $row->getNativeMode();
        if ($row->getState() === ChatImportChannel::SEALED && $mode !== ChatImportNativeMode::Refuse->value) {
            $key          = $mode === ChatImportNativeMode::Merge->value ? 'channelsMerged' : 'channelsReplaced';
            $totals[$key] = ($totals[$key] ?? 0) + 1;
        }

        return $totals;
    }

    /**
     * The run with its channels and totals.
     */
    private function report(ChatImport $run): ChatImportReport
    {
        $views  = [];
        $totals = [];
        foreach ($this->runChannels->findByRun($run) as $row) {
            $views[] = $this->view($row, null);
            if ($row->getState() !== ChatImportChannel::DISCARDED) {
                $totals = $this->total($totals, $row);
            }
        }

        return new ChatImportReport($run->getUuid(), $run->getState(), $views, $totals);
    }
}
