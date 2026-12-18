<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportRules;

/**
 * 2.25 (spec 011): a source person without an account here: ChatImportInterface::upsertGuests().
 */
final readonly class ChatImportGuest
{
    /** The cleaned display name (ChatImportRules::displayName()). */
    public string $displayName;

    /**
     * @param string $externalId The person's id in the source (`U0G9QF9C6`)
     * @param string $displayName The name shown (plain text; the source is added when shown)
     *
     * @throws ChatImportException `invalid_external_id`, or `invalid_name` for an empty name
     */
    public function __construct(
        public string $externalId,
        string $displayName,
    ) {
        if (!ChatImportRules::isExternalId($externalId)) {
            throw new ChatImportException(ChatImportException::INVALID_EXTERNAL_ID);
        }
        $this->displayName = ChatImportRules::displayName($displayName) ?? throw new ChatImportException(ChatImportException::INVALID_NAME);
    }
}
