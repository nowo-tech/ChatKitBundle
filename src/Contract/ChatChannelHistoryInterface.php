<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.45 (contract "merge into native", FR-MG-207, Q-MG-15): the history snapshots of ChatKit-owned channels (the history
 * a `replace` import put aside, in the trash until `channels.trash_days`). Its own interface (Q-MG-20) so that
 * ChatChannelsInterface keeps its 2.44 methods; implemented by the same facade service (ChatChannels) as that one, with
 * the same voters, codes (ChatChannelActionException) and origins.
 *
 * Implemented by ChatKit; hosts consume it. Methods may be added in minor versions — do not implement it in host code
 * (decorate the service instead).
 */
interface ChatChannelHistoryInterface
{
    /**
     * Moves a history snapshot back into the channel: natives come back read with their ids, imported rows stay, merged
     * by time; a snapshot row whose source message the newer import brought again is not restored (the channel keeps
     * the newer row, so the timeline shows the message once) and counts in `skipped`. What hangs on the skipped row
     * goes to the kept one: its replies (under it, or under its thread's root when it is a reply), reactions and saves
     * (a person's duplicate dropped) and its pin (when the kept row has none); the skipped row's own text, link
     * previews and mentions go with it (the kept row has the newer import's version), and so does an author's edit of a
     * row imported before 2.45, with its revisions. A "previous history restored" line is posted
     * and open docks reload (`chat.history_reloaded`). The spec 025 restore rule, on the channel.
     *
     * @param ChatUserInterface $actor Who restores (an admin of the channel or a moderator of its scope)
     * @param string $channelUuid The channel's public uuid
     * @param string $snapshotUuid The snapshot's uuid (historySnapshots())
     * @param ChatChannelOrigin $origin Where the call comes from
     *
     * @throws ChatChannelActionException `not_found`, `channel_busy`
     *
     * @return array{restored: int, skipped: int} The rows moved back, and the snapshot rows the newer import replaced
     */
    public function restoreHistory(ChatUserInterface $actor, string $channelUuid, string $snapshotUuid, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array;

    /**
     * The channel's history snapshots the person may restore, newest first ("Previous histories").
     *
     * @param ChatUserInterface $actor Who asks
     * @param string $channelUuid The channel's public uuid
     *
     * @throws ChatChannelActionException `not_found`
     *
     * @return list<array{uuid: string, replacedAt: string, purgeAt: string, messages: int}>
     */
    public function historySnapshots(ChatUserInterface $actor, string $channelUuid): array;
}
