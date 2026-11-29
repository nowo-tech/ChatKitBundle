<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;

/**
 * 2.12 (spec 008): a new attachment's bytes handed to {@see ChatAttachmentStorageInterface::put()}.
 * ChatKit already checked that the uploader may write in the conversation, sanitized the name and sniffed and
 * allow-listed the type. The file at `$path` is a local regular file ChatKit owns for the call: read it, never move it.
 *
 * The storage may store transformed bytes (for example images with their EXIF data stripped): ChatKit keeps the size
 * and the SHA-256 that `put()` returns (the attachment row, the client API, the scan subject) and never compares them
 * with the upload.
 */
final readonly class ChatAttachmentPut
{
    /**
     * @param string $attachmentUuid The attachment's public id (the row is written after the bytes are stored)
     * @param string $conversationUuid Its conversation
     * @param ChatUserInterface $uploader Who uploads it
     * @param string $path Local regular file with the bytes
     * @param int $size Bytes
     * @param string $name Sanitized file name (user content: never use it as a storage path)
     * @param string $mediaType Allow-listed media type
     * @param ChatStorageTarget $target Where the conversation's files go (ChatAttachmentScopeResolverInterface's answer; empty without a resolver)
     * @param string|null $contextKey The client API context of the upload; null on the web
     * @param string $conversationKind `direct`, `channel` or `support`
     * @param string|null $channelKey The channel's key (a host maps it to its tenant); null outside channels
     */
    public function __construct(
        public string $attachmentUuid,
        public string $conversationUuid,
        public ChatUserInterface $uploader,
        public string $path,
        public int $size,
        public string $name,
        public string $mediaType,
        public ChatStorageTarget $target = new ChatStorageTarget(),
        public ?string $contextKey = null,
        public string $conversationKind = '',
        public ?string $channelKey = null,
    ) {
    }
}
