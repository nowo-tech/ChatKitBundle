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
    /** 2.45: `replace` without ChatHistoryReplacePolicyInterface, or refused by it ({@see self::$hostReason}). */
    public const string REPLACE_FORBIDDEN = 'replace_forbidden';
    /** 2.45: importMessages() / sealChannel() of a `replace` channel before its clear finished (advanceChannel()). */
    public const string CHANNEL_CLEARING = 'channel_clearing';
    /** 2.45: a later upsert of the run's channel asks another `nativeMode`. */
    public const string MODE_CHANGED = 'mode_changed';

    /** 2.47: the key's channel is of another kind than the input asks (ChatImportChannel::$direct). */
    public const string KIND_CHANGED = 'kind_changed';

    /** 2.47: the key's imported direct conversation is hidden by the host (ChatImportedDirectChannelsInterface::hide()). */
    public const string CHANNEL_HELD = 'channel_held';

    /** 2.47: the key's imported direct conversation was discarded by the host; it is never imported again. */
    public const string CHANNEL_DISCARDED = 'channel_discarded';

    /** 2.39 (spec 024): {@see self::$conflictReason} of a `channel_conflict`: another channel of the scope holds the name. */
    public const string CONFLICT_NAME_TAKEN = 'name_taken';
    /** 2.39 (spec 024): {@see self::$conflictReason}: another external key already imports into the target channel. */
    public const string CONFLICT_KEY_IN_USE = 'key_in_use';
    /** 2.39 (spec 024): {@see self::$conflictReason}: this key is being imported into another channel right now. */
    public const string CONFLICT_KEY_IMPORTING = 'key_importing';

    /** The REQ-RUNTIME-003 code of {@see self::CONFLICT}. */
    public const string CONFLICT_CODE = 'CONFLICT_001';

    /**
     * @param string $reason One of the constants
     * @param int|null $retryAfterSeconds For `conflict` and `run_busy`: when to try again; null otherwise
     * @param Throwable|null $previous The cause
     * @param string|null $channelUuid 2.39 (spec 024): for `channel_conflict` on a name clash, the uuid of the channel
     *                                 holding the name when the run's actor may choose it as the target; null otherwise
     * @param string|null $conflictReason 2.39 (spec 024): for `channel_conflict`, why: `name_taken`, `key_in_use` or
     *                                    `key_importing` (the CONFLICT_* constants); null for every other reason
     * @param bool|null $archived 2.39 (spec 024): for a `name_taken` conflict, whether the channel holding the name is
     *                            archived, only when the run's actor can see that channel or may choose it as the
     *                            target; null otherwise (as for the uuid)
     * @param string|null $hostReason 2.45: for `replace_forbidden`, the reason of the host's port (`legal_hold` …);
     *                                null otherwise
     */
    public function __construct(
        public readonly string $reason,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
        public readonly ?string $channelUuid = null,
        public readonly ?string $conflictReason = null,
        public readonly ?bool $archived = null,
        public readonly ?string $hostReason = null,
    ) {
        parent::__construct('Chat import refused: ' . $reason . ($reason === self::CONFLICT ? ' (' . self::CONFLICT_CODE . ')' : '') . ($conflictReason !== null ? ' (' . $conflictReason . ')' : ''), 0, $previous);
    }

    /**
     * 2.39 (spec 024): the refusal as JSON-ready details for a host's own API or UI: always `reason`; `conflictReason`,
     * `channelUuid`, `archived`, `retryAfterSeconds` and (2.45) `hostReason` only when set.
     *
     * @return array{reason: string, conflictReason?: string, channelUuid?: string, archived?: bool, retryAfterSeconds?: int, hostReason?: string}
     */
    public function details(): array
    {
        $details = ['reason' => $this->reason];
        if ($this->conflictReason !== null) {
            $details['conflictReason'] = $this->conflictReason;
        }
        if ($this->channelUuid !== null) {
            $details['channelUuid'] = $this->channelUuid;
        }
        if ($this->archived !== null) {
            $details['archived'] = $this->archived;
        }
        if ($this->retryAfterSeconds !== null) {
            $details['retryAfterSeconds'] = $this->retryAfterSeconds;
        }
        if ($this->hostReason !== null) {
            $details['hostReason'] = $this->hostReason;
        }

        return $details;
    }
}
