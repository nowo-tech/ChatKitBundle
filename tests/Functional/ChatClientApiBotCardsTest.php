<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.16 (Beacon spec 275): a bot card in the client API v1 — `author.bot` true with the bot's key and name, the card's
 * revision, and its `post` / `select` actions without a URL.
 */
final class ChatClientApiBotCardsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function cardProviders(): bool
    {
        return true;
    }

    protected function botCards(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['bots' => ['alerts' => ['name' => 'Beacon alerts', 'card_types' => ['alert']]]]);
    }

    public function testABotCardReadsAsABot(): void
    {
        $ana                                                              = $this->user('Ana');
        $dm                                                               = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $this->get(TestAlertStore::class)->roles[$ana->getChatPublicId()] = 'triage';
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana');
        $uuid = $this->get(ChatBotCardsInterface::class)->post($dm->getUuid(), 'alerts', 'alert', 'a1')->uuid;
        $this->get(ChatBotCardsInterface::class)->update($dm->getUuid(), $uuid, 'alert', 'a1', 1);

        $message = $this->ok('GET', '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages', 'ana')['messages'][0];
        self::assertSame('card', $message['kind']);
        self::assertTrue($message['author']['bot']);
        self::assertNull($message['author']['uuid']);
        self::assertSame('Beacon alerts', $message['author']['name']);
        self::assertSame('alerts', $message['author']['botKey']);
        self::assertSame(2, $message['cardRevision']);
        self::assertFalse($message['edited']);
        $card = $message['body']['blocks'][0]['tokens'][0]['card'];
        self::assertSame([
            ['key' => 'resolve', 'label' => 'Resolve', 'kind' => 'post', 'url' => '', 'dialog' => false],
            ['key' => 'assign', 'label' => 'Assign', 'kind' => 'select', 'url' => '', 'dialog' => false],
            ['key' => 'open', 'label' => 'Open', 'kind' => 'open', 'url' => '/issues/a1', 'dialog' => false],
        ], $card['actions']);
    }
}
