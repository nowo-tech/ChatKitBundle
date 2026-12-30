<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Closure;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatKitRowLock;
use Nowo\ChatKitBundle\Doctrine\ChatKitSavepoint;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;
use Nowo\ChatKitBundle\Entity\ChatMessageRevision;
use Nowo\ChatKitBundle\Entity\ChatMessageUnfurl;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Entity\ChatThreadRead;
use Nowo\ChatKitBundle\Enum\ConversationKind;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

use function array_reverse;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function ksort;
use function max;
use function strtr;
use function usort;

/**
 * Queries for messages: cursor pages, latest message per conversation, unread counts and the retention purge.
 *
 * @extends ServiceEntityRepository<ChatMessage>
 */
class ChatMessageRepository extends ServiceEntityRepository
{
    /**
     * Builds the repository for ChatMessage entities.
     *
     * @param ManagerRegistry $registry Doctrine manager registry
     */
    public function __construct(
        ManagerRegistry $registry,
        private readonly ChatUserReferences $refs = new ChatUserReferences(),
    ) {
        parent::__construct($registry, ChatMessage::class);
    }

    /**
     * 2.11: a message by its public uuid, in any conversation; null unless the stored uuid is exactly this one (a
     * folding collation may match a look-alike).
     *
     * @param string $uuid Public message id
     *
     * @return ChatMessage|null The message
     */
    public function findOneByUuid(string $uuid): ?ChatMessage
    {
        $message = $this->findOneBy(['uuid' => $uuid]);

        return $message instanceof ChatMessage && $message->getUuid() === $uuid && !$message->getConversation()->isShelf() ? $message : null;
    }

    /**
     * 2.51: locks these messages until the end of the caller's unit of work, in id order. The order of every unit that
     * locks both: the conversations first, then their messages.
     *
     * @param list<int> $ids Row ids
     *
     * @return list<int> The ids whose row exists (and is now locked)
     */
    public function lockIds(array $ids): array
    {
        return $ids === [] ? [] : ChatKitRowLock::ids($this->getEntityManager()->getConnection(), $this->getClassMetadata()->getTableName(), $ids);
    }

    /**
     * Finds a message by its public uuid within the given conversation.
     *
     * @param ChatConversation $conversation The conversation the message must belong to
     * @param string $uuid Public message id
     *
     * @return ChatMessage|null The message, or null when not in that conversation
     */
    public function findOneInConversation(ChatConversation $conversation, string $uuid): ?ChatMessage
    {
        return $this->findOneBy(['conversation' => $conversation, 'uuid' => $uuid]);
    }

    /**
     * 2.8 (spec 260): the newest messages of a conversation whose body holds the token tail `](type:id)` of a card,
     * thread replies included and deleted messages left out, searched from the oldest of the newest `$window` top-level
     * messages on (the replies posted since then, also to older roots, included). Two queries on the conversation's
     * index (audit ZCW-L1: the window's floor filters `threadRoot IS NULL`, so MySQL / MariaDB walk the index order
     * instead of sorting the whole conversation), then the page. The rows are refreshed from the database
     * (`HINT_REFRESH`: a worker's manager may hold an older copy; unflushed ChatKit changes to those messages are
     * discarded, audit ZCW-I3). The LIKE is a pre-filter only: the caller checks the exact token (outside code).
     *
     * @param ChatConversation $conversation The conversation
     * @param string $type The card type (KEY_PATTERN)
     * @param string $id The card id (ID_PATTERN)
     * @param int $window Newest top-level messages that set the floor (at least 1)
     * @param int $limit Candidate messages returned at most
     *
     * @return list<ChatMessage> Newest first
     */
    public function findCardHolders(ChatConversation $conversation, string $type, string $id, int $window, int $limit): array
    {
        /** @var list<int|string> $floor */
        $floor = $this->createQueryBuilder('m')
            ->select('m.id')
            ->where('m.conversation = :conversation AND m.threadRoot IS NULL')
            ->setParameter('conversation', $conversation)
            ->orderBy('m.id', 'DESC')
            ->setFirstResult($window - 1)
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult();
        $qb = $this->createQueryBuilder('m');
        $this->refs->join($qb, 'm.author', 'a');
        /** @var list<ChatMessage> $rows */
        $rows = $qb->where('m.conversation = :conversation AND m.id >= :floor AND m.deletedAt IS NULL')
            ->andWhere("m.body LIKE :token ESCAPE '!'")
            ->setParameter('conversation', $conversation)
            ->setParameter('floor', (int) ($floor[0] ?? 0))
            ->setParameter('token', '%' . strtr('](' . $type . ':' . $id . ')', ['!' => '!!', '%' => '!%', '_' => '!_']) . '%')
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $rows;
    }

