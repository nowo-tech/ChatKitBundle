<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\ClientApi\ChatClientCursor;
use Nowo\ChatKitBundle\Controller\ChatSearchController;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Search\ChatMessageSearchHit;
use Nowo\ChatKitBundle\Search\ChatSearchText;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function array_column;
use function array_diff;
use function array_keys;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function gc_collect_cycles;
use function http_build_query;
use function json_encode;
use function memory_get_usage;
use function sort;
use function str_contains;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.31 (client API v1, CK-CLIENT-SEARCH): `GET search/messages` is the web's message search narrowed to the request's
 * context. A client never finds what the same person cannot find on the web (other tenants and contexts, channels the
 * person is not in, other people's conversations and tickets, deleted and edited text, hidden reference titles, thread
 * replies of hidden conversations); unknown and forbidden filters give byte-identical answers; the bounds, the cursor
 * and the budget shared with the web hold; one kernel serves every caller in turn (FrankenPHP worker mode).
 */
final class ChatClientApiSearchTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string SEARCH = '/api/chat/v1/search/messages';

    protected function chatKitConfig(): array
    {
        $search = match ($this->name()) {
            'testOffByDefault'                    => ['enabled' => false],
            'testOutOfContextRowsNeverEndTheList' => ['enabled' => true, 'page_size' => 2],
            default                               => ['enabled' => true],
        };
        $limits = $this->name() === 'testTheWebAndTheClientShareOneBudget' ? 3 : 100_000;

        return self::clientApiConfig([
            'client_api'   => ['limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000]],
            'limits'       => ['searches_per_minute' => $limits],
            'search'       => $search,
            'message_menu' => ['threads' => ['enabled' => true]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
    }

    public function testOffByDefault(): void
    {
        $ana = $this->user('Ana');
        $this->tokens()->grant('ana', $ana);
        $me = $this->ok('GET', '/api/chat/v1/me', 'ana');
        self::assertFalse($me['features']['search']);
        self::assertTrue($me['features']['conversationSearch']);
        self::assertError($this->call('GET', self::SEARCH . '?q=hello', 'ana'), 404, 'not_found');
        self::assertSame('not_found', $this->denied[0]->reason);
        // Anonymous: 401 first, whatever the switch says.
        self::assertError($this->call('GET', self::SEARCH . '?q=hello'), 401, 'invalid_token');
        // Audit ZOS-I1: with search off no call spends the person's web search budget.
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $limiter = $container->get('limiter.nowo_chat_search');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        self::assertSame(100_000, $limiter->create(ChatSearchController::LIMITER_KEY . $ana->getChatPublicId())->consume(0)->getRemainingTokens());
        // The service itself answers nothing while search is off.
        $search = $this->get(ChatMessageSearch::class);
        self::assertSame([], $search->searchWithin($ana, $search->query('hello'), static fn (): bool => true)->page->hits);
    }

    public function testTheFeatureAndTheScope(): void
    {
        $ana = $this->user('Ana');
        $this->tokens()->grant('ana', $ana);
        $this->tokens()->grant('ana-none', $ana, []);
        self::assertTrue($this->ok('GET', '/api/chat/v1/me', 'ana')['features']['search']);
        self::assertSame(['messages' => [], 'nextCursor' => null], $this->ok('GET', self::SEARCH . '?q=hello', 'ana'));
        self::assertError($this->call('GET', self::SEARCH . '?q=hello', 'ana-none'), 403, 'insufficient_scope');
        self::assertError($this->call('GET', self::SEARCH . '?q=hello', 'ana', null), 400, 'context_required');
        self::assertError($this->call('GET', self::SEARCH . '?q=hello', 'ana', 'org:acme'), 403, 'context_forbidden');
    }

    /**
     * The web's matrix, then the context on top: in every context a client finds a subset of what the same person finds
     * on the web, and exactly the web's rows that the context includes.
     */
    public function testAClientNeverFindsWhatTheWebHides(): void
    {
        $ana                           = $this->user('Ana');
        $luis                          = $this->user('Luis');
        $eve                           = $this->user('Eve');
        $stranger                      = $this->user('Stranger Sam');
        $agent                         = $this->user('Agent Alice');
        $chat                          = $this->get(ChatService::class);
        $this->contexts()->acmeMembers = [$ana->getChatPublicId() => true, $luis->getChatPublicId() => true, $agent->getChatPublicId() => true];

        $direct    = $chat->send($luis, $chat->openDirect($ana, $luis), 'The invoice for March is ready');
        $other     = $chat->send($luis, $chat->openDirect($luis, $eve), 'Private invoice between Luis and Eve');
        $channel   = $chat->send($ana, $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme')), 'Channel invoice for the project');
        $anaTicket = $chat->send($ana, $chat->openSupport($ana), 'Support invoice question from Ana');
        $eveTicket = $chat->send($eve, $chat->openSupport($eve), 'Support invoice question from Eve');
        $mine      = $chat->send($stranger, $chat->openDirect($stranger, $agent), 'Stranger invoice to the agent');
        $deleted   = $chat->send($ana, $chat->openDirect($ana, $eve), 'Deleted invoice draft');
        $chat->delete($ana, $deleted);
        $hiddenDm                 = $chat->send($ana, $chat->openDirect($ana, $agent), 'Invoice in a direct the host hides');
        $this->contexts()->hidden = [$hiddenDm->getConversation()->getUuid()];

        foreach (['ana' => $ana, 'luis' => $luis, 'eve' => $eve, 'sam' => $stranger, 'alice' => $agent] as $token => $user) {
            $this->tokens()->grant($token, $user);
        }
        $this->tokens()->grant('ana-acme', $ana, [ChatClientPrincipal::SCOPE_READ], 'org:acme');

        // The web (ChatMessageSearch::search(), the dock's own path) for reference.
        self::assertSame($this->sorted([$direct, $channel, $anaTicket, $hiddenDm]), $this->web($ana, 'invoice'));
        self::assertSame($this->sorted([$direct, $other, $channel]), $this->web($luis, 'invoice'));
        self::assertSame($this->sorted([$mine, $eveTicket, $anaTicket, $hiddenDm, $channel]), $this->web($agent, 'invoice'));

        // The personal context: no Acme channel (another tenant), no conversation the host hides.
        self::assertSame($this->sorted([$direct, $anaTicket]), $this->client('ana', 'invoice'));
        // The Acme context, by header and by a bound token: the channel too.
        self::assertSame($this->sorted([$direct, $channel, $anaTicket]), $this->client('ana', 'invoice', [], 'org:acme'));
        self::assertSame($this->sorted([$direct, $channel, $anaTicket]), $this->client('ana-acme', 'invoice', [], null));
        self::assertSame($this->sorted([$direct, $other]), $this->client('luis', 'invoice'));
        self::assertSame($this->sorted([$other, $eveTicket]), $this->client('eve', 'invoice'));
        // Never in the channel (the provider never lists it to strangers): not in any context.
        self::assertSame($this->sorted([$mine]), $this->client('sam', 'invoice'));
        self::assertSame($this->sorted([$mine, $eveTicket, $anaTicket]), $this->client('alice', 'invoice'));

        // Every client answer is a subset of the web's for the same person.
        self::assertSame($this->sorted([$mine, $eveTicket, $anaTicket, $channel]), $this->client('alice', 'invoice', [], 'org:acme'));
        foreach ([['ana', $ana, 'personal'], ['ana', $ana, 'org:acme'], ['luis', $luis, 'personal'], ['luis', $luis, 'org:acme'], ['eve', $eve, 'personal'], ['sam', $stranger, 'personal'], ['alice', $agent, 'org:acme'], ['alice', $agent, 'personal']] as [$token, $user, $context]) {
            self::assertSame([], array_values(array_diff($this->client($token, 'invoice', [], $context), $this->web($user, 'invoice'))), $token . ' in ' . $context);
        }
        // The rows carry what the web rows carry, plus the marked segments; plain text only.
        $row = $this->page('ana', 'march')['messages'][0];
        self::assertSame(['uuid', 'threadRootUuid', 'conversation', 'author', 'createdAt', 'snippet', 'segments'], array_keys($row));
        self::assertSame(['uuid' => $direct->getConversation()->getUuid(), 'kind' => 'direct', 'title' => 'Luis'], $row['conversation']);
        self::assertSame(['name' => 'Luis', 'publicId' => $luis->getChatPublicId()], $row['author']);
        self::assertContains(['text' => 'March', 'mark' => true], $row['segments']);
    }

    public function testDeletedEditedAndHiddenTextIsNeverFound(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $this->tokens()->grant('luis', $luis);
        $dm     = $chat->openDirect($ana, $luis);
        $edited = $chat->send($ana, $dm, 'the original pelican text');
        $chat->edit($edited, 'the corrected flamingo text');
        $removed = $chat->send($ana, $dm, 'a pelican to delete');
        $chat->delete($ana, $removed);
        $hidden = $chat->send($ana, $dm, 'placeholder');
        $this->storeBody($hidden, 'see #[Pelican plan](task:2)');

        // The old text of an edit, a deleted message and a reference title the reader may not open: on the web and here.
        self::assertSame([], $this->web($luis, 'pelican'));
        self::assertSame([], $this->client('luis', 'pelican'));
        self::assertSame($this->sorted([$edited]), $this->client('luis', 'flamingo'));
        self::assertStringNotContainsString('pelican', json_encode($this->page('luis', 'flamingo'), JSON_THROW_ON_ERROR));
    }

    public function testThreadRepliesFollowTheirConversation(): void
    {
        $ana                           = $this->user('Ana');
        $luis                          = $this->user('Luis');
        $chat                          = $this->get(ChatService::class);
        $threads                       = $this->get(ChatThreads::class);
        $this->contexts()->acmeMembers = [$ana->getChatPublicId() => true];
        $this->tokens()->grant('ana', $ana);
        $root           = $chat->send($ana, $chat->openDirect($ana, $luis), 'Root of the thread');
        [$reply]        = $threads->reply($luis, $root, 'A walrus in the thread', 'k-1');
        $channelRoot    = $chat->send($ana, $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme')), 'Channel root');
        [$channelReply] = $threads->reply($ana, $channelRoot, 'Another walrus in the channel thread', 'k-2');

        $personal = $this->page('ana', 'walrus')['messages'];
        self::assertSame([[$reply->getUuid(), $root->getUuid()]], array_map(static fn (array $row): array => [$row['uuid'], $row['threadRootUuid']], $personal));
        self::assertSame($this->sorted([$reply, $channelReply]), $this->client('ana', 'walrus', [], 'org:acme'));
    }

    /**
     * No oracle: a filter naming something unknown, something of another tenant or context, or a person outside the
     * context gives the same bytes as a filter that matches nothing.
     */
    public function testFiltersOutsideTheContextAnswerLikeUnknownOnes(): void
    {
        $ana                           = $this->user('Ana');
        $luis                          = $this->user('Luis');
        $eve                           = $this->user('Eve');
        $bob                           = $this->user('Bob');
        $chat                          = $this->get(ChatService::class);
        $this->contexts()->acmeMembers = [$ana->getChatPublicId() => true];
        $this->tokens()->grant('ana', $ana);
        $channel = $chat->send($luis, $chat->openChannel($luis, new ChatChannel(TestChannelProvider::KEY, 'Acme')), 'Budget for the tenant');
        $bobs    = $chat->send($bob, $channel->getConversation(), 'Budget from Bob, who writes in Acme only');
        $foreign = $chat->send($eve, $chat->openDirect($luis, $eve), 'Budget between Luis and Eve');
        $chat->send($ana, $chat->openDirect($ana, $luis), 'Budget nothing');

        $empty = $this->rawBody('ana', ['q' => 'budget', 'conversation' => '0190a1b2-0000-7000-8000-000000000000']);
        foreach ([
            ['conversation' => $channel->getConversation()->getUuid()],
            ['conversation' => $foreign->getConversation()->getUuid()],
            ['conversation' => 'not-a-uuid'],
            ['conversation' => $channel->getConversation()->getUuid(), 'from' => $luis->getChatPublicId()],
            ['from' => $eve->getChatPublicId(), 'conversation' => '0190a1b2-0000-7000-8000-000000000000'],
        ] as $filters) {
            self::assertSame($empty, $this->rawBody('ana', ['q' => 'budget'] + $filters), json_encode($filters, JSON_THROW_ON_ERROR));
        }
        // A person who writes only in another context, one who writes only where Ana cannot read, and one who does not
        // exist: the same empty page.
        foreach ([$bob->getChatPublicId(), $eve->getChatPublicId(), 'nobody-at-all'] as $author) {
            self::assertSame('{"messages":[],"nextCursor":null}', $this->rawBody('ana', ['q' => 'budget', 'from' => $author]));
        }
        self::assertSame($this->sorted([$bobs]), $this->client('ana', 'budget', ['from' => $bob->getChatPublicId()], 'org:acme'));
        // In Acme the channel filter finds the channel's row.
        self::assertSame($this->sorted([$channel, $bobs]), $this->client('ana', 'budget', ['conversation' => $channel->getConversation()->getUuid()], 'org:acme'));
        self::assertSame([], $this->denied, 'empty answers are not refusals');
    }

    public function testBoundsAndWildcards(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $this->tokens()->grant('ana', $ana);
        $dm      = $chat->openDirect($ana, $luis);
        $percent = $chat->send($ana, $dm, 'a discount of 50% today');
        $chat->send($ana, $dm, 'a discount of 500 today');
        $under = $chat->send($ana, $dm, 'the key a_b is set');
        $chat->send($ana, $dm, 'the key axb is set');

        self::assertSame($this->sorted([$percent]), $this->web($ana, '50%'));
        self::assertSame($this->sorted([$percent]), $this->client('ana', '50%'));
        // `_` is Markdown emphasis: the text people see (and the search text) has no `_`, on the web as here; it never
        // works as a LIKE wildcard either (`axb` is not found).
        self::assertSame([], $this->web($ana, 'a_b'));
        self::assertSame([], $this->client('ana', 'a_b'));
        self::assertSame($this->sorted([$under]), $this->client('ana', 'ab'));
        self::assertSame([], $this->client('ana', '%%'));

        self::assertError($this->call('GET', self::SEARCH . '?q=a', 'ana'), 400, 'query_too_short');
        self::assertError($this->call('GET', self::SEARCH, 'ana'), 400, 'query_too_short');
        self::assertError($this->call('GET', self::SEARCH . '?q[]=hello', 'ana'), 400, 'query_too_short');
        self::assertError($this->call('GET', self::SEARCH . '?' . http_build_query(['q' => str_repeat('x', 201)]), 'ana'), 400, 'query_too_long');
        foreach (['0', '51', 'x', '', '1.5', '-1'] as $limit) {
            self::assertError($this->call('GET', self::SEARCH . '?q=discount&limit=' . $limit, 'ana'), 400, 'invalid_limit');
        }
        $conversationCursor = ChatClientCursor::after($dm);
        foreach (['nope', '!!', $conversationCursor, str_repeat('A', 65), ChatClientCursor::search(1) . 'x'] as $cursor) {
            self::assertError($this->call('GET', self::SEARCH . '?' . http_build_query(['q' => 'discount', 'cursor' => $cursor]), 'ana'), 400, 'invalid_cursor');
        }
        // A cursor below every row: the end of the list; one above every row: the first page.
        self::assertSame(['messages' => [], 'nextCursor' => null], $this->ok('GET', self::SEARCH . '?' . http_build_query(['q' => 'discount', 'cursor' => ChatClientCursor::search(1)]), 'ana'));
        self::assertCount(2, $this->ok('GET', self::SEARCH . '?' . http_build_query(['q' => 'discount', 'cursor' => ChatClientCursor::search(999_999_999)]), 'ana')['messages']);
        // Paging: a full page carries the cursor of its last row.
        $first = $this->ok('GET', self::SEARCH . '?q=discount&limit=1', 'ana');
        self::assertCount(1, $first['messages']);
        self::assertNotNull($first['nextCursor']);
        $second = $this->ok('GET', self::SEARCH . '?' . http_build_query(['q' => 'discount', 'limit' => 1, 'cursor' => $first['nextCursor']]), 'ana');
        self::assertNotSame($first['messages'][0]['uuid'], $second['messages'][0]['uuid']);
    }

    /**
     * Rows of another context never end the list early: the cursor goes past them, and following it finds every row the
     * context includes.
     */
    public function testOutOfContextRowsNeverEndTheList(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $chat = $this->get(ChatService::class);
        $this->tokens()->grant('ana', $ana);
        $this->contexts()->acmeMembers = [$ana->getChatPublicId() => true];
        $dm                            = $chat->openDirect($ana, $luis);
        $acme                          = $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $old                           = $chat->send($luis, $dm, 'Lantern from long ago');
        $first                         = $chat->send($ana, $acme, 'Lantern in the channel, first');
        for ($i = 0; $i < ChatMessageSearch::MAX_ROUNDS * 2 + 3; ++$i) {
            $chat->send($ana, $acme, 'Lantern in the channel ' . $i);
            $chat->send($luis, $dm, 'Lantern in the direct ' . $i);
        }
        $last = $chat->send($ana, $acme, 'Lantern in the channel, last');
        $new  = $chat->send($luis, $dm, 'Lantern of today');

        // Personal: a channel of another context is left out before the SQL (never read, no round spent on it).
        $personal = $this->pages('ana', 'personal');
        self::assertSame([2], array_values(array_unique(array_map(count(...), array_slice($personal[1], 0, -1)))), 'every page but the last is full');
        self::assertContains($old->getUuid(), $personal[0]);
        self::assertContains($new->getUuid(), $personal[0]);
        self::assertNotContains($first->getUuid(), $personal[0]);
        self::assertCount(ChatMessageSearch::MAX_ROUNDS * 2 + 5, $personal[0]);

        // The host hides the direct conversation from the client API: its rows are narrowed one by one; the rounds may
        // stop on them, the cursor then goes on, and every channel row is found.
        $this->contexts()->hidden = [$dm->getUuid()];
        $acmeRows                 = $this->pages('ana', 'org:acme');
        self::assertContains($first->getUuid(), $acmeRows[0]);
        self::assertContains($last->getUuid(), $acmeRows[0]);
        self::assertNotContains($old->getUuid(), $acmeRows[0]);
        self::assertCount(ChatMessageSearch::MAX_ROUNDS * 2 + 5, $acmeRows[0]);
        self::assertGreaterThan(1, count($acmeRows[1]), 'more than one page');
    }

    /**
     * Every page of `GET search/messages?q=lantern` for the token in the context.
     *
     * @return array{list<string>, list<list<string>>} The uuids found and the uuids of each page
     */
    private function pages(string $token, string $context): array
    {
        $found  = [];
        $pages  = [];
        $cursor = null;
        do {
            $page    = $this->ok('GET', self::SEARCH . '?' . http_build_query(['q' => 'lantern'] + ($cursor === null ? [] : ['cursor' => $cursor])), $token, $context);
            $uuids   = array_column($page['messages'], 'uuid');
            $pages[] = $uuids;
            $found   = [...$found, ...$uuids];
            $cursor  = $page['nextCursor'];
        } while ($cursor !== null && count($pages) < 40);

        return [$found, $pages];
    }

    public function testTheWebAndTheClientShareOneBudget(): void
    {
        $ana = $this->user('Ana');
        $this->tokens()->grant('ana', $ana);
        $this->tokens()->grant('ana-2', $ana);
        $this->ok('GET', self::SEARCH . '?q=hello', 'ana');
        $this->ok('GET', self::SEARCH . '?q=hello', 'ana-2');
        $web = $this->kernel->getContainer()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $web);
        $web->disableReboot();
        $this->em->clear();
        $web->loginUser($this->em->find(TestUser::class, $ana->getId()) ?? $ana);
        $web->request('GET', '/chat/api/search?q=hello');
        self::assertSame(200, $web->getResponse()->getStatusCode());
        $response = $this->call('GET', self::SEARCH . '?q=hello', 'ana');
        self::assertError($response, 429, 'rate_limited');
        self::assertNotNull($response->headers->get('Retry-After'));
        // The query text is in no refusal.
        foreach ($this->denied as $event) {
            self::assertFalse(str_contains(json_encode((array) $event, JSON_THROW_ON_ERROR), 'hello'));
        }
    }

    /**
     * FrankenPHP worker mode, kernel kept alive: callers of different people and contexts in turn never see each other's
     * rows, and memory stays flat.
     */
    public function testOneKernelServesEveryoneInTurn(): void
    {
        $ana                           = $this->user('Ana');
        $luis                          = $this->user('Luis');
        $eve                           = $this->user('Eve');
        $chat                          = $this->get(ChatService::class);
        $this->contexts()->acmeMembers = [$ana->getChatPublicId() => true];
        $this->tokens()->grant('ana', $ana);
        $this->tokens()->grant('eve', $eve);
        $dm      = $chat->send($luis, $chat->openDirect($ana, $luis), 'Orchid for Ana');
        $channel = $chat->send($ana, $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme')), 'Orchid in Acme');
        $eves    = $chat->send($luis, $chat->openDirect($eve, $luis), 'Orchid for Eve');

        $round = function () use ($dm, $channel, $eves): void {
            self::assertSame($this->sorted([$dm, $channel]), $this->client('ana', 'orchid', [], 'org:acme'));
            self::assertSame($this->sorted([$eves]), $this->client('eve', 'orchid'));
            self::assertSame($this->sorted([$dm]), $this->client('ana', 'orchid'));
        };
        $round();
        gc_collect_cycles();
        $before = memory_get_usage();
        for ($i = 0; $i < 20; ++$i) {
            $round();
        }
        gc_collect_cycles();
        self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $before);
    }

    public function testConversationListSearch(): void
    {
        $ana                           = $this->user('Ana');
        $luis                          = $this->user('Luis Ñúñez');
        $eve                           = $this->user('Eve');
        $chat                          = $this->get(ChatService::class);
        $this->contexts()->acmeMembers = [$ana->getChatPublicId() => true];
        $this->tokens()->grant('ana', $ana);
        $chat->send($ana, $chat->openDirect($ana, $luis), 'hello');
        $chat->send($ana, $chat->openDirect($ana, $eve), 'hello');
        $chat->send($ana, $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme')), 'hello');

        $titles = fn (string $q, string $context = 'personal'): array => array_column($this->ok('GET', '/api/chat/v1/conversations?' . http_build_query(['q' => $q]), 'ana', $context)['conversations'], 'title');
        self::assertSame(['Luis Ñúñez'], $titles('ñÚñ'));
        self::assertSame(['Eve'], $titles('  EVE '));
        // The Acme channel is in another context: never matched here.
        self::assertSame([], $titles('acme'));
        self::assertSame(['#Acme'], $titles('acme', 'org:acme'));
        // Wildcards are plain text.
        self::assertSame([], $titles('%'));
        self::assertCount(2, $this->ok('GET', '/api/chat/v1/conversations?q=%20', 'ana')['conversations']);
        self::assertError($this->call('GET', '/api/chat/v1/conversations?' . http_build_query(['q' => str_repeat('x', 101)]), 'ana'), 400, 'query_too_long');
    }

    /**
     * @param array<string, string> $filters
     *
     * @return list<string> Sorted uuids the client finds (first page of 50)
     */
    private function client(string $token, string $text, array $filters = [], ?string $context = 'personal'): array
    {
        $uuids = array_column($this->page($token, $text, $filters, $context)['messages'], 'uuid');
        sort($uuids);

        return $uuids;
    }

    /**
     * @param array<string, string> $filters
     *
     * @return array<string, mixed>
     */
    private function page(string $token, string $text, array $filters = [], ?string $context = 'personal'): array
    {
        return $this->ok('GET', self::SEARCH . '?' . http_build_query(['q' => $text, 'limit' => 50] + $filters), $token, $context);
    }

    /**
     * @param array<string, string> $query
     */
    private function rawBody(string $token, array $query): string
    {
        $response = $this->call('GET', self::SEARCH . '?' . http_build_query($query), $token);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return (string) $response->getContent();
    }

    /**
     * @return list<string> Sorted uuids the web search finds for the person (first page of 50)
     */
    private function web(TestUser $user, string $text): array
    {
        $search = $this->get(ChatMessageSearch::class);
        $uuids  = array_map(static fn (ChatMessageSearchHit $hit): string => $hit->messageUuid, $search->search($user, $search->query($text), 50)->hits);
        sort($uuids);

        return $uuids;
    }

    /**
     * @param list<ChatMessage> $messages
     *
     * @return list<string>
     */
    private function sorted(array $messages): array
    {
        $uuids = array_map(static fn (ChatMessage $message): string => $message->getUuid(), $messages);
        sort($uuids);

        return $uuids;
    }

    private function storeBody(ChatMessage $message, string $body): void
    {
        $this->em->createQueryBuilder()->update(ChatMessage::class, 'm')->set('m.body', ':body')->set('m.searchText', ':search')->where('m.id = :id')
            ->setParameter('body', $body)->setParameter('search', ChatSearchText::indexable($body))->setParameter('id', $message->getId())->getQuery()->execute();
    }
}
