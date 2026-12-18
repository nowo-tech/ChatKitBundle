<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportRules;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): the author of an imported message: a mapped user, or a guest by its external id (upserted with
 * upsertGuests(), or inline with a display name).
 */
final readonly class ChatImportAuthor
{
    private function __construct(
        public ?ChatUserInterface $user,
        public ?string $guestExternalId,
        public ?string $guestDisplayName,
    ) {
    }

    /**
     * A mapped user.
     *
     * @param ChatUserInterface $user The host user
     */
    public static function user(ChatUserInterface $user): self
    {
        return new self($user, null, null);
    }

    /**
     * A guest author.
     *
     * @param string $externalId The person's id in the source
     * @param string|null $displayName Creates or renames the guest inline; null: it must exist already
     *
     * @throws ChatImportException `invalid_external_id` / `invalid_name`
     */
    public static function guest(string $externalId, ?string $displayName = null): self
    {
        if (!ChatImportRules::isExternalId($externalId)) {
            throw new ChatImportException(ChatImportException::INVALID_EXTERNAL_ID);
        }

        return new self(null, $externalId, $displayName === null ? null : (new ChatImportGuest($externalId, $displayName))->displayName);
    }

    /**
     * Whether the author is a guest.
     */
    public function isGuest(): bool
    {
        return !$this->user instanceof ChatUserInterface;
    }
}
