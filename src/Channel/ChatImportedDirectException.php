<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use RuntimeException;

/**
 * 2.47: a refusal of ChatImportedDirectChannelsInterface, with a stable reason.
 *
 * - `not_found`: no imported direct conversation has this uuid (another kind of channel, one in the trash, a shadow
 *   row, another scope's key …);
 * - `channel_busy`: an import is writing it (finish or discard that run first);
 * - `invalid_argument`: a reason, an operator reference or a list of keys that breaks the documented format.
 */
final class ChatImportedDirectException extends RuntimeException
{
    public const string NOT_FOUND        = 'not_found';
    public const string CHANNEL_BUSY     = 'channel_busy';
    public const string INVALID_ARGUMENT = 'invalid_argument';

    /**
     * @param string $reason One of the constants
     */
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct('Imported direct conversation: ' . $reason);
    }
}
