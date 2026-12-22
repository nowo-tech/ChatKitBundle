<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestVaultCardProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function array_filter;
use function array_values;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.31 (client API v1, CK-CLIENT-SEARCH; audit ZCI-L3 lesson): the excerpts of `GET search/messages` render typed cards
 * with the client API's scope and the request's context, never the web's. A card the host shows on the web only never
 * reaches a client through a search result.
 */
final class ChatClientApiSearchCardsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function cardProviders(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000]],
            'limits'     => ['searches_per_minute' => 100_000],
            'search'     => ['enabled' => true],
        ]);
    }

    public function testExcerptsRenderCardsWithTheApiScope(): void
    {
        $ana      = $this->user('Ana');
        $luis     = $this->user('Luis');
        $provider = $this->get(TestVaultCardProvider::class);
        foreach ([$ana, $luis] as $user) {
            $provider->names[$user->getChatPublicId()] = $user->getChatDisplayName();
        }
        $this->tokens()->grant('luis', $luis);
        $chat = $this->get(ChatService::class);
        // `w1` is a web-only secret card: the dock shares and shows it, the client API never does.
        $message = $chat->send($ana, $chat->openDirect($ana, $luis), '#[…](vault_item:w1) heron rotation plan');

        $search = $this->get(ChatMessageSearch::class);
        $web    = $search->search($luis, $search->query('heron'))->hits;
        self::assertCount(1, $web);
        self::assertStringContainsStringIgnoringCase('secret', $web[0]->snippet, 'the web shows its secret line');

        $provider->calls = [];
        $rows            = $this->ok('GET', '/api/chat/v1/search/messages?q=heron', 'luis')['messages'];
        self::assertSame([$message->getUuid()], [$rows[0]['uuid']]);
        $json = json_encode($rows, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsStringIgnoringCase('secret', $json);
        self::assertStringNotContainsString(TestVaultCardProvider::SENTINEL, $json);
        self::assertStringNotContainsString('Prod root DB', $json);
        // Every render of this call used the API scope and the request's context.
        $renders = array_values(array_filter($provider->calls, static fn (array $call): bool => $call[0] === 'render'));
        self::assertNotSame([], $renders);
        self::assertSame([], array_values(array_filter($renders, static fn (array $call): bool => $call[3] !== 'api:personal')), 'no render with the web scope');
    }
}
