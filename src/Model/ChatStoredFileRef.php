<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.12 (spec 008): the stored bytes of one attachment, as ChatKit names them to its storage: the key the storage answered
 * on `put()`, with the attachment and its conversation (a host storage maps the conversation to its tenant bucket).
 */
final readonly class ChatStoredFileRef
{
    /**
     * @param string $key The storage key ({@see ChatStoredFile::$key})
     * @param string $attachmentUuid The attachment's public id
     * @param string $conversationUuid Its conversation
     */
    public function __construct(
        public string $key,
        public string $attachmentUuid,
        public string $conversationUuid,
    ) {
    }
}
