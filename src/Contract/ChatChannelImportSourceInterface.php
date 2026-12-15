<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatChannelImport;

/**
 * 2.19 (spec 010, optional): host channels to move into ChatKit with `nowo:chat:channels:import`. Pages are read by key,
 * in ascending byte order, after `$afterKey`.
 */
interface ChatChannelImportSourceInterface
{
    /**
     * The next page of channels.
     *
     * @param string|null $afterKey The last key of the previous page; null for the first page
     * @param int $limit At most this many channels
     *
     * @return iterable<ChatChannelImport> The channels, ordered by key
     */
    public function channels(?string $afterKey, int $limit): iterable;
}
