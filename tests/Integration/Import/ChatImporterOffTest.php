<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;

/**
 * 2.25 (spec 011): `import.enabled: false` (the default): every call is refused before anything is read.
 */
final class ChatImporterOffTest extends ChannelTestCase
{
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    public function testEveryCallIsRefused(): void
    {
        $importer = $this->get(ChatImportInterface::class);
        foreach ([
            static fn (): mixed => $importer->begin(new ChatImportStart('acme', 'other_chat', 'job')),
            static fn (): mixed => $importer->status('0190a000-0000-7000-8000-000000000000'),
            static fn (): mixed => $importer->sealChannel('0190a000-0000-7000-8000-000000000000', 'x'),
        ] as $call) {
            try {
                $call();
                self::fail('Expected import_disabled');
            } catch (ChatImportException $refused) {
                self::assertSame(ChatImportException::IMPORT_DISABLED, $refused->reason);
            }
        }
    }
}
