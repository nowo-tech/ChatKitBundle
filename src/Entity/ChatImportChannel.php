<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ChatKitBundle\Repository\ChatImportChannelRepository;

/**
 * 2.25 (spec 011): one channel of an import run: its state (`importing` → `sealed` or `discarded`), its counts and its
 * resume point (`last_external_id`). Written under the channel's row lock only, so the counts are never raced.
 */
#[ORM\Entity(repositoryClass: ChatImportChannelRepository::class)]
#[ORM\Table(name: 'nowo_chat_import_channel')]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_import_channel', columns: ['import_id', 'channel_id'])]
#[ORM\Index(name: 'idx_nowo_chat_import_chan_channel', columns: ['channel_id'])]
class ChatImportChannel
{
    public const string IMPORTING = 'importing';
    public const string SEALED    = 'sealed';
    public const string DISCARDED = 'discarded';

    /** 2.39 (spec 024): the run created the channel. */
    public const string TARGET_CREATED = 'created';

    /** 2.39 (spec 024): the run imports into a channel that existed before it (kept as it is when not created by an import). */
    public const string TARGET_EXISTING = 'existing';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16)]
    private string $state = self::IMPORTING;

    /** @var array<string, int>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $counts = null;

    #[ORM\Column(name: 'last_external_id', length: 191, nullable: true)]
    private ?string $lastExternalId = null;

    #[ORM\Column(name: 'newest_created_at', nullable: true)]
    private ?DateTimeImmutable $newestCreatedAt = null;

    #[ORM\Column(name: 'sealed_at', nullable: true)]
    private ?DateTimeImmutable $sealedAt = null;

    /** 2.39 (spec 024): `created` or `existing`; null on rows written before 2.39 (read as `created`). */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $target;

    /** Whether the last upsertChannel() renamed the source name (reported, not stored). */
    private bool $renamed = false;

    /**
     * A channel of a run (unpersisted).
     *
     * @param ChatImport $import The run
     * @param ChatChannel $channel The ChatKit-owned channel
     * @param string $target 2.39: `created` (this run created the channel) or `existing`
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: ChatImport::class)]
        #[ORM\JoinColumn(name: 'import_id', nullable: false, onDelete: 'CASCADE')]
        private ChatImport $import,
        #[ORM\ManyToOne(targetEntity: ChatChannel::class)]
        #[ORM\JoinColumn(name: 'channel_id', nullable: false, onDelete: 'CASCADE')]
        private ChatChannel $channel,
        string $target = self::TARGET_CREATED,
    ) {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->target = $target;
    }

    /**
     * 2.39 (spec 024): `created` (this run created the channel) or `existing` (it existed before the run).
     */
    public function getTarget(): string
    {
        return $this->target ?? self::TARGET_CREATED;
    }

    /**
     * Doctrine identifier.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * The run.
     */
    public function getImport(): ChatImport
    {
        return $this->import;
    }

    /**
     * The channel.
     */
    public function getChannel(): ChatChannel
    {
        return $this->channel;
    }

    /**
     * `importing`, `sealed` or `discarded`.
     */
    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Whether messages may still be imported.
     */
    public function isImporting(): bool
    {
        return $this->state === self::IMPORTING;
    }

    /**
     * The counts so far.
     *
     * @return array<string, int>
     */
    public function getCounts(): array
    {
        return $this->counts ?? [];
    }

    /**
     * The external id of the last message stored (the resume point); null before the first.
     */
    public function getLastExternalId(): ?string
    {
        return $this->lastExternalId;
    }

    /**
     * The time of the newest top-level message stored; null before the first.
     */
    public function getNewestCreatedAt(): ?DateTimeImmutable
    {
        return $this->newestCreatedAt;
    }

    /**
     * When the channel was sealed; null before.
     */
    public function getSealedAt(): ?DateTimeImmutable
    {
        return $this->sealedAt;
    }

    /**
     * Whether the last upsert stored another name than the source's.
     */
    public function wasRenamed(): bool
    {
        return $this->renamed;
    }

    /**
     * Remembers, for the view of this call, whether the name was changed.
     *
     * @param bool $renamed Whether the stored name differs from the source's
     */
    public function renamed(bool $renamed): void
    {
        // @igor-ignore - Doctrine entity state (one row, not mapped), not a shared worker service.
        $this->renamed = $renamed;
    }

    /**
     * Adds counts (only positive amounts are kept).
     *
     * @param array<string, int> $counts Name => amount
     */
    public function count(array $counts): void
    {
        $all = $this->counts ?? [];
        foreach ($counts as $name => $amount) {
            if ($amount > 0) {
                $all[$name] = ($all[$name] ?? 0) + $amount;
            }
        }
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->counts = $all;
    }

    /**
     * Moves the resume point and the newest top-level time.
     *
     * @param string|null $lastExternalId The last external id stored by the chunk (null: unchanged)
     * @param DateTimeImmutable|null $newest The newest top-level time of the chunk (null: unchanged)
     */
    public function advance(?string $lastExternalId, ?DateTimeImmutable $newest): void
    {
        if ($lastExternalId !== null) {
            // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
            $this->lastExternalId = $lastExternalId;
        }
        if ($newest instanceof DateTimeImmutable && (!$this->newestCreatedAt instanceof DateTimeImmutable || $newest > $this->newestCreatedAt)) {
            // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
            $this->newestCreatedAt = $newest;
        }
    }

    /**
     * Seals the channel's import.
     *
     * @param DateTimeImmutable $now When
     */
    public function seal(DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->state = self::SEALED;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->sealedAt = $now;
    }

    /**
     * Marks the channel's import discarded.
     */
    public function discard(): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->state = self::DISCARDED;
    }
}
