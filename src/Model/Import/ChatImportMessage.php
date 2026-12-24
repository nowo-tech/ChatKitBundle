<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportRules;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): one message of the source (top level, or a thread reply with `threadParentExternalId`):
 * ChatImportInterface::importMessages().
 */
final readonly class ChatImportMessage
{
    /**
     * @param string $externalId The message's id in the source (`<channel>:<ts>`), unique in the channel
     * @param ChatImportAuthor $author A mapped user or a guest
     * @param string $body Markdown (converted by the host from the source's format)
     * @param DateTimeImmutable $createdAt The original time
     * @param DateTimeImmutable|null $editedAt The original edit time (the "edited" mark)
     * @param string|null $threadParentExternalId The thread root's external id, for a reply
     * @param list<ChatImportReaction> $reactions Reactions
     * @param list<ChatImportFile> $files Files (2.25.0: counted as refused)
     * @param bool $pinned Pinned in the source
     * @param ChatUserInterface|null $pinnedBy Who pinned it, when mapped
     * @param list<ChatUserInterface> $mentionable The people whose `@[name](publicId)` tokens stay mentions
     * @param bool $broadcast 2.42 (spec 027): a reply the source also sent to the channel (shown in the timeline too);
     *                        ignored on a top-level message; a re-run marks an already-imported reply (false to true only)
     *
     * @throws ChatImportException `invalid_external_id`
     */
    public function __construct(
        public string $externalId,
        public ChatImportAuthor $author,
        public string $body,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $editedAt = null,
        public ?string $threadParentExternalId = null,
        public array $reactions = [],
        public array $files = [],
        public bool $pinned = false,
        public ?ChatUserInterface $pinnedBy = null,
        public array $mentionable = [],
        public bool $broadcast = false,
    ) {
        if (!ChatImportRules::isExternalId($externalId) || ($threadParentExternalId !== null && !ChatImportRules::isExternalId($threadParentExternalId))) {
            throw new ChatImportException(ChatImportException::INVALID_EXTERNAL_ID);
        }
    }
}
