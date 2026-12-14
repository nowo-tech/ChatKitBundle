<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Card;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Card\ChatBots;
use Nowo\ChatKitBundle\Contract\ChatBotIdentityProviderInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * 2.16 (Beacon spec 275): which bots exist, which card types each may post (bot-only for people), and the identity per
 * conversation: a host provider may rename a configured bot, never create one; a failing provider is skipped.
 */
final class ChatBotsTest extends TestCase
{
    private const array BOTS = [
        'alerts' => ['name' => 'Beacon alerts', 'avatar_url' => '/bot.png', 'card_types' => ['alert', 'deploy']],
        'notes'  => ['name' => 'Notes', 'avatar_url' => null, 'card_types' => ['note']],
    ];

    public function testTypesAndKeys(): void
    {
        $bots = new ChatBots(self::BOTS);
        self::assertTrue($bots->exists('alerts'));
        self::assertFalse($bots->exists('ghost'));
        self::assertTrue($bots->mayPost('alerts', 'deploy'));
        self::assertFalse($bots->mayPost('alerts', 'note'));
        self::assertFalse($bots->mayPost('ghost', 'alert'));
        self::assertTrue($bots->isBotOnly('note'));
        self::assertFalse($bots->isBotOnly('vault_item'));
        self::assertFalse((new ChatBots())->isBotOnly('alert'));
    }

    public function testIdentityPerConversation(): void
    {
        $channel = ChatConversation::channel('project:acme');
        $logger  = new RecordingLogger();
        $failing = new class implements ChatBotIdentityProviderInterface {
            public function identity(string $botKey, string $conversationUuid, ?string $channelKey): ?ChatBotIdentity
            {
                throw new RuntimeException('secret ' . $conversationUuid);
            }
        };
        $other = new class implements ChatBotIdentityProviderInterface {
            public function identity(string $botKey, string $conversationUuid, ?string $channelKey): ChatBotIdentity
            {
                // Another key is never taken (a provider renames, it never creates a bot).
                return new ChatBotIdentity('notes', 'Impostor');
            }
        };
        $tenant = new class implements ChatBotIdentityProviderInterface {
            /** @var list<array{string, string, string|null}> */
            public array $asked = [];

            public function identity(string $botKey, string $conversationUuid, ?string $channelKey): ?ChatBotIdentity
            {
                $this->asked[] = [$botKey, $conversationUuid, $channelKey];

                return $channelKey === 'project:acme' ? new ChatBotIdentity($botKey, 'Acme alerts') : null;
            }
        };
        $bots = new ChatBots(self::BOTS, [$failing, $other, $tenant], $logger);
        self::assertSame('Acme alerts', $bots->identity('alerts', $channel)->name);
        self::assertSame([['alerts', $channel->getUuid(), 'project:acme']], $tenant->asked);
        self::assertStringContainsString('RuntimeException', implode("\n", $logger->lines));
        self::assertStringNotContainsString($channel->getUuid(), implode("\n", $logger->lines));
        // Without an answer: the configured identity.
        $fallback = (new ChatBots(self::BOTS))->identity('notes', $channel);
        self::assertSame(['key' => 'notes', 'name' => 'Notes', 'avatar' => null], $fallback->toArray());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ChatBots::UNKNOWN_BOT);
        $bots->identity('ghost', $channel);
    }
}
