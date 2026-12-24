<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_map;

/**
 * 2.42 (spec 027, Q-027-17 / B2): the source's "also sent to the channel" replies. A new reply keeps the flag; a
 * re-import marks an already-imported reply (false to true only, never a duplicate, never cleared); a top-level message
 * ignores it.
 */
final class ChatImporterBroadcastTest extends ImportTestCase
{
    public function testNewRepliesKeepTheFlagAndAReimportMarksOnlyFalseToTrue(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);

        $first = $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('1', ChatImportAuthor::user($ana), 'Root', self::at(1), broadcast: true),
            new ChatImportMessage('2', ChatImportAuthor::user($ana), 'Loud', self::at(2), threadParentExternalId: '1', broadcast: true),
            self::text('3', $ana, 'Quiet', 3, '1'),
            self::text('4', $ana, 'Later loud', 4, '1'),
        ]);
        self::assertSame(1, $first->count('broadcastCreated'));
        self::assertSame(0, $first->count('broadcastMarked'));
        self::assertSame([false, true, false, false], array_map(static fn ($m): bool => $m->isThreadBroadcast(), $this->messagesOf($view->channelKey)));

        // The re-run: '4' is now "also sent"; '3' says nothing more; '2' is unchanged (already marked).
        $again = $this->importer()->importMessages($run, $view->channelKey, [
            new ChatImportMessage('1', ChatImportAuthor::user($ana), 'Root', self::at(1), broadcast: true),
            new ChatImportMessage('2', ChatImportAuthor::user($ana), 'Loud', self::at(2), threadParentExternalId: '1', broadcast: true),
            self::text('3', $ana, 'Quiet', 3, '1'),
            new ChatImportMessage('4', ChatImportAuthor::user($ana), 'Later loud', self::at(4), threadParentExternalId: '1', broadcast: true),
        ]);
        self::assertSame(4, $again->duplicates);
        self::assertSame(0, $again->count('broadcastCreated'));
        self::assertSame(1, $again->count('broadcastMarked'));
        $rows = $this->messagesOf($view->channelKey);
        self::assertCount(4, $rows);
        self::assertSame([false, true, false, true], array_map(static fn ($m): bool => $m->isThreadBroadcast(), $rows));

        // Never cleared, never marked twice.
        $third = $this->importer()->importMessages($run, $view->channelKey, [self::text('2', $ana, 'Loud', 2, '1'), new ChatImportMessage('4', ChatImportAuthor::user($ana), 'Later loud', self::at(4), threadParentExternalId: '1', broadcast: true)]);
        self::assertSame(0, $third->count('broadcastMarked'));
        self::assertSame([false, true, false, true], array_map(static fn ($m): bool => $m->isThreadBroadcast(), $this->messagesOf($view->channelKey)));
    }
}
