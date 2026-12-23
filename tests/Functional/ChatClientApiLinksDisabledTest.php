<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.35: with `links.enabled` off the pinned link routes answer 404 (reads and writes, writes on) and `me` offers none.
 */
final class ChatClientApiLinksDisabledTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true],
            'links'      => ['enabled' => false],
        ]);
    }

    public function testNoPinnedLinksWhileLinksAreOff(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $dm   = $this->get(ChatService::class)->openDirect($ana, $luis);
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana');
        self::assertSame([false, false], [$me['features']['pinnedLinks'], $me['features']['pinnedLinkWrite']]);
        self::assertArrayNotHasKey('pinnedLinksMax', $me['limits']);
        $base = '/api/chat/v1/conversations/' . $dm->getUuid() . '/pinned-links';
        self::assertError($this->call('GET', $base, 'ana'), 404, 'not_found');
        self::assertError($this->call('POST', $base, 'ana', 'personal', '{"url":"https://example.com/x"}', ['Idempotency-Key' => 'k']), 404, 'not_found');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation_link'));
    }
}
