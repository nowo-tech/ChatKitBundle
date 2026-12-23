<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Closure;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\ChatKitBundle\Doctrine\ChatKitRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserLookAlikeException;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatIdempotencyConflict;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Symfony\Contracts\Service\ResetInterface;

use function array_slice;

/**
 * Loads per-user chat settings, falling back to unsaved defaults. `forUser()` is memoized per user id until
 * `reset()`, called at every request / command / message boundary by ChatRequestBoundaryListener (1.26.3) and on
 * `kernel.reset`, so a FrankenPHP worker with kernel reset false never carries it to the next request:
 * per-row checks such as the API's presence visibility read the table once per request, not once per row.
 *
 * @extends ServiceEntityRepository<ChatUserSettings>
 */
class ChatUserSettingsRepository extends ServiceEntityRepository implements ResetInterface
{
    /** @var array<int|string, ChatUserSettings> user key => settings loaded in this request */
    private array $memo = [];

    /**
     * Builds the repository for ChatUserSettings entities.
     *
     * @param ManagerRegistry $registry Doctrine manager registry
     */
    public function __construct(
        ManagerRegistry $registry,
        private readonly ChatUserReferences $refs = new ChatUserReferences(),
        private readonly ?TransactionRunnerInterface $transactions = null,
    ) {
        parent::__construct($registry, ChatUserSettings::class);
    }

    /**
     * Stored settings, or unsaved defaults (persisted only when the user changes something).
     *
     * @param ChatUserInterface $user The user
     *
     * @return ChatUserSettings The stored or default settings
     */
    public function forUser(ChatUserInterface $user): ChatUserSettings
    {
        $id = ChatUserReferences::key($user);
        if ($id === null) {
            return new ChatUserSettings($user);
        }

        $memo = $this->memo[$id] ?? null;
        // A stored row detached by EntityManager::clear() is read again (it would no longer be flushed).
        if ($memo instanceof ChatUserSettings && ($memo->getId() === null || $this->getEntityManager()->contains($memo))) {
            return $memo;
        }

        $found = $this->findOneBy($this->refs->criteria('user', $user));
        // REQ-SEC-006 item 2: the row of exactly this user (a folding collation may return a look-alike's row).
        if ($found instanceof ChatUserSettings && !ChatUserReferences::same($found->getUser(), $user)) {
            // 1.28: unsaved defaults and a warning, never an exception — this runs from ChatDockExtension::config()
            // on every page of the host and inside the GDPR erasure. save() is where the write is refused.
            $this->refs->reportLookAlike($this->userColumn(), $user);
            $found = null;
        }

        return $this->memo[$id] = $found ?? new ChatUserSettings($user);
    }

    /**
     * Forgets the settings memoized by `forUser()` (end of request / message).
     */
    public function reset(): void
    {
        $this->memo = [];
    }

    /**
     * Settings of several users in one query, defaults for the rest.
     *
     * @param list<ChatUserInterface> $users The users
     *
     * @return array<int|string, ChatUserSettings> user key (ChatUserReferences::key()) => settings
     */
    public function forUsers(array $users): array
    {
        $byId = [];
        foreach ($users as $user) {
            $byId[(string) ChatUserReferences::key($user)] = new ChatUserSettings($user);
        }
        if ($byId === []) {
            return [];
        }
        /** @var list<ChatUserSettings> $rows */
        $rows = $this->createQueryBuilder('s')
            ->where($this->refs->identity('s', 'user') . ' IN (:ids)')
            ->setParameter('ids', $this->refs->ids(array_map(strval(...), array_keys($byId))))
            ->getQuery()
            ->getResult();
        $returned = [];
        $foreign  = false;
        foreach ($rows as $settings) {
            $key        = (string) ChatUserReferences::key($settings->getUser());
            $returned[] = $key;
            // REQ-SEC-006 item 2: only rows of the asked users, byte for byte.
            if (isset($byId[$key]) && ChatUserReferences::same($byId[$key]->getUser(), $settings->getUser())) {
                $byId[$key] = $settings;

                continue;
            }
            $foreign = true;
        }
        $this->reportAskedLookAlikes($byId, $returned, $foreign);

        return $byId;
    }

    /**
     * Stores the settings (the first change of a user persists their defaults row).
     *
     * @param ChatUserSettings $settings The changed settings
     *
     * @throws ChatUserLookAlikeException 1.28, `string` mode: when a look-alike's row was read for this user in this table in this
     *                                    request
     */
    public function save(ChatUserSettings $settings): void
    {
        $manager = $this->getEntityManager();
        if ($settings->getId() === null) {
            // 1.28: the first save of a user whose look-alike this request already found would clash with that row's
            // unique user key inside the flush and close the entity manager.
            $this->refs->assertNoLookAlike($this->userColumn(), $settings->getUser());
        }
        // 1.30: one unit of work through the transaction runner (ChatKit's default one when the repository is built by hand).
        ChatKitWrites::runRecovering($this->transactions ?? new ChatKitTransactionRunner($manager), $manager, static function () use ($manager, $settings): void {
            $manager->persist($settings);
        });
    }

