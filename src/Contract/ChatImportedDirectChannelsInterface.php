<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Channel\ChatImportedDirectException;
use Nowo\ChatKitBundle\Model\ChatImportedDirectChannelView;
use Nowo\ChatKitBundle\Model\ChatImportedDirectDiscardResult;

/**
 * 2.47: host and system operations on imported direct conversations (ChatChannelKind::ImportedDirect: a direct or
 * group conversation an import brought in as a private channel). No member actor: the host authorizes the call in its
 * own use case (an operator command, a consent workflow). Only ever acts on an imported direct conversation: any other
 * channel answers `not_found`.
 *
 * - **Hide / unhide**: the conversation exists for nobody while hidden, its members included (lists, counts, search,
 *   mentions, saved messages, notifications, realtime, the client API and the MCP facade leave it out; open docks drop
 *   it). Nothing is deleted.
 * - **Discard**: deletes it for good, safe for a channel ChatKit owns: its messages, files (StorageKit objects after the
 *   commit), reactions, mentions, saved rows, members and the channel row; its import mapping becomes a tombstone, so a
 *   later import of the same source key is refused (`channel_discarded`). Bounded units of work; call it again until
 *   isDone() (the trash purge, `nowo:chat:purge`, also finishes a discard that began).
 * - **Mark**: tells ChatKit which already imported channels were direct conversations (they become private and locked).
 *
 * Idempotent and safe under concurrency (REQ-RUNTIME-003): every unit locks the channel row first (by primary key),
 * then its conversation, and reads the state again under them; a repeated call changes nothing and answers the same.
 * Audited with ChatChannelChangedEvent `hidden` / `unhidden` / `discarded` (then `purged` and
 * ChatConversationDeletedEvent when the last rows go): origin `system`, the operator's reference as `actorRef`, counts
 * and the reason only in `details`.
 *
 * Implemented by ChatKit; hosts consume it. Methods may be added in minor versions — do not implement it in host code
 * (decorate the service instead).
 */
interface ChatImportedDirectChannelsInterface
{
    /** The most rows of one list() page. */
    public const int LIST_MAX = 200;

    /** The most keys of one markImportedDirect() call. */
    public const int MARK_MAX = 500;

    /**
     * The imported direct conversations of a scope (hidden ones and ones being discarded included), oldest first.
     *
     * @param string $scopeKey The scope
     * @param string|null $afterUuid The last uuid of the previous page; null for the first
     * @param int $limit At most this many (1 to LIST_MAX)
     * @param bool|null $held 2.48: true for the hidden ones only, false for the visible ones only, null for all (the
     *                        cursor works the same with each)
     *
     * @throws ChatImportedDirectException `not_found` (an unknown cursor)
     *
     * @return list<ChatImportedDirectChannelView>
     */
    public function list(string $scopeKey, ?string $afterUuid = null, int $limit = 100, ?bool $held = null): array;

    /**
     * One imported direct conversation (hidden or being discarded too); null when there is none with this uuid.
     *
     * @param string $channelUuid The channel's public uuid (compared byte for byte)
     */
    public function get(string $channelUuid): ?ChatImportedDirectChannelView;

    /**
     * Hides it from everyone, its members included.
     *
     * @param string $channelUuid The channel's public uuid
     * @param string|null $operatorRef Who asked, for the audit (`actorRef`; at most 191 characters); null for the system
     * @param string|null $reason Why, for the audit (`[a-z0-9_]{1,40}`, e.g. `consent_pending`); null for none
     *
     * @throws ChatImportedDirectException `not_found`, `channel_busy`, `invalid_argument`
     *
     * @return bool True when this call hid it; false when it was hidden already
     */
    public function hide(string $channelUuid, ?string $operatorRef = null, ?string $reason = null): bool;

    /**
     * Shows it again to its members.
     *
     * @param string $channelUuid The channel's public uuid
     * @param string|null $operatorRef Who asked, for the audit; null for the system
     * @param string|null $reason Why, for the audit (`[a-z0-9_]{1,40}`); null for none
     *
     * @throws ChatImportedDirectException `not_found`, `channel_busy`, `invalid_argument`
     *
     * @return bool True when this call showed it; false when it was not hidden
     */
    public function unhide(string $channelUuid, ?string $operatorRef = null, ?string $reason = null): bool;

    /**
     * Discards it for good (hidden or not), in at most `$maxBatches` units of work. The first call puts it out of
     * everyone's sight at once and for good (never restorable); every call deletes more until nothing is left.
     *
     * 2.51: a call that a hold stops (ChatPurgeHoldInterface) answers `discarding` with the reason
     * ChatRefusalReason::Held. Do not call again in a loop then: nothing changes until the hold ends.
     *
     * @param string $channelUuid The channel's public uuid
     * @param string|null $operatorRef Who asked, for the audit; null for the system
     * @param string|null $reason Why, for the audit (`[a-z0-9_]{1,40}`, e.g. `consent_refused`); null for none
     * @param int $maxBatches The most units of work of this call (at least 1)
     *
     * @throws ChatImportedDirectException `not_found` (another kind of channel), `channel_busy`, `invalid_argument`
     */
    public function discard(string $channelUuid, ?string $operatorRef = null, ?string $reason = null, int $maxBatches = 20): ChatImportedDirectDiscardResult;

    /**
     * Marks channels imported before 2.47 as imported direct conversations, by the source keys they were imported from
     * (a backfill: the host knows which of its keys were direct or group conversations). Each becomes private and
     * locked, and its name stops holding a name (a name people choose never clashes with it). Skipped (not counted):
     * keys that map to no channel of the scope or to one in the trash; a channel the import did not create (an existing
     * channel an import only wrote into, `targetChannelUuid`); a channel with a group rule (a group could widen it:
     * remove the group rules first); a channel an import is writing now (as hide and discard). Idempotent.
     *
     * @param string $scopeKey The scope the keys were imported into
     * @param list<string> $externalKeys The source keys (at most MARK_MAX)
     *
     * @throws ChatImportedDirectException `invalid_argument` (too many keys)
     *
     * @return int The channels this call marked
     */
    public function markImportedDirect(string $scopeKey, array $externalKeys): int;
}
