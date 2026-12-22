<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function count;
use function json_decode;
use function json_encode;
use function range;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.30 (CK-CLIENT-CARD-ACTIONS): card actions and one card's current state through the client API, with
 * `client_api.card_actions` and writes on. Every case is checked against the web dock's rule: the same service decides,
 * so the client can never act where the same person cannot on the web (other tenants, channels they are not in, cards of
 * messages they cannot see, cards that do not offer the action to them, the host's refusal), and a read-only token never
 * acts. The handler gets the web's scope plus the request's context and `api: true`.
 */
final class ChatClientApiCardActionsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const string ACME = 'org:acme';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private TestUser $ana;

    private string $channel;

    private string $message;

    /** @var list<ChatClientApiWriteEvent> */
    private array $writes = [];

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
        return self::clientApiConfig([
            'client_api'   => ['writes' => true, 'card_actions' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'message_menu' => ['threads' => ['enabled' => true]],
            'bots'         => ['alerts' => ['name' => 'Beacon alerts', 'card_types' => ['alert']]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana     = $this->member('Ana', 'triage');
        $this->channel = $this->get(ChatService::class)->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'))->getUuid();
        $this->message = $this->get(ChatBotCardsInterface::class)->post($this->channel, 'alerts', 'alert', 'a1')->uuid;
        $this->tokens()->grant('ana', $this->ana, self::RW, null, 'tok-ana');
        $this->tokens()->grant('ana-ro', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-ro');
        $this->listenToDenials();
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatClientApiWriteEvent::class, function (ChatClientApiWriteEvent $event): void {
            $this->writes[] = $event;
        });
    }

    public function testTheFeatureAndTheListedActionsFollowTheToken(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'ana', self::ACME);
        self::assertTrue($me['features']['cardActions']);
        self::assertTrue($me['features']['markUnread']);
        self::assertTrue($me['features']['threadRead']);
        self::assertSame(['resolve', 'assign', 'open'], array_column($this->bodyCard('ana')['actions'], 'key'));

        // A token without chat:write: no feature, and only the link stays on every card it reads.
        self::assertFalse($this->ok('GET', self::API . '/me', 'ana-ro', self::ACME)['features']['cardActions']);
        self::assertSame(['open'], array_column($this->bodyCard('ana-ro')['actions'], 'key'));
        self::assertSame(['open'], array_column($this->ok('GET', $this->cardUrl(), 'ana-ro', self::ACME)['card']['card']['actions'], 'key'));
        self::assertSame(['open'], array_column($this->ok('GET', self::API . '/conversations/' . $this->channel . '/messages/' . $this->message, 'ana-ro', self::ACME)['message']['body']['blocks'][0]['tokens'][0]['card']['actions'], 'key'));
    }

    public function testAPostRunsOnceAndAnswersTheCurrentCard(): void
    {
        $response = $this->act('ana', 'resolve', null, 'k1');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $answer = self::decode($response);
        self::assertSame([true, 'Resolved', false], [$answer['ok'], $answer['notice'], $answer['replayed']]);
        self::assertSame(['reference', true, 'alert', 'a1', 'resolved'], [$answer['card']['type'], $answer['card']['visible'], $answer['card']['refType'], $answer['card']['id'], $answer['card']['badge']]);
        self::assertSame(['resolve', 'assign', 'open'], array_column($answer['card']['card']['actions'], 'key'));
        // The card of the answer is the card of the message body, byte for byte.
        self::assertSame($this->bodyCard('ana'), $answer['card']['card']);

        // The handler got the dock's scope, plus the request's context and `api: true`.
        self::assertSame([['viewer' => $this->ana->getChatPublicId(), 'conversation' => $this->channel, 'kind' => 'channel', 'channel' => TestChannelProvider::KEY, 'context' => self::ACME, 'api' => true]], $this->store()->scopes);

        // A retry: answered without a second run, with the card as it is NOW (changed elsewhere since).
        $this->store()->status['a1'] = 'escalated';
        $replay                      = self::decode($this->act('ana', 'resolve', null, 'k1'));
        self::assertSame([true, '', true, 'escalated'], [$replay['ok'], $replay['notice'], $replay['replayed'], $replay['card']['badge']]);
        self::assertCount(1, $this->store()->runs);

        // The key for another request: refused, with the current card.
        self::assertError($this->act('ana', 'assign', 'm-ana', 'k1'), 422, 'idempotency_mismatch', ['card' => $replay['card']]);
        self::assertCount(1, $this->store()->runs);

        // Audited as the other client writes: ids only, the replay too.
        self::assertSame(
            [['card_action', 'tok-ana', $this->channel, $this->message, false, self::ACME], ['card_action', 'tok-ana', $this->channel, $this->message, true, self::ACME]],
            array_map(static fn (ChatClientApiWriteEvent $event): array => [$event->action, $event->tokenId, $event->conversationUuid, $event->messageUuid, $event->replayed, $event->contextKey], $this->writes),
        );

        // The key is scoped to the token (another device of Ana's is another key) and the client prefix the dock refuses.
        $this->tokens()->grant('ana-phone', $this->ana, self::RW, null, 'tok-ana-phone');
        self::assertFalse(self::decode($this->act('ana-phone', 'resolve', null, 'k1'))['replayed']);
        self::assertCount(2, $this->store()->runs);
    }

    public function testSelectOptionsAndValues(): void
    {
        self::assertSame(['options' => [['value' => 'm-ana', 'label' => 'Ana'], ['value' => 'm-luis', 'label' => 'Luis']], 'truncated' => false], $this->ok('GET', $this->url('assign') . '/options', 'ana', self::ACME));

        // A value offered twice keeps its first label and does not count twice.
        $this->store()->repeated = ['m-ana'];
        self::assertSame(['options' => [['value' => 'm-ana', 'label' => 'Ana'], ['value' => 'm-luis', 'label' => 'Luis']], 'truncated' => false], self::decode($this->call('GET', $this->url('assign') . '/options', 'ana', self::ACME)));
        $this->store()->repeated = [];

        // More than 100 distinct values: the first 100 and `truncated`; a value past the cut is not offered.
        $many = [];
        foreach (range(0, 100) as $index) {
            $many['m-' . $index] = 'Member ' . $index;
        }
        $this->store()->assignees = $many;
        $page                     = $this->ok('GET', $this->url('assign') . '/options', 'ana', self::ACME);
        self::assertSame([100, true], [count($page['options']), $page['truncated']]);
        $refused = $this->act('ana', 'assign', 'm-100', 'k-cut');
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame('card_action_invalid_value', self::decode($refused)['error']);
        self::assertSame('unresolved', self::decode($refused)['card']['badge']);
        $this->store()->assignees = ['m-ana' => 'Ana', 'm-luis' => 'Luis'];

        foreach (['m-eve', 'M-ANA', 'm-ana '] as $index => $value) {
            self::assertSame(422, $this->act('ana', 'assign', $value, 'k-bad-' . $index)->getStatusCode());
        }
        $answer = self::decode($this->act('ana', 'assign', 'm-luis', 'k-assign'));
        self::assertSame('Assigned to Luis', $answer['notice']);
        self::assertSame([['label' => 'Assignee', 'value' => 'Luis']], $answer['card']['card']['facts']);

        // The kinds do not mix.
        self::assertSame('card_action_forbidden', self::decode($this->act('ana', 'resolve', 'm-ana', 'k-mix-1'))['error']);
        self::assertSame('card_action_forbidden', self::decode($this->act('ana', 'assign', null, 'k-mix-2'))['error']);
        $options = $this->call('GET', $this->url('resolve') . '/options', 'ana', self::ACME);
        self::assertSame(403, $options->getStatusCode());
        self::assertSame('card_action_forbidden', self::decode($options)['error']);
        self::assertSame([['a1', 'assign', 'm-luis']], $this->store()->runs);
    }

    public function testTheRequestShape(): void
    {
        $url = $this->url('resolve');
        self::assertError($this->call('POST', $url, 'ana', self::ACME, '{}'), 400, 'idempotency_key_required');
        foreach (['bad key', str_repeat('k', 81)] as $key) {
            self::assertError($this->call('POST', $url, 'ana', self::ACME, '{}', ['Idempotency-Key' => $key]), 400, 'idempotency_key_invalid');
        }
        foreach (['[', '[1]', '"x"', '{"value":"' . str_repeat('v', 1100) . '"}'] as $index => $body) {
            self::assertError($this->call('POST', $url, 'ana', self::ACME, $body, ['Idempotency-Key' => 'b-' . $index]), 400, 'invalid_json');
        }
        self::assertError($this->call('POST', $url, 'ana', self::ACME, '{"other":"x"}', ['Idempotency-Key' => 'b-f']), 422, 'unsupported_field');
        self::assertError($this->call('POST', $url, 'ana', self::ACME, '{"value":1}', ['Idempotency-Key' => 'b-v']), 422, 'card_action_invalid_value');
        self::assertSame([], $this->store()->runs);
        // An empty body and `{"value": null}` are a `post`.
        self::assertSame(200, $this->call('POST', $url, 'ana', self::ACME, '', ['Idempotency-Key' => 'b-e'])->getStatusCode());
        self::assertSame(200, $this->call('POST', $url, 'ana', self::ACME, '{"value":null}', ['Idempotency-Key' => 'b-n'])->getStatusCode());
        self::assertCount(2, $this->store()->runs);
    }

    public function testAReadOnlyTokenNeverActs(): void
    {
        $refused = $this->act('ana-ro', 'resolve', null, 'k-ro');
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame('insufficient_scope', self::decode($refused)['error']);
        self::assertError($this->call('GET', $this->url('assign') . '/options', 'ana-ro', self::ACME), 404, 'not_found');
        self::assertSame([], $this->store()->runs);
        self::assertSame([], $this->writes);
    }

    /**
     * The client answers what the web dock answers the same person, for every kind of person: one who may act, one
     * whose card shows no action, one the card is hidden from, one outside the channel, one who may read but not write
     * the channel (the web asks only that they may read: the host's handler decides), and the host's own refusal.
     */
    public function testTheClientAnswersAsTheWebDock(): void
    {
        $people = [
            'ana'      => [$this->ana, 200],
            'vera'     => [$this->member('Vera', 'view'), 403],
            'gus'      => [$this->member('Gus', null), 404],
            'stranger' => [$this->member('Stranger Sam', 'triage', false), 404],
            'reader'   => [$this->member('Reader Rita', 'triage'), 200],
        ];
        $web = $this->webBrowser();
        foreach ($people as $token => [$person, $expected]) {
            $this->tokens()->grant($token, $person, self::RW, null, 'tok-' . $token);
            $client = $this->act($token, 'resolve', null, 'parity-' . $token);
            self::assertSame($expected, $client->getStatusCode(), $token . ': ' . $client->getContent());
            self::assertSame($expected, $this->webRun($web, $person, 'parity-web-' . $token), $token . ' on the web');
        }
        // A refusal carries the card as that person sees it: Vera's without actions.
        self::assertSame([], self::decode($this->act('vera', 'resolve', null, 'again-vera'))['card']['card']['actions']);
        // Audit ZOR-L1: a card hidden from Gus answers exactly like a card the message does not hold, on every route.
        $notHeld = static fn (string $url): string => str_replace('/cards/alert/a1', '/cards/alert/a9', $url);
        foreach ([
            ['POST', $this->url('resolve'), '{}'],
            ['GET', $this->url('assign') . '/options', null],
            ['GET', $this->cardUrl(), null],
        ] as [$method, $url, $body]) {
            $hidden = $this->call($method, $url, 'gus', self::ACME, $body, ['Idempotency-Key' => 'hidden-gus']);
            $absent = $this->call($method, $notHeld($url), 'gus', self::ACME, $body, ['Idempotency-Key' => 'absent-gus']);
            self::assertSame([404, $absent->getStatusCode()], [$hidden->getStatusCode(), 404], $url);
            // Same body apart from the request id.
            self::assertSame(array_diff_key(self::decode($absent), ['request_id' => true]), array_diff_key(self::decode($hidden), ['request_id' => true]), $url);
        }
        // The 404 carries no card.
        self::assertArrayNotHasKey('card', self::decode($this->act('stranger', 'resolve', null, 'again-stranger')));

        // The host's own refusal, on both.
        $this->store()->refuse = true;
        $refused               = $this->act('ana', 'resolve', null, 'parity-refused');
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame('card_action_forbidden', self::decode($refused)['error']);
        self::assertSame(403, $this->webRun($web, $this->ana, 'parity-web-refused'));
        // Two runs on each side: Ana's and Reader Rita's.
        self::assertCount(4, $this->store()->runs);
    }

    /**
     * Ids of other tenants, conversations, messages and cards: one audited 404 for the run, the options and the card,
     * exactly as an unknown id.
     */
    public function testEveryForeignIdIsOneAuditedNotFound(): void
    {
        $luis  = $this->member('Luis', 'triage');
        $chat  = $this->get(ChatService::class);
        $dm    = $chat->openDirect($this->ana, $luis);
        $other = $this->get(ChatBotCardsInterface::class)->post($dm->getUuid(), 'alerts', 'alert', 'a9')->uuid;
        $note  = $chat->send($this->ana, $dm, "fyi\n\n#[…](note:n1)")->getUuid();
        $base  = self::API . '/conversations/';
        $cases = [
            // The tenant boundary: the channel is outside the `personal` context.
            [$base . $this->channel . '/messages/' . $this->message . '/cards/alert/a1', 'personal'],
            // The message of another conversation under this conversation's uuid.
            [$base . $this->channel . '/messages/' . $other . '/cards/alert/a9', self::ACME],
            // A card id the message does not hold (the card of another message).
            [$base . $this->channel . '/messages/' . $this->message . '/cards/alert/a9', self::ACME],
            // Unknown uuids.
            [$base . '00000000-0000-4000-8000-000000000000/messages/' . $this->message . '/cards/alert/a1', self::ACME],
            [$base . $this->channel . '/messages/00000000-0000-4000-8000-000000000000/cards/alert/a1', self::ACME],
        ];
        foreach ($cases as $index => [$card, $context]) {
            self::assertError($this->call('GET', $card, 'ana', $context), 404, 'not_found');
            self::assertError($this->call('GET', $card . '/actions/assign/options', 'ana', $context), 404, 'not_found');
            self::assertError($this->call('POST', $card . '/actions/resolve', 'ana', $context, '{}', ['Idempotency-Key' => 'f-' . $index]), 404, 'not_found');
        }
        // A type no handler runs: its card reads, its actions are 404.
        self::assertSame(200, $this->call('GET', $base . $dm->getUuid() . '/messages/' . $note . '/cards/note/n1', 'ana')->getStatusCode());
        self::assertError($this->call('POST', $base . $dm->getUuid() . '/messages/' . $note . '/cards/note/n1/actions/resolve', 'ana', 'personal', '{}', ['Idempotency-Key' => 'f-note']), 404, 'not_found');
        self::assertSame([], $this->store()->runs);
        self::assertGreaterThanOrEqual(3 * count($cases) + 1, count(array_filter($this->denied, static fn ($denied): bool => $denied->reason === 'not_found')));

        // A deleted message holds no card any more.
        $message = $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $this->message]);
        self::assertInstanceOf(ChatMessage::class, $message);
        $message->delete($this->ana);
        $this->em->flush();
        self::assertError($this->call('GET', $this->cardUrl(), 'ana', self::ACME), 404, 'not_found');
        self::assertError($this->act('ana', 'resolve', null, 'f-deleted'), 404, 'not_found');
    }

    public function testOneCardsCurrentState(): void
    {
        $card = $this->ok('GET', $this->cardUrl(), 'ana', self::ACME)['card'];
        self::assertSame($this->bodyToken('ana'), $card);
        self::assertSame('unresolved', $card['badge']);
        // Changed elsewhere: the next read is the new state.
        $this->store()->status['a1'] = 'resolved';
        self::assertSame('resolved', $this->ok('GET', $this->cardUrl(), 'ana', self::ACME)['card']['badge']);
        // A reader the card is hidden from: 404, as for a card the message does not hold (the body shows them the
        // neutral placeholder, without type or id).
        $gus = $this->member('Gus', null);
        $this->tokens()->grant('gus', $gus, [ChatClientPrincipal::SCOPE_READ], null, 'tok-gus');
        self::assertError($this->call('GET', $this->cardUrl(), 'gus', self::ACME), 404, 'not_found');
        self::assertSame(['type' => 'reference', 'visible' => false, 'text' => 'Content not visible'], $this->bodyToken('gus'));
    }

    public function testAHandlerThatChecksAgainOrFails(): void
    {
        // A handler written for the web that checks the permission again in handle() still works: same scope.
        $this->store()->recheck = true;
        self::assertSame('Resolved', self::decode($this->act('ana', 'resolve', null, 'r-1'))['notice']);

        // A failing handler: 422 with the card; the key is released, the retry runs.
        $this->store()->fail = true;
        $failed              = $this->act('ana', 'resolve', null, 'r-2');
        self::assertSame(422, $failed->getStatusCode());
        self::assertSame('card_action_failed', self::decode($failed)['error']);
        self::assertSame('a1', self::decode($failed)['card']['id']);
        $this->store()->fail = false;
        self::assertFalse(self::decode($this->act('ana', 'resolve', null, 'r-2'))['replayed']);
        self::assertCount(2, $this->store()->runs);
    }

    /**
     * FrankenPHP worker mode (one kernel, no reset): people, tokens and contexts served in turn never see each other's
     * cards or actions, and a card changed between two requests is read fresh.
     */
    public function testOneKernelServesEveryoneInTurn(): void
    {
        $vera = $this->member('Vera', 'view');
        $this->tokens()->grant('vera', $vera, self::RW, null, 'tok-vera');
        for ($round = 0; $round < 20; ++$round) {
            $this->store()->status['a1'] = 'round-' . $round;
            self::assertSame(['resolve', 'assign', 'open'], array_column($this->ok('GET', $this->cardUrl(), 'ana', self::ACME)['card']['card']['actions'], 'key'));
            self::assertSame(['open'], array_column($this->ok('GET', $this->cardUrl(), 'ana-ro', self::ACME)['card']['card']['actions'], 'key'));
            self::assertSame([], $this->ok('GET', $this->cardUrl(), 'vera', self::ACME)['card']['card']['actions']);
            self::assertSame(404, $this->call('GET', $this->cardUrl(), 'ana', 'personal')->getStatusCode());
            self::assertSame(403, $this->act('vera', 'resolve', null, 'w-' . $round)->getStatusCode());
            self::assertSame('round-' . $round, $this->ok('GET', $this->cardUrl(), 'vera', self::ACME)['card']['badge']);
        }
        self::assertSame([], $this->store()->runs);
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
        $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;

        return $user;
    }

    private function cardUrl(): string
    {
        return self::API . '/conversations/' . $this->channel . '/messages/' . $this->message . '/cards/alert/a1';
    }

    private function url(string $action): string
    {
        return $this->cardUrl() . '/actions/' . $action;
    }

    private function act(string $token, string $action, ?string $value, string $key): Response
    {
        return $this->call('POST', $this->url($action), $token, self::ACME, json_encode($value === null ? (object) [] : ['value' => $value], JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    /**
     * @return array<string, mixed> The card token of the bot message, as the token reads the timeline
     */
    private function bodyToken(string $token): array
    {
        $messages = $this->ok('GET', self::API . '/conversations/' . $this->channel . '/messages', $token, self::ACME)['messages'];
        $bot      = array_values(array_filter($messages, fn (array $message): bool => $message['uuid'] === $this->message))[0];

        return $bot['body']['blocks'][0]['tokens'][0];
    }

    /**
     * @return array<string, mixed>
     */
    private function bodyCard(string $token): array
    {
        return $this->bodyToken($token)['card'];
    }

    private function webBrowser(): KernelBrowser
    {
        $browser = $this->kernel->getContainer()->get('test.client');
        assert($browser instanceof KernelBrowser);
        $browser->disableReboot();

        return $browser;
    }

    /** The dock's route for the same person: its HTTP status. */
    private function webRun(KernelBrowser $browser, TestUser $person, string $key): int
    {
        $browser->loginUser($person);
        $crawler = $browser->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string} $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $browser->request(Request::METHOD_POST, '/chat/api/conversations/' . $this->channel . '/messages/' . $this->message . '/cards/alert/a1/actions/resolve', server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => $key, 'CONTENT_TYPE' => 'application/json'], content: '{}');

        return $browser->getResponse()->getStatusCode();
    }

    private function store(): TestAlertStore
    {
        return $this->get(TestAlertStore::class);
    }
}
