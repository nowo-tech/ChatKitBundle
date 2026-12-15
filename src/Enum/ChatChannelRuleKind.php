<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.19 (spec 010): what a membership rule of a ChatKit-owned channel names: one person, or one host group resolved
 * through ChatGroupSourceInterface.
 */
enum ChatChannelRuleKind: string
{
    case User  = 'user';
    case Group = 'group';
}
