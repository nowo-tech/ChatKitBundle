<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\Card\TestVaultCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientFeaturePolicy;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Component\HttpFoundation\Response;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.38 (spec 023, audit ZPC-L1): an inline card token in `text` (`#[label](type:id)`) is a typed card as the `cards`
 * field is: without the `cards` feature, a send or an edit that holds one answers 403 `feature_unavailable` and
 * nothing is written.
 */
final class ChatClientApiFeaturePolicyCardsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    protected function cardProviders(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'support' => true, 'feature_policy' => TestClientFeaturePolicy::class, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        ]);
    }

    public function testAnInlineCardNeedsTheCardsFeature(): void
    {
        $ana                                                                     = $this->user('Ana');
        $this->get(TestVaultCardProvider::class)->names[$ana->getChatPublicId()] = 'Ana';
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($ana);
        $tickets->chooseTopic($ana, $ticket, 'billing');
        $this->get(TestClientFeaturePolicy::class)->answer = new ChatClientFeatures([...ChatClientFeatures::SUPPORT_ONLY, 'editOwn'], ['support']);
        $rows                                              = $this->rows();

        self::assertError($this->write($ticket, 'POST', '', ['text' => 'See #[x](vault_item:v1)'], 'k-1'), 403, 'feature_unavailable', ['feature' => 'cards']);
        self::assertSame($rows, $this->rows(), 'nothing written');

        // Plain text still goes; an edit that adds an inline card is refused and leaves the message as it was.
        $sent = $this->write($ticket, 'POST', '', ['text' => 'Plain'], 'k-2');
        self::assertSame(201, $sent->getStatusCode(), (string) $sent->getContent());
        $uuid = self::decode($sent)['message']['uuid'];
        self::assertIsString($uuid);
        self::assertError($this->write($ticket, 'PATCH', '/' . $uuid, ['text' => 'Now #[x](vault_item:v1)'], 'k-3'), 403, 'feature_unavailable', ['feature' => 'cards']);
        $this->em->clear();
        $message = $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $uuid]);
        self::assertInstanceOf(ChatMessage::class, $message);
        self::assertSame('Plain', $message->getBody());

        // With `cards`, the same inline card is sent.
        $this->get(TestClientFeaturePolicy::class)->answer = new ChatClientFeatures([...ChatClientFeatures::SUPPORT_ONLY, 'cards'], ['support']);
        $ok                                                = $this->write($ticket, 'POST', '', ['text' => 'See #[x](vault_item:v1)'], 'k-4');
        self::assertSame(201, $ok->getStatusCode(), (string) $ok->getContent());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function write(ChatConversation $conversation, string $method, string $suffix, array $body, string $key): Response
    {
        return $this->call($method, self::API . '/conversations/' . $conversation->getUuid() . '/messages' . $suffix, 'ana', 'personal', json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    private function rows(): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(m)')->from(ChatMessage::class, 'm')->getQuery()->getSingleScalarResult();
    }
}
