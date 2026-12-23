<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function rawurlencode;

/**
 * 2.35: with `client_api.writes` off (the default) a member reads the pinned links (`canManage` false) and every pinned
 * link write answers 404 to every token and writes nothing; with `client_api.host_entries` off (the default) the host
 * entries route answers 404 even with card, composer action and menu slot providers, and with `client_api.link_previews`
 * off (the default) the link previews route answers 404 even with a provider; `me` says so.
 */
final class ChatClientApiLinksWritesOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function cardProviders(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig();
    }

    public function testThePinnedLinkWritesNeedTheWritesAndTheHostEntriesTheirSwitch(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $dm   = $this->get(ChatService::class)->openDirect($ana, $luis);
        $link = $this->get(ChatLinks::class)->add($luis, $dm, 'https://example.com/board', 'Board');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana');
        self::assertSame([true, false, false, false], [$me['features']['pinnedLinks'], $me['features']['pinnedLinkWrite'], $me['features']['linkPreviews'], $me['features']['hostEntries']]);

        $base  = '/api/chat/v1/conversations/' . $dm->getUuid() . '/pinned-links';
        $state = $this->ok('GET', $base, 'ana');
        self::assertSame([['Board'], false, 20], [[$state['links'][0]['title']], $state['canManage'], $state['max']]);
        foreach ([
            ['POST', $base, '{"url":"https://example.com/x"}'],
            ['PATCH', $base . '/' . $link->getUuid(), '{"url":"https://example.com/x"}'],
            ['DELETE', $base . '/' . $link->getUuid(), null],
        ] as [$method, $path, $body]) {
            self::assertError($this->call($method, $path, 'ana', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        self::assertCount(1, $this->get(ChatLinks::class)->pinned($dm));
        self::assertSame('https://example.com/board', $this->get(ChatLinks::class)->pinned($dm)[0]->getUrl());
        self::assertError($this->call('GET', '/api/chat/v1/conversations/' . $dm->getUuid() . '/host-entries', 'ana'), 404, 'not_found');
        self::assertError($this->call('GET', '/api/chat/v1/link-previews?url=' . rawurlencode('/projects/acme/7'), 'ana'), 404, 'not_found');
        // The 2.6 composer actions of a conversation do not depend on the switch (and need the writes: none here).
        self::assertSame([], $this->ok('GET', '/api/chat/v1/conversations/' . $dm->getUuid(), 'ana')['conversation']['composerActions']);
    }
}
