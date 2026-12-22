<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Component\HttpFoundation\Response;

use function count;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.33: a forward spends the person's send budget (shared with the dock) once per target, as the dock's route; a spent
 * budget answers 429 with `Retry-After` and writes nothing.
 */
final class ChatClientApiForwardBudgetTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'limits'       => ['send_per_minute' => 3],
            'message_menu' => ['forward' => ['enabled' => true, 'max_targets' => 3]],
        ]);
    }

    public function testEveryTargetIsASend(): void
    {
        $ana  = $this->user('Ana');
        $chat = $this->get(ChatService::class);
        $dms  = [];
        foreach (['Luis', 'Bea', 'Bruno'] as $name) {
            $other = $this->user($name);
            $dms[] = $chat->openDirect($ana, $other);
            $chat->send($other, $dms[count($dms) - 1], 'hi');
        }
        $sent = $chat->send($ana, $dms[0], 'news');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $url = '/api/chat/v1/conversations/' . $dms[0]->getUuid() . '/messages/' . $sent->getUuid() . '/forward';
        $two = json_encode(['targets' => [['conversationUuid' => $dms[1]->getUuid()], ['conversationUuid' => $dms[2]->getUuid()]]], JSON_THROW_ON_ERROR);
        self::assertSame(Response::HTTP_CREATED, $this->call('POST', $url, 'ana', 'personal', $two, ['Idempotency-Key' => 'k-1'])->getStatusCode());
        $count    = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message');
        $response = $this->call('POST', $url, 'ana', 'personal', $two, ['Idempotency-Key' => 'k-2']);
        self::assertError($response, 429, 'rate_limited');
        self::assertNotNull($response->headers->get('Retry-After'));
        self::assertSame($count, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
    }
}
