<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;

use function is_string;
use function preg_match;

/**
 * 2.20 (CK-MCP-ORIGIN, Beacon D-20261214-08): the origin of a message — a short slug the host passes when something
 * other than the person typed it (`mcp` for an AI agent over MCP, `api`, `import`, …); null means a person typed it.
 * Stored on the message (`origin`, kept for good) and on its latest edit (`edited_origin`), shown to every reader as a
 * "via agent" badge.
 *
 * An origin is a label, never a credential: ChatKit never reads it for an authorisation decision, and a host must not
 * either (the author is who the message says; the origin only says how they wrote it).
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class ChatMessageOrigin
{
    /** A lower-case letter, then up to 31 lower-case letters, digits, `_` or `-` (32 characters at most). */
    public const string PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/D';

    /** The column length. */
    public const int MAX_LENGTH = 32;

    /** The error code of a refused value (InvalidArgumentException message, as the other write refusals). */
    public const string INVALID = 'invalid_origin';

    /** The host's MCP server (Beacon spec 278). */
    public const string MCP = 'mcp';

    /**
     * The origin as given, or null; refuses anything that is not a slug (before any write).
     *
     * @param string|null $origin The host's value
     *
     * @throws InvalidArgumentException `invalid_origin` for a value outside {@see self::PATTERN}
     *
     * @return string|null The origin
     */
    public static function check(?string $origin): ?string
    {
        if ($origin !== null && preg_match(self::PATTERN, $origin) !== 1) {
            throw new InvalidArgumentException(self::INVALID);
        }

        return $origin;
    }

    /**
     * Whether a stored value is a valid slug (a row written by hand is shown only when it is).
     *
     * @param mixed $origin The value
     *
     * @return bool True for a valid slug
     */
    public static function isValid(mixed $origin): bool
    {
        return is_string($origin) && preg_match(self::PATTERN, $origin) === 1;
    }
}
