<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use Nowo\ChatKitBundle\Enum\ChatAttachmentKind;

/**
 * 2.12 (spec 008): a clean attachment the reader may see now, as the host's preview provider sees it. The name is user
 * content: escape it wherever it is drawn.
 */
final readonly class ChatAttachmentPreviewSubject
{
    /**
     * @param string $uuid The attachment's public id
     * @param string $conversationUuid Its conversation
     * @param string $messageUuid The message it was sent with
     * @param string $viewerPublicId The reader the preview is for
     * @param string $name Sanitized file name
     * @param string $extension Lower-case extension ('' when none)
     * @param string $mediaType Allow-listed media type
     * @param ChatAttachmentKind $kind What it is
     * @param int $size Bytes
     * @param string $storageKey The storage key of its bytes (a host storage finds its own file by it)
     * @param string $sha256 SHA-256 of the stored bytes, as the storage answered on put() (a cache key for previews)
     */
    public function __construct(
        public string $uuid,
        public string $conversationUuid,
        public string $messageUuid,
        public string $viewerPublicId,
        public string $name,
        public string $extension,
        public string $mediaType,
        public ChatAttachmentKind $kind,
        public int $size,
        public string $storageKey,
        public string $sha256 = '',
    ) {
    }
}
