<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportRules;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): the author of an imported message: a mapped user, or a guest by its external id (upserted with
 * upsertGuests(), or inline with a display name).
 *
 * 2.50 (Beacon spec 263 T013): or an **author-only** user ({@see self::authorOnly()}): a host account that is not
 * reachable (an account the host created disabled for the import) and that the host names, in this call, as an author
 * of imported content in one scope. A reachable person outside the run's scope is never admitted by the mark. ChatKit
 * writes the account as the author of that message only, and only when the scope is the run's; nothing else changes: it
 * is never a member, a mention, a reactor, a pinner, a reader, a participant, notified, pushed or counted in presence,
 * and the mark lives in this value only (nothing is stored, kept between calls or reset). Once the host lets the account in, it is an ordinary author of its messages.
 */
final readonly class ChatImportAuthor
{
    private function __construct(
        public ?ChatUserInterface $user,
        public ?string $guestExternalId,
        public ?string $guestDisplayName,
        public ?string $authorOnlyScope = null,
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
     * 2.50 (T013): a user the host admits as an author of imported content only, in one scope, for this call. Deny by
     * default: without this mark, a user outside the run's scope or unreachable is skipped (`unknown_author`).
     *
     * @param ChatUserInterface $user The host user (e.g. a disabled account the import created)
     * @param string $scopeKey The scope it may author in; it must be the run's (byte for byte), else the message is skipped
     */
    public static function authorOnly(ChatUserInterface $user, string $scopeKey): self
    {
        return new self($user, null, null, $scopeKey);
    }

    /**
     * 2.50 (T013): whether the host admitted this user as an author only in the scope (byte for byte).
     *
     * @param string $scopeKey The run's scope
     */
    public function isAuthorOnlyIn(string $scopeKey): bool
    {
        return $this->authorOnlyScope !== null && $this->authorOnlyScope === $scopeKey;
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
