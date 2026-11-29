<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.12 (spec 008): one page of the files shared in a conversation ({@see \Nowo\ChatKitBundle\Contract\ChatSharedFilesInterface}).
 */
final readonly class ChatSharedFilesPage
{
    /**
     * @param list<ChatAttachmentView> $items Newest message first, files in their message order
     * @param string|null $nextCursor The cursor of the next page; null on the last one
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {
    }
}