    /**
     * 2.26 (audit ZNM-L1): writes the person's sidebar state over the latest stored one, in one unit of work. The row
     * is read with a write lock (the latest committed row), and the folds sent are merged into its folds, so two tabs
     * keep each other's keys. A person without a row yet gets one with the defaults first, in its own short unit
     * before the locked one (2.34, audit ZOW-M1): a locking read of a missing key takes a gap lock on MySQL/MariaDB,
     * and two first writes that both inserted after it deadlocked. When another request wrote the row first, the
     * insert is refused quietly and that row is used — the entity manager is never closed and the caller never sees
     * the unique key. The unit itself only ever locks an existing row.
     *
     * @param ChatUserInterface $user The person
     * @param array<string, bool> $sent The folds sent (keys already checked against the person's sections)
     * @param string|null $mode The Recent / Unread choice sent, or null to keep the stored one
     * @param list<string> $known The person's foldable section keys now: 2.38 keeps a stored key outside them too (a
     *                            section not visible now), after them, so only such keys are dropped at the key limit
     * @param (Closure(): bool)|null $before 2.34: first statement of the unit (an `Idempotency-Key`'s claim); false aborts it
     *                                       (ChatIdempotencyConflict)
     * @param (Closure(): void)|null $after 2.34: last statement of the unit (the key's completion)
     *
     * @throws ChatUserLookAlikeException When the row found belongs to a look-alike of the person (REQ-SEC-006 item 2)
     * @throws ChatIdempotencyConflict When `$before` refused the unit
     *
     * @return ChatUserSettings The stored row
     */
    public function mergeSidebarState(ChatUserInterface $user, array $sent, ?string $mode, array $known, ?Closure $before = null, ?Closure $after = null): ChatUserSettings
    {
        $manager = $this->getEntityManager();
        $known   = array_flip($known);
        $apply   = static function (ChatUserSettings $settings) use ($sent, $mode, $known): ChatUserSettings {
            $stored = $settings->getSidebarState();
            $merged = $sent;
            // 2.38 (spec 023): the stored folds of sections the person does not see now (another context, a section the
            // host hides for a while) are kept, after the sections they see: only when the stored keys exceed
            // SIDEBAR_STATE_MAX_KEYS are the ones of hidden sections dropped first.
            $hidden = [];
            foreach ($stored['collapsed'] as $key => $folded) {
                if (isset($merged[$key])) {
                    continue;
                }
                if ($sent === [] || isset($known[$key])) {
                    $merged[$key] = $folded;
                } else {
                    $hidden[$key] = $folded;
                }
            }
            $merged += $hidden;
            // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
            $settings->setSidebarState(array_slice($merged, 0, ChatUserSettings::SIDEBAR_STATE_MAX_KEYS, true), $mode ?? $stored['mode']);

            return $settings;
        };

        $this->ensureRow($user);
        /** @var ChatUserSettings $row */
        $row = ChatKitWrites::runRecovering($this->transactions ?? new ChatKitTransactionRunner($manager), $manager, function () use ($user, $apply, $before, $after): ChatUserSettings {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            $row = $apply($this->existingRow($user));
            if ($after instanceof Closure) {
                $after();
            }

            return $row;
        });
        $this->remember($user, $row);

        return $row;
    }

    /**
     * 2.34 (client API, the person): runs `$work` in one unit of work on the person's settings row read with a write
     * lock (REQ-RUNTIME-003), so two devices changing the person's settings at once never lose either change, and other
     * writes of the person's own state (quick replies) are serialised by the same lock. A person without a row yet gets
     * one with the defaults first, in its own short unit before the locked one (audit ZOW-M1: a locking read of a
     * missing key takes a gap lock on MySQL/MariaDB, and two first writes that both inserted after it deadlocked); when
     * another request wrote it first, that row is used — the entity manager is never closed and the caller never sees
     * the unique key. Whatever `$work` changes on the row is flushed at the end of the unit; when it throws, or `$before`
     * refuses the unit, nothing of it is written (a defaults row written first stays: it reads as the defaults).
     *
     * @template T
     *
     * @param ChatUserInterface $user The person
     * @param Closure(ChatUserSettings): T $work The change, on the locked row
     * @param (Closure(): bool)|null $before First statement of the unit (an `Idempotency-Key`'s claim); false aborts it
     *                                       (ChatIdempotencyConflict)
     *
     * @throws ChatUserLookAlikeException When the row found belongs to a look-alike of the person (REQ-SEC-006 item 2)
     * @throws ChatIdempotencyConflict When `$before` refused the unit
     *
     * @return T What `$work` returned
     */
    public function locked(ChatUserInterface $user, Closure $work, ?Closure $before = null): mixed
    {
        $manager = $this->getEntityManager();
        $row     = null;
        $this->ensureRow($user);
        $result = ChatKitWrites::runRecovering($this->transactions ?? new ChatKitTransactionRunner($manager), $manager, function () use ($user, $work, $before, &$row): mixed {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            $row = $this->existingRow($user);

            return $work($row);
        });
        if ($row instanceof ChatUserSettings) {
            $this->remember($user, $row);
        }

        return $result;
    }

