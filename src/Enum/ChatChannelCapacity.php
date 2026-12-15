<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.19 (spec 010): in which capacity the actor of a channel change acted. A moderator acts through the host policy
 * (ChatChannelPolicyInterface::isModerator()) and is never named to the members.
 */
enum ChatChannelCapacity: string
{
    case Admin     = 'admin';
    case Moderator = 'moderator';
    case Member    = 'member';
    case System    = 'system';
}
