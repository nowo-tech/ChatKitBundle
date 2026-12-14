<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Card;

use RuntimeException;
use Throwable;

/**
 * 2.16 (Beacon spec 275): a card action was refused (ChatCardActions); the message is the error code: `not_found`,
 * `card_action_forbidden`, `card_action_invalid_value` or `card_action_failed`. Nothing of ChatKit's was written.
 */
final class ChatCardActionRefused extends RuntimeException
{
    /**
     * @param string $error The error code
     * @param Throwable|null $previous What made the handler fail (`card_action_failed`)
     */
    public function __construct(public readonly string $error, ?Throwable $previous = null)
    {
        parent::__construct($error, 0, $previous);
    }
}
