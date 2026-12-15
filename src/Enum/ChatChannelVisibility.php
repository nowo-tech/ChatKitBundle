<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.19 (spec 010): who may find a ChatKit-owned channel. Public channels are discoverable in their scope (2.20
 * Explore); private ones are seen by their members (and managed by the scope's moderators) only.
 */
enum ChatChannelVisibility: string
{
    case Public  = 'public';
    case Private = 'private';
}
