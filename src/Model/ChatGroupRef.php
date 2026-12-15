<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;

use function is_string;
use function preg_match;
use function strlen;

/**
 * 2.19 (spec 010): an opaque reference to a host group (a user group, a project role …) that a ChatKit-owned channel
 * can name in a membership rule. `type` is 1–32 bytes of `[a-z0-9_]`; `id` follows the ChatChannelKey rule (1–120
 * bytes of UTF-8, no padding, no control or format characters). ChatKit compares refs byte for byte, never folded.
 */
final readonly class ChatGroupRef
{
    /** Longest type, in bytes (the `group_type` column). */
    public const int TYPE_MAX_LENGTH = 32;

    /**
     * @param string $type The host's group type, e.g. `user_group`, `project_role`
     * @param string $id The host's group id, e.g. `<project uuid>:*`
     *
     * @throws InvalidArgumentException When the type or the id breaks the format rule
     */
    public function __construct(
        public string $type,
        public string $id,
    ) {
        if (!self::isValidType($type) || !ChatChannelKey::isValid($id)) {
            throw new InvalidArgumentException('invalid_group');
        }
    }

    /**
     * Whether a value is a usable group type.
     *
     * @param mixed $type The value
     */
    public static function isValidType(mixed $type): bool
    {
        return is_string($type) && strlen($type) <= self::TYPE_MAX_LENGTH && preg_match('/^[a-z0-9_]+$/D', $type) === 1;
    }

    /**
     * The ref as a map key: `type`, a line feed, `id` (neither part can hold a line feed).
     */
    public function key(): string
    {
        return $this->type . "\n" . $this->id;
    }

    /**
     * Whether both refs name the same group, byte for byte.
     *
     * @param self $other The other ref
     */
    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }
}
