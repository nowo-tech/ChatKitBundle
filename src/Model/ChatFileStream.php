<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use Closure;
use InvalidArgumentException;
use LogicException;

use function fclose;
use function feof;
use function fread;
use function get_resource_type;
use function is_resource;
use function min;
use function sprintf;
use function strlen;

/**
 * 2.7 (spec 259): a bounded, read-only stream of one stored attachment, handed to the host's scanner
 * ({@see ChatScanSubject::$stream}). At most {@see self::$size} bytes are returned. The scanner must not keep it (or the
 * bytes) after `scan()` returns; ChatKit closes it in a `finally` either way. Not cloneable, not serializable: nothing
 * outlives the call (FrankenPHP worker mode).
 */
final class ChatFileStream
{
    /** @var (Closure(int): string)|null */
    private ?Closure $read;

    /** @var (Closure(): bool)|null */
    private ?Closure $eof;

    /** @var (Closure(): void)|null */
    private ?Closure $close;

    /**
     * @param int $size Bytes of the stream
     * @param Closure(int): string $read Up to n more bytes ('' at the end)
     * @param Closure(): bool $eof Whether every byte was read
     * @param Closure(): void $close Releases the source
     *
     * @internal Built by ChatKit; host storages use {@see self::fromResource()}
     */
    public function __construct(
        public readonly int $size,
        Closure $read,
        Closure $eof,
        Closure $close,
    ) {
        $this->read  = $read;
        $this->eof   = $eof;
        $this->close = $close;
    }

    /**
     * 2.12 (spec 008, BC promise): a stream over an open, readable resource (for a host ChatAttachmentStorageInterface,
     * e.g. a filesystem or object-store read stream). At most `$size` bytes are returned; the resource is closed with the
     * stream (by ChatKit, or when it is destroyed).
     *
     * @param resource $stream An open, readable stream
     * @param int $size Bytes of the stored file (0 or more)
     *
     * @throws InvalidArgumentException When `$stream` is not an open stream resource or `$size` is negative
     */
    public static function fromResource(mixed $stream, int $size): self
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream' || $size < 0) {
            throw new InvalidArgumentException('ChatFileStream::fromResource() needs an open stream and a size of 0 or more.');
        }
        $left = $size;

        return new self(
            $size,
            static function (int $length) use ($stream, &$left): string {
                if ($left <= 0 || $length < 1 || feof($stream)) {
                    return '';
                }
                $chunk = fread($stream, min($length, $left));
                $chunk = $chunk === false ? '' : $chunk;
                $left -= strlen($chunk);

                return $chunk;
            },
            static function () use ($stream, &$left): bool {
                return $left <= 0 || !is_resource($stream) || feof($stream);
            },
            static function () use ($stream): void {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            },
        );
    }

    /**
     * Closes the source if nobody did.
     */
    // @igor-ignore - Per-call read stream (a value object handed to the scanner, never a service).
    public function __destruct()
    {
        $this->close();
    }

    /**
     * Up to `$length` more bytes; '' at the end.
     *
     * @throws LogicException When the stream is closed
     */
    public function read(int $length = 65536): string
    {
        $read = $this->read ?? throw new LogicException('The chat file stream is closed.');

        return $read($length);
    }

    /**
     * Whether every byte was read (true once closed).
     */
    public function eof(): bool
    {
        return !$this->eof instanceof Closure || ($this->eof)();
    }

    /**
     * Releases the source. Idempotent.
     */
    public function close(): void
    {
        $close = $this->close;
        // @igor-ignore - Per-call read stream (a value object handed to the scanner, never a service).
        $this->read = $this->eof = $this->close = null;
        if ($close instanceof Closure) {
            $close();
        }
    }

    /**
     * @throws LogicException Always: two readers would split the bytes
     */
    public function __clone()
    {
        throw new LogicException(sprintf('%s cannot be cloned.', self::class));
    }

    /**
     * @throws LogicException Always
     *
     * @return array<never, never>
     */
    public function __serialize(): array
    {
        throw new LogicException(sprintf('%s cannot be serialized.', self::class));
    }
}
