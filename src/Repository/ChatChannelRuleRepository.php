<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelRuleKind;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

use function array_chunk;
use function array_unique;
use function array_values;

/**
 * 2.19 (spec 010): membership rules of ChatKit-owned channels.
 *
 * @extends ServiceEntityRepository<ChatChannelRule>
 */
class ChatChannelRuleRepository extends ServiceEntityRepository
{
    /**
     * @param ManagerRegistry $registry Doctrine
     * @param ChatUserReferences $refs How rows point at users
     */
    public function __construct(
        ManagerRegistry $registry,
        private readonly ChatUserReferences $refs = new ChatUserReferences(),
    ) {
        parent::__construct($registry, ChatChannelRule::class);
    }

    /**
     * Every rule of the channel, oldest first.
     *
     * @param ChatChannel $channel The channel
     *
     * @return list<ChatChannelRule>
     */
    public function rulesOf(ChatChannel $channel): array
    {
        /** @var list<ChatChannelRule> $rules */
        $rules = $this->findBy(['channel' => $channel], ['id' => 'ASC']);

        return $rules;
    }

    /**
     * 2.39 (spec 024, audit ZPE-L1): the channel's rules read again from the database (a role or membership changed by
     * another request since this manager loaded them), oldest first. Call it under the channel's lock.
     *
     * @return list<ChatChannelRule>
     */
    public function freshRulesOf(ChatChannel $channel): array
    {
        /** @var list<ChatChannelRule> $rules */
        $rules = $this->createQueryBuilder('r')
            ->where('r.channel = :channel')
            ->setParameter('channel', $channel)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $rules;
    }

    /**
     * 2.23.1: every rule of these channels in one query (ChatChannelRowMap), by channel id, oldest first. A channel
     * without rules is absent.
     *
     * @param list<int> $channelIds Channel ids
     *
     * @return array<int, list<ChatChannelRule>> channel id => rules
     */
    public function rulesOfMany(array $channelIds): array
    {
        $rules = [];
        foreach (array_chunk(array_values(array_unique($channelIds)), ChatChannelRepository::BATCH) as $chunk) {
            /** @var list<ChatChannelRule> $found */
            $found = $this->createQueryBuilder('r')
                ->where('IDENTITY(r.channel) IN (:ids)')
                ->setParameter('ids', $chunk)
                ->orderBy('r.id', 'ASC')
                ->getQuery()
                ->getResult();
            foreach ($found as $rule) {
                $rules[(int) $rule->getChannel()->getId()][] = $rule;
            }
        }

        return $rules;
    }

    /**
     * A page of the channel's rules after a rule id (people and groups, oldest first).
     *
     * @param ChatChannel $channel The channel
     * @param int $afterId Rules after this id (0 for the first page)
     * @param int $limit At most this many
     *
     * @return list<ChatChannelRule>
     */
    public function pageOf(ChatChannel $channel, int $afterId, int $limit): array
    {
        /** @var list<ChatChannelRule> $rules */
        $rules = $this->createQueryBuilder('r')
            ->where('r.channel = :channel AND r.id > :after')
            ->setParameter('channel', $channel)
            ->setParameter('after', $afterId)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rules;
    }

    /**
     * The rule of the channel with this public id.
     *
     * @param ChatChannel $channel The channel
     * @param string $uuid The rule id
     */
    public function findOneInChannel(ChatChannel $channel, string $uuid): ?ChatChannelRule
    {
        $rule = $uuid === '' ? null : $this->findOneBy(['channel' => $channel, 'uuid' => $uuid]);

        return $rule instanceof ChatChannelRule && $rule->getUuid() === $uuid ? $rule : null;
    }

    /**
     * The person rule of the user in the channel.
     *
     * @param ChatChannel $channel The channel
     * @param ChatUserInterface $user The person
     */
    public function personRule(ChatChannel $channel, ChatUserInterface $user): ?ChatChannelRule
    {
        $rule = $this->findOneBy(['channel' => $channel, 'kind' => ChatChannelRuleKind::User] + $this->refs->criteria('user', $user));

        return $rule instanceof ChatChannelRule && $rule->getUserReference() === ChatUserReferences::reference($user) ? $rule : null;
    }

    /**
     * The group rule of the channel naming exactly this ref.
     *
     * @param ChatChannel $channel The channel
     * @param ChatGroupRef $group The group
     */
    public function groupRule(ChatChannel $channel, ChatGroupRef $group): ?ChatChannelRule
    {
        foreach ($this->findBy(['channel' => $channel, 'kind' => ChatChannelRuleKind::Group, 'groupType' => $group->type, 'groupId' => $group->id]) as $rule) {
            if ($rule->getGroup()?->equals($group) === true) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * How many admin person rules the channel has.
     *
     * @param ChatChannel $channel The channel
     */
    public function countAdmins(ChatChannel $channel): int
    {
        return $this->count(['channel' => $channel, 'kind' => ChatChannelRuleKind::User, 'role' => ChatChannelRole::Admin]);
    }

    /**
     * How many rules the channel has.
     *
     * @param ChatChannel $channel The channel
     */
    public function countRules(ChatChannel $channel): int
    {
        return $this->count(['channel' => $channel]);
    }

    /**
     * The person's rules in every channel (GDPR export).
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<ChatChannelRule>
     */
    public function findForUser(ChatUserInterface $user): array
    {
        return array_values($this->findBy($this->refs->criteria('user', $user), ['id' => 'ASC']));
    }

    /**
     * The rules the person added (GDPR export).
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<ChatChannelRule>
     */
    public function findAddedBy(ChatUserInterface $user): array
    {
        return array_values($this->findBy($this->refs->criteria('addedBy', $user), ['id' => 'ASC']));
    }

    /**
     * Erasure: deletes the person's rules and forgets them as the adder of others.
     *
     * @param ChatUserInterface $user The person
     *
     * @return int Rows deleted or changed
     */
    public function forget(ChatUserInterface $user): int
    {
        $deleted = (int) $this->createQueryBuilder('r')->delete()
            ->where($this->refs->field('r', 'user') . ' = :user')
            ->setParameter('user', $this->refs->value($user))
            ->getQuery()
            ->execute();

        return $deleted + (int) $this->createQueryBuilder('r')->update()
            ->set($this->refs->field('r', 'addedBy'), 'NULL')
            ->where($this->refs->field('r', 'addedBy') . ' = :user')
            ->setParameter('user', $this->refs->value($user))
            ->getQuery()
            ->execute();
    }
}
