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
}
