<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\ClientApi\ChatClientCall;
use Nowo\ChatKitBundle\ClientApi\ChatClientPeople;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestAccessPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientPrincipalResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_combine;
use function array_filter;
use function array_keys;
use function array_map;
use function json_encode;
use function range;
use function sprintf;
use function str_contains;

use const JSON_THROW_ON_ERROR;

/**
 * 2.28: GET contacts and POST direct in a host without contexts: the web picker's directory and access rule. The email
 * rule, `truncated` when the access rule drops candidates, the number of queries, and the budgets.
 */
final class ChatClientApiDirectUnboundTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private TestUser $ana;

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => [
            'realtime_events' => 'ids',
            'client_api'      => [
                'principal_resolver' => TestClientPrincipalResolver::class,
                'writes'             => true,
                'contacts'           => true,
                'limits'             => ['per_ip_per_minute' => 1000, 'per_token_per_minute' => 12, 'writes_per_token_per_minute' => 3, 'contacts_per_person_per_minute' => 10],
            ],
            'limits' => ['reads_per_minute' => 2, 'actions_per_minute' => 5],
        ]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana = $this->user('Ana');
        $this->grant('ana');
    }

    public function testTheHostDirectoryAnswersWithoutAContext(): void
    {
        $luis = $this->user('Luis');
        $this->user('Stranger');
        $this->user('Disabled');
        $me = $this->ok('GET', self::API . '/me', 'ana', null);
        self::assertSame([null, true, true], [$me['context'], $me['features']['contacts'], $me['features']['openDirect']]);

        $answer = $this->ok('GET', self::API . '/contacts', 'ana', null);
        self::assertSame([['uuid' => $luis->getChatPublicId(), 'name' => 'Luis', 'initials' => 'L', 'avatarUrl' => null, 'source' => 'group', 'via' => 'Team', 'email' => null, 'conversationUuid' => null]], $answer['contacts']);
        self::assertFalse($answer['truncated']);
        self::assertSame([], $this->ok('GET', self::API . '/contacts?q=%FF', 'ana', null)['contacts']);

        $body   = json_encode(['userUuid' => $luis->getChatPublicId()], JSON_THROW_ON_ERROR);
        $opened = $this->call('POST', self::API . '/direct', 'ana', null, $body, ['Idempotency-Key' => 'k-1']);
        self::assertSame(201, $opened->getStatusCode(), (string) $opened->getContent());
        $conversation = $this->em->getRepository(ChatConversation::class)->findOneBy([]);
        self::assertInstanceOf(ChatConversation::class, $conversation);
        $this->get(ChatService::class)->send($this->ana, $conversation, 'Hi');
        self::assertSame([self::decode($opened)['conversation']['uuid']], array_column($this->ok('GET', self::API . '/contacts', 'ana', null)['contacts'], 'conversationUuid'));
    }

    public function testAnEmailOnlyTellsPeopleOfOneNameApart(): void
    {
        foreach (['luis1' => 'Luis Gil', 'luis2' => 'LUÍS  GIL', 'luis3' => "Luis\u{200B} Gil", 'luis4' => "Lui\u{0455} Gil", 'luis5' => "Luis Gil\u{2800}", 'other' => 'Luisa Gil'] as $email => $name) {
            $this->em->persist(new TestUser($name, $email . '@example.test'));
        }
        $this->em->flush();
        $rows   = $this->ok('GET', self::API . '/contacts', 'ana', null)['contacts'];
        $emails = array_combine(array_column($rows, 'name'), array_column($rows, 'email'));
        self::assertEquals(['Luis Gil' => 'luis1@example.test', 'LUÍS  GIL' => 'luis2@example.test', "Luis\u{200B} Gil" => 'luis3@example.test', "Lui\u{0455} Gil" => 'luis4@example.test', "Luis Gil\u{2800}" => 'luis5@example.test', 'Luisa Gil' => null], $emails);
        // Alone in the answer (the others were not returned): no address.
        self::assertSame([null], array_column($this->ok('GET', self::API . '/contacts?limit=1', 'ana', null)['contacts'], 'email'));
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('crowds')]
    public function testTruncatedIsHonestWhenPeopleAreDropped(array $names, int $limit, int $returned, bool $truncated): void
    {
        foreach ($names as $name) {
            $this->em->persist(new TestUser($name));
        }
        $this->em->flush();
        $answer = $this->ok('GET', self::API . '/contacts?limit=' . $limit, 'ana', null);
        self::assertCount($returned, $answer['contacts']);
        self::assertSame($truncated, $answer['truncated']);
    }

    /**
     * @return iterable<string, array{list<string>, int, int, bool}>
     */
    public static function crowds(): iterable
    {
        $people = static fn (string $prefix, int $count): array => array_map(static fn (int $i): string => sprintf('%s %03d', $prefix, $i), range(1, $count));
        yield 'exactly the limit' => [$people('Person', 5), 5, 5, false];
        yield 'one more than the limit' => [$people('Person', 6), 5, 5, true];
        // The refused people come first in the host's order: asking for the limit only would answer nobody.
        yield 'refused people first' => [[...$people('Disabled', 40), ...$people('Person', 3)], 5, 3, false];
        yield 'more candidates than are read' => [[...$people('Disabled', ChatClientPeople::CANDIDATES), ...$people('Person', 3)], 5, 1, true];
    }

    public function testTheNumberOfQueriesDoesNotGrowWithThePeople(): void
    {
        $counts = [];
        foreach ([2, 10] as $people) {
            for ($i = 0; $i < $people; ++$i) {
                $chat = $this->get(ChatService::class);
                $chat->send($this->ana, $chat->openDirect($this->ana, $this->user('Person ' . $people . '-' . $i)), 'Hi');
            }
            $this->em->clear();
            $counter = $this->get(QueryCounter::class);
            $counter->clear();
            $rows = $this->ok('GET', self::API . '/contacts?limit=30', 'ana', null)['contacts'];
            self::assertNotContains(null, array_column($rows, 'conversationUuid'));
            $counts[] = $counter->count();
            self::assertCount(1, array_filter($counter->queries(), static fn (string $sql): bool => str_contains($sql, 'FROM nowo_chat_conversation')));
        }
        self::assertSame($counts[0], $counts[1]);
    }

    /**
     * Audit ZOA-L3: the caller's own reachability is asked once per request by the guard and once by the search, never per
     * candidate.
     */
    public function testTheCallersReachabilityIsAskedOncePerSearch(): void
    {
        for ($i = 0; $i < 25; ++$i) {
            $this->em->persist(new TestUser('Person ' . $i));
        }
        $this->em->flush();
        $policy        = $this->get(TestAccessPolicy::class);
        $policy->asked = [];
        self::assertCount(20, $this->ok('GET', self::API . '/contacts', 'ana', null)['contacts']);
        $asked = $this->get(TestAccessPolicy::class)->asked ?? [];
        self::assertCount(2, array_keys($asked, $this->ana->getChatPublicId(), true));
        self::assertCount(2 + 21, $asked);

        // Nobody is listed to a person the policy refuses (the guard already answers 401 to them).
        $call                                               = new ChatClientCall(new ChatClientPrincipal($this->ana, [ChatClientPrincipal::SCOPE_READ], 'tok'), null);
        $policy->unreachable[$this->ana->getChatPublicId()] = true;
        self::assertSame(['contacts' => [], 'truncated' => false], $this->get(ChatClientPeople::class)->search($call, null, 5));
    }

    public function testTheBudgets(): void
    {
        $luis = $this->user('Luis');
        $body = json_encode(['userUuid' => $luis->getChatPublicId()], JSON_THROW_ON_ERROR);
        $open = fn (string $token, string $key) => $this->call('POST', self::API . '/direct', $token, null, $body, ['Idempotency-Key' => $key]);
        // The token ids carry Ana's id: the limiter's storage outlives a test.
        // Three writes per token and minute; a refused person spends them too.
        self::assertSame(201, $open('ana', 'k-1')->getStatusCode());
        self::assertSame(404, $this->call('POST', self::API . '/direct', 'ana', null, '{}', ['Idempotency-Key' => 'k-2'])->getStatusCode());
        self::assertSame(200, $open('ana', 'k-3')->getStatusCode());
        $limited = $open('ana', 'k-4');
        self::assertError($limited, 429, 'rate_limited');
        self::assertGreaterThanOrEqual(1, (int) $limited->headers->get('Retry-After'));
        // Five actions per person, over her tokens.
        $this->grant('ana-2');
        self::assertSame(200, $open('ana-2', 'k-1')->getStatusCode());
        self::assertSame(200, $open('ana-2', 'k-2')->getStatusCode());
        self::assertError($open('ana-2', 'k-3'), 429, 'rate_limited');
        // Ten searches per person, over her tokens, apart from her two reads.
        foreach (['ana-3', 'ana-4'] as $token) {
            $this->grant($token);
            for ($i = 0; $i < 5; ++$i) {
                self::assertSame(200, $this->call('GET', self::API . '/contacts', $token, null)->getStatusCode());
            }
        }
        $limited = $this->call('GET', self::API . '/contacts', 'ana-4', null);
        self::assertError($limited, 429, 'rate_limited');
        self::assertGreaterThanOrEqual(1, (int) $limited->headers->get('Retry-After'));
        self::assertSame(200, $this->call('GET', self::API . '/me', 'ana-4', null)->getStatusCode());
        self::assertSame(1, $this->em->getRepository(ChatConversation::class)->count([]));
        self::assertCount(4, $this->denied);
    }

    private function grant(string $token): void
    {
        $this->tokens()->grant($token, $this->ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-' . $token . '-' . $this->ana->getChatPublicId());
    }
}
