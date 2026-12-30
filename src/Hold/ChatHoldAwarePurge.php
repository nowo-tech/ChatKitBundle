<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;

use function array_chunk;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function strlen;

use const ARRAY_FILTER_USE_BOTH;

/**
 * 2.51 (spec 028): what `nowo:chat:purge` runs when the host has a hold service ({@see ChatPurgeHolds::active()});
 * without one the command keeps its 2.50 statements.
 *
 * Every step walks its expired rows with a cursor over a total order, a page per unit of work, so a kept row is passed
 * over once per run: it never uses up a batch and never hides the rows behind it. Each unit locks the page's
 * conversations first (by id), reads its rows again under the locks, asks the host once, and deletes what is not kept.
 * A hold committed before the unit starts is honoured; one committed while it runs applies from the next unit on (a host
 * that reads on the same connection sees the unit's snapshot under REPEATABLE READ).
 *
 * Stateless.
 *
 * @internal {@see ChatPurgeCommand}
 */
final readonly class ChatHoldAwarePurge
{
    /** Rows per unit of work. */
    public const int PAGE = 500;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param TransactionRunnerInterface $transactions ChatKit's runner
     * @param ChatPurgeHolds $holds Asks the host
     * @param ChatConversationRepository $conversations Locks the conversation rows
     * @param ChatMessageRepository $messages Deletes the messages
     * @param ChatMessageHeldRepository $kept The kept texts
     * @param ChatHeldShelf $shelf Hides the expired rows a hold keeps
     * @param ChatUserReferences $refs The user columns of the message table
     * @param ChatAttachmentCleanup|null $attachments The files; null: attachments off
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TransactionRunnerInterface $transactions,
        private ChatPurgeHolds $holds,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatMessageHeldRepository $kept,
        private ChatHeldShelf $shelf,
        private ChatUserReferences $refs = new ChatUserReferences(),
        private ?ChatAttachmentCleanup $attachments = null,
    ) {
    }

    /**
     * Whether the host has a hold service.
     */
    public function active(): bool
    {
        return $this->holds->active();
    }

    /**
     * Whether anything a hold kept is still stored. Without a service the purge then deletes nothing, unless the host says
     * that its holds ended (`--without-holds`): release(), messages(), links() and readMarks() delete what was kept, and
     * leave the rest to the purge without holds.
     */
    public function traces(): bool
    {
        return $this->holds->traces();
    }

    /**
     * Clears the kept texts and files whose hold ended, but for those of hidden messages (messages() decides them).
     *
     * @param int $maxBatches The most units of work that clear something
     *
     * @return array{released: int, kept: int} Messages cleared, and messages still kept
     */
    public function release(DateTimeImmutable $now, int $maxBatches): array
    {
        $released = 0;
        $kept     = 0;
        $after    = 0;
        for ($batches = 0; $batches < $maxBatches;) {
            $page = $this->kept->messagesAfter($after, self::PAGE);
            if ($page === []) {
                break;
            }
            $after  = $page[array_key_last($page)];
            $places = $this->conversationsOf($page);
            $done   = $this->write(fn (): array => $this->releaseUnit($page, $places, $now));
            if ($done['cleared']) {
                ++$batches;
                $this->attachments?->afterCommit();
            }
            $released += $done['released'];
            $kept += $done['kept'];
        }

        return ['released' => $released, 'kept' => $kept];
    }

    /**
     * The retention purge: messages older than the cutoff, but for those of a held conversation or author, those with
     * something kept, and the root of a thread with a kept reply. The kept ones are hidden ({@see ChatHeldShelf}); first
     * the hidden ones whose hold ended go, whatever the retention is now.
     *
     * @param int $max The most messages deleted (a unit may go over it by its threads)
     *
     * @return array{deleted: int, kept: int} `kept` leaves out the messages release() counted
     */
    public function messages(DateTimeImmutable $cutoff, DateTimeImmutable $now, int $max): array
    {
        $deleted = 0;
        $kept    = 0;
        foreach ($this->active() ? [$this->hidden(...), $this->expired(...)] : [$this->hidden(...)] as $hidden => $next) {
            $after = null;
            while ($deleted < $max) {
                $page = $next($cutoff, $after);
                if ($page === []) {
                    break;
                }
                $after   = $page[array_key_last($page)];
                $ids     = array_map(static fn (array $row): int => $row['id'], $page);
                $replies = $this->repliesOf($ids);
                $places  = $this->shelf->places(array_values(array_unique([...array_map(static fn (array $row): int => $row['conversation'], $page), ...array_values($replies)])));
                $unit    = $this->write(fn (): array => $this->messagesUnit($ids, array_keys($replies), $places, $now, $hidden === 0));
                if ($unit['files']) {
                    $this->attachments?->afterCommit();
                }
                $deleted += $unit['deleted'];
                $kept += $unit['kept'];
            }
        }

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * Deletes the hidden conversations with nothing left in them: the last step of a run.
     */
    public function tidy(): void
    {
        for ($after = 0; ($page = $this->shelf->emptyAfter($after)) !== [];) {
            $after  = $page[array_key_last($page)];
            $places = $this->shelf->places($page);
            $this->write(function () use ($page, $places): void {
                $this->conversations->lockIds($places);
                $this->shelf->drop($page);
            });
        }
    }

    /**
     * Pinned links not changed since the cutoff, but for those of a held conversation, which are hidden.
     *
     * @return array{deleted: int, kept: int}
     */
    public function links(DateTimeImmutable $cutoff, DateTimeImmutable $now, int $max): array
    {
        return $this->rows(ChatConversationLink::class, 'IDENTITY(x.conversation)', '((x.updatedAt IS NULL AND x.createdAt < :cutoff) OR x.updatedAt < :cutoff)', $cutoff, $max, fn (array $kept) => $this->shelf->links($kept, $now));
    }

    /**
     * Read times older than the cutoff, but for those of a held conversation (who read a kept message, and when).
     *
     * @return array{deleted: int, kept: int}
     */
    public function readMarks(DateTimeImmutable $cutoff, DateTimeImmutable $now, int $max): array
    {
        return $this->rows(ChatReadMark::class, 'IDENTITY(p.conversation)', 'x.readAt < :cutoff', $cutoff, $max, fn (array $kept) => $this->shelf->readMarks($kept, $now), 'x.participant');
    }

    /**
     * @param list<int> $page Message ids with something kept
     * @param list<int> $places Their conversations, as read before the unit (its first statement is the lock)
     *
     * @return array{released: int, kept: int, cleared: bool} Messages with nothing kept any more, messages with something
     *                                                        left, and whether anything was cleared
     */
    private function releaseUnit(array $page, array $places, DateTimeImmutable $now): array
    {
        $this->conversations->lockIds($places);
        $this->messages->lockIds($page);
        $messages = array_filter($this->read($page), static fn (array $message): bool => !$message['hidden']);
        $rows     = $this->kept->rowsIn(array_keys($messages) === [] ? $page : array_keys($messages));
        $authors  = [];
        foreach ($rows['texts'] as $row) {
            // A message whose author column was emptied: the author its texts were kept with.
            $authors[$row['message']] ??= $row['author'];
        }
        $answers = [];
        $keeps   = function (int $conversation, string $author) use (&$answers): bool {
            $answer = $answers[$conversation . ':' . $author] ??= $this->holds->keepsDeleted($conversation, $author) ?? 'failed';

            return $answer !== false;
        };
        $ended = ['texts' => [], 'files' => []];
        $left  = [];
        foreach ($rows as $kind => $kept) {
            foreach ($kept as $row) {
                $message = $messages[$row['message']] ?? null;
                if ($message === null) {
                    continue;
                }
                $own = $message['author'] !== '' ? $message['author'] : $authors[$row['message']] ?? '';
                // Each row by the author it had (a restore may have given the message another one); a file also by its message's.
                $asked = $kind === 'texts' ? [$row['author'] !== '' ? $row['author'] : $own] : array_unique([$own, $row['author'] !== '' ? $row['author'] : $own]);
                $keep  = false;
                foreach ($asked as $author) {
                    $keep = $keeps($message['conversation'], $author) || $keep;
                }
                if ($keep) {
                    $left[$row['message']] = true;
                } else {
                    $ended[$kind][] = $row['id'];
                }
            }
        }
        if (in_array('failed', $answers, true)) {
            // One failed question keeps the whole page (and is asked once).
            return ['released' => 0, 'kept' => count($messages), 'cleared' => false];
        }
        $this->kept->deleteRows($ended['texts']);
        $this->attachments?->releaseFiles($ended['files'], $now);

        return ['released' => count($messages) - count($left), 'kept' => count($left), 'cleared' => $ended !== ['texts' => [], 'files' => []]];
    }

    /**
     * @param list<int> $candidates Expired (or hidden) message ids
     * @param list<int> $replyIds The replies of their threads, as read before the unit
     * @param list<int> $places What ChatHeldShelf::places() names for them, as read before the unit
     * @param bool $hidden Whether the candidates are hidden already
     *
     * @return array{deleted: int, kept: int, files: bool}
     */
    private function messagesUnit(array $candidates, array $replyIds, array $places, DateTimeImmutable $now, bool $hidden): array
    {
        $locked = $this->conversations->lockIds($places);
        $this->messages->lockIds([...$candidates, ...$replyIds]);
        // A folding legacy column may name a conversation of the host among the hidden ones: its messages are left alone.
        $expired = array_filter($this->read($candidates), static fn (array $row): bool => !$hidden || $row['hidden']);
        $replies = $this->read(array_keys($expired), true);
        $all     = $expired + $replies;
        if ($all === []) {
            return ['deleted' => 0, 'kept' => 0, 'files' => false];
        }
        $texts   = array_flip($this->kept->among(array_keys($all)));
        $held    = $this->holds->conversations(array_values(array_unique(array_map(static fn (array $row): int => $row['conversation'], $all))));
        $authors = $held === null ? null : $this->holds->authors(array_values(array_unique(array_map(static fn (array $row): string => $row['author'], $all))));
        // A message with something kept outside the hidden conversations is release()'s: it is counted there.
        $count = static fn (array $ids): int => count(array_filter($ids, static fn (int $id): bool => isset($expired[$id]) && ($hidden || !isset($texts[$id]))));
        if ($held === null || $authors === null) {
            // Fail closed: the whole batch stays as it is.
            return ['deleted' => 0, 'kept' => $count(array_keys($expired)), 'files' => false];
        }
        $asked = $hidden ? $this->stillKept(array_keys($texts), $all) : $texts;
        $keep  = array_filter($all, static fn (array $row, int $id): bool => in_array($row['conversation'], $held, true)
            || in_array($row['author'], $authors, true) || isset($asked[$id])
            // Moved to another conversation since the page was read (its lock is not held): the next run asks.
            || !in_array($row['conversation'], $locked, true), ARRAY_FILTER_USE_BOTH);
        foreach ($keep as $row) {
            // A root stays with its text while one of its replies stays.
            if ($row['root'] !== null && isset($expired[$row['root']])) {
                $keep[$row['root']] = $expired[$row['root']];
            }
        }
        // An expired root takes its whole thread with it, kept or not: its replies are deleted, or hidden with it.
        $gone    = array_keys(array_diff_key($all, $keep));
        $ordered = [...array_filter($gone, static fn (int $id): bool => $all[$id]['root'] !== null), ...array_filter($gone, static fn (int $id): bool => $all[$id]['root'] === null)];
        $files   = false;
        $deleted = 0;
        foreach (array_chunk($ordered, self::PAGE) as $chunk) {
            $files = $this->attachments?->forMessages($chunk, $now) === true || $files;
            $this->kept->deleteFor($chunk);
            $deleted += $this->messages->deleteRows($chunk);
        }
        $hide  = array_map(static fn (array $row): int => $row['conversation'], array_filter($keep, static fn (array $row): bool => !$row['hidden'] && in_array($row['conversation'], $locked, true)));
        $files = $this->shelf->messages($hide, $now) || $files;
        // A root that lost replies counts the ones left beside it.
        $lost  = array_flip($gone);
        $roots = array_filter(array_map(static fn (int $id): ?int => $all[$id]['root'], [...$gone, ...array_keys($hide)]), static fn (?int $root): bool => $root !== null && !isset($lost[$root]));
        $this->messages->recountReplies(array_values(array_unique($roots)));

        return ['deleted' => $deleted, 'kept' => $count(array_keys($keep)), 'files' => $files];
    }

    /**
     * Of these hidden messages with something kept, those whose texts or files the host still keeps (a failed question
     * keeps them).
     *
     * @param list<int> $ids
     * @param array<int, array{conversation: int, root: int|null, author: string, hidden: bool}> $messages
     *
     * @return array<int, true>
     */
    private function stillKept(array $ids, array $messages): array
    {
        $kept    = [];
        $answers = [];
        foreach ($ids === [] ? [] : array_merge(...array_values($this->kept->rowsIn($ids))) as $row) {
            $message = $messages[$row['message']];
            foreach (array_unique([$message['author'], $row['author']]) as $author) {
                if ($answers[$message['conversation'] . ':' . $author] ??= $this->holds->keepsDeleted($message['conversation'], $author) !== false) {
                    $kept[$row['message']] = true;
                }
            }
        }

        return $kept;
    }

    /**
     * The next page of hidden messages, by id.
     *
     * @param array{id: int, conversation: int, at: string}|null $after The last row of the previous page
     *
     * @return list<array{id: int, conversation: int, at: string}>
     */
    private function hidden(DateTimeImmutable $cutoff, ?array $after): array
    {
        return array_values(array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'conversation' => (int) $row['conversation'], 'at' => ''], $this->entityManager->createQueryBuilder()
            ->select('m.id', 'IDENTITY(m.conversation) AS conversation')->from(ChatMessage::class, 'm')
            ->where('IDENTITY(m.conversation) IN (' . ChatHeldShelf::DQL . ') AND m.id > :after')->setParameter('shelves', ChatHeldShelf::LIKE)->setParameter('after', $after['id'] ?? 0)
            ->orderBy('m.id', 'ASC')->setMaxResults(self::PAGE)->getQuery()->getArrayResult()));
    }

    /**
     * The next page of expired messages that are not hidden yet, in `(created_at, id)` order. The cursor carries the column's own text, so a
     * column with fractions of a second never repeats a page.
     *
     * @param array{id: int, conversation: int, at: string}|null $after The last row of the previous page
     *
     * @return list<array{id: int, conversation: int, at: string}>
     */
    private function expired(DateTimeImmutable $cutoff, ?array $after): array
    {
        $metadata   = $this->entityManager->getClassMetadata(ChatMessage::class);
        $connection = $this->entityManager->getConnection();
        $at         = 'm.' . $metadata->getColumnName('createdAt');
        $qb         = $connection->createQueryBuilder()
            ->select('m.id', 'm.' . $metadata->getSingleAssociationJoinColumnName('conversation') . ' AS conversation', $at . ' AS at')
            ->from($metadata->getTableName(), 'm')
            ->where($at . ' < :cutoff')->setParameter('cutoff', $cutoff, Types::DATETIME_IMMUTABLE)
            ->andWhere('m.' . $metadata->getSingleAssociationJoinColumnName('conversation') . ' NOT IN (SELECT shelf.id FROM ' . $this->entityManager->getClassMetadata(ChatConversation::class)->getTableName() . ' shelf WHERE shelf.channel_key LIKE :shelves AND ' . $connection->getDatabasePlatform()->getSubstringExpression('shelf.channel_key', '1', (string) strlen(ChatChannelKey::SHELF)) . ' = :prefix)')
            ->setParameter('prefix', ChatChannelKey::SHELF)
            ->setParameter('shelves', ChatHeldShelf::LIKE)
            ->orderBy($at, 'ASC')->addOrderBy('m.id', 'ASC')->setMaxResults(self::PAGE);
        if ($after !== null) {
            $qb->andWhere($at . ' >= :at AND (' . $at . ' > :at OR m.id > :id)')->setParameter('at', $after['at'])->setParameter('id', $after['id'], ParameterType::INTEGER);
        }

        return array_values(array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'conversation' => (int) $row['conversation'], 'at' => (string) $row['at']], $qb->executeQuery()->fetchAllAssociative()));
    }

    /**
     * These messages, or the replies of their threads, as they are now.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{conversation: int, root: int|null, author: string, hidden: bool}>
     */
    private function read(array $ids, bool $replies = false): array
    {
        $rows = [];
        foreach ($this->entityManager->createQueryBuilder()
            ->select('m.id', 'IDENTITY(m.conversation) AS conversation', 'IDENTITY(m.threadRoot) AS root', $this->refs->identity('m', 'author') . ' AS author', 'c.channelKey AS place')
            ->from(ChatMessage::class, 'm')->innerJoin('m.conversation', 'c')->where(($replies ? 'IDENTITY(m.threadRoot)' : 'm.id') . ' IN (:ids)')->setParameter('ids', $ids)
            ->orderBy('m.id', 'ASC')->getQuery()->getArrayResult() as $row) {
            $rows[(int) $row['id']] = [
                'conversation' => (int) $row['conversation'],
                'root'         => $row['root'] === null ? null : (int) $row['root'],
                'author'       => (string) $row['author'],
                'hidden'       => ChatChannelKey::isShelf((string) $row['place']),
            ];
        }

        return $rows;
    }

    /**
     * The conversations of these messages.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function conversationsOf(array $ids): array
    {
        return array_values(array_map(intval(...), $this->entityManager->createQueryBuilder()->select('DISTINCT IDENTITY(m.conversation)')
            ->from(ChatMessage::class, 'm')->where('m.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getSingleColumnResult()));
    }

    /**
     * The replies of the threads of these messages.
     *
     * @param list<int> $ids
     *
     * @return array<int, int> message id => conversation id
     */
    private function repliesOf(array $ids): array
    {
        return array_map(static fn (array $row): int => $row['conversation'], $this->read($ids, true));
    }

    /**
     * Walks the expired rows of a table that hang on a conversation, by id, deletes those not of a held one and hides the
     * others; then the hidden ones, and deletes those whose hold ended.
     *
     * @param class-string $class
     * @param string $conversation The DQL path of the conversation id
     * @param string $expired The DQL condition (`:cutoff`)
     * @param Closure(array<int, int>): void $hide Hides rows (row id => conversation id)
     * @param string|null $through The relation the path goes through, joined as `p`
     *
     * @return array{deleted: int, kept: int}
     */
    private function rows(string $class, string $conversation, string $expired, DateTimeImmutable $cutoff, int $max, Closure $hide, ?string $through = null): array
    {
        $deleted = 0;
        $kept    = 0;
        $hidden  = ['x.id > 0', ' IN (', []];
        foreach ($this->active() ? [[$expired, ' NOT IN (', ['cutoff' => $cutoff]], $hidden] : [$hidden] as [$condition, $in, $parameters]) {
            $after = 0;
            while ($deleted < $max) {
                $qb = $this->entityManager->createQueryBuilder()->select('x.id', $conversation . ' AS conversation')->from($class, 'x')
                    ->where($condition . ' AND x.id > :after AND ' . $conversation . $in . ChatHeldShelf::DQL . ')')->setParameter('after', $after)->setParameter('shelves', ChatHeldShelf::LIKE)
                    ->orderBy('x.id', 'ASC')->setMaxResults(self::PAGE);
                foreach ($parameters as $name => $value) {
                    $qb->setParameter($name, $value);
                }
                if ($through !== null) {
                    $qb->innerJoin($through, 'p');
                }
                /** @var array<int, int> $page row id => conversation id */
                $page = [];
                foreach ($qb->getQuery()->getArrayResult() as $row) {
                    $page[(int) $row['id']] = (int) $row['conversation'];
                }
                if ($page === []) {
                    break;
                }
                $after  = array_key_last($page);
                $places = $this->shelf->places(array_values(array_unique($page)));
                $gone   = $this->write(function () use ($class, $page, $places, $condition, $parameters, $hide): int {
                    $this->conversations->lockIds($places);
                    $held = $this->holds->conversations(array_values(array_unique($page)));
                    if ($held === null) {
                        return 0;
                    }
                    // Read again: a link changed since the page was read is not expired any more.
                    $still = $this->entityManager->createQueryBuilder()->select('x.id')->from($class, 'x')->where('x.id IN (:ids) AND ' . $condition)->setParameter('ids', array_keys($page));
                    foreach ($parameters as $name => $value) {
                        $still->setParameter($name, $value);
                    }
                    $rows = array_intersect_key($page, array_flip(array_map(intval(...), $still->getQuery()->getSingleColumnResult())));
                    if ($parameters === []) {
                        // Only of conversations that really are hidden (see messagesUnit()).
                        $shelves = $this->conversations->shelvesAmong(array_values(array_unique($rows)));
                        $rows    = array_filter($rows, static fn (int $place): bool => in_array($place, $shelves, true));
                    } else {
                        $hide(array_filter($rows, static fn (int $place): bool => in_array($place, $held, true)));
                    }
                    $ids = array_keys(array_filter($rows, static fn (int $place): bool => !in_array($place, $held, true)));

                    return $ids === [] ? 0 : (int) $this->entityManager->createQueryBuilder()->delete($class, 'x')->where('x.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
                });
                $deleted += $gone;
                $kept += count($page) - $gone;
            }
        }
        ChatKitManagedRows::forgetGone($this->entityManager, [$class]);

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * @template T
     *
     * @param Closure(): T $unit
     *
     * @return T
     */
    private function write(Closure $unit): mixed
    {
        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, $unit);
    }
}
