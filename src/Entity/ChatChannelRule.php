<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelRuleKind;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Symfony\Component\Uid\Uuid;

/**
 * 2.19 (spec 010): one membership rule of a ChatKit-owned channel — a person (role `admin` or `member`) or a host group
 * (always `member`). Membership is always read from these rules, never from `nowo_chat_participant`.
 */
#[ORM\Entity(repositoryClass: ChatChannelRuleRepository::class)]
#[ORM\Table(name: 'nowo_chat_channel_rule')]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_channel_rule_uuid', columns: ['uuid'])]
// 2.49 (MySQL 9.7 SQL-layer foreign keys): no unique key starts with `channel_id` (its first index is the single-column
// foreign-key index); `user_id` leads its unique key with a NOT NULL `channel_id` after it.
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_channel_rule_user', columns: ['user_id', 'channel_id'])]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_channel_rule_group', columns: ['group_type', 'group_id', 'channel_id'])]
#[ORM\Index(name: 'idx_nowo_chat_channel_rule_member', columns: ['user_id'])]
#[ORM\Index(name: 'idx_nowo_chat_channel_rule_group', columns: ['group_type', 'group_id'])]
class ChatChannelRule
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 36)]
    private string $uuid;

    #[ORM\Column(length: 16, enumType: ChatChannelRuleKind::class)]
    private ChatChannelRuleKind $kind;

    #[ORM\ManyToOne(targetEntity: ChatUserInterface::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'CASCADE')]
    private ?ChatUserInterface $user;

    #[ORM\Column(name: 'group_type', length: 32, nullable: true)]
    private ?string $groupType;

    #[ORM\Column(name: 'group_id', length: 120, nullable: true)]
    private ?string $groupId;

    #[ORM\Column(length: 16, enumType: ChatChannelRole::class)]
    private ChatChannelRole $role;

    #[ORM\ManyToOne(targetEntity: ChatUserInterface::class)]
    #[ORM\JoinColumn(name: 'added_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChatUserInterface $addedBy;

    #[ORM\Column(name: 'created_at')]
    private DateTimeImmutable $createdAt;

    /** `user` as a reference (`doctrine.user_reference: id` / `string`). */
    private ?string $userRef;

    /** `addedBy` as a reference (`doctrine.user_reference: id` / `string`). */
    private ?string $addedByRef;

    private function __construct(
        #[ORM\ManyToOne(targetEntity: ChatChannel::class)]
        #[ORM\JoinColumn(name: 'channel_id', nullable: false, onDelete: 'CASCADE')]
        private ChatChannel $channel,
        ?ChatUserInterface $user,
        ?ChatGroupRef $group,
        ChatChannelRole $role,
        ?ChatUserInterface $addedBy,
        DateTimeImmutable $now,
    ) {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->uuid       = Uuid::v7()->toRfc4122();
        $this->kind       = $user instanceof ChatUserInterface ? ChatChannelRuleKind::User : ChatChannelRuleKind::Group;
        $this->user       = $user;
        $this->userRef    = ChatUserReferences::reference($user);
        $this->groupType  = $group?->type;
        $this->groupId    = $group?->id;
        $this->role       = $role;
        $this->addedBy    = $addedBy;
        $this->addedByRef = ChatUserReferences::reference($addedBy);
        $this->createdAt  = $now;
    }

    /**
     * A person rule.
     *
     * @param ChatChannel $channel The channel
     * @param ChatUserInterface $user The person
     * @param ChatChannelRole $role Their role
     * @param ChatUserInterface|null $addedBy Who added them; null when unknown
     * @param DateTimeImmutable $now When
     */
    public static function person(ChatChannel $channel, ChatUserInterface $user, ChatChannelRole $role, ?ChatUserInterface $addedBy, DateTimeImmutable $now): self
    {
        return new self($channel, $user, null, $role, $addedBy, $now);
    }

    /**
     * A group rule (always `member`).
     *
     * @param ChatChannel $channel The channel
     * @param ChatGroupRef $group The group
     * @param ChatUserInterface|null $addedBy Who added it; null when unknown
     * @param DateTimeImmutable $now When
     */
    public static function group(ChatChannel $channel, ChatGroupRef $group, ?ChatUserInterface $addedBy, DateTimeImmutable $now): self
    {
        return new self($channel, null, $group, ChatChannelRole::Member, $addedBy, $now);
    }

    /**
     * Doctrine identifier.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Public id (`ruleId`).
     */
    public function getUuid(): string
    {
        return $this->uuid;
    }

    /**
     * The channel.
     */
    public function getChannel(): ChatChannel
    {
        return $this->channel;
    }

    /**
     * A person or a group.
     */
    public function getKind(): ChatChannelRuleKind
    {
        return $this->kind;
    }

    /**
     * Whether the rule names a person.
     */
    public function isPerson(): bool
    {
        return $this->kind === ChatChannelRuleKind::User;
    }

    /**
     * The person (null for a group rule, or a person the directory no longer knows in id mode).
     */
    public function getUser(): ?ChatUserInterface
    {
        return $this->user;
    }

    /**
     * The stored reference of the person.
     */
    public function getUserReference(): ?string
    {
        return $this->userRef ?? ChatUserReferences::reference($this->user);
    }

    /**
     * The group (null for a person rule).
     */
    public function getGroup(): ?ChatGroupRef
    {
        return $this->groupType === null || $this->groupId === null ? null : new ChatGroupRef($this->groupType, $this->groupId);
    }

    /**
     * The role.
     */
    public function getRole(): ChatChannelRole
    {
        return $this->role;
    }

    /**
     * Whether the rule makes its person an admin.
     */
    public function isAdmin(): bool
    {
        return $this->role === ChatChannelRole::Admin;
    }

    /**
     * Changes the role of a person rule.
     *
     * @param ChatChannelRole $role The role
     */
    public function changeRole(ChatChannelRole $role): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->role = $role;
    }

    /**
     * Who added the rule (null when unknown or erased).
     */
    public function getAddedBy(): ?ChatUserInterface
    {
        return $this->addedBy;
    }

    /**
     * The stored reference of who added the rule.
     */
    public function getAddedByReference(): ?string
    {
        return $this->addedByRef ?? ChatUserReferences::reference($this->addedBy);
    }

    /**
     * When the rule was added.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
