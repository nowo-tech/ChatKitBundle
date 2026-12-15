<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;

/**
 * 2.19 (spec 010): a host channel handed to `nowo:chat:channels:import` (ChatChannelImportSourceInterface). The channel
 * keeps its key (which must start with `channels.key_prefix`, e.g. `channel:<uuid>`) and its uuid, so its existing
 * conversation, messages, read cursors and deep links stay. `archivedBy` and `createdBy` may be null (amendment D).
 */
final readonly class ChatChannelImport
{
    /**
     * @param string $key The channel key (kept)
     * @param string $uuid The channel uuid (kept; RFC 4122)
     * @param string $scopeKey The host scope
     * @param string $name The name as the host stores it (normalised; a refused or taken name is renamed, never refused)
     * @param string|null $description The description
     * @param ChatChannelVisibility $visibility Public or private
     * @param DateTimeImmutable|null $archivedAt Archived for everyone since; null when not archived
     * @param ChatUserInterface|null $archivedBy Who archived it; null when unknown
     * @param ChatUserInterface|null $createdBy Who created it; null when unknown
     * @param DateTimeImmutable $createdAt When it was created
     * @param list<ChatChannelImportRule> $rules Its membership rules
     */
    public function __construct(
        public string $key,
        public string $uuid,
        public string $scopeKey,
        public string $name,
        public ?string $description,
        public ChatChannelVisibility $visibility,
        public ?DateTimeImmutable $archivedAt,
        public ?ChatUserInterface $archivedBy,
        public ?ChatUserInterface $createdBy,
        public DateTimeImmutable $createdAt,
        public array $rules,
    ) {
    }
}
