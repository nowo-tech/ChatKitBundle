<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.19 (spec 010): where a channel change came from (ChatChannelChangedEvent::$origin).
 */
enum ChatChannelOrigin: string
{
    case Web       = 'web';
    case ClientApi = 'client_api';
    case Mcp       = 'mcp';
    case Import    = 'import';
}
