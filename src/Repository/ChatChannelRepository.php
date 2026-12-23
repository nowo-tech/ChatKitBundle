<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatKitRowLock;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Enum\ChatChannelRuleKind;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

use function array_chunk;
use function array_filter;
use function array_unique;
use function array_values;
use function implode;
use function in_array;
use function sort;
use function sprintf;

/**
 * 2.19 (spec 010): ChatKit-owned channels. Every lookup by key, uuid or name is re-checked byte for byte in PHP (house
 * rule LQ), so a folding collation never hands back a look-alike.
 *
 * @extends ServiceEntityRepository<ChatChannel>
 */
class ChatChannelRepository extends ServiceEntityRepository
{
    /** 2.23.1: the most keys of one `IN` list (findManyByKeys()). */
    public const int BATCH = 500;

    /**
     * @param ManagerRegistry $registry Doctrine
     * @param ChatUserReferences $refs How rows point at users
     */
    public function __construct(
        ManagerRegistry $registry,
        private readonly ChatUserReferences $refs = new ChatUserReferences(),
    ) {
        parent::__construct($registry, ChatChannel::class);
    }

    /**
     * The channel of a conversation key.
     *
     * @param string $key The conversation's channel key
     */
    public function findOneByKey(string $key): ?ChatChannel
    {
        if (!ChatChannelKey::isValid($key)) {
            return null;
        }
        $channel = $this->createQueryBuilder('ch')
            ->innerJoin('ch.conversation', 'c')->addSelect('c')
            ->where('c.channelKey = :key')
            ->setParameter('key', $key)
            ->getQuery()
            ->getOneOrNullResult();

        return $channel instanceof ChatChannel && $channel->getKey() === $key ? $channel : null;
    }

    /**
     * 2.23.1: the channels of these conversation keys in one query (ChatChannelRowMap), by key. Invalid keys and keys
     * without a channel are absent; every hit is re-checked byte for byte (house rule LQ).
     *
     * @param list<string> $keys Channel keys
     *
     * @return array<string, ChatChannel> key => channel
     */
    public function findManyByKeys(array $keys): array
    {
        $keys  = array_values(array_unique(array_filter($keys, ChatChannelKey::isValid(...))));
        $found = [];
        foreach (array_chunk($keys, self::BATCH) as $chunk) {
            /** @var list<ChatChannel> $channels */
            $channels = $this->createQueryBuilder('ch')
                ->innerJoin('ch.conversation', 'c')->addSelect('c')
                ->where('c.channelKey IN (:keys)')
                ->setParameter('keys', $chunk)
                ->getQuery()
                ->getResult();
            foreach ($channels as $channel) {
                if (in_array($channel->getKey(), $chunk, true)) {
                    $found[$channel->getKey()] = $channel;
                }
            }
        }

        return $found;
    }

    /**
     * 2.23.1: whether the row is managed by the manager this repository reads through now (a row of a replaced or
     * cleared manager is not: ChatChannelRowMap then reads it again).
     *
     * @param ChatChannel $channel The channel
     */
    public function manages(ChatChannel $channel): bool
    {
        return $this->getEntityManager()->contains($channel);
    }

    /**
     * The channel of a public uuid.
     *
     * @param string $uuid The channel uuid
     */
    public function findOneByChannelUuid(string $uuid): ?ChatChannel
    {
        $channel = $uuid === '' ? null : $this->findOneBy(['uuid' => $uuid]);

        return $channel instanceof ChatChannel && $channel->getUuid() === $uuid ? $channel : null;
    }

    /**
     * The channel of a conversation, by the conversation's uuid.
     *
     * @param string $conversationUuid The conversation uuid
     */
    public function findOneByConversationUuid(string $conversationUuid): ?ChatChannel
    {
        $channel = $conversationUuid === '' ? null : $this->createQueryBuilder('ch')
            ->innerJoin('ch.conversation', 'c')->addSelect('c')
            ->where('c.uuid = :uuid')
            ->setParameter('uuid', $conversationUuid)
            ->getQuery()
            ->getOneOrNullResult();

        return $channel instanceof ChatChannel && $channel->getConversation()->getUuid() === $conversationUuid ? $channel : null;
    }

    /**
     * The channel of the scope whose name has this skeleton (archived ones included), other than `$except`.
     *
     * @param string $scopeKey The scope
     * @param string $nameKey The skeleton
     * @param ChatChannel|null $except A channel to leave out (a rename)
     */
    public function findNameHolder(string $scopeKey, string $nameKey, ?ChatChannel $except = null): ?ChatChannel
    {
        $found = $this->findBy(['scopeKey' => $scopeKey, 'nameKey' => $nameKey]);
        foreach ($found as $channel) {
            if ($channel->getScopeKey() === $scopeKey && $channel->getNameKey() === $nameKey && $channel !== $except) {
                return $channel;
            }
        }

        return null;
    }

