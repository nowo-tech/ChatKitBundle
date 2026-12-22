<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function array_column;

/**
 * 2.30: `client_api.card_actions` on but `client_api.writes` off: no card action for anyone (the routes answer 404,
 * `me.features.cardActions` is false, no card lists a `post` / `select` action), as every other client write.
 */
final class ChatClientApiCardActionsWritesOffTest extends DatabaseTestCase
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
        return self::clientApiConfig(['client_api' => ['card_actions' => true], 'bots' => ['alerts' => ['name' => 'Beacon alerts', 'card_types' => ['alert']]]]);
    }

    public function testNoActionWhileWritesAreOff(): void
    {
        $ana                                                              = $this->user('Ana');
        $dm                                                               = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $this->get(TestAlertStore::class)->roles[$ana->getChatPublicId()] = 'triage';
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $message = $this->get(ChatBotCardsInterface::class)->post($dm->getUuid(), 'alerts', 'alert', 'a1')->uuid;
        $card    = '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages/' . $message . '/cards/alert/a1';

        self::assertFalse($this->ok('GET', '/api/chat/v1/me', 'ana')['features']['cardActions']);
        self::assertSame(['open'], array_column($this->ok('GET', '/api/chat/v1/conversations/' . $dm->getUuid() . '/messages', 'ana')['messages'][0]['body']['blocks'][0]['tokens'][0]['card']['actions'], 'key'));
        self::assertSame(['open'], array_column($this->ok('GET', $card, 'ana')['card']['card']['actions'], 'key'));
        self::assertError($this->call('POST', $card . '/actions/resolve', 'ana', 'personal', '{}', ['Idempotency-Key' => 'k1']), 404, 'not_found');
        self::assertError($this->call('GET', $card . '/actions/assign/options', 'ana'), 404, 'not_found');
        self::assertSame([], $this->get(TestAlertStore::class)->runs);
    }
}
