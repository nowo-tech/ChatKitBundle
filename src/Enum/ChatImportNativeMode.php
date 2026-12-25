<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.45 (D-20261225-17 / -18): what an import does with a kept channel (a target, or a key kept before) that already holds
 * native messages (a person's message, a bot card, a buzz).
 *
 * - `Refuse` (the default): `channel_has_native_messages`, as before 2.45.
 * - `Merge`: the imported history is placed among the native messages by its original time; natives are never changed,
 *   moved or removed, and the channel stays visible and writable during the run.
 * - `Replace`: the channel's current history moves into a trashed "history snapshot" (restorable for
 *   `channels.trash_days`), then the import fills the channel; needs ChatHistoryReplacePolicyInterface's allow.
 */
enum ChatImportNativeMode: string
{
    case Refuse  = 'refuse';
    case Merge   = 'merge';
    case Replace = 'replace';
}
