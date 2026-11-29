<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;

use function in_array;

/**
 * 2.12 (spec 008): how the preview of one attachment is shown in the message. `frame`: an `<iframe sandbox="">` with
 * `referrerpolicy="no-referrer"` (a page drawn without scripts: PDF pages as images, tables, text); `image`: an `<img>`
 * with a lightbox. The width and height reserve the space (no layout shift); null lets the client pick.
 */
final readonly class ChatAttachmentPreview
{
    public const string FRAME = 'frame';
    public const string IMAGE = 'image';

    /** Largest accepted width or height (CSS pixels). */
    public const int MAX_DIMENSION = 4096;

    /**
     * @param string $mode {@see self::FRAME} or {@see self::IMAGE}
     * @param int|null $width Intrinsic width (1–4096) or null
     * @param int|null $height Intrinsic height (1–4096) or null
     *
     * @throws InvalidArgumentException `invalid_preview`
     */
    public function __construct(
        public string $mode,
        public ?int $width = null,
        public ?int $height = null,
    ) {
        if (!in_array($mode, [self::FRAME, self::IMAGE], true)
            || ($width !== null && ($width < 1 || $width > self::MAX_DIMENSION))
            || ($height !== null && ($height < 1 || $height > self::MAX_DIMENSION))) {
            throw new InvalidArgumentException('invalid_preview');
        }
    }
}
