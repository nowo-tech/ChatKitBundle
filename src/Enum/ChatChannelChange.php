<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.19 (spec 010): what ChatChannelChangedEvent reports.
 */
enum ChatChannelChange: string
{
    case Created            = 'created';
    case Renamed            = 'renamed';
    case DescriptionChanged = 'description_changed';
    case VisibilityChanged  = 'visibility_changed';
    case Archived           = 'archived';
    case Unarchived         = 'unarchived';
    case MemberAdded        = 'member_added';
    case MemberRemoved      = 'member_removed';
    case RoleChanged        = 'role_changed';
    case Joined             = 'joined';
    case Left               = 'left';
    case Imported           = 'imported';
    // 2.40 (spec 025): put in the trash, taken out of it, purged for good (details: counts only).
    case Deleted  = 'deleted';
    case Restored = 'restored';
    case Purged   = 'purged';

    /** 2.45 (FR-MG-204): a `replace` import swapped the channel's history (counts and the snapshot uuid only). */
    case HistoryReplaced = 'history_replaced';

    /** 2.45 (FR-MG-207): a history snapshot was moved back into its channel. */
    case HistoryRestored = 'history_restored';
    /**
     * 2.47: an imported direct conversation hidden from everyone, shown again, or discarded for good by the host
     * (ChatImportedDirectChannelsInterface; origin `system`, details: counts and the host's reason only).
     */
    case Hidden    = 'hidden';
    case Unhidden  = 'unhidden';
    case Discarded = 'discarded';
}
