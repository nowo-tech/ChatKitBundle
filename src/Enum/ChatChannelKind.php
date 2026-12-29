<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.47: what a ChatKit-owned channel is.
 *
 * - `channel`: a channel people create, join and manage (every channel before 2.47).
 * - `imported_direct`: a direct or group conversation an import brought in as a channel
 *   (ChatImportChannel::$direct, or ChatImportedDirectChannelsInterface::markImportedDirect()). It is always private and
 *   locked: only its members see it, nobody adds members to it, makes it public, joins, manages, archives or deletes
 *   it (`409 imported_direct_locked`; `404` for anyone who cannot see it); a member may only leave. The host hides,
 *   unhides and discards it through ChatImportedDirectChannelsInterface.
 */
enum ChatChannelKind: string
{
    case Channel        = 'channel';
    case ImportedDirect = 'imported_direct';
}
