<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ChatKitBundle\Repository\ChatGuestAuthorRepository;
use Symfony\Component\Uid\Uuid;

/**
 * 2.25 (spec 011): a person of an imported chat history who has no account here (a **guest author**). It is never a
 * user: it cannot sign in, is never a member, reactor, mention target or voter subject, and is never listed by the
 * directory. It only names the author of imported messages (`nowo_chat_message.guest_author_id`).
 *
 * Guests are per scope and source: `(scope_key, source, external_id)` is unique, so the same person imported into two
 * scopes is two guests. Erasure keeps the row (thread structure and counts stay) but drops the name and the external
 * id ({@see self::erase()}).
 */
#[ORM\Entity(repositoryClass: ChatGuestAuthorRepository::class)]
#[ORM\Table(name: 'nowo_chat_guest_author')]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_guest_author_uuid', columns: ['uuid'])]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_guest_author_ext', columns: ['scope_key', 'source', 'external_id'])]
class ChatGuestAuthor
{
    /** Longest display name (characters). */
    public const int NAME_MAX_LENGTH = 80;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 36)]
    private string $uuid;

    #[ORM\Column(name: 'display_name', length: self::NAME_MAX_LENGTH)]
    private string $displayName;

    #[ORM\Column(name: 'erased_at', nullable: true)]
    private ?DateTimeImmutable $erasedAt = null;

    #[ORM\Column(name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at')]
    private DateTimeImmutable $updatedAt;

    /**
     * A new guest (unpersisted).
     *
     * @param string $scopeKey The host scope
     * @param string $source The source system (`other_chat`)
     * @param string $externalId The person's id in the source (`U…`)
     * @param string $displayName A cleaned display name (ChatImportText::displayName())
     * @param DateTimeImmutable $now Creation time
     */
    public function __construct(
        #[ORM\Column(name: 'scope_key', length: 120)]
        private string $scopeKey,
        #[ORM\Column(length: 32)]
        private string $source,
        #[ORM\Column(name: 'external_id', length: 191)]
        private string $externalId,
        string $displayName,
        DateTimeImmutable $now,
    ) {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->uuid        = Uuid::v7()->toRfc4122();
        $this->displayName = $displayName;
        $this->createdAt   = $now;
        $this->updatedAt   = $now;
    }

    /**
     * Doctrine identifier.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Public id of the guest.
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
     * The source system (`other_chat`).
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * The person's id in the source; `erased:<uuid>` once erased.
     */
    public function getExternalId(): string
    {
        return $this->externalId;
    }

    /**
     * The display name (without the source suffix); empty once erased.
     */
    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    /**
     * Whether the guest was erased.
     */
    public function isErased(): bool
    {
        return $this->erasedAt instanceof DateTimeImmutable;
    }

    /**
     * When the guest was erased; null when not erased.
     */
    public function getErasedAt(): ?DateTimeImmutable
    {
        return $this->erasedAt;
    }

    /**
     * Creation time.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Last change.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Renames the guest (a later import with another name); an erased guest keeps no name.
     *
     * @param string $displayName A cleaned display name
     * @param DateTimeImmutable $now When
     *
     * @return bool Whether the name changed
     */
    public function rename(string $displayName, DateTimeImmutable $now): bool
    {
        if ($this->isErased() || $displayName === $this->displayName) {
            return false;
        }
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->displayName = $displayName;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->updatedAt = $now;

        return true;
    }

    /**
     * Erases the guest: no name, no external id (the link to the source person is gone), erased since now.
     *
     * @param DateTimeImmutable $now When
     */
    public function erase(DateTimeImmutable $now): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->displayName = '';
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->externalId = 'erased:' . $this->uuid;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->erasedAt = $now;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->updatedAt = $now;
    }
}
