<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Command\ChatChannelsImportCommand;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * 2.19 (spec 010): with `channels.enabled: false` (the default) nothing about owned channels answers.
 */
final class ChatChannelsOffTest extends DatabaseTestCase
{
    public function testEverythingIsEmptyOrNotFound(): void
    {
        $ana    = $this->user('Ana');
        $facade = $this->get(ChatChannels::class);
        $owned  = $this->get(ChatOwnedChannels::class);

        self::assertFalse($facade->enabled());
        self::assertSame([], $facade->channelsOf('org:acme'));
        self::assertSame([], $facade->channelsFor($ana));
        self::assertSame(['scopes' => []], $facade->scopes($ana));
        self::assertFalse($facade->canWrite($ana, '00000000-0000-4000-8000-000000000000'));
        self::assertSame([], $owned->scopesOf($ana));
        self::assertSame([], $owned->rowsFor($ana));
        self::assertSame(['count' => 0, 'capped' => false], $owned->memberCount(new ChatChannel(ChatConversation::channel('chatkit:y'), 'org:acme', 'Y', null, ChatChannelVisibility::Public, $ana, new DateTimeImmutable())));
        self::assertSame([], $owned->groupsOf($ana, 'org:acme'));
        self::assertSame([], $owned->members(new ChatChannel(ChatConversation::channel('chatkit:x'), 'org:acme', 'X', null, ChatChannelVisibility::Public, $ana, new DateTimeImmutable())));
        foreach ([
            static fn (): mixed => $facade->explore($ana),
            static fn (): mixed => $facade->join($ana, '00000000-0000-4000-8000-000000000000'),
        ] as $call) {
            try {
                $call();
                self::fail('off');
            } catch (ChatChannelActionException $refused) {
                self::assertSame(404, $refused->status);
            }
        }
        try {
            $facade->create($ana, new ChatChannelDraft('Ops'));
            self::fail('off');
        } catch (ChatChannelActionException $refused) {
            self::assertSame(404, $refused->status);
        }

        $tester = new CommandTester($this->get(ChatChannelsImportCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('channels are off', $tester->getDisplay());
    }
}
