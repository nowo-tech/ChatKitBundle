<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;

use function base64_decode;
use function base64_encode;
use function preg_match;
use function rtrim;
use function strlen;
use function strtr;

/**
 * 2.4 (client API v1): the opaque cursor of the conversation list — the position after the last conversation a page
 * scanned (its last activity and id, newest first). Base64url of `v1.<Y-m-d\TH:i:s>.<id>`: the wall-clock time as the
 * database stores it, so the next query compares exactly what it reads. 2.13: the mentions feed has its own cursor
 * (`m1.`, a mention's time and id); 2.31: message search too (`s1.`, a message id); 2.32: the Saved list (`b1.`, a saved row id); none is accepted for another. Pure functions.
 *
 * @internal
 */
final class ChatClientCursor
{
    private const string FORMAT = 'Y-m-d\TH:i:s';

    /** The decoded cursor: `v1.<date>T<time>.<id>`. */
    private const string PATTERN = '/^v1\.(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})\.([1-9]\d{0,18})$/D';

    /** 2.31: the decoded cursor of message search, `s1.<id>`. */
    private const string SEARCH_PATTERN = '/^s1\.([1-9]\d{0,17})$/D';

    /** 2.32: the decoded cursor of the Saved list, `b1.<saved row id>`. */
    private const string SAVED_PATTERN = '/^b1\.([1-9]\d{0,17})$/D';

    /** 2.13: the decoded cursor of the mentions feed, `m1.<date>T<time>.<id>` (never read as a conversation cursor). */
    private const string MENTION_PATTERN = '/^m1\.(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})\.([1-9]\d{0,18})$/D';

    /**
     * The cursor after a conversation.
     *
     * @param ChatConversation $conversation The last conversation scanned
     *
     * @return string The cursor
     */
    public static function after(ChatConversation $conversation): string
    {
        return self::encode('v1', $conversation->getLastMessageAt(), (int) $conversation->getId());
    }

    /**
     * 2.13: the cursor of the mentions feed after a mention (its time and id, newest first).
     *
     * @param ChatMessageMention $mention The last mention scanned
     *
     * @return string The cursor
     */
    public static function afterMention(ChatMessageMention $mention): string
    {
        return self::encode('m1', $mention->getCreatedAt(), (int) $mention->getId());
    }

    /**
     * 2.13: reads a cursor of the mentions feed.
     *
     * @param string $cursor A cursor from afterMention()
     *
     * @return array{DateTimeImmutable, int}|null The mention time and id; null when it is not a valid mentions cursor
     */
    public static function readMention(string $cursor): ?array
    {
        return self::decode($cursor, self::MENTION_PATTERN);
    }

    /**
     * 2.31: the cursor of message search (`GET search/messages`): the id the next page starts before. Never read as a
     * conversation or mentions cursor.
     *
     * @param int $id The message id (ChatMessageSearchRun::$nextId)
     *
     * @return string The cursor
     */
    public static function search(int $id): string
    {
        return rtrim(strtr(base64_encode('s1.' . $id), '+/', '-_'), '=');
    }

    /**
     * 2.31: reads a cursor of message search.
     *
     * @param string $cursor A cursor from search()
     *
     * @return int|null The id; null when it is not a valid search cursor
     */
    public static function readSearch(string $cursor): ?int
    {
        return self::decodeId($cursor, self::SEARCH_PATTERN);
    }

    /**
     * 2.32: the cursor of the Saved list (`GET saved`): the saved row id the next page starts before. Never read as
     * another list's cursor.
     *
     * @param int $id The saved row id (ChatMessageActions::savedPage()'s `next`)
     *
     * @return string The cursor
     */
    public static function saved(int $id): string
    {
        return rtrim(strtr(base64_encode('b1.' . $id), '+/', '-_'), '=');
    }

    /**
     * 2.32: reads a cursor of the Saved list.
     *
     * @param string $cursor A cursor from saved()
     *
     * @return int|null The saved row id; null when it is not a valid Saved list cursor
     */
    public static function readSaved(string $cursor): ?int
    {
        return self::decodeId($cursor, self::SAVED_PATTERN);
    }

    private static function decodeId(string $cursor, string $pattern): ?int
    {
        if ($cursor === '' || strlen($cursor) > 64 || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($decoded === false || preg_match($pattern, $decoded, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    /**
     * Reads a cursor.
     *
     * @param string $cursor A cursor from after()
     *
     * @return array{DateTimeImmutable, int}|null The last activity and id; null when it is not a valid cursor
     */
    public static function read(string $cursor): ?array
    {
        return self::decode($cursor, self::PATTERN);
    }

    private static function encode(string $version, DateTimeImmutable $time, int $id): string
    {
        return rtrim(strtr(base64_encode($version . '.' . $time->format(self::FORMAT) . '.' . $id), '+/', '-_'), '=');
    }

    /**
     * @return array{DateTimeImmutable, int}|null
     */
    private static function decode(string $cursor, string $pattern): ?array
    {
        if ($cursor === '' || strlen($cursor) > 64 || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($decoded === false || preg_match($pattern, $decoded, $match) !== 1) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $match[1]);
        if ($time === false || $time->format(self::FORMAT) !== $match[1]) {
            return null;
        }

        return [$time, (int) $match[2]];
    }
}
