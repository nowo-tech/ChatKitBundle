<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

use function assert;
use function json_decode;
use function sort;
use function str_contains;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * 2.20 (CK-MCP-ORIGIN): the server-rendered "via agent" badge — on the full chat page (a message sent through an agent,
 * a message edited through one, none on a typed or deleted message) and in the search results — with the host's label
 * printed as text and the screen-reader sentence.
 */
final class ChatOriginBadgePageTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['search' => ['enabled' => true], 'origins' => ['labels' => ['import' => 'chat.edited']]]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testFullPageAndSearchResults(): void
    {
        $chat = $this->get(ChatService::class);
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $dm   = $chat->openDirect($ana, $luis);
        $chat->send($ana, $dm, 'zebra by an agent', 'mcp');
        $chat->send($luis, $dm, 'zebra typed');
        $edited = $chat->send($luis, $dm, 'zebra to edit');
        $chat->edit($edited, 'zebra edited by an import', 'import');
        $gone = $chat->send($ana, $dm, 'zebra removed', 'mcp');
        $chat->delete($ana, $gone);

        $this->login($luis);
        $page = $this->client->request(Request::METHOD_GET, '/chat/' . $dm->getUuid());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $badge = $this->row($page, 'zebra by an agent')->filter('.nowo-chat-origin-badge');
        self::assertCount(1, $badge);
        self::assertSame('mcp', $badge->attr('data-origin'));
        self::assertSame('via agent', trim($badge->filter('[aria-hidden="true"]')->text()));
        self::assertSame('Written through an agent (via agent)', trim($badge->filter('.nowo-chat-sr-only')->text()));
        self::assertCount(0, $this->row($page, 'zebra typed')->filter('.nowo-chat-origin-badge'));
        self::assertSame('edited', trim($this->row($page, 'zebra edited by an import')->filter('.nowo-chat-origin-badge [aria-hidden="true"]')->text()), 'the host\'s label');
        self::assertCount(1, $page->filter('li.nowo-chat-msg .nowo-chat-bubble--deleted'));
        self::assertCount(2, $page->filter('li.nowo-chat-msg .nowo-chat-origin-badge'), 'never on a deleted message');

        // The dock's labels (origin.ts), in the reader's locale, and the strings of the default one.
        $dock   = $this->client->request(Request::METHOD_GET, '/page');
        $config = json_decode((string) $dock->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertSame(['import' => 'edited'], $config['originLabels'] ?? null);
        self::assertSame('via agent', $config['i18n']['origin.agent'] ?? null);

        $results = $this->client->request(Request::METHOD_GET, '/chat/search?q=zebra');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $badges = $results->filter('.nowo-chat-search__author .nowo-chat-origin-badge');
        self::assertCount(2, $badges, 'search hits carry the origin of the message, or of its latest edit');
        $origins = $badges->each(static fn (Crawler $badge): string => (string) $badge->attr('data-origin'));
        sort($origins);
        self::assertSame(['import', 'mcp'], $origins);

        // The modal's fragment (the dock and the conversation window's search).
        $fragment = $this->client->request(Request::METHOD_GET, '/chat/search/results?q=zebra');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $badges = $fragment->filter('.nowo-chat-msearch__author .nowo-chat-origin-badge');
        self::assertCount(2, $badges);
        $badges = $badges->reduce(static fn (Crawler $badge): bool => $badge->attr('data-origin') === 'mcp');
        self::assertSame('Written through an agent (via agent)', trim($badges->filter('.nowo-chat-sr-only')->text()));
    }

    private function row(Crawler $page, string $text): Crawler
    {
        $row = $page->filter('li.nowo-chat-msg')->reduce(static fn (Crawler $li): bool => str_contains($li->text(), $text));
        self::assertCount(1, $row, $text);

        return $row;
    }

    private function login(TestUser $user): void
    {
        $this->em->clear();
        $found = $this->em->find(TestUser::class, $user->getId());
        self::assertInstanceOf(TestUser::class, $found);
        $this->client->loginUser($found);
    }
}
