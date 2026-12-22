<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.34: typing has a budget of its own. It spends neither the person's action budget nor the token's write budget, so a
 * client that types a lot can still send; the person's writes spend both.
 */
final class ChatClientApiPersonBudgetTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 1]],
            'limits'     => ['actions_per_minute' => 1, 'typing_per_minute' => 30],
        ]);
    }

    public function testTypingNeverStarvesAWrite(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $dm   = $this->get(ChatService::class)->openDirect($ana, $luis);
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(['ok' => true, 'sent' => true], $this->ok('POST', '/api/chat/v1/conversations/' . $dm->getUuid() . '/typing', 'ana'));
        }
        self::assertSame(200, $this->call('PUT', '/api/chat/v1/person/status', 'ana', 'personal', '{"status":"away"}', ['Idempotency-Key' => 's1'])->getStatusCode());
        $spent = $this->call('PUT', '/api/chat/v1/person/status', 'ana', 'personal', '{"status":"busy"}', ['Idempotency-Key' => 's2']);
        self::assertError($spent, 429, 'rate_limited');
        // Typing still answers after the write budgets are spent.
        self::assertSame(['ok' => true, 'sent' => true], $this->ok('POST', '/api/chat/v1/conversations/' . $dm->getUuid() . '/typing', 'ana'));
    }
}
