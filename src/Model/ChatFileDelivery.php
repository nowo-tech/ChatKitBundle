<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use Closure;
use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;

use function preg_match;
use function sprintf;
use function strlen;

/**
 * 2.12 (spec 008): how a {@see ChatAttachmentStorageInterface} delivers one checked
 * download, without an HTTP type in the port (REQ-ARCH-001 rule 3). ChatKit turns it into the response and adds its own
 * headers to streamed bytes (the allow-listed `Content-Type`, `nosniff`, `private, no-store`, the sandbox CSP,
 * `Referrer-Policy` and the `Content-Disposition`; a redirect target sends its own); a storage that cannot deliver throws instead (the uniform 404).
 *
 * - {@see self::redirect()}: a short-lived storage URL (`302`, no body).
 * - {@see self::stream()}: every byte (`200`).
 * - {@see self::partial()}: one byte range (`206`), when the storage honours `ChatFileDeliveryRequest::$range`.
 */
final class ChatFileDelivery
{
    public const string REDIRECT = 'redirect';
    public const string BYTES    = 'bytes';

    /**
     * @param Closure(Closure(string): void): void|null $body Writes the bytes chunk by chunk
     */
    private function __construct(
        public readonly string $mode,
        public readonly int $status,
        public readonly ?string $location,
        public readonly ?int $length,
        public readonly ?string $contentRange,
        private ?Closure $body,
    ) {
    }

    /**
     * A redirect to a short-lived storage URL (e.g. a pre-signed bucket URL valid for at most
     * `ChatFileDeliveryRequest::$ttlSeconds`). The target serves the bytes with its own headers: it must send the
     * request's media type, `nosniff`, `Content-Disposition: attachment`, `no-store` and a sandbox CSP.
     *
     * @param string $location An absolute `https://` or `http://` URL, or a root-relative path of the host (`/…`, never
     *                         `//…`), printable ASCII only (no white space, backslash, control or non-ASCII character)
     *
     * @throws InvalidArgumentException When `$location` is not such a URL
     */
    public static function redirect(string $location): self
    {
        if (strlen($location) > 8192 || preg_match('~^(?:https?://[^\s/?#\\\\]+(?:[/?#][^\s\\\\]*)?|/(?![/\\\\])[^\s\\\\]*)\z~i', $location) !== 1 || preg_match('/[^\x21-\x7e]/', $location) === 1) {
            throw new InvalidArgumentException('ChatFileDelivery::redirect() needs an absolute http(s) URL or a root-relative path.');
        }

        return new self(self::REDIRECT, 302, $location, null, null, null);
    }

    /**
     * Every byte of the stored file (`200`); the stream is read to its end and closed.
     */
    public static function stream(ChatFileStream $stream): self
    {
        return new self(self::BYTES, 200, null, $stream->size, null, self::copy($stream));
    }

    /**
     * One byte range (`206`): `$stream` yields exactly the bytes `$first`–`$last` (inclusive) of a file of `$total` bytes.
     *
     * @throws InvalidArgumentException When the range is not inside the file or does not match the stream's size
     */
    public static function partial(ChatFileStream $stream, int $first, int $last, int $total): self
    {
        if ($first < 0 || $last < $first || $last >= $total || $stream->size !== $last - $first + 1) {
            throw new InvalidArgumentException('ChatFileDelivery::partial() needs a range inside the file and a stream of its length.');
        }

        return new self(self::BYTES, 206, null, $stream->size, sprintf('bytes %d-%d/%d', $first, $last, $total), self::copy($stream));
    }

    /**
     * A body written chunk by chunk by a push-based source (ChatKit's StorageKit adapter).
     *
     * @param Closure(Closure(string): void): void $writer Calls the given closure with each chunk
     * @param int $status 200 or 206
     * @param string|null $contentRange The `Content-Range` of a 206
     *
     * @throws InvalidArgumentException When the status is not 200 / 206, or a 206 has no range
     *
     * @internal
     */
    public static function written(Closure $writer, int $status, int $length, ?string $contentRange = null): self
    {
        if (($status !== 200 && $status !== 206) || ($status === 206) !== ($contentRange !== null) || $length < 0
            || ($contentRange !== null && preg_match('~^bytes \d{1,19}-\d{1,19}/\d{1,19}\z~', $contentRange) !== 1)) {
            throw new InvalidArgumentException('ChatFileDelivery::written() needs 200, or 206 with a byte range.');
        }

        return new self(self::BYTES, $status, null, $length, $contentRange, $writer);
    }

    /** Whether ChatKit answers with a redirect. */
    public function isRedirect(): bool
    {
        return $this->mode === self::REDIRECT;
    }

    /**
     * Writes the bytes (once).
     *
     * @param Closure(string): void $write Receives each chunk
     *
     * @throws LogicException For a redirect, or when the bytes were already written
     */
    public function writeTo(Closure $write): void
    {
        $body = $this->body ?? throw new LogicException('This delivery has no bytes to write (a redirect, or already written).');
        // @igor-ignore - a per-call value (one delivery, written once), not shared service state.
        $this->body = null;
        $body($write);
    }

    /**
     * @return Closure(Closure(string): void): void
     */
    private static function copy(ChatFileStream $stream): Closure
    {
        return static function (Closure $write) use ($stream): void {
            try {
                while (!$stream->eof()) {
                    $chunk = $stream->read(65_536);
                    if ($chunk === '') {
                        break;
                    }
                    $write($chunk);
                }
            } finally {
                $stream->close();
            }
        };
    }
}
