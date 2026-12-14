<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.6 (spec 259): the kind of a card action. `open`, `request_access` and `host` are same-origin links of the host (or
 * its dialog); ChatKit never runs anything itself for them.
 *
 * 2.16 (Beacon spec 275): `post` and `select` are buttons the dock sends to ChatKit's card action route (`POST`, CSRF,
 * `Idempotency-Key`), which checks the viewer and the card again and calls the host's ChatCardActionHandlerInterface.
 */
enum ChatCardActionKind: string
{
    /** Opens the item (reveal, view). */
    case Open = 'open';

    /** Asks for access to a locked item. */
    case RequestAccess = 'request_access';

    /** Any other host action. */
    case Host = 'host';

    /** 2.16: a button that runs the host's action handler (no value). */
    case Post = 'post';

    /** 2.16: a drop-down whose options come from the host's action handler; the chosen value runs the handler. */
    case Select = 'select';

    /**
     * 2.16: whether the action runs through ChatKit's card action route (no URL).
     */
    public function isHandled(): bool
    {
        return $this === self::Post || $this === self::Select;
    }
}
