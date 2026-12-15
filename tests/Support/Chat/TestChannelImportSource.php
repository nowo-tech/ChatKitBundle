<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatChannelImportSourceInterface;
use Nowo\ChatKitBundle\Model\ChatChannelImport;

use function array_filter;
use function array_slice;
use function array_values;
use function strcmp;
use function usort;

/**
 * 2.19 (spec 010): the test host's channels to import, in key order (set `$channels` in a test).
 */
final class TestChannelImportSource implements ChatChannelImportSourceInterface
{
    /** @var list<ChatChannelImport> */
    public array $channels = [];

    public function channels(?string $afterKey, int $limit): iterable
    {
        $rows = $this->channels;
        usort($rows, static fn (ChatChannelImport $a, ChatChannelImport $b): int => strcmp($a->key, $b->key));

        return array_slice(array_values(array_filter($rows, static fn (ChatChannelImport $row): bool => $afterKey === null || strcmp($row->key, $afterKey) > 0)), 0, $limit);
    }
}