    /**
     * Channels of these scopes the user reaches through a person rule or one of these group rules.
     *
     * @param list<string> $scopes The user's scopes
     * @param ChatUserInterface $user The person
     * @param array<string, list<ChatGroupRef>> $groups The user's group refs by scope
     *
     * @return list<ChatChannel>
     */
    public function findForMember(array $scopes, ChatUserInterface $user, array $groups): array
    {
        if ($scopes === []) {
            return [];
        }
        $qb = $this->createQueryBuilder('ch')
            ->innerJoin('ch.conversation', 'c')->addSelect('c')
            ->where('ch.scopeKey IN (:scopes)')
            // 2.25 (spec 011): a channel an import is writing is nobody's yet.
            ->andWhere('(ch.importState IS NULL OR ch.importState <> :importing)')
            ->setParameter('importing', ChatChannel::IMPORTING)
            ->setParameter('scopes', $scopes)
            ->orderBy('ch.id', 'ASC');
        $sub = $this->getEntityManager()->createQueryBuilder()->select('r.id')->from(ChatChannelRule::class, 'r')
            ->where('r.channel = ch');
        $or = [$this->refs->field('r', 'user') . ' = :user'];
        $qb->setParameter('user', $this->refs->value($user));
        $n = 0;
        foreach ($groups as $scope => $refs) {
            foreach ($refs as $ref) {
                $or[] = sprintf('(ch.scopeKey = :gs%1$d AND r.kind = :gk AND r.groupType = :gt%1$d AND r.groupId = :gi%1$d)', $n);
                $qb->setParameter('gs' . $n, (string) $scope)->setParameter('gt' . $n, $ref->type)->setParameter('gi' . $n, $ref->id);
                ++$n;
            }
        }
        if ($n > 0) {
            $qb->setParameter('gk', ChatChannelRuleKind::Group);
        }
        $sub->andWhere('(' . implode(' OR ', $or) . ')');
        $qb->andWhere($qb->expr()->exists($sub->getDQL()));
        /** @var list<ChatChannel> $channels */
        $channels = $qb->getQuery()->getResult();

        return array_values(array_filter($channels, static fn (ChatChannel $channel): bool => in_array($channel->getScopeKey(), $scopes, true) && !$channel->isImporting()));
    }

    /**
     * Every channel of a scope (archived ones included), by name skeleton.
     *
     * @param string $scopeKey The scope
     * @param int $limit At most this many
     *
     * @return list<ChatChannel>
     */
    public function findInScope(string $scopeKey, int $limit): array
    {
        /** @var list<ChatChannel> $channels */
        $channels = $this->scoped($scopeKey)->setMaxResults($limit)->getQuery()->getResult();

        return array_values(array_filter($channels, static fn (ChatChannel $channel): bool => $channel->getScopeKey() === $scopeKey && !$channel->isImporting()));
    }

    /**
     * 2.21 (Explore): public, unarchived channels of these scopes after a position, by name skeleton then id (the
     * `(scope_key, visibility, archived_at)` index; `name_key` has a binary collation, so the order is the byte order).
     *
     * @param list<string> $scopes The scopes
     * @param array{string, int}|null $after The `(name_key, id)` of the last channel already read; null for the start
     * @param int $limit At most this many
     *
     * @return list<ChatChannel>
     */
    public function findExplorable(array $scopes, ?array $after, int $limit): array
    {
        if ($scopes === []) {
            return [];
        }
        $qb = $this->createQueryBuilder('ch')
            ->innerJoin('ch.conversation', 'c')->addSelect('c')
            ->where('ch.scopeKey IN (:scopes)')
            ->andWhere('ch.visibility = :public')
            ->andWhere('ch.archivedAt IS NULL')
            ->andWhere('(ch.importState IS NULL OR ch.importState <> :importing)')
            ->setParameter('importing', ChatChannel::IMPORTING)
            ->setParameter('scopes', $scopes)
            ->setParameter('public', ChatChannelVisibility::Public)
            ->orderBy('ch.nameKey', 'ASC')
            ->addOrderBy('ch.id', 'ASC')
            ->setMaxResults($limit);
        if ($after !== null) {
            $qb->andWhere('(ch.nameKey > :afterName OR (ch.nameKey = :afterName AND ch.id > :afterId))')
                ->setParameter('afterName', $after[0])
                ->setParameter('afterId', $after[1]);
        }
        /** @var list<ChatChannel> $channels */
        $channels = $qb->getQuery()->getResult();

        return array_values(array_filter($channels, static fn (ChatChannel $channel): bool => in_array($channel->getScopeKey(), $scopes, true) && !$channel->isPrivate() && !$channel->isArchived() && !$channel->isImporting()));
    }

