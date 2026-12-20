<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\ChatKitBundle\ClientApi\ChatWebContext;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatChannelRef;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatSidebarItem;
use Nowo\ChatKitBundle\Model\ChatSidebarSection;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestSidebarProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestWebContextResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_keys;
use function array_map;
use function array_replace_recursive;
use function assert;
use function count;
use function is_array;
use function json_decode;
use function sort;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * 2.24 (spec 305): the host's web context (ChatWebContextResolverInterface) narrows the web lists — conversation list,
 * page, sidebar rows, Explore and channelRefsFor() — by the client API's rule: a ChatKit-owned channel by the context
 * of its scope (TestChannelPolicy: `org:acme`), every other conversation by the context policy's includes()
 * (TestClientContextPolicy: the host channel in `org:acme` only, direct conversations everywhere). Access is unchanged.
 */
final class ChatWebContextTest extends ChannelTestCase
{
    use ClientApiCalls;

    private KernelBrowser $client;

    private TestUser $ana;

    private TestUser $bea;

    private ChatConversation $direct;

    private ChatConversation $owned;

    private ChatConversation $hosted;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::channelsConfig(), self::clientApiConfig(['client_api' => ['web_context_resolver' => TestWebContextResolver::class]]));
    }

    protected function sidebarProviders(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
        $this->ana    = $this->user('Ana');
        $this->bea    = $this->user('Bea');
        $service      = $this->get(ChatService::class);
        $this->owned  = $this->createChannel($this->ana, 'Zebra room', ChatChannelVisibility::Public, [$this->bea->getChatPublicId() => ChatChannelRole::Member])->getConversation();
        $this->direct = $service->openDirect($this->ana, $this->bea);
        $this->hosted = $service->channelConversation($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        foreach ([$this->direct, $this->owned, $this->hosted] as $conversation) {
            $service->send($this->bea, $conversation, 'Hola');
        }
        $this->client->loginUser($this->ana);
    }

    public function testWithoutAContextEveryConversationIsListedAndHiddenUnreadIsNull(): void
    {
        $list = $this->getJson('/chat/api/conversations');

        self::assertSame($this->uuids($this->direct, $this->owned, $this->hosted), $this->sorted(array_column($list['conversations'], 'uuid')));
        self::assertSame(3, $list['unreadTotal']);
        self::assertNull($list['hiddenUnread']);
        self::assertSame(1, $this->resolver()->calls, 'asked once for the request');
    }

    public function testAContextNarrowsTheConversationListAndCountsWhatItHides(): void
    {
        $this->resolver()->key = 'personal';

        $list = $this->getJson('/chat/api/conversations');
        self::assertSame([$this->direct->getUuid()], array_column($list['conversations'], 'uuid'), 'direct conversations belong to every context');
        self::assertSame(1, $list['unreadTotal'], 'only the listed conversations');
        self::assertSame(2, $list['hiddenUnread'], 'the two channels of org:acme');
        self::assertSame(1, $this->resolver()->calls, 'one answer per request, kept on the request');

        $this->resolver()->key = 'org:acme';
        $list                  = $this->getJson('/chat/api/conversations');
        self::assertSame($this->uuids($this->direct, $this->owned, $this->hosted), $this->sorted(array_column($list['conversations'], 'uuid')));
        self::assertSame(3, $list['unreadTotal']);
        self::assertSame(0, $list['hiddenUnread']);
        self::assertSame(2, $this->resolver()->calls, 'a new request asks again');
    }

    public function testAMutedHiddenConversationIsNotCounted(): void
    {
        $this->get(ChatService::class)->mute($this->ana, $this->hosted, new DateTimeImmutable('+1 day'));
        $this->resolver()->key = 'personal';

        self::assertSame(1, $this->getJson('/chat/api/conversations')['hiddenUnread']);
    }

    public function testAHiddenConversationStillOpensByUrl(): void
    {
        $this->resolver()->key = 'personal';

        $this->client->request(Request::METHOD_GET, '/chat/api/conversations/' . $this->owned->getUuid());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request(Request::METHOD_GET, '/chat/api/conversations/' . $this->owned->getUuid() . '/messages');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request(Request::METHOD_GET, '/chat/' . $this->owned->getUuid());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testThePageListIsNarrowedToo(): void
    {
        $this->client->request(Request::METHOD_GET, '/chat/');
        self::assertStringContainsString('Zebra room', (string) $this->client->getResponse()->getContent());

        $this->resolver()->key = 'personal';
        $this->client->request(Request::METHOD_GET, '/chat/');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('Zebra room', (string) $this->client->getResponse()->getContent());
    }

    public function testExploreListsTheChannelsOfTheContextOnly(): void
    {
        $this->resolver()->key = 'personal';
        self::assertSame([], $this->getJson('/chat/api/channels')['channels']);

        $this->resolver()->key = 'org:acme';
        self::assertSame(['Zebra room'], array_column($this->getJson('/chat/api/channels')['channels'], 'name'));

        $this->resolver()->key = null;
        self::assertSame(['Zebra room'], array_column($this->getJson('/chat/api/channels')['channels'], 'name'));
    }

    public function testTheSidebarLeavesOutRowsOfOtherContextsAndChannelRefsFollowTheRequest(): void
    {
        $channels                                     = $this->get(ChatChannelsInterface::class);
        $direct                                       = $this->direct->getUuid();
        $hosted                                       = $this->hosted->getUuid();
        $ana                                          = $this->ana;
        $this->get(TestSidebarProvider::class)->build = static fn (): iterable => [
            new ChatSidebarSection('channels', 'Channels', items: array_map(
                static fn (ChatChannelRef $ref): ChatSidebarItem => new ChatSidebarItem($ref->uuid, $ref->name, conversationUuid: $ref->conversationUuid, unread: $ref->unread),
                $channels->channelRefsFor($ana),
            )),
            new ChatSidebarSection('more', 'More', items: [
                new ChatSidebarItem('dm', 'Bea', conversationUuid: $direct),
                new ChatSidebarItem('project', 'Acme', conversationUuid: $hosted),
                new ChatSidebarItem('docs', 'Docs', url: '/docs'),
            ]),
        ];

        $sidebar = $this->getJson('/chat/api/sidebar');
        self::assertSame(['Zebra room'], array_column($sidebar['sections'][0]['items'], 'label'));
        self::assertSame(['Bea', 'Acme', 'Docs'], array_column($sidebar['sections'][1]['items'], 'label'));
        self::assertNull($sidebar['hiddenUnread']);

        $this->resolver()->key = 'personal';
        $sidebar               = $this->getJson('/chat/api/sidebar');
        self::assertSame([], $sidebar['sections'][0]['items'], 'channelRefsFor() answers the context of the request');
        self::assertSame(['Bea', 'Docs'], array_column($sidebar['sections'][1]['items'], 'label'), 'link rows stay');
        self::assertSame(1, $sidebar['hiddenUnread'], 'the host channel row; the owned channel never reached the section');

        // Outside a request there is no context: host code sees every channel.
        self::assertCount(1, $channels->channelRefsFor($this->ana));
    }

    public function testCloseAllReadClosesOnlyTheListedConversations(): void
    {
        $service = $this->get(ChatService::class);
        foreach ([$this->direct, $this->owned, $this->hosted] as $conversation) {
            $service->markRead($this->ana, $conversation, (int) $service->send($this->ana, $conversation, 'Visto')->getId());
        }
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string} $config */
        $config                = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $this->resolver()->key = 'personal';

        $this->client->request(Request::METHOD_POST, '/chat/api/conversations/archive-read', server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame(['archived' => 1], json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $this->resolver()->key = null;
        self::assertSame($this->uuids($this->owned, $this->hosted), $this->sorted(array_column($this->getJson('/chat/api/conversations')['conversations'], 'uuid')));
    }

    public function testAResolverThatThrowsFailsTheRequestWithoutLeakingAnything(): void
    {
        $this->resolver()->during = static fn (): never => throw new RuntimeException('org:secret-tenant-42');

        $this->client->request(Request::METHOD_GET, '/chat/api/conversations');
        self::assertSame(500, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('secret-tenant', (string) $this->client->getResponse()->getContent());
    }

    public function testThePolicySeesTheWebPrincipal(): void
    {
        $this->resolver()->key = 'personal';
        $this->getJson('/chat/api/conversations');

        $principals = $this->contexts()->principals;
        self::assertNotSame([], $principals, 'the direct and the host channel are asked to includes()');
        foreach ($principals as $principal) {
            self::assertSame(ChatWebContext::TOKEN_ID, $principal->tokenId);
            self::assertSame([ChatClientPrincipal::SCOPE_READ], $principal->scopes);
            self::assertNull($principal->contextKey);
            self::assertSame($this->ana->getChatPublicId(), $principal->user->getChatPublicId());
        }
        self::assertNotContains($this->owned->getUuid(), array_map(static fn (ChatClientConversationRef $ref): string => $ref->uuid, $this->contexts()->asked), 'an owned channel is placed by its scope');
    }

    public function testTicketsAndClosedConversationsFollowTheContext(): void
    {
        $service = $this->get(ChatService::class);
        $ticket  = $service->openSupport($this->ana);
        $service->send($this->ana, $ticket, 'Help');
        $service->archive($this->ana, [$this->direct, $this->hosted], true);
        $this->resolver()->key = 'personal';

        $open = $this->getJson('/chat/api/conversations');
        self::assertSame([$ticket->getUuid()], array_column($open['conversations'], 'uuid'), 'tickets belong to every context here');
        $closed = $this->getJson('/chat/api/conversations?archived=1');
        self::assertSame([$this->direct->getUuid()], array_column($closed['conversations'], 'uuid'), 'the closed host channel stays hidden');
        self::assertSame($open['hiddenUnread'], $closed['hiddenUnread'], 'the same hidden conversations in both lists');
    }

    public function testAResolverThatReadsTheChatDoesNotCallItself(): void
    {
        $channels                 = $this->get(ChatChannelsInterface::class);
        $seen                     = [];
        $this->resolver()->key    = 'personal';
        $this->resolver()->during = static function (ChatUserInterface $user) use ($channels, &$seen): void {
            $seen[] = count($channels->channelRefsFor($user));
        };

        self::assertSame([$this->direct->getUuid()], array_column($this->getJson('/chat/api/conversations')['conversations'], 'uuid'));
        self::assertSame(1, $this->resolver()->calls);
        self::assertSame([1], $seen, 'unfiltered inside the resolver');
    }

    public function testTheClientApiIgnoresTheWebResolver(): void
    {
        $this->tokens()->grant('ana-token', $this->ana);
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true];
        $this->resolver()->key         = 'personal';

        $response = $this->call('GET', '/api/chat/v1/conversations', 'ana-token', 'org:acme');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        /** @var array{conversations: list<array{uuid: string}>} $body */
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($this->uuids($this->direct, $this->owned, $this->hosted), $this->sorted(array_column($body['conversations'], 'uuid')));
        self::assertSame(0, $this->resolver()->calls);
    }

    public function testWithoutAContextTheAnswersHaveNoElsewhereFields(): void
    {
        $list = $this->getJson('/chat/api/conversations');
        self::assertSame(['conversations', 'unreadTotal', 'hiddenUnread'], array_keys($list), '2.26.1 shape');
        self::assertArrayNotHasKey('outsideContext', $this->conversationJson($this->owned));
        $this->client->request(Request::METHOD_GET, '/chat/' . $this->owned->getUuid());
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="chat-page-outside-context"]'));
    }

    public function testHiddenUnreadMessagesCountOnlyTheViewersOtherContexts(): void
    {
        $this->get(ChatService::class)->send($this->bea, $this->hosted, 'Otra');
        $this->resolver()->key = 'personal';

        // Not a member of org:acme: the two channels stay hidden but nothing is said about that context.
        $list = $this->getJson('/chat/api/conversations');
        self::assertSame(2, $list['hiddenUnread']);
        self::assertSame(0, $list['hiddenUnreadMessages']);
        self::assertSame([], $list['hiddenUnreadContexts']);
        self::assertNull($this->conversationJson($this->owned)['outsideContext'], 'no context of the viewer holds it');

        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true];
        $list                          = $this->getJson('/chat/api/conversations');
        self::assertSame(3, $list['hiddenUnreadMessages'], 'one in the owned channel, two in the host channel');
        self::assertSame([['key' => 'org:acme', 'name' => 'Acme', 'unread' => 3]], $list['hiddenUnreadContexts']);
        self::assertSame(1, $list['unreadTotal'], 'the kept rows only');
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Zebra room', $body, 'no title of a hidden conversation');
        self::assertStringNotContainsString('Otra', $body, 'no message of a hidden conversation');

        $this->get(ChatService::class)->mute($this->ana, $this->hosted, new DateTimeImmutable('+1 day'));
        self::assertSame([['key' => 'org:acme', 'name' => 'Acme', 'unread' => 1]], $this->getJson('/chat/api/conversations')['hiddenUnreadContexts'], 'muted rows leave the count');
    }

    public function testInTheirOwnContextNothingIsHiddenElsewhere(): void
    {
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true];
        $this->resolver()->key         = 'org:acme';

        $list = $this->getJson('/chat/api/conversations');
        self::assertSame(0, $list['hiddenUnreadMessages']);
        self::assertSame([], $list['hiddenUnreadContexts']);
        self::assertNull($this->conversationJson($this->owned)['outsideContext']);
    }

    public function testAConversationOpenedOutsideTheContextNamesItsContext(): void
    {
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true];
        $this->resolver()->key         = 'personal';

        self::assertSame(['key' => 'org:acme', 'name' => 'Acme'], $this->conversationJson($this->owned)['outsideContext']);
        self::assertSame(['key' => 'org:acme', 'name' => 'Acme'], $this->conversationJson($this->hosted)['outsideContext']);
        self::assertNull($this->conversationJson($this->direct)['outsideContext'], 'in the current context');

        $crawler = $this->client->request(Request::METHOD_GET, '/chat/' . $this->owned->getUuid());
        self::assertSame('This conversation is in Acme.', trim($crawler->filter('[data-testid="chat-page-outside-context"]')->text()));
        $crawler = $this->client->request(Request::METHOD_GET, '/chat/' . $this->direct->getUuid());
        self::assertCount(0, $crawler->filter('[data-testid="chat-page-outside-context"]'));
    }

    public function testOutsideContextNeverOpensAConversationTheViewerMayNotRead(): void
    {
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true];
        $this->resolver()->key         = 'personal';
        $cid                           = $this->user('Cid');
        $this->client->loginUser($cid);

        $this->client->request(Request::METHOD_GET, '/chat/api/conversations/' . $this->direct->getUuid());
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('outsideContext', (string) $this->client->getResponse()->getContent());
    }

    private function resolver(): TestWebContextResolver
    {
        return $this->get(TestWebContextResolver::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(string $url): array
    {
        $this->client->request(Request::METHOD_GET, $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($data));

        /* @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function conversationJson(ChatConversation $conversation): array
    {
        $conversation = $this->getJson('/chat/api/conversations/' . $conversation->getUuid())['conversation'];
        assert(is_array($conversation));

        /* @var array<string, mixed> $conversation */
        return $conversation;
    }

    /**
     * @return list<string>
     */
    private function uuids(ChatConversation ...$conversations): array
    {
        return $this->sorted(array_map(static fn (ChatConversation $conversation): string => $conversation->getUuid(), $conversations));
    }

    /**
     * @param array<mixed> $uuids
     *
     * @return list<string>
     */
    private function sorted(array $uuids): array
    {
        $list = [];
        foreach ($uuids as $uuid) {
            $list[] = (string) $uuid;
        }
        sort($list);

        return $list;
    }
}
