<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ChatKitBundle\Channel\ChatChannelName;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Enum\ChatChannelKind;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Symfony\Component\Uid\Uuid;

/**
 * 2.19 (spec 010): a channel owned by ChatKit (name, description, visibility, archive for everyone); its members are
 * its rules (ChatChannelRule). Its conversation is a `ConversationKind::Channel` row whose `channel_key` is
 * `<channels.key_prefix><uuid>` (imported channels keep their host key), created in the same unit of work.
 *
 * `(scope_key, name_key)` is unique: `name_key` is the look-alike skeleton of the name (ChatChannelName), so two
 * concurrent creates of `design-review` and `Design_Review` cannot both win. Archived channels keep their name.
 */
#[ORM\Entity(repositoryClass: ChatChannelRepository::class)]
#[ORM\Table(name: 'nowo_chat_channel')]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_channel_uuid', columns: ['uuid'])]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_channel_conversation', columns: ['conversation_id'])]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_channel_name', columns: ['scope_key', 'name_key'])]
#[ORM\Index(name: 'idx_nowo_chat_channel_explore', columns: ['scope_key', 'visibility', 'archived_at'])]
#[ORM\Index(name: 'idx_nowo_chat_channel_deleted', columns: ['deleted_at'])]
#[ORM\Index(name: 'idx_nowo_chat_channel_shadow', columns: ['shadow_of_id'])]
#[ORM\Index(name: 'idx_nowo_chat_channel_kind', columns: ['scope_key', 'kind'])]
class ChatChannel
{
    /** 2.25 (spec 011): `import_state` of a channel an import is writing. */
    public const string IMPORTING = 'importing';

    /** 2.25 (spec 011): `import_state` of an imported channel. */
    public const string SEALED = 'sealed';

    /**
     * 2.40 (spec 025): the prefix of `name_key` while the channel is in the trash. A skeleton never starts with `-`
     * (ChatChannelName::skeleton() trims it), so a trashed channel never holds a name.
     */
    public const string TRASHED_NAME_KEY_PREFIX = '-deleted-';

    /**
     * 2.47: the prefix of `name_key` of an imported direct conversation (followed by its uuid): its name never holds a
     * name people choose, so a name clash never tells that it exists.
     */
    public const string DIRECT_NAME_KEY_PREFIX = '-direct-';

    /** 2.45 (FR-MG-101): the prefix of `name_key` of a `merge` staging channel (never a name). */
    public const string SHADOW_NAME_KEY_PREFIX = '-shadow-';

    /** 2.45 (D5): `shadow_kind` of the hidden channel a `merge` import writes into before the rows move. */
    public const string SHADOW_STAGING = 'staging';

    /** 2.45 (D6): `shadow_kind` of the trashed "history snapshot" a `replace` import moved the old history into. */
    public const string SHADOW_HISTORY = 'history';

