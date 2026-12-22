<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\ClientApi\ChatClientCursor;
use Nowo\ChatKitBundle\Controller\ChatSearchController;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function array_column;
use function array_intersect;
use function array_map;
use function date;
use function http_build_query;
use function json_decode;
use function sort;

use const JSON_THROW_ON_ERROR;

/**
 * 2.31 (audit ZOS-L1, ZOS-I1): a token bound to one context learns nothing about the person's direct conversations and
 * tickets in other contexts. Hidden rows are never read: a word found only there answers the same bytes as an unknown
 * word (cursor null, with every filter), and paging never hands out the id of a hidden row. A token that may not search
 * here never spends the person's web search budget.
 */
final class ChatClientApiSearchOracleTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string SEARCH = '/api/chat/v1/search/messages';

    private const string NOTHING = '{"messages":[],"nextCursor":null}';

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000]],
            'limits'     => ['searches_per_minute' => $this->name() === 'testRefusedCallsSpendNoSearchBudget' ? 3 : 100_000],
            'search'     => ['enabled' => true],
        ]);
    }

    public function testHiddenRowsAnswerLikeUnknownWords(): void
    {
        $ana    = $this->user('Ana');
        $luis   = $this->user('Luis');
        $bea    = $this->user('Bea');
        $chat   = $this->get(ChatService::class);
        $hidden = $chat->openDirect($ana, $luis);
        $shown  = $chat->openDirect($ana, $bea);
        $this->tokens()->grant('ana-personal', $ana, [ChatClientPrincipal::SCOPE_READ], 'personal');

        $visible = [$chat->send($bea, $shown, 'Zebra crossing at the old bridge')];
        $secret  = [];
        for ($i = 0; $i < ChatMessageSearch::MAX_ROUNDS * 2 + 2; ++$i) {
            $secret[] = $chat->send($luis, $hidden, 'Zebra salary ' . $i);
            if ($i % 4 === 0) {
                $visible[] = $chat->send($bea, $shown, 'Zebra notes ' . $i);
            }
        }
        for ($i = 0; $i < 3; ++$i) {
            $secret[] = $chat->send($luis, $hidden, 'Okapi salary ' . $i);
        }
        $this->contexts()->hidden = [$hidden->getUuid()];
        $secretIds                = array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $secret);

        // A word found only in the hidden conversation answers exactly as a word found nowhere, with every filter.
        $today = date('Y-m-d');
        foreach ([[], ['from' => $luis->getChatPublicId()], ['after' => $today], ['before' => $today], ['after' => $today, 'before' => $today], ['from' => $luis->getChatPublicId(), 'after' => $today]] as $filters) {
            foreach (['unicornword', 'okapi', 'salary'] as $word) {
                foreach (['1', '2', '50'] as $limit) {
                    self::assertSame(self::NOTHING, $this->raw(['q' => $word, 'limit' => $limit] + $filters), $word . ' ' . http_build_query($filters) . ' limit ' . $limit);
                }
            }
        }

        // Paging through a word found on both sides: only the shown rows, and no cursor ever names a hidden row.
        foreach (['1', '2'] as $limit) {
            $found  = [];
            $cursor = null;
            $pages  = 0;
            do {
                $page = json_decode($this->raw(['q' => 'zebra', 'limit' => $limit] + ($cursor === null ? [] : ['cursor' => $cursor])), true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($page);
                $found  = [...$found, ...array_column($page['messages'], 'uuid')];
                $cursor = $page['nextCursor'];
                if ($cursor !== null) {
                    self::assertSame([], array_intersect([ChatClientCursor::readSearch($cursor)], $secretIds), 'a cursor names a hidden row');
                }
                ++$pages;
            } while ($cursor !== null && $pages < 40);
            $expected = array_map(static fn (ChatMessage $message): string => $message->getUuid(), $visible);
            sort($expected);
            sort($found);
            self::assertSame($expected, $found);
        }

        // The web still finds them for the same person (only the client's context hides them).
        $search = $this->get(ChatMessageSearch::class);
        self::assertCount(3, $search->search($ana, $search->query('okapi'))->hits);
    }

    public function testRefusedCallsSpendNoSearchBudget(): void
    {
        $ana = $this->user('Ana');
        $this->tokens()->grant('ana', $ana);
        $this->tokens()->grant('ana-none', $ana, []);
        for ($i = 0; $i < 5; ++$i) {
            self::assertError($this->call('GET', self::SEARCH . '?q=hello', 'ana-none'), 403, 'insufficient_scope');
            self::assertError($this->call('GET', self::SEARCH . '?q=hello', 'ana', 'org:acme'), 403, 'context_forbidden');
            self::assertError($this->call('GET', self::SEARCH . '?q=hello', 'ana', 'Not a context'), 400, 'invalid_context');
        }
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $limiter = $container->get('limiter.nowo_chat_search');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        self::assertSame(3, $limiter->create(ChatSearchController::LIMITER_KEY . $ana->getChatPublicId())->consume(0)->getRemainingTokens(), 'no search budget spent');
        for ($i = 0; $i < 3; ++$i) {
            $this->ok('GET', self::SEARCH . '?q=hello', 'ana');
        }
        self::assertError($this->call('GET', self::SEARCH . '?q=hello', 'ana'), 429, 'rate_limited');
    }

    /**
     * @param array<string, string> $query
     */
    private function raw(array $query): string
    {
        $response = $this->call('GET', self::SEARCH . '?' . http_build_query($query), 'ana-personal', null);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return (string) $response->getContent();
    }
}
