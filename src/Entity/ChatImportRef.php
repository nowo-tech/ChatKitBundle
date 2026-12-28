<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;

/**
 * 2.25 (spec 011, Q-I-1): the mapping of one imported object to its row: `(scope_key, kind, container_id,
 * external_id)` is unique and decides idempotency. `container_id` is 0 for channels and the conversation id for
 * messages. The mapping is forgettable after the import (the history stays; only resumes end).
 *
 * 2.39 (spec 024): when a later run points a channel key at another channel, a `channel_was` row remembers the previous
 * channel (`container_id` = `target_id` = its row id); a message already mapped in one of the key's previous channels
 * is not written again (`duplicatesElsewhere`).
 *
 * 2.40 (spec 025): while a channel is in the trash its `channel` and `channel_was` rows are parked
 * (`trash_channel`, `trash_was`), so they no longer hold the key.
 */
#[ORM\Entity(repositoryClass: ChatImportRefRepository::class)]
#[ORM\Table(name: 'nowo_chat_import_ref')]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_import_ref', columns: ['scope_key', 'kind', 'container_id', 'external_id'])]
#[ORM\Index(name: 'idx_nowo_chat_import_ref_target', columns: ['kind', 'target_id'])]
// 2.45: the history steps read a container's mappings and join on them (every scope, so no scope_key prefix).
#[ORM\Index(name: 'idx_nowo_chat_import_ref_container', columns: ['kind', 'container_id', 'external_id'])]
class ChatImportRef
{
    public const string CHANNEL = 'channel';
    public const string MESSAGE = 'message';
    public const string FILE    = 'file';

    /** 2.39 (spec 024): a channel a channel key pointed at before a later run chose another target. */
    public const string CHANNEL_WAS = 'channel_was';

    /**
     * 2.40 (spec 025, D4): a `channel` mapping parked while its channel is in the trash (`container_id` = the channel's
     * row id, so the key is free for a new import); a restore turns it back into `channel` when the key is still free.
     */
    public const string TRASHED_CHANNEL = 'trash_channel';

    /** 2.40 (spec 025, D4): a `channel_was` row parked while its channel is in the trash. */
    public const string TRASHED_WAS = 'trash_was';

    /**
     * 2.47: the mapping of an imported direct conversation the host discarded (`target_id` = the channel's former row
     * id, `container_id` 0): a later import of the same key is refused (`channel_discarded`), so a discarded
     * conversation never comes back. Kept for good (an opaque source key, no content).
     */
    public const string CHANNEL_GONE = 'channel_gone';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    private int|string|null $id = null;

    #[ORM\Column(name: 'created_at')]
    private DateTimeImmutable $createdAt;

    /**
     * A new mapping (unpersisted).
     *
     * @param ChatImport|null $import The run that wrote it
     * @param string $scopeKey The run's scope
     * @param string $kind `channel`, `message` or `file`
     * @param int $containerId 0 for channels, the conversation id otherwise
     * @param string $externalId The id in the source
     * @param int $targetId The channel, message or attachment id
     * @param DateTimeImmutable $now When
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: ChatImport::class)]
        #[ORM\JoinColumn(name: 'import_id', nullable: true, onDelete: 'SET NULL')]
        private ?ChatImport $import,
        #[ORM\Column(name: 'scope_key', length: 120)]
        private string $scopeKey,
        #[ORM\Column(length: 16)]
        private string $kind,
        #[ORM\Column(name: 'container_id', options: ['default' => 0])]
        private int $containerId,
        #[ORM\Column(name: 'external_id', length: 191)]
        private string $externalId,
        #[ORM\Column(name: 'target_id', type: 'bigint')]
        private int|string $targetId,
        DateTimeImmutable $now,
    ) {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->createdAt = $now;
    }

    /**
     * Doctrine identifier.
     */
    public function getId(): ?int
    {
        return $this->id === null ? null : (int) $this->id;
    }

    /**
     * The run that wrote it (null once that run row is gone).
     */
    public function getImport(): ?ChatImport
    {
        return $this->import;
    }

    /**
     * The run's scope.
     */
    public function getScopeKey(): string
    {
        return $this->scopeKey;
    }

    /**
     * `channel`, `message` or `file`.
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * 0 for channels; the conversation id otherwise.
     */
    public function getContainerId(): int
    {
        return $this->containerId;
    }

    /**
     * The id in the source.
     */
    public function getExternalId(): string
    {
        return $this->externalId;
    }

    /**
     * The row id it maps to.
     */
    public function getTargetId(): int
    {
        return (int) $this->targetId;
    }

    /**
     * 2.39 (spec 024): points a channel mapping at another channel (a later run chose another target); the run that did
     * it becomes the mapping's run.
     *
     * @param ChatImport|null $run The run (null when a discard points the key back at its previous channel)
     * @param int $targetId The channel row id
     */
    public function repoint(?ChatImport $run, int $targetId): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->import = $run;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->targetId = $targetId;
    }

    /**
     * 2.40 (spec 025): changes the kind and the container of a channel mapping (parked while its channel is in the
     * trash, bound again on restore).
     *
     * @param string $kind `channel`, `channel_was`, `trash_channel` or `trash_was`
     * @param int $containerId 0 for `channel`; the channel row id otherwise
     */
    public function park(string $kind, int $containerId): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->kind = $kind;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->containerId = $containerId;
    }

    /**
     * When it was written.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
