<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Avatar\ChatAvatars;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Doctrine\UnresolvedChatUser;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Event\ChatConversationMarkedUnreadEvent;
use Nowo\ChatKitBundle\Event\ChatMessageSavedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageUnsavedEvent;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatReadMarkRepository;
use Nowo\ChatKitBundle\Repository\ChatSavedMessageRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;

use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function usort;

use const DATE_ATOM;

/**
 * 1.35 (Beacon, owner decision D-20261118-02): the server side of the richer message menu — save for later (and the
 * Saved list), mark unread from here, and message info. Access (the conversation is visible to the user) is the
 * caller's job; every write is one unit of work through ChatKit's runner (REQ-RUNTIME-003), side effects (realtime,
 * events) follow the commit.
 *
 * Stateless: configuration and services only (safe in worker mode without a kernel reset).
 */
final readonly class ChatMessageActions
{
    /** Saved rows per page of the Saved list. */
    public const int SAVED_PAGE = 30;

    private TransactionRunnerInterface $transactions;

    /**
     * @param array{enabled?: bool, max_per_user?: int, dock_entry?: bool} $save `message_menu.save`
     * @param bool $markUnread `message_menu.mark_unread`
     * @param TransactionRunnerInterface|null $transactions ChatKit's runner; null uses the default one
     * @param ChatKitConfigProviderInterface|null $runtimeSettings 2.15: `save.max_per_user` asked on every save; null keeps $save
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatSavedMessageRepository $saved,
        private ChatParticipantRepository $participants,
        private ChatMessageRepository $messages,
        private ChatConversationRepository $conversations,
        private ChatReadMarkRepository $marks,
        private ChatReadTimes $readTimes,
        private ChatRecipients $recipients,
        private ChatAccess $access,
        private ChatNotifier $notifier,
        private ?ChatAvatars $avatars = null,
        private ClockInterface $clock = new Clock(),
        private ?EventDispatcherInterface $events = null,
        private array $save = [],
        private bool $markUnread = true,
        ?TransactionRunnerInterface $transactions = null,
        private ?ChatKitConfigProviderInterface $runtimeSettings = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * Whether "Save for later" is offered.
     */
    public function saveEnabled(): bool
    {
        return ($this->save['enabled'] ?? false) === true;
    }

    /**
     * Whether "Mark unread from here" is offered.
     */
    public function markUnreadEnabled(): bool
    {
        return $this->markUnread;
    }

    /**
     * Whether message info is offered.
     */
    public function infoEnabled(): bool
    {
        return $this->readTimes->infoEnabled();
    }

    /**
     * Saves or unsaves a message for the user. Idempotent: saving a saved message (or unsaving one that is not) changes
     * nothing and answers the same state.
     *
     * @param ChatUserInterface $user The user (who may read the conversation)
     * @param ChatMessage $message The message
     * @param bool $saved True to save, false to unsave
     * @param (Closure(): bool)|null $before 2.32: an `Idempotency-Key`'s claim, first statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(list<ChatMessage>): void)|null $after 2.32: the key's completion, last statement of the unit
     *
     * @throws InvalidArgumentException `not_savable` for lines, bot messages and tombstones; `too_many_saved` over `max_per_user`
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return bool Whether the message is saved now
     */
    public function markSaved(ChatUserInterface $user, ChatMessage $message, bool $saved, ?Closure $before = null, ?Closure $after = null): bool
    {
        $existing = $this->saved->findOneFor($message, $user);
        // 2.32: with a key the unit always runs, so the key is claimed (a retry after another device's change replays).
        $keyed = $before instanceof Closure || $after instanceof Closure;
        if ($saved) {
            if ($existing instanceof ChatSavedMessage && !$keyed) {
                return true;
            }
            if (!$message->isPinnable()) {
                throw new InvalidArgumentException('not_savable');
            }
            $max = $this->runtimeSettings?->current()->limit(ChatKitSettings::SAVE_MAX_PER_USER) ?? $this->save['max_per_user'] ?? 500;
            // A soft cap: two saves racing at the limit may both pass (no data is lost; docs/CONCURRENCY.md).
            if (!$existing instanceof ChatSavedMessage && $max > 0 && $this->saved->countFor($user) >= $max) {
                throw new InvalidArgumentException('too_many_saved');
            }
            if (!$existing instanceof ChatSavedMessage) {
                $this->saved->assertInsertable($user);
            }
        } elseif (!$existing instanceof ChatSavedMessage && !$keyed) {
            return false;
        }
        $now     = $this->clock->now();
        $changed = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($user, $message, $saved, $now, $before, $after): bool {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            // 2.38.1: the conversation's row first (one lock order, as every unit that writes its rows): two saves of one
            // message queue here. Without it, on MySQL / MariaDB both duplicate checks of the unique (user, message) key
            // took shared locks on the rows earlier unsaves left (not purged yet) and both inserts then waited for the
            // other's: a deadlock, answered 409 instead of saved.
            $this->conversations->lockActivity($message->getConversation());
            // 2.38.1 (audit ZPD-I1): the saved row is read again under the lock (every save and unsave of the conversation
            // holds it), so a save or unsave another device committed while this one waited is seen: the person ends with
            // what this request asked for.
            $current = $this->saved->findOneFor($message, $user);
            if ($saved) {
                if (!$current instanceof ChatSavedMessage) {
                    // A look-alike row the read under the lock found refuses the insert (REQ-SEC-006).
                    $this->saved->assertInsertable($user);
                }
                // The savepoint insert on the unique (user, message) key stays: never two rows.
                $changed = !$current instanceof ChatSavedMessage && $this->saved->claim(ChatKitWrites::attach($this->entityManager, $message), $user, $now);
            } else {
                // An unsave racing another one deletes nothing the second time.
                $changed = $current instanceof ChatSavedMessage && $this->saved->delete($current);
            }
            if ($after instanceof Closure) {
                $after([$message]);
            }

            return $changed;
        });
        if ($changed) {
            $this->notifier->saved($user, $message, $saved);
            $this->events?->dispatch($saved ? new ChatMessageSavedEvent($message, $user) : new ChatMessageUnsavedEvent($message, $user));
        }

        return $saved;
    }

    /**
     * A page of the user's Saved list, newest save first: only messages the user may still read, never deleted ones
     * (rows of a conversation the user lost access to are hidden, not removed: they come back with the access).
     *
     * @param ChatUserInterface $user The user
     * @param int|null $before Saved row id of the previous page's last entry; null for the first page
     * @param (Closure(ChatConversation): bool)|null $visible 2.32: which conversations are shown (the client API: the
     *                                                        token's person in the request's context); null: ChatAccess::canView()
     *
     * @return array{rows: list<ChatSavedMessage>, next: int|null} The rows and the cursor of the next page (null: no more)
     */
    public function savedPage(ChatUserInterface $user, ?int $before, ?Closure $visible = null): array
    {
        $rows   = [];
        $cursor = $before;
        $shown  = [];
        // Hidden rows do not shorten a page: read on (bounded) until a page is full or the list ends.
        for ($round = 0; $round < 10 && count($rows) <= self::SAVED_PAGE; ++$round) {
            $batch = $this->saved->page($user, $cursor, self::SAVED_PAGE + 1);
            foreach ($batch as $row) {
                $conversation = $row->getMessage()->getConversation();
                $key          = (string) $conversation->getId();
                $shown[$key] ??= $visible instanceof Closure ? $visible($conversation) : $this->access->canView($conversation, $user);
                if ($shown[$key] && !$row->getMessage()->isDeleted()) {
                    $rows[] = $row;
                }
            }
            if (count($batch) <= self::SAVED_PAGE) {
                $cursor = null;

                break;
            }
            $cursor = (int) $batch[count($batch) - 1]->getId();
        }
        if (count($rows) > self::SAVED_PAGE) {
            $rows = array_slice($rows, 0, self::SAVED_PAGE);

            return ['rows' => $rows, 'next' => (int) $rows[self::SAVED_PAGE - 1]->getId()];
        }

        // Audit TK-6: the scan stopped before the end of the list (a run of hidden rows): its cursor goes on, even
        // with nothing to show on this page.
        return ['rows' => $rows, 'next' => $cursor];
    }

    /**
     * Which messages of a page the user saved (one query).
     *
     * @param ChatUserInterface $user The user
     * @param list<ChatMessage> $messages The page
     *
     * @return list<string> Uuids of the saved ones
     */
    public function savedUuids(ChatUserInterface $user, array $messages): array
    {
        if (!$this->saveEnabled() || $messages === []) {
            return [];
        }
        $byId = [];
        foreach ($messages as $message) {
            $byId[(int) $message->getId()] = $message->getUuid();
        }

        return array_values(array_map(static fn (int $id): string => $byId[$id], $this->saved->savedAmong($user, array_keys($byId))));
    }

    /**
     * "Mark unread from here": moves the user's read marker to just before the message, so the unread badge comes back.
     * The receipt other people see does not move. Nothing happens when the marker is already before the message.
     *
     * @param ChatUserInterface $user The user (who may read the conversation)
     * @param ChatMessage $message The first message to show as unread
     *
     * @throws InvalidArgumentException 2.45 (C7): `history_not_markable` on imported history (never unread)
     *
     * @return int|null The read marker now (null: nothing read)
     */
    public function markUnreadFrom(ChatUserInterface $user, ChatMessage $message): ?int
    {
        if ($message->isHistory()) {
            throw new InvalidArgumentException('history_not_markable');
        }
        $conversation = $message->getConversation();
        $before       = $this->messages->findIdBefore($conversation, (int) $message->getId());
        $member       = $this->participants->findOneFor($conversation, $user) instanceof ChatParticipant;
        if (!$member) {
            $this->participants->assertInsertable($user);
        }
        $now                = $this->clock->now();
        [$moved, $readUpTo] = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($user, $conversation, $before, $member, $now): array {
            $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
            $this->conversations->lockActivity($conversation, $member);
            // Audit TK-7: the participant row is read again under an exclusive lock (a read racing in another tab).
            $participant = $this->participants->claim($conversation, $user, $now);
            $this->entityManager->refresh($participant, LockMode::PESSIMISTIC_WRITE);
            $moved = $participant->markUnreadFrom($before);

            return [$moved, $participant->getLastReadMessageId()];
        });
        if ($moved) {
            $this->notifier->unread($conversation, $user, $readUpTo);
            $this->events?->dispatch(new ChatConversationMarkedUnreadEvent($conversation, $user, $message->getUuid(), $readUpTo));
        }

        return $readUpTo;
    }

    /**
     * Whether the viewer may open the read info of a message: their own message, or any message for a moderator
     * (a support agent outside direct conversations); every message when `own_messages_only` is off.
     *
     * @param ChatUserInterface $viewer The viewer (who may read the conversation)
     * @param ChatMessage $message The message
     */
    public function mayReadInfo(ChatUserInterface $viewer, ChatMessage $message): bool
    {
        if ($message->isDeleted() || $message->getKind() !== ChatMessage::KIND_TEXT) {
            return false;
        }

        return !$this->readTimes->ownMessagesOnly() || $message->isAuthoredBy($viewer) || $this->isModerator($viewer, $message);
    }

    /**
     * Message info: who read the message (with the time, when both the viewer and the reader share read times) in
     * conversations up to `per_person_max_members` people, counts above it; and when it was last edited.
     *
     * @param ChatUserInterface $viewer The viewer ({@see self::mayReadInfo()} said yes)
     * @param ChatMessage $message The message
     *
     * @return array{mode: string, memberCount: int, readCount: int, readTimes: bool, readers: list<array{uuid: string, name: string, initials: string, avatarUrl: string|null, read: bool, readAt: string|null}>, editedAt: string|null}
     */
    public function info(ChatUserInterface $viewer, ChatMessage $message): array
    {
        $conversation = $message->getConversation();
        $author       = $message->getAuthor();
        $people       = array_values(array_filter(
            $this->recipients->of($conversation),
            static fn (ChatUserInterface $user): bool => !$user instanceof UnresolvedChatUser && !ChatUserReferences::same($user, $author),
        ));
        $receipts = [];
        foreach ($author instanceof ChatUserInterface ? $this->participants->findReaders($conversation, $author, 500) : [] as $participant) {
            $receipts[(string) ChatUserReferences::key($participant->getUser())] = $participant;
        }
        if ($conversation->isSupport() && !$this->access->isSupportAgent($viewer)) {
            // Audit TK-1: a requester sees the agents who took part in the ticket (a read receipt), never the roster.
            $people = array_values(array_filter(
                $people,
                fn (ChatUserInterface $user): bool => !$this->access->isSupportAgent($user) || isset($receipts[(string) ChatUserReferences::key($user)]),
            ));
        }
        $read      = static fn (ChatUserInterface $user): ?ChatParticipant => ($row = $receipts[(string) ChatUserReferences::key($user)] ?? null) instanceof ChatParticipant && (int) $row->getReceiptMessageId() >= (int) $message->getId() ? $row : null;
        $readCount = count(array_filter($people, static fn (ChatUserInterface $user): bool => $read($user) instanceof ChatParticipant));
        $base      = ['memberCount' => count($people), 'readCount' => $readCount, 'editedAt' => $message->getEditedAt()?->format(DATE_ATOM)];
        if (count($people) > $this->readTimes->perPersonMax()) {
            return ['mode' => 'counts', 'readTimes' => false, 'readers' => []] + $base;
        }
        // Reciprocal: a viewer who does not share read times sees nobody's.
        $times = $this->readTimes->timesEnabled() && $this->readTimes->shares($viewer);
        $at    = [];
        if ($times) {
            $sharing = array_filter(array_map($read, $people), fn (?ChatParticipant $row): bool => $row instanceof ChatParticipant && $this->readTimes->shares($row->getUser()));
            // Audit TK-2 / TK-4: never a time stored before the reader last turned sharing back on.
            $since = [];
            foreach ($sharing as $row) {
                $since[(int) $row->getId()] = $this->readTimes->sharedSince($row->getUser());
            }
            $at = $this->marks->readTimes(array_values(array_map(static fn (ChatParticipant $row): int => (int) $row->getId(), $sharing)), (int) $message->getId(), $since);
        }
        $this->avatars?->prime($people);
        $readers = array_map(function (ChatUserInterface $user) use ($read, $at): array {
            $row  = $read($user);
            $time = $row instanceof ChatParticipant ? ($at[(int) $row->getId()] ?? null) : null;

            return [
                'uuid'      => $user->getChatPublicId(),
                'name'      => $user->getChatDisplayName(),
                'initials'  => $user->getChatInitials(),
                'avatarUrl' => $this->avatars?->urlOf($user),
                'read'      => $row instanceof ChatParticipant,
                'readAt'    => $time instanceof DateTimeImmutable ? $time->format(DATE_ATOM) : null,
            ];
        }, $people);
        // Read first (most recent first), then the others by name.
        usort($readers, static fn (array $a, array $b): int => [$b['read'], $b['readAt'] ?? '', $a['name']] <=> [$a['read'], $a['readAt'] ?? '', $b['name']]);

        return ['mode' => 'people', 'readTimes' => $times, 'readers' => $readers] + $base;
    }

    private function isModerator(ChatUserInterface $viewer, ChatMessage $message): bool
    {
        return !$message->getConversation()->isDirect() && $this->access->isSupportAgent($viewer);
    }
}