    /** Longest description (characters). */
    public const int DESCRIPTION_MAX_LENGTH = 250;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 36)]
    private string $uuid;

    #[ORM\Column(length: 60)]
    private string $name;

    #[ORM\Column(name: 'name_key', length: 240)]
    private string $nameKey;

    #[ORM\Column(length: self::DESCRIPTION_MAX_LENGTH, nullable: true)]
    private ?string $description;

    #[ORM\Column(length: 16, enumType: ChatChannelVisibility::class)]
    private ChatChannelVisibility $visibility;

    #[ORM\Column(name: 'archived_at', nullable: true)]
    private ?DateTimeImmutable $archivedAt = null;

    #[ORM\ManyToOne(targetEntity: ChatUserInterface::class)]
    #[ORM\JoinColumn(name: 'archived_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChatUserInterface $archivedBy = null;

    /** Whether a moderator (not an admin) archived it: the archived banner says "a moderator". */
    #[ORM\Column(name: 'archived_by_moderator', options: ['default' => false])]
    private bool $archivedByModerator = false;

    #[ORM\ManyToOne(targetEntity: ChatUserInterface::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChatUserInterface $createdBy;

    #[ORM\Column(name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at')]
    private DateTimeImmutable $updatedAt;

    /**
     * 2.25 (spec 011): `importing` while an import writes it (hidden from everyone, written by the import only),
     * `sealed` once imported; null for a channel that was never imported.
     */
    #[ORM\Column(name: 'import_state', length: 16, nullable: true)]
    private ?string $importState = null;

    /**
     * 2.40 (spec 025): in the trash since (deleted by an admin or a moderator; restorable until the purge); null when
     * not deleted.
     */
    #[ORM\Column(name: 'deleted_at', nullable: true)]
    private ?DateTimeImmutable $deletedAt = null;

    /**
     * 2.40 (spec 025): when the purge began deleting the channel's messages; from then on it is never restorable (part
     * of it may be gone already), whatever `channels.trash_days` says later. Null otherwise.
     */
    #[ORM\Column(name: 'purge_started_at', nullable: true)]
    private ?DateTimeImmutable $purgeStartedAt = null;

    /**
     * 2.45 (D5, D6): the channel this shadow row belongs to (a plain bound, no foreign key, like the read floor); null
     * for every real channel.
     */
    #[ORM\Column(name: 'shadow_of_id', nullable: true)]
    private ?int $shadowOfId = null;

    /** 2.45: `staging` (a `merge`) or `history` (a `replace` snapshot); null for every real channel. */
    #[ORM\Column(name: 'shadow_kind', length: 8, nullable: true)]
    private ?string $shadowKind = null;

    /** 2.47: `channel`, or `imported_direct` (an imported direct or group conversation: locked, ChatChannelKind). */
    #[ORM\Column(length: 16, enumType: ChatChannelKind::class, options: ['default' => 'channel'])]
    private ChatChannelKind $kind = ChatChannelKind::Channel;

    /**
     * 2.47: hidden by the host since (ChatImportedDirectChannelsInterface::hide()): the channel exists for nobody, its
     * members included, until unhide(); null when not hidden.
     */
    #[ORM\Column(name: 'held_at', nullable: true)]
    private ?DateTimeImmutable $heldAt = null;

    /** Bumped by every settings change (`expectedVersion` of the edits). */
    #[ORM\Column(options: ['default' => 1])]
    private int $version = 1;

    /** `archivedBy` as a reference (`doctrine.user_reference: id` / `string`). */
    private ?string $archivedByRef = null;

    /** `createdBy` as a reference (`doctrine.user_reference: id` / `string`). */
    private ?string $createdByRef;

    /**
     * A new channel (unpersisted).
     *
     * @param ChatConversation $conversation Its conversation (`ConversationKind::Channel`)
     * @param string $scopeKey The host scope
     * @param string $name A name ChatChannelName::normalise() accepted
     * @param string|null $description The description (at most DESCRIPTION_MAX_LENGTH characters)
     * @param ChatChannelVisibility $visibility Public or private
     * @param ChatUserInterface|null $createdBy The creator (audit only; grants nothing)
     * @param DateTimeImmutable $now Creation time
     * @param string|null $uuid A kept uuid (import); null for a new one
     */
    public function __construct(
        #[ORM\OneToOne(targetEntity: ChatConversation::class)]
        #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
        private ChatConversation $conversation,
        #[ORM\Column(name: 'scope_key', length: 120)]
        private string $scopeKey,
        string $name,
        ?string $description,
        ChatChannelVisibility $visibility,
        ?ChatUserInterface $createdBy,
        DateTimeImmutable $now,
        ?string $uuid = null,
    ) {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->uuid         = $uuid ?? Uuid::v7()->toRfc4122();
        $this->name         = $name;
        $this->nameKey      = ChatChannelName::skeleton($name);
        $this->description  = $description;
        $this->visibility   = $visibility;
        $this->createdBy    = $createdBy;
        $this->createdByRef = ChatUserReferences::reference($createdBy);
        $this->createdAt    = $now;
        $this->updatedAt    = $now;
    }

    /**
     * Doctrine identifier.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Public id (`channel.uuid`).
     */
    public function getUuid(): string
    {
        return $this->uuid;
    }

    /**
     * Its conversation.
     */
    public function getConversation(): ChatConversation
    {
        return $this->conversation;
    }

    /**
     * Its conversation's channel key.
     */
    public function getKey(): string
    {
        return (string) $this->conversation->getChannelKey();
    }

    /**
     * The host scope it belongs to.
     */
    public function getScopeKey(): string
    {
        return $this->scopeKey;
    }

    /**
     * The name (without `#`).
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * The look-alike skeleton of the name.
     */
    public function getNameKey(): string
    {
        return $this->nameKey;
    }

    /**
     * The description; null when none.
     */
    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * Public or private.
     */
    public function getVisibility(): ChatChannelVisibility
    {
        return $this->visibility;
    }

    /**
     * Whether the channel is private.
     */
    public function isPrivate(): bool
    {
        return $this->visibility === ChatChannelVisibility::Private;
    }

    /**
     * Archived for everyone since; null when not archived.
     */
    public function getArchivedAt(): ?DateTimeImmutable
    {
        return $this->archivedAt;
    }

    /**
     * Whether the channel is archived for everyone.
     */
    public function isArchived(): bool
    {
        return $this->archivedAt instanceof DateTimeImmutable;
    }

    /**
     * Who archived it (null when unknown, erased, or not archived).
     */
    public function getArchivedBy(): ?ChatUserInterface
    {
        return $this->archivedBy;
    }

    /**
     * The stored reference of who archived it.
     */
    public function getArchivedByReference(): ?string
    {
        return $this->archivedByRef ?? ChatUserReferences::reference($this->archivedBy);
    }

    /**
     * Whether a moderator archived it.
     */
    public function isArchivedByModerator(): bool
    {
        return $this->archivedByModerator;
    }

    /**
     * The creator (null when unknown or erased).
     */
    public function getCreatedBy(): ?ChatUserInterface
    {
        return $this->createdBy;
    }

    /**
     * The stored reference of the creator.
     */
    public function getCreatedByReference(): ?string
    {
        return $this->createdByRef ?? ChatUserReferences::reference($this->createdBy);
    }

    /**
     * Creation time.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Last settings change.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * The settings version.
     */
    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * 2.25 (spec 011): `importing`, `sealed`, or null when never imported.
     */
    public function getImportState(): ?string
    {
        return $this->importState;
    }

    /**
     * 2.25 (spec 011): whether an import is writing the channel (hidden from everyone meanwhile).
     */
    public function isImporting(): bool
    {
        return $this->importState === self::IMPORTING;
    }

    /**
     * 2.25 (spec 011): marks the channel as being imported (hidden) or as imported (visible).
     *
     * @param bool $importing True while importing, false once sealed
     */
    public function importing(bool $importing): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->importState = $importing ? self::IMPORTING : self::SEALED;
    }

    /**
     * 2.40 (spec 025): in the trash since; null when not deleted.
     */
    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    /**
     * 2.40 (spec 025): whether the channel is in the trash (hidden from everyone; only its admins and the scope's
     * moderators may restore it until the purge).
     */
    public function isDeleted(): bool
    {
        return $this->deletedAt instanceof DateTimeImmutable;
    }

    /**
     * 2.40 (spec 025): whether the purge began deleting the channel (it is then never restorable).
     */
    public function isPurging(): bool
    {
        return $this->purgeStartedAt instanceof DateTimeImmutable;
    }

    /**
     * 2.40 (spec 025): marks the start of the purge (the first time only).
     *
     * @param DateTimeImmutable $now When
     */
    public function startPurge(DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->purgeStartedAt ??= $now;
    }

    /**
     * 2.45 (D5): a hidden `merge` staging channel of `$target` (importing, its own conversation, no name taken).
     *
     * @param ChatChannel $target The channel the rows move into at seal (stored)
     * @param ChatConversation $conversation The staging conversation
     * @param DateTimeImmutable $now Creation time
     */
    public static function staging(self $target, ChatConversation $conversation, DateTimeImmutable $now): self
    {
        $row = new self($conversation, $target->scopeKey, $target->name, null, $target->visibility, null, $now);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $row->nameKey = self::SHADOW_NAME_KEY_PREFIX . $row->uuid;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $row->shadowOfId = (int) $target->getId();
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $row->shadowKind = self::SHADOW_STAGING;
        $row->importing(true);

        return $row;
    }

    /**
     * 2.45 (D6, FR-MG-201): the "history snapshot" of `$target` a `replace` import moves the old history into: created
     * already in the trash (restorable with ChatChannelHistoryInterface::restoreHistory() until the purge, never as a channel).
     *
     * @param ChatChannel $target The channel whose history is replaced (stored)
     * @param ChatConversation $conversation The snapshot conversation
     * @param DateTimeImmutable $now Creation time (also its time in the trash)
     */
    public static function snapshot(self $target, ChatConversation $conversation, DateTimeImmutable $now): self
    {
        $row = new self($conversation, $target->scopeKey, $target->name, null, $target->visibility, null, $now);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $row->shadowOfId = (int) $target->getId();
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $row->shadowKind = self::SHADOW_HISTORY;
        $row->trash($now);

        return $row;
    }

    /**
     * 2.45: the channel this shadow row belongs to; null for a real channel.
     */
    public function getShadowOfId(): ?int
    {
        return $this->shadowOfId;
    }

    /**
     * 2.45: `staging`, `history` or null (a real channel).
     */
    public function getShadowKind(): ?string
    {
        return $this->shadowKind;
    }

    /**
     * 2.45: whether this row is a shadow (a `merge` staging channel or a `replace` snapshot), never a channel of anyone.
     */
    public function isShadow(): bool
    {
        return $this->shadowKind !== null;
    }

    /**
     * 2.40 (spec 025): whether the channel exists for nobody now: an import is writing it, or it is in the trash; 2.47:
     * or the host hid it (isHeld()).
     */
    public function isHidden(): bool
    {
        return $this->isImporting() || $this->isDeleted() || $this->isHeld();
    }

    /**
     * 2.47: what the channel is (ChatChannelKind).
     */
    public function getKind(): ChatChannelKind
    {
        return $this->kind;
    }

    /**
     * 2.47: whether it is an imported direct or group conversation (locked: ChatChannelKind::ImportedDirect).
     */
    public function isImportedDirect(): bool
    {
        return $this->kind === ChatChannelKind::ImportedDirect;
    }

    /**
     * 2.47: marks the channel as an imported direct or group conversation, and makes it private (never undone).
     *
     * @param DateTimeImmutable $now When
     */
    public function markImportedDirect(DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->kind = ChatChannelKind::ImportedDirect;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->visibility = ChatChannelVisibility::Private;
        if (!$this->isDeleted()) {
            // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
            $this->nameKey = self::DIRECT_NAME_KEY_PREFIX . $this->uuid;
        }
        $this->changed($now);
    }

    /**
     * 2.47: hidden by the host since; null when not hidden.
     */
    public function getHeldAt(): ?DateTimeImmutable
    {
        return $this->heldAt;
    }

    /**
     * 2.47: whether the host hid the channel (from everyone, its members included).
     */
    public function isHeld(): bool
    {
        return $this->heldAt instanceof DateTimeImmutable;
    }

    /**
     * 2.47: hides the channel from everyone (`$now`), or shows it again (null).
     *
     * @param DateTimeImmutable|null $at Hidden since; null to show it again
     * @param DateTimeImmutable $now When
     */
    public function hold(?DateTimeImmutable $at, DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->heldAt = $at;
        $this->changed($now);
    }

    /**
     * 2.40 (spec 025): puts the channel in the trash. Its name is freed (`name_key` becomes a key no name has); the
     * name itself is kept for the trash list and the restore.
     *
     * @param DateTimeImmutable $now When
     */
    public function trash(DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->deletedAt = $now;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->nameKey = self::TRASHED_NAME_KEY_PREFIX . $this->uuid;
        $this->changed($now);
    }

    /**
     * 2.40 (spec 025): takes the channel out of the trash under a free name (the caller checked it).
     *
     * @param string $name The name it comes back with (the old one, or a suffixed one when it was taken meanwhile)
     * @param DateTimeImmutable $now When
     */
    public function untrash(string $name, DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->deletedAt = null;
        $this->rename($name, $now);
    }

    /**
     * Renames the channel (the caller checked the name).
     *
     * @param string $name A name ChatChannelName::normalise() accepted
     * @param DateTimeImmutable $now When
     */
    public function rename(string $name, DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->name = $name;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->nameKey = $this->isImportedDirect() ? self::DIRECT_NAME_KEY_PREFIX . $this->uuid : ChatChannelName::skeleton($name);
        $this->changed($now);
    }

    /**
     * Changes the description.
     *
     * @param string|null $description The description; null for none
     * @param DateTimeImmutable $now When
     */
    public function describe(?string $description, DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->description = $description;
        $this->changed($now);
    }

    /**
     * Changes the visibility.
     *
     * @param ChatChannelVisibility $visibility Public or private
     * @param DateTimeImmutable $now When
     */
    public function changeVisibility(ChatChannelVisibility $visibility, DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->visibility = $visibility;
        $this->changed($now);
    }

    /**
     * Archives the channel for everyone, or unarchives it.
     *
     * @param ChatUserInterface|null $by Who (null on unarchive, or unknown)
     * @param bool $moderator Whether a moderator did it
     * @param DateTimeImmutable|null $at Archived since; null to unarchive
     * @param DateTimeImmutable $now When
     */
    public function archive(?ChatUserInterface $by, bool $moderator, ?DateTimeImmutable $at, DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->archivedAt = $at;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->archivedBy = $at instanceof DateTimeImmutable ? $by : null;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->archivedByRef = ChatUserReferences::reference($this->archivedBy);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->archivedByModerator = $at instanceof DateTimeImmutable && $moderator;
        $this->changed($now);
    }

    private function changed(DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->updatedAt = $now;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        ++$this->version;
    }
}
