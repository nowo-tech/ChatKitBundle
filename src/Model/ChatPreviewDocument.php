<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatAttachmentPreviewProviderInterface;

use function in_array;
use function strlen;

/**
 * 2.12 (spec 008): one preview drawn by a {@see ChatAttachmentPreviewProviderInterface},
 * without an HTTP type in the port (REQ-ARCH-001 rule 3). ChatKit serves it inline with `nosniff`, `private, no-store`,
 * `Cross-Origin-Resource-Policy: same-origin` and a sandbox CSP (the provider's `$policy` only when it is at least as
 * strict, see USAGE). A provider that cannot draw the preview throws instead (the uniform 404).
 */
final readonly class ChatPreviewDocument
{
    /** Image types a preview may be. */
    public const array IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif'];

    /** Largest preview body ChatKit serves (8 MiB). */
    public const int MAX_BYTES = 8_388_608;

    private function __construct(
        public string $body,
        public string $mediaType,
        public ?string $policy,
    ) {
    }

    /**
     * An HTML page without scripts (served `text/html; charset=UTF-8`, framed in `<iframe sandbox="">`).
     *
     * @param string $html The page
     * @param string|null $policy The page's own Content-Security-Policy (e.g. a style hash); null: ChatKit's default
     *
     * @throws InvalidArgumentException When the page is larger than {@see self::MAX_BYTES}
     */
    public static function html(string $html, ?string $policy = null): self
    {
        return new self(self::bounded($html), 'text/html; charset=UTF-8', $policy);
    }

    /**
     * An image (a thumbnail).
     *
     * @param string $bytes The image
     * @param string $mediaType One of {@see self::IMAGE_TYPES}
     *
     * @throws InvalidArgumentException For another type, an empty image or one larger than {@see self::MAX_BYTES}
     */
    public static function image(string $bytes, string $mediaType): self
    {
        if (!in_array($mediaType, self::IMAGE_TYPES, true) || $bytes === '') {
            throw new InvalidArgumentException('ChatPreviewDocument::image() needs a non-empty PNG, JPEG, WebP, GIF or AVIF image.');
        }

        return new self(self::bounded($bytes), $mediaType, null);
    }

    private static function bounded(string $body): string
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new InvalidArgumentException('A preview is at most 8 MiB.');
        }

        return $body;
    }
}