    /**
     * Channels the person created (GDPR export).
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<ChatChannel>
     */
    public function findCreatedBy(ChatUserInterface $user): array
    {
        /** @var list<ChatChannel> $channels */
        $channels = $this->findBy($this->refs->criteria('createdBy', $user), ['id' => 'ASC']);

        return $channels;
    }

    /**
     * 2.39 (spec 024, audit ZPE-L1): exclusive locks on channel rows by id, ascending, without reading the rows. The
     * first statements of an import unit, so that every plain read after them (MySQL / MariaDB REPEATABLE READ take
     * the snapshot at the first plain read) sees what committed while the unit waited.
     *
     * @param list<int> $ids Channel ids
     *
     * @return list<int> The ids whose row exists (and is now locked)
     */
    public function lockIds(array $ids): array
    {
        sort($ids);
        $metadata   = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        $locked     = [];
        foreach (array_values(array_unique($ids)) as $id) {
            $found = ChatKitRowLock::fetchOne($connection, $connection->createQueryBuilder()
                ->select($metadata->getSingleIdentifierColumnName())
                ->from($metadata->getTableName())
                ->where($metadata->getSingleIdentifierColumnName() . ' = :id')
                ->setParameter('id', $id, ParameterType::INTEGER));
            if ($found !== false) {
                $locked[] = $id;
            }
        }

        return $locked;
    }

    /**
     * Exclusive lock on the channel row (first statement of a settings, archive, rules or leave unit of work; the
     * conversation row is locked after it, never before), then the row read again.
     *
     * @param ChatChannel $channel The channel
     */
    public function lock(ChatChannel $channel): void
    {
        $metadata   = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        ChatKitRowLock::fetchOne($connection, $connection->createQueryBuilder()
            ->select($metadata->getSingleIdentifierColumnName())
            ->from($metadata->getTableName())
            ->where($metadata->getSingleIdentifierColumnName() . ' = :id')
            ->setParameter('id', (int) $channel->getId(), ParameterType::INTEGER));
        $this->getEntityManager()->refresh($channel);
    }

    /**
     * 2.33: shared lock on the channel row, and whether that row is archived as the lock reads it (the latest committed
     * state, never an older snapshot). For writers that only need the channel to stay as it is while they write into its
     * conversation (a forward into it): taken before the conversation's lock, as every channel writer does, so it never
     * forms a cycle with settings, archive or membership changes (channel row first, then the conversation).
     *
     * @param ChatChannel $channel The channel
     *
     * @return bool True when the row is gone or archived
     */
    public function lockSharedArchived(ChatChannel $channel): bool
    {
        $metadata   = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        $archived   = ChatKitRowLock::fetchOne($connection, $connection->createQueryBuilder()
            ->select('CASE WHEN ' . $metadata->getColumnName('archivedAt') . ' IS NULL THEN 0 ELSE 1 END')
            ->from($metadata->getTableName())
            ->where($metadata->getSingleIdentifierColumnName() . ' = :id')
            ->setParameter('id', (int) $channel->getId(), ParameterType::INTEGER), true);

        return $archived === false || (int) $archived !== 0;
    }

    /**
     * Nulls the person's references on channels (erasure): `created_by` and `archived_by`.
     *
     * @param ChatUserInterface $user The person
     *
     * @return int Rows changed
     */
    public function forget(ChatUserInterface $user): int
    {
        $changed = 0;
        foreach (['createdBy', 'archivedBy'] as $relation) {
            $changed += (int) $this->createQueryBuilder('ch')->update()
                ->set($this->refs->field('ch', $relation), 'NULL')
                ->where($this->refs->field('ch', $relation) . ' = :user')
                ->setParameter('user', $this->refs->value($user))
                ->getQuery()
                ->execute();
        }

        return $changed;
    }

    private function scoped(string $scopeKey): QueryBuilder
    {
        return $this->createQueryBuilder('ch')
            ->innerJoin('ch.conversation', 'c')->addSelect('c')
            ->where('ch.scopeKey = :scope')
            ->setParameter('scope', $scopeKey)
            ->orderBy('ch.nameKey', 'ASC')
            ->addOrderBy('ch.id', 'ASC');
    }
}
