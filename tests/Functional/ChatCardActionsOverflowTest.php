<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

use function array_filter;
use function array_values;
use function assert;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.17 (Beacon spec 275 FR-017): a card holds up to 5 actions; the dock renders each one inline with its slot and repeats
 * the ones from the third on in the "More" menu (a popover menu button). A sixth action is dropped and refused, an action
 * the host's isAllowed() refuses is rendered nowhere, and an action of the menu runs through the same route and checks
 * (CSRF, `Idempotency-Key`, isAllowed(), handle()) as an inline one.
 */
final class ChatCardActionsOverflowTest extends DatabaseTestCase
{
    /** The five actions of the wide test card, in order. */
    private const array FIVE = ['resolve', 'archive', 'assign', 'analyze', 'open'];

    private KernelBrowser $client;

    private TestUser $ana;

    private string $channel;

    private string $message;

    private string $csrf;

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
        $this->channel                                       = $this->get(ChatService::class)->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'))->getUuid();
        $this->store()->roles[$this->ana->getChatPublicId()] = 'triage';
        $this->store()->wide                                 = true;
        $this->message                                       = $this->get(ChatBotCardsInterface::class)->post($this->channel, 'alerts', 'alert', 'a1')->uuid;
        $this->client->loginUser($this->ana);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string} $config */
        $config     = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $this->csrf = $config['csrf'];
    }

    public function testFiveActionsInlineAndTheLastThreeRepeatedInTheMoreMenu(): void
    {
        $actions = $this->card()->filter('.nowo-chat-card__actions');
        self::assertSame('5', $actions->attr('data-card-actions'));

        $inline = $actions->filter('.nowo-chat-card__actions > .nowo-chat-card__action');
        self::assertSame(self::FIVE, $inline->each(static fn (Crawler $node): string => (string) $node->attr('data-card-action')));
        self::assertSame(['0', '1', '2', '3', '4'], $inline->each(static fn (Crawler $node): string => (string) $node->attr('data-card-slot')));
        self::assertSame(['Resolve', 'Archive', 'Assign', 'Analyze with AI', 'Open issue'], $inline->each(static fn (Crawler $node): string => $node->text()));

        // The menu button: right after the inline actions, its popover right after it (no implicit aria-details).
        $more = $actions->filter('button[data-card-more]');
        self::assertCount(1, $more);
        self::assertSame('More', $more->text());
        self::assertSame('menu', $more->attr('aria-haspopup'));
        self::assertSame('false', $more->attr('aria-expanded'));
        self::assertSame('button', $more->attr('type'));
        $menu = $actions->filter('[data-card-menu]');
        self::assertSame('auto', $menu->attr('popover'));
        $list = $menu->filter('.nowo-chat-card__menu-list');
        self::assertSame('menu nomemory', $list->attr('focusgroup'));
        self::assertSame('More actions', $list->attr('aria-label'));

        // From the third action on, each one again as a menu item with the same attributes (same wiring).
        $items = $menu->filter('.nowo-chat-card__menu-item');
        self::assertSame(['assign', 'analyze', 'open'], $items->each(static fn (Crawler $node): string => (string) $node->attr('data-card-action')));
        self::assertSame(['2', '3', '4'], $items->each(static fn (Crawler $node): string => (string) $node->attr('data-card-slot')));
        self::assertSame(['select', 'post', null], $items->each(static fn (Crawler $node): ?string => $node->attr('data-card-run')));
        self::assertNull($items->eq(0)->attr('aria-expanded'), 'a select item opens in place of "More"');
        self::assertSame('/issues/a1', $items->eq(2)->attr('href'));
        self::assertSame('false', $inline->eq(2)->attr('aria-expanded'));

        // The sixth action is over the cap: rendered nowhere.
        self::assertStringNotContainsString('escalate', $this->messageHtml());
        self::assertStringNotContainsString('Escalate', $this->messageHtml());
    }

    public function testTheSixthActionIsRefused(): void
    {
        $this->act('escalate', 'card-6th');
        self::assertSame(403, $this->httpStatus());
        self::assertSame('card_action_forbidden', $this->decode()['error']);
        self::assertSame([], $this->store()->runs);
    }

    public function testAnOverflowActionRunsLikeAnInlineOne(): void
    {
        // `analyze` is the fourth action: in the menu on every card width. Same route, CSRF, key, isAllowed(), handle().
        self::assertSame(['ok' => true, 'notice' => 'Analyzed', 'replayed' => false], $this->act('analyze', 'card-ov1'));
        self::assertSame([['a1', 'analyze', null]], $this->store()->runs);
        self::assertSame(['ok' => true, 'notice' => '', 'replayed' => true], $this->act('analyze', 'card-ov1'));
        self::assertCount(1, $this->store()->runs);

        // No CSRF header, no key: refused as for an inline action.
        $this->client->request(Request::METHOD_POST, $this->url('analyze'), server: ['HTTP_IDEMPOTENCY_KEY' => 'card-ov2', 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(403, $this->httpStatus());
        self::assertSame('invalid_csrf', $this->decode()['error']);
        $this->client->request(Request::METHOD_POST, $this->url('analyze'), server: ['HTTP_X_CSRF_TOKEN' => $this->csrf, 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(400, $this->httpStatus());
        self::assertSame('idempotency_key_required', $this->decode()['error']);

        // A `select` of the menu: its options and value as for an inline one.
        $this->client->request(Request::METHOD_GET, $this->url('assign') . '/options');
        self::assertSame(200, $this->httpStatus());
        $this->client->request(Request::METHOD_POST, $this->url('assign'), server: ['HTTP_X_CSRF_TOKEN' => $this->csrf, 'HTTP_IDEMPOTENCY_KEY' => 'card-ov3', 'CONTENT_TYPE' => 'application/json'], content: json_encode(['value' => 'm-luis'], JSON_THROW_ON_ERROR));
        self::assertSame(200, $this->httpStatus());
        self::assertSame('m-luis', $this->store()->assignee['a1']);
        self::assertCount(2, $this->store()->runs);
    }

    public function testEveryRefusedActionIsRenderedNowhereAndRefused(): void
    {
        foreach (['resolve', 'archive', 'assign', 'analyze'] as $index => $refused) {
            $this->store()->refused = [$refused];
            $card                   = $this->card();
            self::assertCount(0, $card->filter('[data-card-action="' . $refused . '"]'), $refused . ': neither inline nor in the menu');
            $expected = array_values(array_filter(self::FIVE, static fn (string $key): bool => $key !== $refused));
            self::assertSame($expected, $card->filter('.nowo-chat-card__actions > .nowo-chat-card__action')->each(static fn (Crawler $node): string => (string) $node->attr('data-card-action')));
            self::assertSame(['0', '1', '2', '3'], $card->filter('.nowo-chat-card__actions > .nowo-chat-card__action')->each(static fn (Crawler $node): string => (string) $node->attr('data-card-slot')));
            self::assertSame('4', $card->filter('.nowo-chat-card__actions')->attr('data-card-actions'));
            $this->act($refused, 'card-r' . $index);
            self::assertSame(403, $this->httpStatus(), $refused);
        }
        // All four host actions refused: only the provider's own link is left, inline, and no menu.
        $this->store()->refused = ['resolve', 'archive', 'assign', 'analyze'];
        $card                   = $this->card();
        self::assertSame(['open'], $card->filter('[data-card-action]')->each(static fn (Crawler $node): string => (string) $node->attr('data-card-action')));
        self::assertCount(0, $card->filter('[data-card-more], [data-card-menu]'));
        // Three actions: "More" and a menu holding the third (shown only on a narrow card, by CSS).
        $this->store()->refused = ['archive', 'analyze'];
        $card                   = $this->card();
        self::assertSame('3', $card->filter('.nowo-chat-card__actions')->attr('data-card-actions'));
        self::assertSame(['open'], $card->filter('.nowo-chat-card__menu-item')->each(static fn (Crawler $node): string => (string) $node->attr('data-card-action')));
        self::assertSame([], $this->store()->runs);
    }

    public function testARefusedSelectIsRefusedForItsOptionsAndItsValue(): void
    {
        // 2.18 (audit ZJS-I4): the host refuses the menu's `select` for this triager: no options, no run, 403 both.
        $this->store()->refused = ['assign'];
        $this->client->request(Request::METHOD_GET, $this->url('assign') . '/options');
        self::assertSame(403, $this->httpStatus());
        self::assertSame('card_action_forbidden', $this->decode()['error']);
        $this->client->request(Request::METHOD_POST, $this->url('assign'), server: ['HTTP_X_CSRF_TOKEN' => $this->csrf, 'HTTP_IDEMPOTENCY_KEY' => 'card-rs1', 'CONTENT_TYPE' => 'application/json'], content: json_encode(['value' => 'm-luis'], JSON_THROW_ON_ERROR));
        self::assertSame(403, $this->httpStatus());
        self::assertSame('card_action_forbidden', $this->decode()['error']);
        self::assertSame([], $this->store()->runs);
        self::assertArrayNotHasKey('a1', $this->store()->assignee);
    }

    public function testTwoReadersOfOneCardEachGetTheirOwnActions(): void
    {
        // 2.18 (audit ZJS-I4): two triagers read the same card in turn, in one kernel (worker mode); the host refuses
        // three actions to the second one only. Each render asks the host for that reader, nothing of one reader's
        // answer reaches the other, and the route refuses what the second reader does not see.
        $vera = $this->user('Vera');
        $this->get(ChatService::class)->openChannel($vera, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $this->store()->roles[$vera->getChatPublicId()]      = 'triage';
        $this->store()->refusedFor[$vera->getChatPublicId()] = ['resolve', 'archive', 'analyze'];
        $inline                                              = static fn (Crawler $card): array => $card->filter('.nowo-chat-card__actions > .nowo-chat-card__action')->each(static fn (Crawler $node): string => (string) $node->attr('data-card-action'));
        foreach ([1, 2] as $round) {
            $this->client->loginUser($this->ana);
            self::assertSame(self::FIVE, $inline($this->card()), 'Ana, round ' . $round);
            $this->client->loginUser($vera);
            $card = $this->card();
            self::assertSame(['assign', 'open'], $inline($card), 'Vera, round ' . $round);
            self::assertCount(0, $card->filter('[data-card-more], [data-card-menu]'));
        }
        $config = json_decode((string) $this->client->request(Request::METHOD_GET, '/page')->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($config) && is_string($config['csrf']));
        $this->client->request(Request::METHOD_POST, $this->url('analyze'), server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'HTTP_IDEMPOTENCY_KEY' => 'card-two1', 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(403, $this->httpStatus());
        $this->client->request(Request::METHOD_GET, $this->url('assign') . '/options');
        self::assertSame(200, $this->httpStatus());
        self::assertSame([], $this->store()->runs);
    }

    private function card(): Crawler
    {
        return (new Crawler('<div>' . $this->messageHtml() . '</div>'))->filter('.nowo-chat-card');
    }

    private function url(string $action): string
    {
        return '/chat/api/conversations/' . $this->channel . '/messages/' . $this->message . '/cards/alert/a1/actions/' . $action;
    }

    /**
     * @return array<string, mixed>
     */
    private function act(string $action, string $key): array
    {
        $this->client->request(Request::METHOD_POST, $this->url($action), server: ['HTTP_X_CSRF_TOKEN' => $this->csrf, 'HTTP_IDEMPOTENCY_KEY' => $key, 'CONTENT_TYPE' => 'application/json'], content: '{}');

        return $this->decode();
    }

    private function messageHtml(): string
    {
        $this->client->request(Request::METHOD_GET, '/chat/api/conversations/' . $this->channel . '/messages');
        self::assertSame(200, $this->httpStatus());
        $html = $this->decode()['messages'][0]['html'];
        assert(is_string($html));

        return $html;
    }

    private function store(): TestAlertStore
    {
        return $this->get(TestAlertStore::class);
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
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