    /**
     * Cursor page: the `limit` messages older than `beforeId` (newest page when null), returned
     * oldest first for rendering. `afterId` instead returns what arrived after it (reconnect catch-up).
     *
     * 2.45 (D1, C1): the timeline is in `(sort_key, id)` order: `beforeId` resolves to its pair and the older page is the
     * keyset below that pair, so no row is skipped or repeated around imported history; `afterId` is arrival (a newer id)
     * and never returns a history row (they come with the `chat.history_reloaded` hint instead).
     *
     * @param ChatConversation $conversation The conversation
     * @param int $limit Page size
     * @param int|null $beforeId Return messages older than this one (in timeline order); null for the newest page
     * @param int|null $afterId Return messages that arrived after this id instead (takes precedence)
     *
     * @return list<ChatMessage> The page, oldest first
     */
    public function findPage(ChatConversation $conversation, int $limit, ?int $beforeId = null, ?int $afterId = null): array
    {
        $anchor = $afterId === null && $beforeId !== null ? $this->sortKeyOf($conversation, $beforeId) : null;
        // 1.36: thread replies are not part of the main timeline; 2.42 (spec 027): broadcast replies are. Two
        // index-friendly branches (never an OR across the two columns), merged by position.
        $rows = [];
        foreach ([false, true] as $broadcast) {
            $qb = $this->createQueryBuilder('m');
            $this->refs->join($qb, 'm.author', 'a');
            $this->timelineBranch($qb, $broadcast)
                ->andWhere('m.conversation = :conversation')
                ->setParameter('conversation', $conversation)
                ->setMaxResults($limit);
            if ($afterId !== null) {
                $qb->andWhere('m.id > :after AND m.history = false')->setParameter('after', $afterId)->orderBy('m.id', 'ASC');
            } else {
                if ($beforeId !== null) {
                    self::below($qb, $anchor, $beforeId);
                }
                $qb->orderBy('m.sortKey', 'DESC')->addOrderBy('m.id', 'DESC');
            }
            /** @var list<ChatMessage> $branch */
            $branch = $qb->getQuery()->getResult();
            foreach ($branch as $message) {
                $rows[(int) $message->getId()] = $message;
            }
        }
        if ($afterId !== null) {
            ksort($rows);
            $rows = array_values($rows);

            // The oldest `limit` after the cursor (catch-up), in arrival order.
            return array_slice($rows, 0, $limit);
        }
        $rows = self::inTimelineOrder($rows);

        // The newest `limit` (older page), oldest first.
        return array_slice($rows, max(0, count($rows) - $limit));
    }

    /**
     * 2.45 (C1): the `sort_key` of a message of the conversation (the keyset anchor); null when it is not there.
     *
     * @param ChatConversation $conversation The conversation
     * @param int $messageId The anchor
     */
    public function sortKeyOf(ChatConversation $conversation, int $messageId): ?int
    {
        /** @var list<int|string> $found */
        $found = $this->createQueryBuilder('m')->select('m.sortKey')
            ->where('m.id = :id AND m.conversation = :conversation')
            ->setParameter('id', $messageId)
            ->setParameter('conversation', $conversation)
            ->getQuery()
            ->getSingleColumnResult();

        return $found === [] ? null : (int) $found[0];
    }

    /**
     * 2.45 (C1): the keyset bound "before the pair (sort key, id)" on alias `m`; an anchor that is gone falls back to the
     * id bound (best effort: a purged or moved anchor).
     */
    private static function below(QueryBuilder $qb, ?int $sortKey, int $id): void
    {
        if ($sortKey === null) {
            $qb->andWhere('m.id < :before')->setParameter('before', $id);

            return;
        }
        $qb->andWhere('(m.sortKey < :beforeKey OR (m.sortKey = :beforeKey AND m.id < :before))')
            ->setParameter('beforeKey', $sortKey)
            ->setParameter('before', $id);
    }

