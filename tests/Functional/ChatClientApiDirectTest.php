<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\ClientApi\ChatClientPeople;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatIdempotencyKey;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Event\ChatClientApiDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestAccessPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestContextDirectory;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_diff_key;
use function array_keys;
use function array_map;
use function assert;
use function gc_collect_cycles;
use function json_encode;
use function memory_get_usage;
use function str_repeat;
use function strtoupper;

use const JSON_THROW_ON_ERROR;

/**
 * 2.28 (client API v1): GET contacts and POST direct in a host with contexts and a ChatContextDirectoryInterface. The port
 * is the only source of people in a context, every refusal of a person is the same audited 404 without a trace, an
 * existing conversation follows the visibility rule, and an empty one is in nobody's list.
 */
final class ChatClientApiDirectTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private TestUser $ana;

    private TestUser $luis;

    private TestUser $bea;

    /** @var list<ChatClientApiWriteEvent> */
    private array $written = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000, 'contacts_per_person_per_minute' => 100_000]],
            'push'       => true,
        ]);
    }

    protected function contextDirectory(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->bea  = $this->user('Bea');
        $this->tokens()->grant('ana', $this->ana, self::RW, null, 'tok-ana');
        $this->tokens()->grant('ana-2', $this->ana, self::RW, null, 'tok-ana-2');
        $this->tokens()->grant('ana-read', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-read');
        $this->tokens()->grant('ana-acme', $this->ana, self::RW, 'org:acme', 'tok-ana-acme');
        $this->tokens()->grant('luis', $this->luis, self::RW, null, 'tok-luis');
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true, $this->luis->getChatPublicId() => true];
        // Bea is in Ana's personal context only, Luis in both.
        $this->people()->members = [
            'personal' => [$this->ana->getChatPublicId(), $this->luis->getChatPublicId(), $this->bea->getChatPublicId()],
            'org:acme' => [$this->ana->getChatPublicId(), $this->luis->getChatPublicId()],
        ];
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatClientApiWriteEvent::class, function (ChatClientApiWriteEvent $event): void {
            $this->written[] = $event;
        });
    }

    public function testMeOffersBothOnlyToATokenThatMayWrite(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'ana');
        self::assertSame([true, true, 30], [$me['features']['contacts'], $me['features']['openDirect'], $me['limits']['contactsMax']]);
        $me = $this->ok('GET', self::API . '/me', 'ana-read');
        self::assertSame([true, false], [$me['features']['contacts'], $me['features']['openDirect']]);
        $me = $this->ok('GET', self::API . '/me', 'ana-acme', null);
        self::assertSame(['org:acme', true, true], [$me['context'], $me['features']['contacts'], $me['features']['openDirect']]);
    }

    public function testContactsAreThePeopleOfTheContextOnly(): void
    {
        $contacts = $this->ok('GET', self::API . '/contacts', 'ana-read');
        self::assertSame(['contacts', 'truncated'], array_keys($contacts));
        self::assertFalse($contacts['truncated']);
        // The caller is in the port's answer and never in this one; `via` is null when empty.
        self::assertSame([
            ['uuid' => $this->luis->getChatPublicId(), 'name' => 'Luis', 'initials' => 'L', 'avatarUrl' => null, 'source' => 'member', 'via' => null, 'email' => null, 'conversationUuid' => null],
            ['uuid' => $this->bea->getChatPublicId(), 'name' => 'Bea', 'initials' => 'B', 'avatarUrl' => null, 'source' => 'member', 'via' => null, 'email' => null, 'conversationUuid' => null],
        ], $contacts['contacts']);

        // By header and by a bound token.
        foreach ([['ana', 'org:acme'], ['ana-acme', null]] as [$token, $context]) {
            $acme = $this->ok('GET', self::API . '/contacts', $token, $context)['contacts'];
            self::assertSame([[$this->luis->getChatPublicId(), 'Acme']], array_map(static fn (array $row): array => [$row['uuid'], $row['via']], $acme));
        }
        // A context the person does not belong to, and a bound token naming another one.
        self::assertError($this->call('GET', self::API . '/contacts', 'ana-acme', 'personal'), 403, 'context_forbidden');
        self::assertError($this->call('GET', self::API . '/contacts', 'ana', null), 400, 'context_required');

        // The port gets the context, the trimmed and cut text and a bounded limit above the answer's.
        $this->people()->searches = [];
        $this->ok('GET', self::API . '/contacts?limit=1&q=%20' . str_repeat('x', 90) . '%20', 'ana');
        $this->ok('GET', self::API . '/contacts?q=%20', 'ana', 'org:acme');
        self::assertSame([['personal', str_repeat('x', 80), ChatClientPeople::CANDIDATES + 1], ['org:acme', null, ChatClientPeople::CANDIDATES + 1]], $this->people()->searches);
    }

    /**
     * An empty direct conversation somebody opened (the other person never saw it) adds nobody to the list
     * of a context its port does not return: `conversationUuid` decorates the port's rows only.
     */
    public function testAnExistingConversationNeverAddsAPersonToAContext(): void
    {
        $empty = $this->dm($this->ana, $this->bea);
        self::assertSame([$this->luis->getChatPublicId()], array_column($this->ok('GET', self::API . '/contacts', 'ana', 'org:acme')['contacts'], 'uuid'));
        self::assertSame([], $this->ok('GET', self::API . '/contacts?q=Bea', 'ana', 'org:acme')['contacts']);
        // Empty: no uuid, where the port returns her too.
        self::assertSame([null, null], array_column($this->ok('GET', self::API . '/contacts', 'ana')['contacts'], 'conversationUuid'));
        // With a message neither.
        $this->get(ChatService::class)->send($this->bea, $empty, 'Hi');
        self::assertSame([$this->luis->getChatPublicId()], array_column($this->ok('GET', self::API . '/contacts', 'ana-acme', null)['contacts'], 'uuid'));
        // Where the port returns Bea, the row carries the conversation.
        self::assertSame([null, $empty->getUuid()], array_column($this->ok('GET', self::API . '/contacts', 'ana')['contacts'], 'conversationUuid'));
        // The context policy hides it: no uuid.
        $this->contexts()->hidden = [$empty->getUuid()];
        self::assertSame([null, null], array_column($this->ok('GET', self::API . '/contacts', 'ana')['contacts'], 'conversationUuid'));
    }

    public function testOpenCreatesOnceAndTellsNobody(): void
    {
        $first = $this->open('ana', $this->luis, 'k-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getContent());
        self::assertSame('no-store, private', $first->headers->get('Cache-Control'));
        $body = self::decode($first);
        self::assertSame(['conversation'], array_keys($body));
        $uuid = $body['conversation']['uuid'];
        // The object of GET conversations/{uuid}.
        self::assertSame($this->ok('GET', self::API . '/conversations/' . $uuid, 'ana'), $body);
        self::assertSame(['direct', $this->luis->getChatPublicId(), 2, true, null], [$body['conversation']['kind'], $body['conversation']['peerUuid'], $body['conversation']['membersCount'], $body['conversation']['canSend'], $body['conversation']['lastMessage']]);
        // The port was asked, before; the context policy never about a conversation that does not exist.
        self::assertSame([['personal', $this->luis->getChatPublicId()]], $this->people()->asked);
        self::assertNotContains('', array_column($this->contexts()->asked, 'uuid'));

        // Another key: it exists (200). The replay of the first key: 201 again, nothing written.
        self::assertSame([200, $uuid], $this->opened($this->open('ana', $this->luis, 'k-2')));
        self::assertSame([201, $uuid], $this->opened($this->open('ana', $this->luis, 'k-1')));
        self::assertSame([200, $uuid], $this->opened($this->open('ana', $this->luis, 'k-2')));
        // The other person opening it, another token with the same key: the same conversation.
        self::assertSame([200, $uuid], $this->opened($this->open('luis', $this->ana, 'k-1')));
        self::assertSame([200, $uuid], $this->opened($this->open('ana-2', $this->luis, 'k-1')));
        self::assertSame([1, 2, 4, 0], [$this->rows(ChatConversation::class), $this->rows(ChatParticipant::class), $this->rows(ChatIdempotencyKey::class), $this->rows(ChatMessage::class)]);

        // Nothing reaches the other person: no hub event, no push.
        self::assertSame([], $this->get(RecordingRealtime::class)->published);
        self::assertSame([], $this->get(RecordingPushSender::class)->sent);
        self::assertSame([[false, 'tok-ana'], [false, 'tok-ana'], [true, 'tok-ana'], [true, 'tok-ana'], [false, 'tok-luis'], [false, 'tok-ana-2']], array_map(static fn (ChatClientApiWriteEvent $event): array => [$event->replayed, $event->tokenId], $this->written));
        self::assertSame(['open_direct', $uuid, null, 'personal', $this->ana->getChatPublicId()], [$this->written[0]->action, $this->written[0]->conversationUuid, $this->written[0]->messageUuid, $this->written[0]->contextKey, $this->written[0]->userPublicId]);
    }

    public function testAnEmptyConversationIsInNobodysListUntilItsFirstMessage(): void
    {
        $older = $this->dm($this->ana, $this->bea);
        $this->get(ChatService::class)->send($this->bea, $older, 'One');
        $this->ok('GET', self::API . '/conversations', 'ana');
        $before = $this->ok('GET', self::API . '/conversations?limit=1', 'ana');
        self::assertSame(1, $before['unreadTotal']);
        $uuid = self::decode($this->open('ana', $this->luis, 'k-1'))['conversation']['uuid'];

        foreach (['', '?archived=1', '?closed=1', '?limit=1'] as $query) {
            self::assertNotContains($uuid, array_column($this->ok('GET', self::API . '/conversations' . $query, 'ana')['conversations'], 'uuid'), $query);
            $list = $this->ok('GET', self::API . '/conversations' . $query, 'luis');
            self::assertSame([[], null, 0, false], [$list['conversations'], $list['nextCursor'], $list['unreadTotal'], $list['unreadTotalCapped']], $query);
        }
        // The empty conversation (the newest activity) takes no place in a page and moves no cursor.
        self::assertSame($before, $this->ok('GET', self::API . '/conversations?limit=1', 'ana'));
        // Closed by the opener: still not listed.
        self::assertSame(200, $this->call('POST', self::API . '/conversations/' . $uuid . '/close', 'ana')->getStatusCode());
        self::assertSame([], $this->ok('GET', self::API . '/conversations?closed=1', 'ana')['conversations']);
        // Audit ZOA-L1: no contact row names it, to the other person or to the opener. She gets back to it with POST direct.
        foreach (['ana' => 'Luis', 'luis' => 'Ana'] as $token => $name) {
            self::assertSame([null], array_column($this->ok('GET', self::API . '/contacts?q=' . $name, $token)['contacts'], 'conversationUuid'));
        }
        self::assertSame([200, $uuid], $this->opened($this->open('ana', $this->luis, 'k-again')));
        self::assertSame([], $this->ok('GET', self::API . '/conversations/' . $uuid . '/messages', 'ana')['messages']);

        $sent = $this->call('POST', self::API . '/conversations/' . $uuid . '/messages', 'ana', 'personal', '{"text":"Hello"}', ['Idempotency-Key' => 's-1']);
        self::assertSame(201, $sent->getStatusCode(), (string) $sent->getContent());
        foreach (['ana' => 'Luis', 'luis' => 'Ana'] as $token => $name) {
            self::assertSame([$uuid], array_column($this->ok('GET', self::API . '/contacts?q=' . $name, $token)['contacts'], 'conversationUuid'));
        }
        $list = $this->ok('GET', self::API . '/conversations', 'luis');
        self::assertSame([[$uuid], 1], [array_column($list['conversations'], 'uuid'), $list['unreadTotal']]);
        self::assertSame([$uuid, $older->getUuid()], array_column($this->ok('GET', self::API . '/conversations', 'ana')['conversations'], 'uuid'));
    }

    /**
     * Audit ZOA-M1: opening a conversation tells no address. `subtitle` is empty until the first message, on every route
     * that answers the conversation.
     */
    public function testAnEmptyConversationTellsNoEmail(): void
    {
        $eva = new TestUser('Eva', 'eva@example.test');
        $this->em->persist($eva);
        $this->em->flush();
        $this->people()->members['personal'][] = $eva->getChatPublicId();

        self::assertSame([null], array_column($this->ok('GET', self::API . '/contacts?q=Eva', 'ana')['contacts'], 'email'));
        $created = $this->open('ana', $eva, 'k-1');
        $uuid    = self::decode($created)['conversation']['uuid'];
        $answers = [$created, $this->open('ana', $eva, 'k-1'), $this->open('ana', $eva, 'k-2'), $this->call('GET', self::API . '/conversations/' . $uuid, 'ana')];
        self::assertSame([201, 201, 200, 200], array_map(static fn (Response $answer): int => $answer->getStatusCode(), $answers));
        foreach ($answers as $answer) {
            self::assertSame(['Eva', ''], [self::decode($answer)['conversation']['title'], self::decode($answer)['conversation']['subtitle']]);
            self::assertStringNotContainsString('example.test', (string) $answer->getContent());
        }

        // From the first message on: as before 2.28.
        self::assertSame(201, $this->call('POST', self::API . '/conversations/' . $uuid . '/messages', 'ana', 'personal', '{"text":"Hello"}', ['Idempotency-Key' => 's-1'])->getStatusCode());
        self::assertSame('eva@example.test', $this->ok('GET', self::API . '/conversations/' . $uuid, 'ana')['conversation']['subtitle']);
        self::assertSame(['eva@example.test'], array_column($this->ok('GET', self::API . '/conversations', 'ana')['conversations'], 'subtitle'));
    }

    public function testEveryRefusedPersonIsTheSameAuditedNotFoundWithoutATrace(): void
    {
        $stranger = $this->user('Stranger');
        $disabled = $this->user('Disabled');
        $outside  = $this->user('Outside');
        foreach ([$stranger, $disabled] as $member) {
            $this->people()->members['personal'][] = $member->getChatPublicId();
        }
        $luis  = $this->luis->getChatPublicId();
        $cases = [
            'missing'                     => [[], 'personal'],
            'null'                        => [['userUuid' => null], 'personal'],
            'a number'                    => [['userUuid' => 7], 'personal'],
            'a list'                      => [['userUuid' => [$luis]], 'personal'],
            'empty'                       => [['userUuid' => ''], 'personal'],
            'not an id'                   => [['userUuid' => "no such\0one"], 'personal'],
            'too long'                    => [['userUuid' => str_repeat('a', 191)], 'personal'],
            'unknown'                     => [['userUuid' => '00000000-0000-4000-8000-000000000000'], 'personal'],
            'another case (a look-alike)' => [['userUuid' => strtoupper($luis)], 'personal'],
            'padded'                      => [['userUuid' => $luis . ' '], 'personal'],
            'oneself'                     => [['userUuid' => $this->ana->getChatPublicId()], 'personal'],
            'not allowed to write to'     => [['userUuid' => $stranger->getChatPublicId()], 'personal'],
            'an unreachable account'      => [['userUuid' => $disabled->getChatPublicId()], 'personal'],
            'outside every context'       => [['userUuid' => $outside->getChatPublicId()], 'personal'],
            'outside this context'        => [['userUuid' => $this->bea->getChatPublicId()], 'org:acme'],
        ];
        $headers = null;
        foreach ($cases as $case => [$body, $context]) {
            $this->denied = [];
            $response     = $this->call('POST', self::API . '/direct', 'ana', $context, $body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'k-refused']);
            self::assertError($response, 404, 'not_found');
            self::assertSame([['not_found', 'tok-ana', $this->ana->getChatPublicId(), '203.0.113.0/24']], array_map(static fn (ChatClientApiDeniedEvent $event): array => [$event->reason, $event->tokenId, $event->userPublicId, $event->ipPrefix], $this->denied), $case);
            $seen = array_diff_key($response->headers->all(), ['x-request-id' => true, 'date' => true]);
            $headers ??= $seen;
            self::assertSame($headers, $seen, $case);
        }
        // The same with a bound token.
        self::assertError($this->open('ana-acme', $this->bea, 'k-refused', null), 404, 'not_found');
        self::assertSame([0, 0, 0], [$this->rows(ChatConversation::class), $this->rows(ChatParticipant::class), $this->rows(ChatIdempotencyKey::class)]);
        self::assertSame([], $this->written);
        // No refusal took the key.
        self::assertSame(201, $this->open('ana', $this->luis, 'k-refused')->getStatusCode());
        self::assertSame(200, $this->open('ana-acme', $this->luis, 'k-other', null)->getStatusCode());
    }

    public function testAnExistingConversationFollowsTheVisibilityRule(): void
    {
        $dm = $this->dm($this->ana, $this->bea);
        // A new one with Bea is refused in Acme; the existing one is shown there by the context policy, so it opens.
        self::assertSame([200, $dm->getUuid()], $this->opened($this->open('ana', $this->bea, 'k-1', 'org:acme')));
        self::assertSame([], $this->people()->asked);
        // Hidden there: the same 404, the replay too.
        $this->contexts()->hidden = [$dm->getUuid()];
        self::assertError($this->open('ana', $this->bea, 'k-1', 'org:acme'), 404, 'not_found');
        self::assertError($this->open('ana', $this->bea, 'k-2', 'org:acme'), 404, 'not_found');
        self::assertSame(1, $this->rows(ChatIdempotencyKey::class));
    }

    public function testAReplayChecksAccessAgainAndAKeyIsForOnePerson(): void
    {
        self::assertSame(201, $this->open('ana', $this->luis, 'k-1')->getStatusCode());
        self::assertError($this->open('ana', $this->bea, 'k-1'), 422, 'idempotency_mismatch');
        // A refused person is a 404 whatever the key was used for.
        self::assertError($this->call('POST', self::API . '/direct', 'ana', 'personal', '{"userUuid":"nobody"}', ['Idempotency-Key' => 'k-1']), 404, 'not_found');
        self::assertSame(1, $this->rows(ChatConversation::class));

        $policy                                              = $this->get(TestAccessPolicy::class);
        $policy->unreachable[$this->luis->getChatPublicId()] = true;
        self::assertError($this->open('ana', $this->luis, 'k-1'), 404, 'not_found');
        $policy->unreachable = [];
        self::assertSame(201, $this->open('ana', $this->luis, 'k-1')->getStatusCode());

        // The conversation is gone: a replay writes nothing, a new key opens a new one.
        self::assertTrue($this->get(ChatService::class)->dropEmptyDirect($this->em->getRepository(ChatConversation::class)->findAll()[0]));
        self::assertError($this->open('ana', $this->luis, 'k-1'), 404, 'not_found');
        self::assertSame(0, $this->rows(ChatConversation::class));
        self::assertSame(201, $this->open('ana', $this->luis, 'k-3')->getStatusCode());
    }

    public function testTheRequestItselfIsChecked(): void
    {
        self::assertError($this->open('ana-read', $this->luis, 'k-1'), 403, 'insufficient_scope');
        $body = json_encode(['userUuid' => $this->luis->getChatPublicId()], JSON_THROW_ON_ERROR);
        self::assertError($this->call('POST', self::API . '/direct', 'ana', 'personal', $body), 400, 'idempotency_key_required');
        self::assertError($this->call('POST', self::API . '/direct', 'ana', 'personal', $body, ['Idempotency-Key' => 'bad key!']), 400, 'idempotency_key_invalid');
        foreach (['', 'nope', '"text"', '[1]', '{"userUuid":"' . str_repeat('a', 4096) . '"}'] as $invalid) {
            self::assertError($this->call('POST', self::API . '/direct', 'ana', 'personal', $invalid, ['Idempotency-Key' => 'k-1']), 400, 'invalid_json');
        }
        self::assertError($this->call('POST', self::API . '/direct', 'ana', 'personal', '{"userUuid":"x","text":"Hi"}', ['Idempotency-Key' => 'k-1']), 422, 'unsupported_field');
        foreach (['0', '31', '-1', 'x', '1x', ''] as $limit) {
            self::assertError($this->call('GET', self::API . '/contacts?limit=' . $limit, 'ana'), 400, 'invalid_limit');
        }
        self::assertError($this->call('GET', self::API . '/contacts', 'nobody'), 401, 'invalid_token');
        self::assertSame(0, $this->rows(ChatConversation::class));
    }

    /**
     * REQ-RUNTIME-002: one kernel, no services resetter. People, contexts and access change between requests; every answer
     * follows the request's own, and memory stays flat.
     */
    public function testNothingIsKeptBetweenRequestsOnOneKernel(): void
    {
        $luis     = $this->luis->getChatPublicId();
        $baseline = 0;
        for ($round = 0; $round < 200; ++$round) {
            $in                                  = $round % 2 === 0;
            $this->people()->members['org:acme'] = $in ? [$this->ana->getChatPublicId(), $luis] : [$this->ana->getChatPublicId()];
            self::assertSame($in ? [$luis] : [], array_column($this->ok('GET', self::API . '/contacts', 'ana', 'org:acme')['contacts'], 'uuid'), 'round ' . $round);
            self::assertCount(2, $this->ok('GET', self::API . '/contacts', 'ana')['contacts']);
            self::assertSame([$this->ana->getChatPublicId(), $this->bea->getChatPublicId()], array_column($this->ok('GET', self::API . '/contacts', 'luis')['contacts'], 'uuid'));
            $opened = $this->open('ana', $this->luis, 'k-' . $round, 'org:acme');
            self::assertSame($in ? 201 : 404, $opened->getStatusCode(), 'round ' . $round);
            if ($in) {
                $this->get(ChatService::class)->dropEmptyDirect($this->em->getRepository(ChatConversation::class)->findAll()[0]);
            }
            $this->people()->searches     = [];
            $this->people()->asked        = [];
            $this->tokens()->requests     = [];
            $this->contexts()->asked      = [];
            $this->contexts()->principals = [];
            $this->denied                 = [];
            $this->written                = [];
            $this->get(QueryCounter::class)->clear();
            if ($round === 50) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
        }
        gc_collect_cycles();
        self::assertLessThan($baseline + 4 * 1024 * 1024, memory_get_usage());
    }

    private function people(): TestContextDirectory
    {
        return $this->get(TestContextDirectory::class);
    }

    private function open(string $token, TestUser $other, string $key, ?string $context = 'personal'): Response
    {
        return $this->call('POST', self::API . '/direct', $token, $context, json_encode(['userUuid' => $other->getChatPublicId()], JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    /**
     * @return array{int, string|null}
     */
    private function opened(Response $response): array
    {
        return [$response->getStatusCode(), self::decode($response)['conversation']['uuid'] ?? null];
    }

    private function dm(TestUser $a, TestUser $b): ChatConversation
    {
        return $this->get(ChatService::class)->openDirect($a, $b);
    }

    /**
     * @param class-string $class
     */
    private function rows(string $class): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(e)')->from($class, 'e')->getQuery()->getSingleScalarResult();
    }
}
