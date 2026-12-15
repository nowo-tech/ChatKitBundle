<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Command\ChatChannelsImportCommand;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * 2.19 (spec 010): the import command refuses to run without an import source (channels on, no source).
 */
final class ChatChannelImportOffTest extends ChannelTestCase
{
    public function testWithoutAnImportSourceTheCommandFails(): void
    {
        $tester = new CommandTester($this->get(ChatChannelsImportCommand::class));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('No import source', $tester->getDisplay());
    }
}
