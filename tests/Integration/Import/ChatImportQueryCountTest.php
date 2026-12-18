<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_filter;
use function array_map;
use function count;
use function json_encode;
use function range;
use function sprintf;
use function str_starts_with;
use function strtoupper;
use function trim;

/**
 * 2.25 (spec 011): a chunk reads in a constant number of statements (mappings, rows, guests in one batch each) whatever
 * its size; it writes one INSERT per stored row (message, mapping, reaction) and nothing per message besides.
 */
final class ChatImportQueryCountTest extends ImportTestCase
{
    /**
     * SQLite only: with PostgreSQL sequences every new row reads its id first (a statement per row by design).
     */
    protected function runsOnServerDatabase(): bool
    {
        return false;
    }

    public function testReadsAreConstantForOneFiftyAndTwoHundredMessages(): void
    {
        $ana     = $this->user('Ana');
        $run     = $this->begin($ana);
        $counter = $this->get(QueryCounter::class);
        $this->importer()->upsertGuests($run, array_map(static fn (int $i): ChatImportGuest => new ChatImportGuest('U' . $i, 'Guest ' . $i), range(0, 9)));

        $reads  = [];
        $writes = [];
        foreach ([1, 50, 200] as $size) {
            $view     = $this->upsert($run, 'other_chat:T1:C' . $size, 'chan-' . $size);
            $messages = [];
            foreach (range(1, $size) as $i) {
                // Every fifth message a reply to the previous top-level one; authors alternate between a person and guests.
                $author     = $i % 2 === 0 ? ChatImportAuthor::user($ana) : ChatImportAuthor::guest('U' . ($i % 10));
                $parent     = $i % 5 === 0 ? (string) ($i - 1) : null;
                $messages[] = new ChatImportMessage((string) $i, $author, 'Message ' . $i, self::at($i % 60), threadParentExternalId: $parent);
            }
            $this->em->clear();
            $counter->clear();
            $chunk = $this->importer()->importMessages($run, $view->channelKey, $messages);
            self::assertSame($size, $chunk->imported);
            $statements    = $counter->queries();
            $reads[$size]  = count(array_filter($statements, static fn (string $sql): bool => str_starts_with(strtoupper(trim($sql)), 'SELECT')));
            $writes[$size] = count(array_filter($statements, static fn (string $sql): bool => str_starts_with(strtoupper(trim($sql)), 'INSERT')));
            // A re-run of the same chunk: the same reads, no write but the run's own rows.
            $counter->clear();
            self::assertSame($size, $this->importer()->importMessages($run, $view->channelKey, $messages)->duplicates);
            self::assertCount(0, array_filter($counter->queries(), static fn (string $sql): bool => str_starts_with(strtoupper(trim($sql)), 'INSERT')));
        }

        self::assertSame($reads[1], $reads[50], sprintf('reads %s, inserts %s', json_encode($reads), json_encode($writes)));
        self::assertSame($reads[1], $reads[200], sprintf('reads %s, inserts %s', json_encode($reads), json_encode($writes)));
        // One message row and one mapping row per message.
        self::assertSame([2, 100, 400], [$writes[1], $writes[50], $writes[200]]);
    }
}
