<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

/**
 * 2.25 (spec 011): a file of an imported message. 2.25.0 does not store files yet (spec 011 phase 2): each one is
 * counted `filesRefused` and listed with the reason `files_not_supported`, and the message is kept.
 */
final readonly class ChatImportFile
{
    /**
     * @param string $externalId The file's id in the source
     * @param string|null $path A local file the worker can read; null when the host could not download it
     * @param string $name The file name
     * @param string|null $mediaType The media type, when known
     * @param int $size The size in bytes
     */
    public function __construct(
        public string $externalId,
        public ?string $path,
        public string $name,
        public ?string $mediaType = null,
        public int $size = 0,
    ) {
    }
}
