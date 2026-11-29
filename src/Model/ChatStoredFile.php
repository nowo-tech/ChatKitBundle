<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;

use function preg_match;

/**
 * 2.12 (spec 008): what a storage answered for stored bytes. The key is what ChatKit keeps on the attachment row and hands
 * back in every {@see ChatStoredFileRef}: 1–36 characters of `[A-Za-z0-9._-]`, never `.` or `..` (a uuid fits). Still never use it as a path segment unchecked.
 */
final readonly class ChatStoredFile
{
    /** Accepted storage keys. */
    public const string KEY_PATTERN = '/^(?!\.{1,2}\z)[A-Za-z0-9._-]{1,36}\z/';

    /**
     * @param string $key The storage's id of the bytes
     * @param int $size Bytes stored
     * @param string $sha256 Lower-case hex SHA-256 of the stored bytes
     *
     * @throws InvalidArgumentException `invalid_storage_key`, `invalid_size` or `invalid_sha256`
     */
    public function __construct(
        public string $key,
        public int $size,
        public string $sha256,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('invalid_storage_key');
        }
        if ($size < 1) {
            throw new InvalidArgumentException('invalid_size');
        }
        if (preg_match('/^[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new InvalidArgumentException('invalid_sha256');
        }
    }
}