    /**
     * 2.34 (audit ZOW-M1): the person's row with the defaults, written when missing in its own short unit, BEFORE the
     * unit that locks it — never a locking read of a missing key followed by an insert in one transaction (the gap
     * locks of two such units deadlock on MySQL/MariaDB). The insert is a savepoint insert: when another request wrote
     * the row first, its unique key refuses this one quietly. A look-alike's row is left to the locked read, which
     * reports it and refuses the write.
     *
     * @throws ChatUserLookAlikeException When this request already found a look-alike's row for the person
     */
    private function ensureRow(ChatUserInterface $user): void
    {
        // A plain read (no lock): a row of the person, or of a look-alike in a folding column, is left to the unit.
        if ($this->count($this->refs->criteria('user', $user)) > 0) {
            return;
        }
        $manager = $this->getEntityManager();
        $this->refs->assertNoLookAlike($this->userColumn(), $user);
        ChatKitWrites::runRecovering($this->transactions ?? new ChatKitTransactionRunner($manager), $manager, function () use ($user): void {
            // A refused insert (the unique key) means another request wrote the row first: that row is used.
            $this->insertRow(new ChatUserSettings($user));
        });
    }

    /**
     * The person's row, locked, inside the unit (written by ensureRow() before it).
     *
     * @throws ChatUserLookAlikeException When the row found belongs to a look-alike of the person (REQ-SEC-006 item 2)
     */
    private function existingRow(ChatUserInterface $user): ChatUserSettings
    {
        $row = $this->lockedRow($user);
        if ($row instanceof ChatUserSettings) {
            return $row;
        }
        $this->refs->assertNoLookAlike($this->userColumn(), $user);

        throw new LogicException('The settings row was written but cannot be read.'); // @codeCoverageIgnore
    }

    /** The row now stored for the person, for forUser() in the rest of the request. */
    private function remember(ChatUserInterface $user, ChatUserSettings $row): void
    {
        $id = ChatUserReferences::key($user);
        if ($id !== null) {
            // @igor-ignore - the per-request memo of this repository, cleared by reset() (ResetInterface).
            $this->memo[$id] = $row;
        }
    }

    /**
     * The savepoint insert of a person's first row (ChatKitRows::insert()).
     *
     * @param ChatUserSettings $settings The new row (not persisted)
     *
     * @return UniqueConstraintViolationException|null What refused the row (another request wrote it first)
     */
    protected function insertRow(ChatUserSettings $settings): ?UniqueConstraintViolationException
    {
        return ChatKitRows::insert($this->getEntityManager(), $settings);
    }

    /**
     * The person's row, read again with a write lock (refreshing a managed one). A look-alike's row (a folding column)
     * is reported and not returned: the insert that follows is then refused before it clashes.
     */
    private function lockedRow(ChatUserInterface $user): ?ChatUserSettings
    {
        $row = $this->getEntityManager()->getUnitOfWork()->getEntityPersister(ChatUserSettings::class)
            ->load($this->refs->criteria('user', $user), null, null, [Query::HINT_REFRESH => true], LockMode::PESSIMISTIC_WRITE, 1);
        if ($row instanceof ChatUserSettings && !ChatUserReferences::same($row->getUser(), $user)) {
            $this->refs->reportLookAlike($this->userColumn(), $user);

            return null;
        }

        return $row instanceof ChatUserSettings ? $row : null;
    }

    /**
     * 1.28 (audit PV-L1): an asked user left without a row of their own while the query returned a row whose key may
     * fold onto theirs (`bob`'s row for `Bob`, whether or not `bob` was asked too) — the column folds. The list path
     * says so like the single-row path and keeps the defaults; what it flags is that ASKED user (whose first save would
     * clash with the row), never the row's owner. When a row belongs to none of the asked users but no key folds onto
     * it by that test (a collation that folds further), every asked user left without a row is flagged, which only
     * refuses their first save of settings in this request.
     *
     * @param array<int|string, ChatUserSettings> $byId Asked user key => their settings (a row, or unsaved defaults)
     * @param list<string> $returned Keys of the rows the query returned
     * @param bool $foreign Whether one of those rows belongs to none of the asked users
     */
    private function reportAskedLookAlikes(array $byId, array $returned, bool $foreign): void
    {
        $unmatched = array_filter($byId, static fn (ChatUserSettings $settings): bool => $settings->getId() === null);
        $asked     = array_filter($unmatched, static function (ChatUserSettings $settings) use ($returned): bool {
            foreach ($returned as $key) {
                if (ChatUserReferences::mayFold($key, (string) ChatUserReferences::key($settings->getUser()))) {
                    return true;
                }
            }

            return false;
        });
        foreach ($asked === [] && $foreign ? $unmatched : $asked as $settings) {
            $this->refs->reportLookAlike($this->userColumn(), $settings->getUser());
        }
    }

    /**
     * `table.column` of the user column of this entity, for the look-alike warning (1.28).
     */
    private function userColumn(): string
    {
        $metadata = $this->getClassMetadata();

        return $metadata->getTableName() . '.' . ($this->refs->isIdMode() ? $metadata->getColumnName('userRef') : 'user_id');
    }
}
