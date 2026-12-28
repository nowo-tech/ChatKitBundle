<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use RuntimeException;
use Throwable;

/**
 * 2.19 (spec 010): a refused channel action, with the error code, HTTP status and details the web and the client API
 * answer (`{ok: false, error, details}`), and the MCP facade (ChatChannelsInterface) throws as is.
 *
 * Codes: 400 `invalid_body`; 403 `create_forbidden`, `limit_reached`, `manage_forbidden`; 404 `not_found`; 409
 * `name_taken` (details.similarTo and, 2.39, details.archived only when the actor can see that channel), `last_admin`, `channel_conflict`,
 * `archived`, `idempotency_conflict`, `not_member` (2.21: a replayed join after a leave); 422 `invalid_name`
 * (details.reason), `description_length`, `scope_required`,
 * `unknown_member`, `member_not_allowed`, `not_a_person`, `leave_through_group` (details.group), `too_many_rules`,
 * `idempotency_mismatch`. 2.47: 409 `imported_direct_locked` (an imported direct conversation: nobody adds members to
 * it, makes it public, joins, manages, archives or deletes it; a member may only leave).
 */
final class ChatChannelActionException extends RuntimeException
{
    /** 2.47: the code of a change refused on an imported direct conversation. */
    public const string IMPORTED_DIRECT_LOCKED = 'imported_direct_locked';

    /**
     * @param string $error The error code
     * @param int $status The HTTP status
     * @param array<string, mixed> $details Ids and enum values only
     * @param Throwable|null $previous The cause
     */
    public function __construct(
        public readonly string $error,
        public readonly int $status,
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($error, $status, $previous);
    }

    /**
     * 404 `not_found` (unknown, private and not visible, out of scope or context).
     */
    public static function notFound(): self
    {
        return new self('not_found', 404);
    }

    /**
     * 403 `manage_forbidden` (a channel the actor can see but not change).
     */
    public static function forbidden(): self
    {
        return new self('manage_forbidden', 403);
    }

    /**
     * 2.47: 409 `imported_direct_locked` (a change of an imported direct conversation, asked by one of its members).
     */
    public static function importedDirectLocked(): self
    {
        return new self(self::IMPORTED_DIRECT_LOCKED, 409);
    }
}
