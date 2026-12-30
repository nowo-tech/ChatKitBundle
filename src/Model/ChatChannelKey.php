<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use LogicException;

use function preg_match;
use function preg_quote;
use function str_starts_with;
use function stripos;
use function strlen;
use function substr;

/**
 * The format rule of a channel key (house rule LQ, look-alike keys). A key is compared byte for byte: `project:Acme`,
 * `project:acme` and `project:acme ` are three channels. A key must be 1–120 bytes of valid UTF-8, with no whitespace
 * or separator at either end and no control, format, surrogate, private-use, line or paragraph separator character
 * anywhere. Keys that break the rule are refused, never normalised: ChatAccess::channel() treats them as unknown and
 * ChatService::openChannel() / ChatConversation::channel() throw.
 *
 * 2.51: a new channel cannot take a key that starts with {@see self::SHELF}, in any case ({@see self::isReserved()}). One that
 * exists already keeps working: isValid() refuses only what looks like the key of a hidden conversation.
 */
final class ChatChannelKey
{
    /** Longest key, in bytes (the `channel_key` column length). */
    public const int MAX_LENGTH = 120;

    /**
     * 2.51 (spec 028): prefix of the key of a hidden conversation that holds what the retention passed over (followed by
     * the uuid of the conversation it was written in). Never a usable key, so nothing opens, lists or searches one.
     */
    public const string SHELF = 'chat-kit.held:';

    /** What follows the prefix in the key of a hidden conversation. */
    private const string UUID = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';

    /** No control (Cc), format (Cf), surrogate (Cs), private-use (Co), line (Zl) or paragraph (Zp) separator. */
    private const string FORBIDDEN = '/[\p{Cc}\p{Cf}\p{Cs}\p{Co}\p{Zl}\p{Zp}]/u';

    /** Whitespace or a space separator at the start or the end. */
    private const string PADDED = '/\A[\s\p{Z}]|[\s\p{Z}]\z/u';

    /**
     * Whether the key follows the format rule.
     *
     * @param string $key The channel key
     *
     * @return bool True when the key is usable
     */
    public static function isValid(string $key): bool
    {
        return $key !== ''
            && strlen($key) <= self::MAX_LENGTH
            && preg_match('/\A' . preg_quote(self::SHELF, '/') . self::UUID . '\z/i', $key) !== 1
            && preg_match('//u', $key) === 1
            && preg_match(self::FORBIDDEN, $key) === 0
            && preg_match(self::PADDED, $key) === 0;
    }

    /**
     * 2.51 (spec 028): whether this is the key of a hidden conversation: the exact prefix and a uuid. A channel an
     * application named `chat-kit.held:ops` before 2.51 is not one.
     *
     * @param string $key The channel key
     *
     * @return bool True for the key of a hidden conversation
     */
    public static function isShelf(string $key): bool
    {
        return str_starts_with($key, self::SHELF) && preg_match('/\A' . self::UUID . '\z/i', substr($key, strlen(self::SHELF))) === 1;
    }

    /**
     * 2.51 (spec 028): whether the key starts with ChatKit's own prefix, in any case. No new channel can take one.
     *
     * @param string $key The channel key
     *
     * @return bool True for a reserved key
     */
    public static function isReserved(string $key): bool
    {
        return stripos($key, self::SHELF) === 0;
    }

    /**
     * Refuses a key a new channel cannot have: one that does not follow the format rule, or (2.51) a reserved one.
     *
     * @param string $key The channel key
     *
     * @throws LogicException When the key is not usable
     */
    public static function assertValid(string $key): void
    {
        if (self::isReserved($key)) {
            throw new LogicException('A channel key must not start with "' . self::SHELF . '", in any case: ChatKit uses that prefix.');
        }
        if (!self::isValid($key)) {
            throw new LogicException('A channel key must be 1–120 bytes of UTF-8, with no whitespace at either end and no control or format characters.');
        }
    }
}
