<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

use function array_keys;
use function assert;
use function count;
use function is_string;
use function json_decode;
use function json_encode;
use function str_repeat;
use function str_replace;

use const JSON_THROW_ON_ERROR;

/**
 * 2.16 (Beacon spec 275): `post` and `select` card actions through the dock's route — CSRF, a required
 * `Idempotency-Key` (a double submit runs once), deny by default (the card must offer the action to this viewer and the
 * host handler must allow it), the select value checked against the host's options again, and every id scoped to its
 * conversation.
 */
final class ChatCardActionsApiTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    private TestUser $ana;

    private string $channel;

    private string $message;

    /** @var array<string, mixed> */
    private array $config;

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
        $this->client                                        = $client;
        $this->ana                                           = $this->user('Ana');
        $chat                                                = $this->get(ChatService::class);
        $this->channel                                       = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'))->getUuid();
        $this->store()->roles[$this->ana->getChatPublicId()] = 'triage';
        $this->message                                       = $this->get(ChatBotCardsInterface::class)->post($this->channel, 'alerts', 'alert', 'a1')->uuid;
        $this->config                                        = $this->login($this->ana);
    }

    public function testTheDockGetsTheActionAddresses(): void
    {
        self::assertSame(['run', 'options'], array_keys($this->config['cardActions']));
        self::assertSame('/chat/api/conversations/__uuid__/messages/__message__/cards/__type__/__id__/actions/__action__', $this->config['cardActions']['run']);
        self::assertSame('/chat/api/conversations/__uuid__/messages/__message__/cards/__type__/__id__/actions/__action__/options', $this->config['cardActions']['options']);
    }

    public function testPostRunsOncePerKeyAndRefreshesEveryReader(): void
    {
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        $answer              = $this->act('resolve', null, 'card-k1');
        self::assertSame(200, $this->httpStatus());
        self::assertSame(['ok' => true, 'notice' => 'Resolved', 'replayed' => false], $answer);
        self::assertSame([['a1', 'resolve', null]], $this->store()->runs);
        self::assertSame(['message_updated'], $realtime->types());
        self::assertStringContainsString('resolved', $this->messageHtml());

        // A double submit with the same key: answered, never run twice.
        self::assertSame(['ok' => true, 'notice' => '', 'replayed' => true], $this->act('resolve', null, 'card-k1'));
        self::assertCount(1, $this->store()->runs);
        // The same key for another request is refused.
        $this->act('assign', 'm-ana', 'card-k1');
        self::assertSame(422, $this->httpStatus());
        self::assertSame('idempotency_mismatch', $this->decode()['error']);
        self::assertCount(1, $this->store()->runs);
    }

    public function testARetryReplaysEvenWhenTheCardNoLongerOffersTheAction(): void
    {
        // Audit ZJK-2: the first request ran; meanwhile the card stopped offering the action (resolved, role changed).
        self::assertFalse($this->act('resolve', null, 'card-retry')['replayed']);
        $this->store()->roles[$this->ana->getChatPublicId()] = 'view';
        self::assertSame(['ok' => true, 'notice' => '', 'replayed' => true], $this->act('resolve', null, 'card-retry'));
        self::assertSame(200, $this->httpStatus());
        // A new key is checked again, and still behind the conversation's 404 gate.
        $this->act('resolve', null, 'card-new');
        self::assertSame(403, $this->httpStatus());
        $this->client->request(Request::METHOD_POST, '/chat/api/conversations/00000000-0000-4000-8000-000000000000/messages/' . $this->message . '/cards/alert/a1/actions/resolve', server: ['HTTP_X_CSRF_TOKEN' => $this->config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => 'card-retry', 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(404, $this->httpStatus());
        self::assertCount(1, $this->store()->runs);
    }

    public function testSelectChecksTheValueAgainstTheHostOptions(): void
    {
        self::assertSame(['options' => [['value' => 'm-ana', 'label' => 'Ana'], ['value' => 'm-luis', 'label' => 'Luis']]], $this->getJson($this->url('assign') . '/options'));

        // A value the host does not offer (any more) is refused, nothing runs.
        foreach (['m-eve', 'M-ANA', 'm-ana '] as $value) {
            $this->act('assign', $value, 'card-x-' . count($this->store()->runs) . '-' . str_replace(' ', '_', $value));
            self::assertSame(422, $this->httpStatus());
            self::assertSame('card_action_invalid_value', $this->decode()['error']);
        }
        self::assertSame([], $this->store()->runs);

        self::assertSame('Assigned to Luis', $this->act('assign', 'm-luis', 'card-k2')['notice']);
        self::assertSame('m-luis', $this->store()->assignee['a1']);
        self::assertStringContainsString('Luis', $this->messageHtml());

        // The kinds do not mix: `resolve` takes no value, `assign` needs one; neither is offered as the other kind.
        $this->act('resolve', 'm-ana', 'card-k3');
        self::assertSame(403, $this->httpStatus());
        $this->act('assign', null, 'card-k4');
        self::assertSame(403, $this->httpStatus());
        $this->client->request(Request::METHOD_GET, $this->url('resolve') . '/options');
        self::assertSame(403, $this->httpStatus());
        self::assertCount(1, $this->store()->runs);
    }

    public function testCsrfAndIdempotencyKeyAreRequired(): void
    {
        $url = $this->url('resolve');
        foreach ([['HTTP_IDEMPOTENCY_KEY' => 'card-k1'], ['HTTP_IDEMPOTENCY_KEY' => 'card-k1', 'HTTP_X_CSRF_TOKEN' => 'forged']] as $server) {
            $this->client->request(Request::METHOD_POST, $url, server: $server + ['CONTENT_TYPE' => 'application/json'], content: '{}');
            self::assertSame(403, $this->httpStatus());
            self::assertSame('invalid_csrf', $this->decode()['error']);
        }
        $this->client->request(Request::METHOD_POST, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->config['csrf'], 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(400, $this->httpStatus());
        self::assertSame('idempotency_key_required', $this->decode()['error']);
        foreach (['client:abc', 'bad key', str_repeat('k', 81)] as $key) {
            $this->act('resolve', null, $key);
            self::assertSame(400, $this->httpStatus());
            self::assertSame('idempotency_key_invalid', $this->decode()['error']);
        }
        // Malformed bodies.
        foreach (['[', '{"value":1}', '{"other":"x"}', '"x"', '{"value":"' . str_repeat('v', 1100) . '"}'] as $body) {
            $this->client->request(Request::METHOD_POST, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => 'card-b', 'CONTENT_TYPE' => 'application/json'], content: $body);
            self::assertSame(400, $this->httpStatus(), $body);
            self::assertSame('invalid_body', $this->decode()['error']);
        }
        // An empty body is a `post` without value.
        $this->client->request(Request::METHOD_POST, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => 'card-e'], content: '');
        self::assertSame(200, $this->httpStatus());
        self::assertCount(1, $this->store()->runs);
    }

    public function testEveryOtherViewerAndTheHostRefusalAreDenied(): void
    {
        // A viewer whose card shows no actions, and the host's own refusal: 403.
        $config = $this->login($this->member('Vera', 'view'));
        $this->act('resolve', null, 'card-p', $config['csrf']);
        self::assertSame(403, $this->httpStatus());
        self::assertSame('card_action_forbidden', $this->decode()['error']);
        $this->client->request(Request::METHOD_GET, $this->url('assign') . '/options');
        self::assertSame(403, $this->httpStatus());
        // A member the provider hides the card from: exactly the answer of a card the message does not hold (a9).
        $config  = $this->login($this->member('Gus', null));
        $answers = [];
        foreach (['a1', 'a9'] as $id) {
            $this->client->request(Request::METHOD_POST, str_replace('/alert/a1/', '/alert/' . $id . '/', $this->url('resolve')), server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => 'card-g-' . $id, 'CONTENT_TYPE' => 'application/json'], content: '{}');
            $answers[] = [$this->httpStatus(), $this->decode()];
            $this->client->request(Request::METHOD_GET, str_replace('/alert/a1/', '/alert/' . $id . '/', $this->url('assign')) . '/options');
            $answers[] = [$this->httpStatus(), $this->decode()];
        }
        self::assertSame(404, $answers[0][0]);
        self::assertSame([$answers[0], $answers[1]], [$answers[2], $answers[3]]);
        $this->login($this->ana);
        $this->store()->refuse = true;
        $this->act('resolve', null, 'card-r');
        self::assertSame(403, $this->httpStatus());
        self::assertSame([], $this->store()->runs);

        // Someone who may not read the conversation: 404, as an unknown one.
        $stranger = $this->member('Stranger Sam', 'triage', false);
        $config   = $this->login($stranger);
        $this->act('resolve', null, 'card-s', $config['csrf']);
        self::assertSame(404, $this->httpStatus());
        self::assertSame([], $this->store()->runs);
    }

    public function testIdsAreScopedToTheirConversationAndCard(): void
    {
        $luis  = $this->user('Luis');
        $chat  = $this->get(ChatService::class);
        $dm    = $chat->openDirect($this->ana, $luis);
        $other = $this->get(ChatBotCardsInterface::class)->post($dm->getUuid(), 'alerts', 'alert', 'a9')->uuid;
        $note  = $chat->send($this->ana, $dm, "fyi\n\n#[…](note:n1)")->getUuid();
        $cases = [
            // The message of another conversation under this conversation's uuid.
            '/chat/api/conversations/' . $this->channel . '/messages/' . $other . '/cards/alert/a9/actions/resolve',
            // A card id the message does not hold (the card of another message).
            '/chat/api/conversations/' . $this->channel . '/messages/' . $this->message . '/cards/alert/a9/actions/resolve',
            // A type without a handler.
            '/chat/api/conversations/' . $dm->getUuid() . '/messages/' . $note . '/cards/note/n1/actions/resolve',
            // Unknown and look-alike uuids.
            '/chat/api/conversations/00000000-0000-4000-8000-000000000000/messages/' . $this->message . '/cards/alert/a1/actions/resolve',
            '/chat/api/conversations/' . $this->channel . '/messages/00000000-0000-4000-8000-000000000000/cards/alert/a1/actions/resolve',
        ];
        foreach ($cases as $index => $url) {
            $this->client->request(Request::METHOD_POST, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => 'card-c' . $index, 'CONTENT_TYPE' => 'application/json'], content: '{}');
            self::assertSame(404, $this->httpStatus(), $url);
            self::assertSame('not_found', $this->decode()['error']);
        }
        self::assertSame([], $this->store()->runs);
    }

    public function testAFailingHandlerKeepsNothingAndTheKeyStaysUsable(): void
    {
        $this->store()->fail = true;
        $this->act('resolve', null, 'card-f');
        self::assertSame(422, $this->httpStatus());
        self::assertSame('card_action_failed', $this->decode()['error']);
        $logs = json_encode($this->logger()->lines, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('RuntimeException', $logs);
        self::assertStringNotContainsString('tracker down', $logs, 'class names only');
        // The key was released with the rollback: the retry runs.
        $this->store()->fail = false;
        self::assertSame('Resolved', $this->act('resolve', null, 'card-f')['notice']);
        self::assertFalse($this->decode()['replayed']);
        // Options that fail read as none.
        $this->store()->failOptions = true;
        self::assertSame(['options' => []], $this->getJson($this->url('assign') . '/options'));
        $this->act('assign', 'm-ana', 'card-o');
        self::assertSame(422, $this->httpStatus());
        self::assertSame('card_action_invalid_value', $this->decode()['error']);
    }

    private function member(string $name, ?string $role, bool $join = true): TestUser
    {
        $user = $this->user($name);
        if ($join) {
            $this->get(ChatService::class)->openChannel($user, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        }
        if ($role !== null) {
            $this->store()->roles[$user->getChatPublicId()] = $role;
        }

        return $user;
    }

    private function url(string $action): string
    {
        return '/chat/api/conversations/' . $this->channel . '/messages/' . $this->message . '/cards/alert/a1/actions/' . $action;
    }

    /**
     * @return array<string, mixed>
     */
    private function act(string $action, ?string $value, string $key, ?string $csrf = null): array
    {
        $this->client->request(Request::METHOD_POST, $this->url($action), server: ['HTTP_X_CSRF_TOKEN' => $csrf ?? $this->config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => $key, 'CONTENT_TYPE' => 'application/json'], content: json_encode($value === null ? (object) [] : ['value' => $value], JSON_THROW_ON_ERROR));

        return $this->decode();
    }

    private function messageHtml(): string
    {
        $html = $this->getJson('/chat/api/conversations/' . $this->channel . '/messages')['messages'][0]['html'];
        assert(is_string($html));

        return $html;
    }

    private function logger(): RecordingLogger
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);
        $logger = $container->get('logger');
        assert($logger instanceof RecordingLogger);

        return $logger;
    }

    private function store(): TestAlertStore
    {
        return $this->get(TestAlertStore::class);
    }

    /** @phpstan-impure The status of the last request (each request changes it) */
    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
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
        self::assertSame(200, $this->httpStatus(), (string) $this->client->getResponse()->getContent());

        return $this->decode();
    }

    /**
     * @phpstan-impure The body of the last request (each request changes it)
     *
     * @return array<string, mixed>
     */
    private function decode(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }
}
