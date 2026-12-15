<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Search;

use InvalidArgumentException;

/**
 * 1.37: a search text outside the length bounds (`search.min_query_length` / `search.max_query_length`). The code is
 * the API error code; the message never holds the text.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class ChatSearchQueryException extends InvalidArgumentException
{
    public const string TOO_LONG = 'query_too_long';

    public const string TOO_SHORT = 'query_too_short';

    /** 2.20 (CK-MCP-ORIGIN): the allowed-conversation list names more than ChatMessageSearchQuery::MAX_ALLOWED_CONVERSATIONS. */
    public const string TOO_MANY_CONVERSATIONS = 'too_many_conversations';

    /**
     * @param string $errorCode {@see self::TOO_LONG}, {@see self::TOO_SHORT} or (2.20) {@see self::TOO_MANY_CONVERSATIONS}
     */
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct(match ($errorCode) {
            self::TOO_LONG               => 'The search text is too long.',
            self::TOO_MANY_CONVERSATIONS => 'The search names too many conversations.',
            default                      => 'The search text is too short.',
        });
    }
}
