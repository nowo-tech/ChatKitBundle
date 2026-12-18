<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportRules;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): a channel of the source: ChatImportInterface::upsertChannel().
 */
final readonly class ChatImportChannel
{
    /**
     * @param string $externalKey The source's channel key (`T024BE7LD:C024BE91L`), unique in the scope
     * @param string $name The source's name (normalised like a ChatKit name; a clash is suffixed, a refused one replaced)
     * @param string|null $topic The description (plain text, cut to 250)
     * @param ChatChannelVisibility $visibility Public or private
     * @param list<ChatImportMember> $members Mapped people (person rules; only added, never removed)
     * @param ChatUserInterface|null $createdBy The mapped creator (audit only)
     * @param DateTimeImmutable|null $createdAt The source's creation time; null for now
     * @param bool $archived Archived in the source: sealed archived for everyone
     *
     * @throws ChatImportException `invalid_external_id`
     */
    public function __construct(
        public string $externalKey,
        public string $name,
        public ?string $topic = null,
        public ChatChannelVisibility $visibility = ChatChannelVisibility::Public,
        public array $members = [],
        public ?ChatUserInterface $createdBy = null,
        public ?DateTimeImmutable $createdAt = null,
        public bool $archived = false,
    ) {
        if (!ChatImportRules::isExternalId($externalKey)) {
            throw new ChatImportException(ChatImportException::INVALID_EXTERNAL_ID);
        }
    }
}
