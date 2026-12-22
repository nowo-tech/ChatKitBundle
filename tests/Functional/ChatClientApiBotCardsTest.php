<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function array_column;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.16 (Beacon spec 275): a bot card in the client API v1 — `author.bot` true with the bot's key and name, the card's
 * revision, and its `post` / `select` actions without a URL. 2.30: those actions are listed only to a token that may run
 * them (`client_api.card_actions`, writes and `chat:write`); the tests grant such a token.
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
        return self::clientApiConfig(['bots' => ['alerts' => ['name' => 'Beacon alerts', 'card_types' => ['alert']]], 'client_api' => ['writes' => true, 'card_actions' => true]]);
    }

    public function testABotCardReadsAsABot(): void
    {
        $ana                                                              = $this->user('Ana');
        $dm                                                               = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $this->get(TestAlertStore::class)->roles[$ana->getChatPublicId()] = 'triage';
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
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

    public function testALegacyPersonRowWithABotOnlyCardIsNotVisible(): void
    {
        // Audit ZJK-6: a person's message holding the bot-only `alert` card (stored before the type became bot-only)
        // renders the neutral placeholder in the client API, while the bot's own card renders in full.
        $ana                                                              = $this->user('Ana');
        $dm                                                               = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $this->get(TestAlertStore::class)->roles[$ana->getChatPublicId()] = 'triage';
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $body   = '#[…](alert:a1)';
        $legacy = new ChatMessage($dm, $ana, $body, $this->get(ChatMarkdownRenderer::class)->render($body));
        $this->em->persist($legacy);
        $this->em->flush();
        $this->get(ChatBotCardsInterface::class)->post($dm->getUuid(), 'alerts', 'alert', 'a1');

        $messages = $this->ok('GET', '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages', 'ana')['messages'];
        $byKind   = array_column($messages, null, 'kind');
        $person   = $byKind['text']['body']['blocks'][0]['tokens'][0];
        self::assertSame(['type' => 'reference', 'visible' => false, 'text' => 'Content not visible'], $person);
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, json_encode($byKind['text'], JSON_THROW_ON_ERROR));
        $bot = $byKind['card']['body']['blocks'][0]['tokens'][0];
        self::assertTrue($bot['visible']);
        self::assertSame(TestAlertCardProvider::TITLE, $bot['title']);
        self::assertSame(['resolve', 'assign', 'open'], array_column($bot['card']['actions'], 'key'));
    }

    public function testFiveActionsStayAFlatListWithoutTheRefusedOnes(): void
    {
        // 2.17 (FR-017): the client API lists at most 5 actions, flat (clients render their own overflow), and never
        // one the host's isAllowed() refuses.
        $ana                                   = $this->user('Ana');
        $dm                                    = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $store                                 = $this->get(TestAlertStore::class);
        $store->roles[$ana->getChatPublicId()] = 'triage';
        $store->wide                           = true;
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $this->get(ChatBotCardsInterface::class)->post($dm->getUuid(), 'alerts', 'alert', 'a1');
        $url = '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages';

        $card = $this->ok('GET', $url, 'ana')['messages'][0]['body']['blocks'][0]['tokens'][0]['card'];
        self::assertSame(['resolve', 'archive', 'assign', 'analyze', 'open'], array_column($card['actions'], 'key'));
        self::assertSame(['key' => 'analyze', 'label' => 'Analyze with AI', 'kind' => 'post', 'url' => '', 'dialog' => false], $card['actions'][3]);

        $store->refused = ['archive', 'analyze'];
        $card           = $this->ok('GET', $url, 'ana')['messages'][0]['body']['blocks'][0]['tokens'][0]['card'];
        self::assertSame(['resolve', 'assign', 'open'], array_column($card['actions'], 'key'));
    }
}
