<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.19 (spec 010): the host's answer to "may this person create a channel in this scope?"
 * (ChatChannelPolicyInterface::canCreate()). `reason` is `forbidden` or `limit_reached` when refused.
 */
final readonly class ChatChannelDecision
{
    public const string FORBIDDEN     = 'forbidden';
    public const string LIMIT_REACHED = 'limit_reached';

    private function __construct(
        public bool $allowed,
        public ?string $reason,
    ) {
    }

    /**
     * Allowed.
     */
    public static function allow(): self
    {
        return new self(true, null);
    }

    /**
     * Refused: not allowed to create channels in the scope.
     */
    public static function forbidden(): self
    {
        return new self(false, self::FORBIDDEN);
    }

    /**
     * Refused: allowed, but the plan's limit is reached.
     */
    public static function limitReached(): self
    {
        return new self(false, self::LIMIT_REACHED);
    }
}
