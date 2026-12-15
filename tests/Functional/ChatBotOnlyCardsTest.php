<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_filter;
use function array_values;
use function assert;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.16, audit ZJK-1: a bot-only card type never shows or acts under a person's name — not through an automatic reply
 * (refused when saved, validated again when posted), nor in a person's message stored before the type became bot-only.
 */
final class ChatBotOnlyCardsTest extends DatabaseTestCase
{
    private KernelBrowser $client;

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
        return ['profiles' => ['default' => ['bots' => ['alerts' => ['name' => 'Beacon alerts', 'card_types' => ['alert']]]]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testTheAuditorsAutoReplyFlowIsRefused(): void
    {
        $ana                                                               = $this->user('Ana');
        $luis                                                              = $this->user('Luis');
        $this->get(TestAlertStore::class)->roles[$luis->getChatPublicId()] = 'triage';

        // PoC: Ana saves an automatic reply holding the bot-only `alert` card (or any card): refused, nothing saved.
        $config = $this->login($ana);
        foreach (['#[x](alert:a1)', 'away #[…](alert:a1)', 'see #[x](vault_item:v1)'] as $text) {
            $this->client->request(Request::METHOD_POST, '/chat/api/auto-reply', server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json'], content: json_encode(['enabled' => true, 'text' => $text, 'when' => 'status'], JSON_THROW_ON_ERROR));
            self::assertSame(422, $this->client->getResponse()->getStatusCode(), $text);
            self::assertSame('card_not_allowed', $this->decode()['error']);
        }
        self::assertFalse($this->decodeSettings($ana)->autoReplyView()['enabled']);

        // A text stored before 2.16 (or written around the API): the reply is validated when posted, and skipped.
        $this->autoReply($ana, '#[x](alert:a1)');
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($luis, $ana);
        $chat->send($luis, $dm, 'are you there?');
        self::assertSame(0, $this->autoReplies($dm));

        // A plain text still answers, and a #reference the replier may not open becomes plain text.
        $this->autoReply($ana, 'Away, see #[Secret](task:999)');
        $chat->send($luis, $this->fresh($dm), 'hello?');
        self::assertSame(1, $this->autoReplies($dm));
        $reply = $this->em->getRepository(ChatMessage::class)->findOneBy(['conversation' => $dm->getId(), 'kind' => ChatMessage::KIND_AUTO]);
        assert($reply instanceof ChatMessage);
        self::assertSame('Away, see #Secret', $reply->getBody());
    }

    public function testABotOnlyCardInAPersonsMessageIsTheNeutralChip(): void
    {
        $ana                                                               = $this->user('Ana');
        $luis                                                              = $this->user('Luis');
        $this->get(TestAlertStore::class)->roles[$luis->getChatPublicId()] = 'triage';
        $dm                                                                = $this->get(ChatService::class)->openDirect($ana, $luis);
        // Shared by Ana before `alert` became bot-only (or written around the checks): stored as a person's message.
        $body    = "look\n\n#[…](alert:a1)";
        $message = new ChatMessage($this->fresh($dm), $this->fresh($ana), $body, $this->get(ChatMarkdownRenderer::class)->render($body));
        $this->em->persist($message);
        $this->em->flush();

        $config = $this->login($luis);
        $view   = $this->getJson('/chat/api/conversations/' . $dm->getUuid() . '/messages')['messages'][0];
        self::assertStringContainsString('nowo-chat-ref--restricted', $view['html']);
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, $view['html']);
        self::assertStringNotContainsString('data-card-run', $view['html']);
        // 2.18.1: the empty Acme channel the viewer belongs to is listed too (left out here).
        $preview = array_values(array_filter($this->getJson('/chat/api/conversations')['conversations'], static fn (array $row): bool => $row['kind'] !== 'channel'))[0]['lastMessage']['preview'];
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, $preview);

        // Its actions are not found, even for a triager the card itself would offer them to.
        $this->client->request(Request::METHOD_POST, '/chat/api/conversations/' . $dm->getUuid() . '/messages/' . $message->getUuid() . '/cards/alert/a1/actions/resolve', server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => 'card-k1', 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertSame('not_found', $this->decode()['error']);
        self::assertSame([], $this->get(TestAlertStore::class)->runs);
    }

    private function autoReply(TestUser $user, string $text): void
    {
        $settings = $this->decodeSettings($user);
        $settings->setAutoReply(true, $text, 'range', new DateTimeImmutable('-1 day'), new DateTimeImmutable('+1 day'), false);
        $this->em->persist($settings);
        $this->em->flush();
    }

    private function decodeSettings(TestUser $user): ChatUserSettings
    {
        return $this->em->getRepository(ChatUserSettings::class)->forUser($this->fresh($user));
    }

    private function autoReplies(ChatConversation $conversation): int
    {
        return $this->em->getRepository(ChatMessage::class)->count(['conversation' => $conversation->getId(), 'kind' => ChatMessage::KIND_AUTO]);
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function fresh(object $entity): object
    {
        $found = $this->em->find($entity::class, $this->em->getUnitOfWork()->getSingleIdentifierValue($entity));
        assert($found instanceof $entity);

        return $found;
    }

    /**
     * @return array<string, mixed>
     */
    private function login(TestUser $user): array
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array<string, mixed> $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(string $url): array
    {
        $this->client->request(Request::METHOD_GET, $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return $this->decode();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }
}
