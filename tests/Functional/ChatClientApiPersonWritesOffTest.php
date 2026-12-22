<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.34: with `client_api.writes` off (the default) the person may read their state, but every write of the person —
 * typing included — answers 404 to every token and writes nothing; `me` says so.
 */
final class ChatClientApiPersonWritesOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig();
    }

    public function testThePersonsWritesNeedTheWrites(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $dm   = $this->get(ChatService::class)->openDirect($ana, $luis);
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $features = $this->ok('GET', '/api/chat/v1/me', 'ana')['features'];
        foreach (['status', 'autoReply', 'settings', 'quickReplyWrite', 'sidebarState', 'closeRead', 'typing', 'buzz'] as $flag) {
            self::assertFalse($features[$flag], $flag);
        }
        self::assertTrue($features['person']);
        self::assertSame('available', $this->ok('GET', '/api/chat/v1/person', 'ana')['status']['status']);
        self::assertSame(['quickReplies' => []], $this->ok('GET', '/api/chat/v1/person/quick-replies', 'ana'));
        foreach ([
            ['PUT', '/person/status', '{"status":"busy"}'],
            ['PUT', '/person/auto-reply', '{"enabled":false}'],
            ['PATCH', '/person/settings', '{"volume":10}'],
            ['PATCH', '/person/sidebar', '{"mode":"unread"}'],
            ['POST', '/person/quick-replies', '{"title":"a","body":"b"}'],
            ['PATCH', '/person/quick-replies/1', '{"title":"a","body":"b"}'],
            ['DELETE', '/person/quick-replies/1', null],
            ['POST', '/conversations/close-read', null],
            ['POST', '/conversations/' . $dm->getUuid() . '/typing', null],
            ['POST', '/conversations/' . $dm->getUuid() . '/buzz', null],
        ] as [$method, $path, $body]) {
            self::assertError($this->call($method, '/api/chat/v1' . $path, 'ana', 'personal', $body, ['Idempotency-Key' => 'k']), 404, 'not_found');
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_user_settings'));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_quick_reply'));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
    }
}
