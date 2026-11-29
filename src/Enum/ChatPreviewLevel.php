<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

use function is_string;

/**
 * 2.11: how much a notification preview of a message shows, ordered `none` < `sender` < `text`.
 *
 * - `none`: nothing about the message (the client shows a generic "New message");
 * - `sender`: who wrote it and where (a channel's name, or "direct message");
 * - `text`: also the first characters of the text, as the viewer may read it, and how many files it has (never their
 *   names).
 *
 * The level a viewer gets is the stricter of the level the client asks for and the host's maximum for the conversation
 * ({@see self::clamp()}).
 */
enum ChatPreviewLevel: string
{
    case None   = 'none';
    case Sender = 'sender';
    case Text   = 'text';

    /**
     * The level of a query value; anything unknown (or absent) is `none`, never an error, so an older or a newer client
     * is never shown more than it asked for.
     *
     * @param mixed $value The raw query value
     *
     * @return self The level
     */
    public static function fromQuery(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::None) : self::None;
    }

    /**
     * The order of the level: 0 (`none`), 1 (`sender`), 2 (`text`).
     *
     * @return int The rank
     */
    public function rank(): int
    {
        return match ($this) {
            self::None   => 0,
            self::Sender => 1,
            self::Text   => 2,
        };
    }

    /**
     * The stricter of the two levels.
     *
     * @param self $other The other level
     *
     * @return self The level that shows less
     */
    public function stricterOf(self $other): self
    {
        return $other->rank() < $this->rank() ? $other : $this;
    }

    /**
     * This level capped at a maximum; null means no maximum.
     *
     * @param self|null $maximum The host's maximum
     *
     * @return self The effective level
     */
    public function clamp(?self $maximum): self
    {
        return $maximum instanceof self ? $this->stricterOf($maximum) : $this;
    }
}
