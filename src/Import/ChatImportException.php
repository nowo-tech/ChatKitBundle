<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Import;

use RuntimeException;
use Throwable;

/**
 * 2.25 (spec 011): a refusal of the import facade (ChatImportInterface), with a stable reason. Per-item problems never
 * throw: they are counted and listed in the chunk view. `conflict` is the REQ-RUNTIME-003 `CONFLICT_001` case (a lock
 * wait, deadlock or duplicate key that survived the retry): nothing half-done stays, the host retries the same call
 * after {@see self::$retryAfterSeconds}.
 */
final class ChatImportException extends RuntimeException
{
    public const string IMPORT_DISABLED             = 'import_disabled';
    public const string IMPORT_FORBIDDEN            = 'import_forbidden';
    public const string RUN_NOT_FOUND               = 'run_not_found';
    public const string RUN_FINISHED                = 'run_finished';
    public const string RUN_BUSY                    = 'run_busy';
    public const string CHANNEL_NOT_FOUND           = 'channel_not_found';
    public const string CHANNEL_SEALED              = 'channel_sealed';
    public const string CHANNEL_BUSY                = 'channel_busy';
    public const string CHANNEL_HAS_NATIVE_MESSAGES = 'channel_has_native_messages';
    /** 2.39 (spec 024): the name clashes with another channel of the scope, or the key / target is held elsewhere. */
    public const string CHANNEL_CONFLICT = 'channel_conflict';
    /** 2.39 (spec 024): the run's actor may not import into the target channel. */
    public const string TARGET_FORBIDDEN    = 'target_forbidden';
    public const string CHANNELS_NOT_SEALED = 'channels_not_sealed';
    public const string INVALID_EXTERNAL_ID = 'invalid_external_id';
    public const string INVALID_NAME        = 'invalid_name';
    public const string NAME_TAKEN          = 'name_taken';
    public const string UNKNOWN_GUEST       = 'unknown_guest';
    public const string INVALID_BODY        = 'invalid_body';
    public const string INVALID_TIMESTAMP   = 'invalid_timestamp';
    public const string CHUNK_TOO_LARGE     = 'chunk_too_large';
    public const string CONFLICT            = 'conflict';

    /** The REQ-RUNTIME-003 code of {@see self::CONFLICT}. */
    public const string CONFLICT_CODE = 'CONFLICT_001';

    /**
     * @param string $reason One of the constants
     * @param int|null $retryAfterSeconds For `conflict` and `run_busy`: when to try again; null otherwise
     * @param Throwable|null $previous The cause
     * @param string|null $channelUuid 2.39 (spec 024): for `channel_conflict` on a name clash, the uuid of the channel
     *                                 holding the name when the run's actor may choose it as the target; null otherwise
     */
    public function __construct(
        public readonly string $reason,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
        public readonly ?string $channelUuid = null,
    ) {
        parent::__construct('Chat import refused: ' . $reason . ($reason === self::CONFLICT ? ' (' . self::CONFLICT_CODE . ')' : ''), 0, $previous);
    }
}
