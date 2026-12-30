<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Enum;

/**
 * 2.51 (spec 028): why ChatKit left something in place that the host asked it to delete. Null where it is used means that
 * nothing was refused. More cases may come: treat an unknown one as "refused, do not retry in a loop".
 */
enum ChatRefusalReason: string
{
    /** A hold keeps it (ChatPurgeHoldInterface said so, or its answer failed, which keeps everything). */
    case Held = 'held';
}
