<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.19 (spec 010): the role of a membership rule of a ChatKit-owned channel. Only person rules can be `admin`; group
 * rules are always `member`.
 */
enum ChatChannelRole: string
{
    case Admin  = 'admin';
    case Member = 'member';
}
