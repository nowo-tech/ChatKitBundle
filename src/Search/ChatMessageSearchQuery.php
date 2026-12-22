<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Search;

use DateTimeImmutable;

use function array_keys;
use function array_map;
use function count;
use function is_string;
use function mb_strlen;
use function preg_match;
use function preg_replace;
use function trim;

/**
 * 1.37: what a viewer searches for: the trimmed text and its words, optional filters (one conversation, one author, a
 * date range, "has a link") and the keyset cursor. Every filter value is client input: the search treats an unknown and
 * a forbidden value alike (no rows). Built through {@see self::create()}, which enforces the length bounds.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class ChatMessageSearchQuery
{
    /** The author filter value meaning "the viewer". */
    public const string ME = 'me';

    /** Longest filter value accepted (a uuid or a public id); longer values match nothing. */
    public const int MAX_FILTER_LENGTH = 64;

    /** 2.20 (CK-MCP-ORIGIN): most conversations an allowed-conversation list may name (one SQL parameter each). */
    public const int MAX_ALLOWED_CONVERSATIONS = 1000;

    /** @var list<string> The words of the text ({@see ChatSearchText::words()}) */
    public array $words;

    /**
     * @param string $text Trimmed text (control characters removed)
     * @param string|null $conversation Uuid of one conversation, or null for every conversation
     * @param string|null $author Public id of the author, {@see self::ME}, or null for any author
     * @param DateTimeImmutable|null $after Only messages created at or after this time
     * @param DateTimeImmutable|null $before Only messages created before this time
     * @param bool $hasLink Only messages with a link
     * @param string|null $cursor Uuid of the last row of the previous page, or null for the first page
     * @param list<string>|null $conversationUuids 2.20 (CK-MCP-ORIGIN): only these conversations (uuids, compared in the
     *                                             SQL with the membership filter, so pages stay exact); null: every
     *                                             conversation the viewer may read; []: none. It only narrows what the
     *                                             viewer may read, never widens it
     */
    private function __construct(
        public string $text,
        public ?string $conversation,
        public ?string $author,
        public ?DateTimeImmutable $after,
        public ?DateTimeImmutable $before,
        public bool $hasLink,
        public ?string $cursor,
        public ?array $conversationUuids = null,
    ) {
        $this->words = ChatSearchText::words($text);
    }

    /**
     * 2.31: a date filter value (`Y-m-d`, the start of that day); null for anything else (the web search and the client
     * API ignore such a value).
     *
     * @param string|null $value The raw value
     *
     * @return DateTimeImmutable|null The day
     */
    public static function day(?string $value): ?DateTimeImmutable
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date === false ? null : $date;
    }

    /**
     * Builds a query, checking the text length.
     *
     * @param string $text The raw text
     * @param int $minLength Shortest trimmed text, in characters
     * @param int $maxLength Longest trimmed text, in characters
     * @param string|null $conversation See the constructor (empty = null)
     * @param string|null $author See the constructor (empty = null)
     * @param DateTimeImmutable|null $after See the constructor
     * @param DateTimeImmutable|null $before See the constructor
     * @param bool $hasLink See the constructor
     * @param string|null $cursor See the constructor (empty = null)
     * @param list<string>|null $conversationUuids 2.20: see the constructor (blank and duplicate entries left out)
     *
     * @throws ChatSearchQueryException When the text is shorter or longer than allowed, or (2.20) the list names more
     *                                  than {@see self::MAX_ALLOWED_CONVERSATIONS} conversations
     *
     * @return self The query
     */
    public static function create(string $text, int $minLength, int $maxLength, ?string $conversation = null, ?string $author = null, ?DateTimeImmutable $after = null, ?DateTimeImmutable $before = null, bool $hasLink = false, ?string $cursor = null, ?array $conversationUuids = null): self
    {
        $allowed = null;
        if ($conversationUuids !== null) {
            $allowed = [];
            foreach ($conversationUuids as $uuid) {
                // A value no conversation can have (blank, too long) is left out: it could only match nothing.
                if (is_string($uuid) && trim($uuid) !== '' && mb_strlen($uuid) <= self::MAX_FILTER_LENGTH) {
                    $allowed[$uuid] = true;
                }
            }
            $allowed = array_keys($allowed);
            if (count($allowed) > self::MAX_ALLOWED_CONVERSATIONS) {
                throw new ChatSearchQueryException(ChatSearchQueryException::TOO_MANY_CONVERSATIONS);
            }
            $allowed = array_map(strval(...), $allowed);
        }
        $text   = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        $length = mb_strlen($text);
        if ($length > $maxLength) {
            throw new ChatSearchQueryException(ChatSearchQueryException::TOO_LONG);
        }
        if ($length < $minLength) {
            throw new ChatSearchQueryException(ChatSearchQueryException::TOO_SHORT);
        }
        $blank = static fn (?string $value): ?string => $value === null || trim($value) === '' ? null : trim($value);

        return new self($text, $blank($conversation), $blank($author), $after, $before, $hasLink, $blank($cursor), $allowed);
    }
}
