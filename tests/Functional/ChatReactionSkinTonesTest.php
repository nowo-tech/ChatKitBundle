<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Support\ChatEmojiCatalog;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function assert;
use function json_decode;
use function json_encode;
use function rawurlencode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.50 (CK-REACTION-TONES): with `reaction_skin_tones`, the web route, the client API and the messaging facade (the one
 * MCP tools call) accept an accepted emoji with exactly one skin tone, and nothing more; off, only the list, as before.
 */
final class ChatReactionSkinTonesTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const string TONED = "👍\u{1F3FD}";

    private TestUser $ana;

    private TestUser $luis;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'          => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'reaction_skin_tones' => $this->name() !== 'testOffKeepsTheListOnly',
            // A toned quick reaction is valid configuration while the option is on.
            'message_menu' => ['quick_reactions' => ['emojis' => $this->name() === 'testOffKeepsTheListOnly' ? ['👍'] : ['👍', "👋\u{1F3FB}"]]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->tokens()->grant('ana', $this->ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
    }

    public function testTheClientApiAcceptsOneToneOnly(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'ana');
        self::assertTrue($me['reactions']['skinTones']);
        self::assertContains('👍', $me['reactions']['toneable']);
        self::assertContains('✌️', $me['reactions']['toneable']);
        self::assertNotContains('🚀', $me['reactions']['toneable']);

        $dm      = $this->dm();
        $message = $this->get(ChatService::class)->send($this->luis, $dm, 'react to me');
        $base    = self::API . '/conversations/' . $dm->getUuid() . '/messages/' . $message->getUuid() . '/reactions/';
        $set     = $this->write('PUT', $base . rawurlencode(self::TONED), 'k-1');
        self::assertSame(200, $set->getStatusCode(), (string) $set->getContent());
        self::assertSame([['emoji' => self::TONED, 'count' => 1, 'mine' => true]], self::decode($set)['reactions']);
        // The base and its toned form are two reactions of the same person (byte for byte).
        self::assertCount(2, self::decode($this->write('PUT', $base . rawurlencode('👍'), 'k-2'))['reactions']);

        foreach (["👍\u{1F3FD}\u{1F3FD}", "🚀\u{1F3FB}", "✌️\u{1F3FB}", "\u{1F3FB}"] as $index => $refused) {
            self::assertError($this->write('PUT', $base . rawurlencode($refused), 'r-' . $index), 422, 'invalid_reaction');
        }
        self::assertSame(200, $this->write('PUT', $base . rawurlencode("✌\u{1F3FF}"), 'k-3')->getStatusCode());
    }

    public function testTheWebRouteAndTheMessagingFacadeAcceptATone(): void
    {
        $dm      = $this->dm();
        $message = $this->get(ChatService::class)->send($this->luis, $dm, 'hello');
        $client  = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->em->clear();
        $client->loginUser($this->fresh($this->ana));
        $crawler = $client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string, menu: array{skinTones: bool, quick: list<string>}} $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($config['menu']['skinTones']);
        self::assertSame(['👍', "👋\u{1F3FB}"], $config['menu']['quick']);

        $url = '/chat/api/conversations/' . $dm->getUuid() . '/messages/' . $message->getUuid() . '/reactions';
        $client->request(Request::METHOD_POST, $url, server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json'], content: json_encode(['emoji' => self::TONED], JSON_THROW_ON_ERROR));
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $client->request(Request::METHOD_POST, $url, server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json'], content: json_encode(['emoji' => "😀\u{1F3FB}"], JSON_THROW_ON_ERROR));
        self::assertSame(422, $client->getResponse()->getStatusCode());

        $messaging = $this->get(ChatMessagingInterface::class);
        $reactions = $messaging->toggleReaction($this->fresh($this->luis), $dm->getUuid(), $message->getUuid(), "🙏\u{1F3FE}");
        self::assertArrayHasKey("🙏\u{1F3FE}", $reactions);
        $this->expectException(InvalidArgumentException::class);
        $messaging->toggleReaction($this->fresh($this->luis), $dm->getUuid(), $message->getUuid(), "🙏\u{1F3FE}\u{1F3FE}");
    }

    public function testOffKeepsTheListOnly(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'ana');
        self::assertFalse($me['reactions']['skinTones']);
        self::assertSame([], $me['reactions']['toneable']);
        $dm      = $this->dm();
        $message = $this->get(ChatService::class)->send($this->luis, $dm, 'hello');
        self::assertError($this->write('PUT', self::API . '/conversations/' . $dm->getUuid() . '/messages/' . $message->getUuid() . '/reactions/' . rawurlencode(self::TONED), 'k-1'), 422, 'invalid_reaction');
        self::assertFalse(ChatEmojiCatalog::isAccepted(self::TONED, ['👍'], false));
    }

    private function write(string $method, string $uri, string $key): Response
    {
        return $this->call($method, $uri, 'ana', 'personal', null, ['Idempotency-Key' => $key]);
    }

    private function fresh(TestUser $user): TestUser
    {
        $managed = $this->em->find(TestUser::class, $user->getId());
        self::assertNotNull($managed);

        return $managed;
    }

    private function dm(): ChatConversation
    {
        return $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
    }
}