    /**
     * 2.45 (D1): messages in timeline order, `(sort_key, id)` ascending.
     *
     * @param array<ChatMessage> $rows
     *
     * @return list<ChatMessage>
     */
    public static function inTimelineOrder(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, static fn (ChatMessage $a, ChatMessage $b): int => [$a->getSortKey(), (int) $a->getId()] <=> [$b->getSortKey(), (int) $b->getId()]);

        return $rows;
    }

    /**
     * 2.42 (spec 027): one branch of the main timeline: top-level messages (`thread_root_id IS NULL`, the unread index's
     * prefix) or broadcast replies that are not deleted (`idx_nowo_chat_message_broadcast`). Every timeline query runs
     * both and merges them, so neither ever needs an OR across the two columns.
     *
     * @param QueryBuilder $qb A query on alias `m`
     * @param bool $broadcast The broadcast branch
     */
    private function timelineBranch(QueryBuilder $qb, bool $broadcast): QueryBuilder
    {
        if (!$broadcast) {
            return $qb->andWhere('m.threadRoot IS NULL');
        }

        // The root comes with the page (the context line never loads one root per row).
        return $qb->andWhere('m.threadBroadcast = true AND m.threadRoot IS NOT NULL AND m.deletedAt IS NULL')
            ->leftJoin('m.threadRoot', 'tr')->addSelect('tr');
    }

    /**
     * 1.35: id of the newest message of the conversation before a message ("Mark unread from here").
     *
     * 2.45 (FR-MG-006): "before" is the timeline order `(sort_key, id)`, and only native rows count (history rows are
     * never unread, C7 refuses the action on a history row; no imported row counts, whatever its import mode). Native rows are increasing in both id and sort key, so the
     * answer is an exact read cursor.
     *
     * @param ChatConversation $conversation The conversation
     * @param int $messageId The message
     *
     * @return int|null The id, or null when the message is the first one
     */
    public function findIdBefore(ChatConversation $conversation, int $messageId): ?int
    {
        $anchor = $this->sortKeyOf($conversation, $messageId);
        // 2.42 (spec 027): the larger of the two timeline branches (broadcast replies are timeline messages).
        $best = null;
        foreach (['m.threadRoot IS NULL', 'm.threadBroadcast = true AND m.threadRoot IS NOT NULL AND m.deletedAt IS NULL'] as $branch) {
            // Imported rows (any mode: their positions are their source times, not their id order) never count; a
            // native system line (the channel's own lines) does.
            $qb = $this->createQueryBuilder('m')->select('MAX(m.id)')
                ->where('m.conversation = :conversation AND m.history = false AND ' . $branch)
                ->andWhere('NOT EXISTS (SELECT ir.id FROM ' . ChatImportRef::class . ' ir WHERE ir.kind = :refKind AND ir.targetId = m.id)')
                ->setParameter('conversation', $conversation)
                ->setParameter('refKind', ChatImportRef::MESSAGE);
            self::below($qb, $anchor, $messageId);
            $id = $qb->getQuery()->getSingleScalarResult();
            if ($id !== null && ($best === null || (int) $id > $best)) {
                $best = (int) $id;
            }
        }

        return $best;
    }

    /**
     * Finds the newest message of the conversation.
     *
     * @param ChatConversation $conversation The conversation
     *
     * @return ChatMessage|null The newest message, or null when the conversation is empty
     */
    public function findLatest(ChatConversation $conversation): ?ChatMessage
    {
        // 1.36: of the main timeline (a thread reply is not the conversation's newest message); 2.42: a broadcast one is.
        // 2.45 (D4): never a history row (the list preview and the read cursor cap are about arrivals).
        $latest = $this->findOneBy(['conversation' => $conversation, 'threadRoot' => null, 'history' => false], ['id' => 'DESC']);
        /** @var list<ChatMessage> $broadcast */
        $broadcast = $this->createQueryBuilder('m')
            ->where('m.conversation = :conversation AND m.threadBroadcast = true AND m.threadRoot IS NOT NULL AND m.deletedAt IS NULL AND m.history = false')
            ->setParameter('conversation', $conversation)
            ->orderBy('m.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();
        $candidate = $broadcast[0] ?? null;

        return $candidate instanceof ChatMessage && (!$latest instanceof ChatMessage || (int) $candidate->getId() > (int) $latest->getId()) ? $candidate : $latest;
    }

    /**
     * Unread counts per conversation id for one user, one query: messages newer than the read cursor
     * and not written by the user. Conversations without a participant row count every foreign message.
     *
     * 2.25 (spec 011): messages up to the conversation's import read floor are read for everyone (one more lower bound on
     * `id`, the conversation joined by primary key; the unread index stays usable).
     *
     * 2.45 (D4, FR-MG-006): history rows (a `merge` / `replace` import) are never unread (`history` is the last column of
     * the unread index, so it stays covering).
     *
     * @param int|string $userId Key of the reader (ChatUserReferences::key())
     * @param list<int> $conversationIds Conversations to count
     *
     * @return array<int, int> conversation id => unread count (conversations with none are left out)
     */
    public function countUnreadByConversation(int|string $userId, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }
        // Physical names come from the metadata: doctrine.table_name_prefix / table_prefix rename them (REQ-ORM-002).
        $em            = $this->getEntityManager();
        $messages      = $em->getClassMetadata(ChatMessage::class)->getTableName();
        $participants  = $em->getClassMetadata(ChatParticipant::class)->getTableName();
        $conversations = $em->getClassMetadata(ChatConversation::class)->getTableName();
        // 1.27 (audit OJ-M1, REQ-SEC-006 item 6): with user references on MySQL / MariaDB the user columns are compared
        // byte for byte in SQL too (a folding legacy column would count a look-alike's read cursor or messages).
        $exact       = $this->refs->isIdMode() && $em->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $sameUser    = $exact ? ' AND CAST(p.user_id AS BINARY) = CAST(:user AS BINARY)' : '';
        $otherAuthor = $exact ? 'CAST(m.author_id AS BINARY) <> CAST(:user AS BINARY)' : 'm.author_id <> :user';
        // 2.42 (spec 027): two branches in one statement (top-level messages, broadcast replies), never an OR across
        // `thread_root_id` and `thread_broadcast`: each keeps its own index.
        $branch = static fn (string $timeline): string => 'SELECT m.conversation_id AS cid, COUNT(m.id) AS n
               FROM ' . $messages . ' m
          LEFT JOIN ' . $participants . ' p ON p.conversation_id = m.conversation_id AND p.user_id = :user' . $sameUser . '
               JOIN ' . $conversations . ' c ON c.id = m.conversation_id
              WHERE m.conversation_id IN (:ids)
                AND ' . $timeline . '
                AND m.deleted_at IS NULL
                AND m.history = :history
                AND (m.author_id IS NULL OR ' . $otherAuthor . ')
                AND m.id > COALESCE(p.last_read_message_id, 0)
                AND m.id > COALESCE(c.import_floor_message_id, 0)
           GROUP BY m.conversation_id';
        $rows = $em->getConnection()->fetchAllAssociative(
            'SELECT u.cid AS cid, SUM(u.n) AS n FROM (' . $branch('m.thread_root_id IS NULL') . ' UNION ALL ' . $branch('m.thread_broadcast = :broadcast AND m.thread_root_id IS NOT NULL') . ') u GROUP BY u.cid',
            // 1.24: in `doctrine.user_reference: id` the user columns hold the id as text.
            ['user' => $this->refs->sqlValue($userId), 'ids' => $conversationIds, 'broadcast' => true, 'history' => false],
            ['ids' => ArrayParameterType::INTEGER, 'broadcast' => ParameterType::BOOLEAN, 'history' => ParameterType::BOOLEAN],
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['cid']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Newest message of each conversation in one query (list previews).
     *
     * @param list<int> $conversationIds Conversations to look up
     *
     * @return array<int, ChatMessage> conversation id => message
     */
    public function findLatestByConversationIds(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }
        // 2.42 (spec 027): the newest of each conversation over both timeline branches.
        $newest = [];
        // 2.45 (D4): never a history row (natives are in id order, so the highest id is the newest of the timeline).
        foreach (['m2.threadRoot IS NULL AND m2.history = false', 'm2.threadBroadcast = true AND m2.threadRoot IS NOT NULL AND m2.deletedAt IS NULL AND m2.history = false'] as $branch) {
            /** @var list<array{cid: int|string, latest: int|string}> $found */
            $found = $this->createQueryBuilder('m2')
                ->select('IDENTITY(m2.conversation) AS cid', 'MAX(m2.id) AS latest')
                ->where('IDENTITY(m2.conversation) IN (:ids) AND ' . $branch)
                ->groupBy('m2.conversation')
                ->setParameter('ids', $conversationIds)
                ->getQuery()
                ->getArrayResult();
            foreach ($found as $row) {
                $newest[(int) $row['cid']] = max($newest[(int) $row['cid']] ?? 0, (int) $row['latest']);
            }
        }
        $latestIds = array_values($newest);
        if ($latestIds === []) {
            return [];
        }
        $qb = $this->createQueryBuilder('m');
        $this->refs->join($qb, 'm.author', 'a');
        /** @var list<ChatMessage> $messages */
        $messages = $qb->where('m.id IN (:ids)')
            ->setParameter('ids', $latestIds)
            ->getQuery()
            ->getResult();
        $byConversation = [];
        foreach ($messages as $message) {
            $byConversation[(int) $message->getConversation()->getId()] = $message;
        }

        return $byConversation;
    }

    /**
     * Deletes one batch of messages older than the retention window, with their reactions.
     *
     * @param DateTimeImmutable $cutoff Messages created before this are deleted
     * @param int $batchSize Maximum number of messages per batch
     * @param (Closure(list<int>): void)|null $beforeDelete 2.7: called with the batch's message ids (thread replies
     *                                                      included) before they are deleted (their files are marked)
     *
     * @return int The number of messages deleted
     */
    public function purgeOlderThan(DateTimeImmutable $cutoff, int $batchSize, ?Closure $beforeDelete = null): int
    {
        $ids = $this->createQueryBuilder('m')
            ->select('m.id')
            ->where('m.createdAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->setMaxResults($batchSize)
            ->getQuery()
            ->getSingleColumnResult();
        if ($ids === []) {
            return 0;
        }
        // 1.36: a purged root takes its thread with it (replies, their rows), and the previous texts go with the messages.
        $replies = $this->createQueryBuilder('m')
            ->select('m.id')
            ->where('IDENTITY(m.threadRoot) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getSingleColumnResult();
        $ids = array_values(array_unique([...$ids, ...$replies]));
        if ($beforeDelete instanceof Closure) {
            $beforeDelete(array_values(array_map(intval(...), $ids)));
        }

        return $this->deleteRows(array_values(array_map(intval(...), $ids)));
    }

    /**
     * 2.51: deletes these messages with the rows that hang on them (the statements of the retention purge).
     *
     * @param list<int> $ids Message ids; the replies of a root among them (or deleted before)
     *
     * @return int The number of messages deleted
     *
     * @internal
     */
    public function deleteRows(array $ids): int
    {
        ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->getEntityManager()->createQueryBuilder()
            ->delete(ChatMessageRevision::class, 'rv')
            ->where('IDENTITY(rv.message) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());
        ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->getEntityManager()->createQueryBuilder()
            ->delete(ChatThreadRead::class, 'tr')
            ->where('IDENTITY(tr.root) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());
        // Forwards of these messages keep their neutral marker.
        ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('f')
            ->update()
            ->set('f.forwardedFrom', ':none')
            ->where('IDENTITY(f.forwardedFrom) IN (:ids)')
            ->setParameter('none', null)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());
        ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->getEntityManager()->createQueryBuilder()
            ->delete(ChatReaction::class, 'r')
            ->where('IDENTITY(r.message) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());
        // 1.35: and the Saved lists.
        ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->getEntityManager()->createQueryBuilder()
            ->delete(ChatSavedMessage::class, 'sv')
            ->where('IDENTITY(sv.message) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());
        // 1.19: their links leave the Links panel.
        ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->getEntityManager()->createQueryBuilder()
            ->delete(ChatMessageLink::class, 'ml')
            ->where('IDENTITY(ml.message) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());
        // 2.12: and their link cards.
        ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->getEntityManager()->createQueryBuilder()
            ->delete(ChatMessageUnfurl::class, 'mu')
            ->where('IDENTITY(mu.message) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());

        // Replies before their roots (the self-reference).
        ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('m')
            ->delete()
            ->where('m.id IN (:ids) AND m.threadRoot IS NOT NULL')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());

        $deleted = (int) ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('m')
            ->delete()
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute());
        // 2.0: purged rows the manager held are forgotten, and forwards it holds drop the pointer the database dropped.
        ChatKitManagedRows::forgetGone($this->getEntityManager(), [ChatMessage::class, ChatMessageRevision::class, ChatThreadRead::class, ChatReaction::class, ChatSavedMessage::class, ChatMessageLink::class, ChatMessageMention::class]);

        return $deleted;
    }

    /**
     * 1.36: a page of a thread's replies, oldest first (`afterId`: what arrived after it; `beforeId`: the older page).
     *
     * 2.45 (D1, C1, C5): in `(sort_key, id)` order (imported replies by their original time, a native reply after them);
     * `beforeId` resolves to its pair (keyset); `afterId` is arrival and never returns a history row.
     *
     * @param ChatMessage $root The root
     * @param int $limit Page size
     * @param int|null $beforeId Replies older than this one; null for the newest page
     * @param int|null $afterId Replies that arrived after this id instead (takes precedence)
     *
     * @return list<ChatMessage> The page, oldest first
     */
    public function findReplies(ChatMessage $root, int $limit, ?int $beforeId = null, ?int $afterId = null): array
    {
        $qb = $this->createQueryBuilder('m');
        $this->refs->join($qb, 'm.author', 'a');
        // 2.45: only the root's own conversation (a staged merge reply or one a restore has not moved yet is hidden).
        $qb->where('m.threadRoot = :root AND m.conversation = :conversation')->setParameter('root', $root)->setParameter('conversation', $root->getConversation())->setMaxResults($limit);
        if ($afterId !== null) {
            /** @var list<ChatMessage> $newer */
            $newer = $qb->andWhere('m.id > :after AND m.history = false')->setParameter('after', $afterId)->orderBy('m.id', 'ASC')->getQuery()->getResult();

            return $newer;
        }
        if ($beforeId !== null) {
            self::below($qb, $this->sortKeyOf($root->getConversation(), $beforeId), $beforeId);
        }
        /** @var list<ChatMessage> $rows */
        $rows = $qb->orderBy('m.sortKey', 'DESC')->addOrderBy('m.id', 'DESC')->getQuery()->getResult();

        return array_reverse($rows);
    }

    /**
     * 2.42 (audit ZPN-3): the newest live broadcast replies of a root (their timeline lines show the root's excerpt), to
     * publish them again when the root is edited or deleted.
     *
     * @param ChatMessage $root The root
     * @param int $limit At most this many, newest first
     *
     * @return list<ChatMessage>
     */
    public function findLiveBroadcastReplies(ChatMessage $root, int $limit): array
    {
        /** @var list<ChatMessage> $rows */
        $rows = $this->createQueryBuilder('m')
            ->where('m.threadRoot = :root AND m.conversation = :conversation AND m.threadBroadcast = true AND m.deletedAt IS NULL')
            ->setParameter('root', $root)
            ->setParameter('conversation', $root->getConversation())
            ->orderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * 1.36: counts a new (or deleted) reply on its root in one statement, under the conversation's lock (the unit of
     * work of every reply takes it first): concurrent replies never lose a count.
     *
     * @param ChatMessage $root The root
     * @param int $delta +1 for a new reply, -1 for a deleted one
     * @param DateTimeImmutable|null $at Time of the new reply (moves the last reply time forward only); null keeps it
     */
    public function countReply(ChatMessage $root, int $delta, ?DateTimeImmutable $at): void
    {
        $qb = $this->createQueryBuilder('m')->update()
            ->set('m.threadReplyCount', 'm.threadReplyCount + :delta')
            ->where('m.id = :id')
            ->setParameter('delta', $delta)
            ->setParameter('id', $root->getId());
        if ($delta < 0) {
            $qb->andWhere('m.threadReplyCount > 0');
        }
        ChatKitSavepoint::write($this->getEntityManager(), static fn (): mixed => $qb->getQuery()->execute());
        if ($at instanceof DateTimeImmutable) {
            ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('m')->update()
                ->set('m.threadLastReplyAt', ':at')
                ->where('m.id = :id AND (m.threadLastReplyAt IS NULL OR m.threadLastReplyAt < :at)')
                ->setParameter('at', $at)
                ->setParameter('id', $root->getId())
                ->getQuery()
                ->execute());
        }
    }

    /**
     * 2.51: sets the reply count and the last reply of these roots from the replies they still have.
     *
     * @param list<int> $rootIds Root ids
     *
     * @internal
     */
    public function recountReplies(array $rootIds): void
    {
        foreach ($rootIds as $id) {
            /** @var array{n: int|string, latest: string|null} $left */
            $left = $this->createQueryBuilder('m')->select('COUNT(m.id) AS n', 'MAX(m.createdAt) AS latest')
                ->innerJoin('m.threadRoot', 'tr')
                // Only the root's own conversation: a hidden reply (spec 028) never counts.
                ->where('IDENTITY(m.threadRoot) = :id AND m.deletedAt IS NULL AND m.conversation = tr.conversation')->setParameter('id', $id)
                ->getQuery()->getSingleResult(AbstractQuery::HYDRATE_ARRAY);
            ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('m')->update()
                ->set('m.threadReplyCount', ':n')->set('m.threadLastReplyAt', ':latest')->where('m.id = :id')
                ->setParameter('n', (int) $left['n'])
                ->setParameter('latest', $left['latest'] === null ? null : new DateTimeImmutable($left['latest']), Types::DATETIME_IMMUTABLE)
                ->setParameter('id', $id)->getQuery()->execute());
        }
        ChatKitManagedRows::refresh($this->getEntityManager(), ChatMessage::class, $rootIds);
    }

    /**
     * 1.36: id of the newest reply (not deleted) of each thread, one query.
     *
     * @param non-empty-list<int> $rootIds Root ids
     *
     * @return array<int, int> root id => newest reply id (threads without a reply are left out)
     */
    public function latestReplyIds(array $rootIds): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('IDENTITY(m.threadRoot) AS root', 'MAX(m.id) AS latest')
            ->innerJoin('m.threadRoot', 'tr')
            // 2.45 (D4): a history reply is never "new" in a followed thread; only the root's own conversation.
            ->where('IDENTITY(m.threadRoot) IN (:ids) AND m.deletedAt IS NULL AND m.history = false AND m.conversation = tr.conversation')
            ->groupBy('m.threadRoot')
            ->setParameter('ids', $rootIds)
            ->getQuery()
            ->getArrayResult();
        $latest = [];
        foreach ($rows as $row) {
            $latest[(int) $row['root']] = (int) $row['latest'];
        }

        return $latest;
    }

    /**
     * 1.36: the newest repliers of threads (up to three per root, newest first), one query for a page of the timeline.
     *
     * @param non-empty-list<int> $rootIds Root ids
     *
     * @return array<int, list<ChatUserInterface>> root id => repliers
     */
    public function recentRepliers(array $rootIds): array
    {
        $qb = $this->createQueryBuilder('m');
        $this->refs->join($qb, 'm.author', 'a');
        /** @var list<ChatMessage> $rows */
        $rows = $qb->innerJoin('m.threadRoot', 'tr')
            // 2.45: only the root's own conversation (staged merge replies stay hidden until the seal).
            ->where('IDENTITY(m.threadRoot) IN (:ids) AND m.deletedAt IS NULL AND m.conversation = tr.conversation')
            ->setParameter('ids', $rootIds)
            // 2.45: the newest in thread order.
            ->orderBy('m.sortKey', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults(count($rootIds) * 20)
            ->getQuery()
            ->getResult();
        $byRoot = [];
        $seen   = [];
        foreach ($rows as $reply) {
            $root   = (int) $reply->getThreadRoot()?->getId();
            $author = $reply->getAuthor();
            // An author-less reply is a tombstone (erased), which the query leaves out already.
            $key = $root . ':' . ($author instanceof ChatUserInterface ? ChatUserReferences::key($author) : '');
            if (!$author instanceof ChatUserInterface || isset($seen[$key]) || count($byRoot[$root] ?? []) >= 3) {
                continue;
            }
            $seen[$key]      = true;
            $byRoot[$root][] = $author;
        }

        return $byRoot;
    }

    /**
     * Moves every message of one conversation to another (a support draft continued in an earlier ticket).
     *
     * @param ChatConversation $from The conversation that loses its messages
     * @param ChatConversation $to The conversation that receives them
     *
     * @return int The number of messages moved
     */
    public function moveAll(ChatConversation $from, ChatConversation $to): int
    {
        $fromId = $from->getId();
        $moved  = (int) ChatKitSavepoint::write($this->getEntityManager(), fn (): mixed => $this->createQueryBuilder('m')
            ->update()
            ->set('m.conversation', ':to')
            ->where('m.conversation = :from')
            ->setParameter('to', $to)
            ->setParameter('from', $from)
            ->getQuery()
            ->execute());
        // 2.0: the moved messages the manager holds point at their new conversation.
        ChatKitManagedRows::refreshManaged($this->getEntityManager(), ChatMessage::class, static fn (ChatMessage $message): bool => $message->getConversation()->getId() === $fromId);

        return $moved;
    }

    /**
     * Pinned messages of a conversation, latest pin first (1.10).
     *
     * @param ChatConversation $conversation The conversation
     * @param int $limit Maximum number of rows
     *
     * @return list<ChatMessage> The pinned messages
     */
    public function findPinned(ChatConversation $conversation, int $limit = 50): array
    {
        /** @var list<ChatMessage> $rows */
        $rows = $this->createQueryBuilder('m')
            ->where('m.conversation = :conversation AND m.pinnedAt IS NOT NULL AND m.deletedAt IS NULL')
            ->setParameter('conversation', $conversation)
            ->orderBy('m.pinnedAt', 'DESC')
            // 2.45: pins of one time in timeline order.
            ->addOrderBy('m.sortKey', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * 2.2 (ChatQueryInterface usage counts): the summed `LENGTH()` of the message bodies per channel key, every message of
     * the channel conversations of these keys (thread replies and tombstones included). The SQL `IN` runs on the column
     * collation, so the caller keeps only the exact keys it asked for (house rule LQ).
     *
     * @param list<string> $channelKeys Channel keys
     *
     * @return array<string, int> stored channel key => total length
     */
    public function bodyLengthByChannelKey(array $channelKeys): array
    {
        if ($channelKeys === []) {
            return [];
        }
        /** @var list<array{channel: string, total: int|string|null}> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select('c.channelKey AS channel, SUM(LENGTH(m.body)) AS total')
            ->innerJoin('m.conversation', 'c')
            ->where('c.kind = :channel AND c.channelKey IN (:keys)')
            ->setParameter('channel', ConversationKind::Channel)
            ->setParameter('keys', $channelKeys)
            ->groupBy('c.channelKey')
            ->getQuery()
            ->getArrayResult();
        $totals = [];
        foreach ($rows as $row) {
            $totals[$row['channel']] = (int) $row['total'];
        }

        return $totals;
    }

    /**
     * 2.2 (ChatQueryInterface usage counts): the summed `LENGTH()` of the message bodies per author key, messages of
     * direct conversations only. The caller keeps only the exact keys it asked for (house rule LQ).
     *
     * @param list<string> $authorKeys User keys (ChatUserReferences::key())
     *
     * @return array<string, int> stored author key => total length
     */
    public function bodyLengthByDirectAuthor(array $authorKeys): array
    {
        if ($authorKeys === []) {
            return [];
        }
        /** @var list<array{author: int|string, total: int|string|null}> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select($this->refs->identity('m', 'author') . ' AS author, SUM(LENGTH(m.body)) AS total')
            ->innerJoin('m.conversation', 'c')
            ->where('c.kind = :direct AND ' . $this->refs->field('m', 'author') . ' IN (:authors)')
            ->setParameter('direct', ConversationKind::Direct)
            ->setParameter('authors', $this->refs->ids($authorKeys))
            ->groupBy($this->refs->field('m', 'author'))
            ->getQuery()
            ->getArrayResult();
        $totals = [];
        foreach ($rows as $row) {
            $totals[(string) $row['author']] = (int) $row['total'];
        }

        return $totals;
    }
}
