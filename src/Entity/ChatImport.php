<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatImportRepository;
use Symfony\Component\Uid\Uuid;

/**
 * 2.25 (spec 011): one import run of external chat history (ChatImportInterface). `(scope_key, source, run_key)` is
 * unique: begin() with the same key returns the open run (the host's resume handle). A run is `running` until
 * finish(); its lease (`lease_owner`, `lease_until`) is held by one call at a time. Counts live on the run's channels
 * (ChatImportChannel), never on this row (no hot row).
 */
#[ORM\Entity(repositoryClass: ChatImportRepository::class)]
#[ORM\Table(name: 'nowo_chat_import')]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_import_uuid', columns: ['uuid'])]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_import_run', columns: ['scope_key', 'source', 'run_key'])]
class ChatImport
{
    public const string RUNNING  = 'running';
    public const string FINISHED = 'finished';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 36)]
    private string $uuid;

    #[ORM\Column(length: 16)]
    private string $state = self::RUNNING;

    #[ORM\ManyToOne(targetEntity: ChatUserInterface::class)]
    #[ORM\JoinColumn(name: 'started_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChatUserInterface $startedBy;

    /** `startedBy` as a reference (`doctrine.user_reference: id` / `string`). */
    private ?string $startedByRef;

    #[ORM\Column(name: 'started_at')]
    private DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'finished_at', nullable: true)]
    private ?DateTimeImmutable $finishedAt = null;

    #[ORM\Column(name: 'lease_owner', length: 64, nullable: true)]
    private ?string $leaseOwner = null;

    #[ORM\Column(name: 'lease_until', nullable: true)]
    private ?DateTimeImmutable $leaseUntil = null;

    /** 2.50 (CK-IMPORT-SWEEP): when a facade call last took the lease (null: none since the column was added). */
    #[ORM\Column(name: 'last_call_at', nullable: true)]
    private ?DateTimeImmutable $lastCallAt = null;

    /** @var array<string, int>|null Totals of the run, written by finish() */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $counts = null;

    #[ORM\Column(options: ['default' => 1])]
    private int $version = 1;

    /**
     * A new run (unpersisted).
     *
     * @param string $scopeKey The host scope
     * @param string $source The source system (`other_chat`)
     * @param string $runKey The host's resume key
     * @param ChatUserInterface|null $startedBy The host admin; null for a console job
     * @param string|null $label A label of the run (plain text, at most 120 characters)
     * @param DateTimeImmutable $now Start time
     */
    public function __construct(
        #[ORM\Column(name: 'scope_key', length: 120)]
        private string $scopeKey,
        #[ORM\Column(length: 32)]
        private string $source,
        #[ORM\Column(name: 'run_key', length: 120)]
        private string $runKey,
        ?ChatUserInterface $startedBy,
        #[ORM\Column(length: 120, nullable: true)]
        private ?string $label,
        DateTimeImmutable $now,
    ) {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->uuid         = Uuid::v7()->toRfc4122();
        $this->startedBy    = $startedBy;
        $this->startedByRef = ChatUserReferences::reference($startedBy);
        $this->startedAt    = $now;
    }

    /**
     * Doctrine identifier.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Public id of the run.
     */
    public function getUuid(): string
    {
        return $this->uuid;
    }

    /**
     * The host scope.
     */
    public function getScopeKey(): string
    {
        return $this->scopeKey;
    }

    /**
     * The source system.
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * The host's resume key.
     */
    public function getRunKey(): string
    {
        return $this->runKey;
    }

    /**
     * The run's label; null when none.
     */
    public function getLabel(): ?string
    {
        return $this->label;
    }

    /**
     * `running` or `finished`.
     */
    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Whether the run is finished.
     */
    public function isFinished(): bool
    {
        return $this->state === self::FINISHED;
    }

    /**
     * Who started the run (null for a console job, or once erased).
     */
    public function getStartedBy(): ?ChatUserInterface
    {
        return $this->startedBy;
    }

    /**
     * The stored reference of who started the run.
     */
    public function getStartedByReference(): ?string
    {
        return $this->startedByRef ?? ChatUserReferences::reference($this->startedBy);
    }

    /**
     * Start time.
     */
    public function getStartedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }

    /**
     * End time; null while running.
     */
    public function getFinishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * The token of the call holding the lease; null when free.
     */
    public function getLeaseOwner(): ?string
    {
        return $this->leaseOwner;
    }

    /**
     * 2.50 (CK-IMPORT-SWEEP): when a facade call last took the lease; null when none did since the column was added.
     */
    public function getLastCallAt(): ?DateTimeImmutable
    {
        return $this->lastCallAt;
    }

    /**
     * 2.50: when the run was last used (its last call, else its start).
     */
    public function getLastActivityAt(): DateTimeImmutable
    {
        return $this->lastCallAt ?? $this->startedAt;
    }

    /**
     * Until when the lease is held; null when free.
     */
    public function getLeaseUntil(): ?DateTimeImmutable
    {
        return $this->leaseUntil;
    }

    /**
     * Totals written by finish(); empty while running.
     *
     * @return array<string, int>
     */
    public function getCounts(): array
    {
        return $this->counts ?? [];
    }

    /**
     * The row version.
     */
    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * Ends the run with its totals.
     *
     * @param array<string, int> $counts Totals of every channel of the run
     * @param DateTimeImmutable $now When
     */
    public function finish(array $counts, DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->state = self::FINISHED;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->counts = $counts;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->finishedAt = $now;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        ++$this->version;
    }
}
