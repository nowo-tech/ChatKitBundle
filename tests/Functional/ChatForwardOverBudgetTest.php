<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_map;
use function assert;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.33 (audit ZOV-L1): a forward to more targets than the whole send budget (`limits.send_per_minute` below
 * `message_menu.forward.max_targets`) answers 429 `rate_limited` on the client API and on the dock, never 500, and
 * writes nothing.
 */
final class ChatForwardOverBudgetTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'limits'       => ['send_per_minute' => 2],
            'message_menu' => ['forward' => ['enabled' => true, 'max_targets' => 5]],
        ]);
    }

    public function testMoreTargetsThanTheBudgetIsRateLimited(): void
    {
        $ana     = $this->user('Ana');
        $chat    = $this->get(ChatService::class);
        $targets = [];
        foreach (['Luis', 'Bea', 'Bruno', 'Carla'] as $name) {
            $other     = $this->user($name);
            $dm        = $chat->openDirect($ana, $other);
            $targets[] = $dm;
            $chat->send($other, $dm, 'hi');
        }
        $source = $chat->send($ana, $targets[0], 'news');
        $count  = $this->messageCount();
        $body   = json_encode(['targets' => array_map(static fn (ChatConversation $dm): array => ['conversationUuid' => $dm->getUuid()], $targets)], JSON_THROW_ON_ERROR);
        $path   = '/conversations/' . $targets[0]->getUuid() . '/messages/' . $source->getUuid() . '/forward';

        // The client API: 4 targets, a budget of 2.
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $response = $this->call('POST', '/api/chat/v1' . $path, 'ana', 'personal', $body, ['Idempotency-Key' => 'k-1']);
        self::assertError($response, 429, 'rate_limited');
        self::assertSame('60', $response->headers->get('Retry-After'));
        self::assertSame($count, $this->messageCount());

        // The dock: the same.
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->em->clear();
        $client->loginUser($this->em->find($ana::class, $ana->getId()) ?? self::fail('ana'));
        $crawler = $client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string} $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $client->request(Request::METHOD_POST, '/chat/api' . $path, server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'k-2'], content: $body);
        self::assertSame(429, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertSame($count, $this->messageCount());
    }

    private function messageCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message');
    }
}
