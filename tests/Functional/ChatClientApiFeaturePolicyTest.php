<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\ClientApi\ChatClientApiGuard;
use Nowo\ChatKitBundle\ClientApi\ChatClientFeatureGate;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatClientApiDeniedEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientFeaturePolicy;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Routing\RouterInterface;

use function array_column;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function file_put_contents;
use function json_encode;
use function sort;
use function str_starts_with;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;

use const JSON_THROW_ON_ERROR;

/**
 * 2.38 (spec 023): the host's client feature policy. The default allows everything; the support only mode leaves the
 * person their own tickets (list, conversation, messages, send) and the support routes, and every other route answers
 * 403 `feature_unavailable`; a policy that throws refuses every request.
 */
final class ChatClientApiFeaturePolicyTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const string RANDOM = '0190a0a0-0000-7000-8000-000000000001';

    private TestUser $ana;

    private TestUser $bea;

    private TestUser $luis;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'  => ['writes' => true, 'support' => true, 'support_agents' => true, 'feature_policy' => TestClientFeaturePolicy::class, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'attachments' => ['enabled' => true, 'scanner' => TestScanner::class],
        ]);
    }

    protected function attachments(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana  = $this->user('Ana');
        $this->bea  = $this->user('Agent Bea');
        $this->luis = $this->user('Luis');
        $rw         = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];
        $this->tokens()->grant('ana', $this->ana, $rw, null, 'tok-ana');
        $this->tokens()->grant('bea', $this->bea, $rw, null, 'tok-bea');
        $this->tokens()->grant('bea-support', $this->bea, [...$rw, ChatClientPrincipal::SCOPE_SUPPORT], null, 'tok-bea-support');
    }

    public function testEveryClientApiRouteHasAFeature(): void
    {
        $router = $this->kernel->getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $names = [];
        foreach (array_keys($router->getRouteCollection()->all()) as $name) {
            if (str_starts_with($name, ChatClientFeatureGate::ROUTE_PREFIX)) {
                $names[] = substr($name, strlen(ChatClientFeatureGate::ROUTE_PREFIX));
            }
        }
        sort($names);
        $mapped = array_keys(ChatClientFeatureGate::ROUTE_FEATURES);
        sort($mapped);
        self::assertSame($mapped, $names, 'every client API route is mapped (an unmapped one is refused while a policy restricts anything)');
        $features = array_values(ChatClientFeatureGate::ROUTE_FEATURES);
        self::assertSame([], array_values(array_diff($features, [ChatClientFeatureGate::BASE, ...ChatClientFeatures::FEATURES])), 'every route names a feature');
    }

    public function testTheDefaultAllowsEverything(): void
    {
        $direct = $this->direct();
        $me     = $this->ok('GET', self::API . '/me', 'ana');
        self::assertSame(['direct', 'channel', 'support'], $me['conversationKinds']);
        self::assertTrue($me['features']['send']);
        self::assertTrue($me['features']['person']);
        self::assertTrue($me['features']['attachments']);
        self::assertSame(200, $this->call('GET', self::API . '/person', 'ana')->getStatusCode());
        self::assertSame(200, $this->call('GET', self::API . '/conversations/' . $direct->getUuid() . '/members', 'ana')->getStatusCode());
        self::assertSame([[$this->ana->getChatPublicId(), 'personal'], [$this->ana->getChatPublicId(), 'personal'], [$this->ana->getChatPublicId(), 'personal']], $this->policy()->asked, 'asked once per request');
    }

    public function testTheSupportOnlyModeLeavesThePersonTheirOwnTickets(): void
    {
        $own    = $this->ticket($this->bea, 'The agent asks for help');
        $others = $this->ticket($this->ana, 'Wrong invoice');
        $direct = $this->get(ChatService::class)->openDirect($this->bea, $this->luis);
        $this->get(ChatService::class)->send($this->luis, $direct, 'Hi Bea');
        $this->policy()->byPerson[$this->bea->getChatPublicId()] = ChatClientFeatures::supportOnly();

        // GET me: 200, only support, supportWrite and send.
        $me = $this->ok('GET', self::API . '/me', 'bea');
        self::assertSame(['support'], $me['conversationKinds']);
        $on = array_keys(array_filter($me['features'], static fn (mixed $value): bool => $value === true));
        sort($on);
        self::assertSame(['send', 'support', 'supportWrite'], $on);
        self::assertTrue($me['features']['send']);
        self::assertSame('ids', $me['features']['realtimeEvents'], 'a format, not a feature');

        // The list: the person's own tickets only (an agent's view of other tickets needs supportInbox).
        $listed = array_column($this->ok('GET', self::API . '/conversations', 'bea')['conversations'], 'uuid');
        self::assertSame([$own->getUuid()], $listed);
        self::assertSame([$own->getUuid()], array_column($this->ok('GET', self::API . '/conversations', 'bea-support')['conversations'], 'uuid'), 'chat:support does not widen the policy');

        // The person's own ticket: conversation, messages, one message and send.
        self::assertSame(200, $this->call('GET', self::API . '/conversations/' . $own->getUuid(), 'bea')->getStatusCode());
        $messages = $this->ok('GET', self::API . '/conversations/' . $own->getUuid() . '/messages', 'bea')['messages'];
        self::assertNotSame([], $messages);
        self::assertSame(200, $this->call('GET', self::API . '/conversations/' . $own->getUuid() . '/messages/' . $messages[0]['uuid'], 'bea')->getStatusCode());
        $sent = $this->send($own, 'bea', 'k-own', ['text' => 'More details']);
        self::assertSame(201, $sent->getStatusCode(), (string) $sent->getContent());

        // send is true, yet a send outside the person's own ticket is refused: 403 feature_unavailable, nothing written.
        $this->denied = [];
        foreach ([$direct, $others] as $i => $elsewhere) {
            self::assertError($this->send($elsewhere, 'bea', 'k-else-' . $i, ['text' => 'Elsewhere']), 403, 'feature_unavailable');
            self::assertError($this->send($elsewhere, 'bea-support', 'k-else-s-' . $i, ['text' => 'Elsewhere']), 403, 'feature_unavailable');
            self::assertError($this->call('GET', self::API . '/conversations/' . $elsewhere->getUuid(), 'bea'), 403, 'feature_unavailable');
            self::assertError($this->call('GET', self::API . '/conversations/' . $elsewhere->getUuid() . '/messages', 'bea'), 403, 'feature_unavailable');
        }
        self::assertSame(['feature_unavailable'], array_values(array_unique(array_map(static fn (ChatClientApiDeniedEvent $event): string => $event->reason, $this->denied))), 'audited');
        self::assertSame(1, $this->messagesOf($direct), 'nothing posted');
        self::assertSame(1, $this->messagesOf($others), 'nothing posted');
        // An unknown uuid stays the audited 404 (no oracle).
        self::assertError($this->call('GET', self::API . '/conversations/' . self::RANDOM, 'bea'), 404, 'not_found');
        // Files and typed cards in the person's own ticket need their own features.
        self::assertError($this->send($own, 'bea', 'k-files', ['text' => 'A file', 'attachments' => [self::RANDOM]]), 403, 'feature_unavailable', ['feature' => 'attachments']);

        // The support routes of the person's own tickets answer.
        self::assertSame(200, $this->call('GET', self::API . '/support/tickets', 'bea')->getStatusCode());
        self::assertSame(200, $this->call('GET', self::API . '/support/topics', 'bea')->getStatusCode());

        // Every other client API route: 403 feature_unavailable, the feature named.
        $conv    = self::API . '/conversations/' . $own->getUuid();
        $message = $conv . '/messages/' . $messages[0]['uuid'];
        foreach ([
            ['GET', '/person', 'person'],
            ['GET', '/realtime', 'realtime'],
            ['GET', '/search/messages?q=invoice', 'search'],
            ['GET', '/mentions', 'mentions'],
            ['GET', '/saved', 'saved'],
            ['GET', '/contacts?q=lu', 'contacts'],
            ['GET', '/forward-targets', 'forward'],
            ['GET', '/channels', 'channelExplore'],
            ['GET', '/support/inbox', 'supportInbox'],
            ['GET', '/support/agents', 'supportInbox'],
            ['GET', '/conversations?q=agent', 'conversationSearch'],
            ['GET', '/notifications/preview/' . $messages[0]['uuid'], 'notificationPreviews'],
            ['GET', '/attachments/' . self::RANDOM, 'attachments'],
            ['GET', $conv . '/members', 'members'],
            ['GET', $conv . '/pins', 'pins'],
            ['GET', $conv . '/files', 'filesTab'],
            ['GET', $conv . '/pinned-links', 'pinnedLinks'],
            ['GET', $message . '/thread', 'threads'],
            ['POST', $conv . '/read', 'readMarks'],
            ['POST', $conv . '/typing', 'typing'],
            ['POST', $conv . '/attachments', 'attachments'],
            ['PUT', $message . '/reactions/%F0%9F%91%8D', 'reactions'],
            ['PATCH', $message, 'editOwn'],
            ['POST', $message . '/forward', 'forward'],
            ['POST', $message . '/thread', 'threadReply'],
            ['POST', '/presence/desktop', 'desktopPresence'],
            ['POST', '/direct', 'openDirect'],
            ['PUT', '/person/status', 'status'],
        ] as [$method, $path, $feature]) {
            $uri = str_starts_with($path, self::API) ? $path : self::API . $path;
            // With every scope (chat:support too): the scopes are checked first, the policy narrows what they allow.
            self::assertError($this->call($method, $uri, 'bea-support', 'personal', '{}', ['Idempotency-Key' => 'k-' . $feature]), 403, 'feature_unavailable', ['feature' => $feature]);
        }

        // Another person keeps everything.
        self::assertTrue($this->ok('GET', self::API . '/me', 'ana')['features']['person']);
    }

    public function testNarrowedKindsAnswer403OnEveryConversationRoute(): void
    {
        $direct = $this->direct();
        $first  = $this->em->getRepository(ChatMessage::class)->findOneBy(['conversation' => $direct]);
        self::assertInstanceOf(ChatMessage::class, $first);
        $this->policy()->answer = new ChatClientFeatures(ChatClientFeatures::FEATURES, ['channel', 'support', 'nope']);

        $me = $this->ok('GET', self::API . '/me', 'ana');
        self::assertSame(['channel', 'support'], $me['conversationKinds']);
        self::assertFalse($me['features']['contacts'], 'tied to the direct kind');
        self::assertFalse($me['features']['openDirect']);
        self::assertTrue($me['features']['realtime'], 'realtime_events: ids');
        self::assertSame(200, $this->call('GET', self::API . '/realtime', 'ana')->getStatusCode());
        self::assertSame([], $this->ok('GET', self::API . '/conversations', 'ana')['conversations']);

        $conv    = self::API . '/conversations/' . $direct->getUuid();
        $message = $conv . '/messages/' . $first->getUuid();
        foreach ([
            ['GET', $conv],
            ['GET', $conv . '/pins'],
            ['GET', $conv . '/files'],
            ['GET', $conv . '/pinned-links'],
            ['GET', $message . '/info'],
            ['POST', $conv . '/typing'],
        ] as [$method, $uri]) {
            self::assertError($this->call($method, $uri, 'ana', 'personal', '{}', ['Idempotency-Key' => 'k-' . $uri]), 403, 'feature_unavailable');
        }
    }

    public function testAPolicyThatThrowsRefusesEveryRequest(): void
    {
        $this->policy()->fail = true;
        foreach (['/me', '/conversations', '/person'] as $path) {
            self::assertError($this->call('GET', self::API . $path, 'ana'), 403, 'feature_unavailable');
        }
        self::assertSame(['feature_policy_failed'], array_values(array_unique(array_map(static fn (ChatClientApiDeniedEvent $event): string => $event->reason, $this->denied))));
        $this->policy()->fail = false;
        self::assertSame(200, $this->call('GET', self::API . '/me', 'ana')->getStatusCode(), 'never kept across requests');
    }

    public function testNothingAllowedLeavesMeAndEmptyLists(): void
    {
        $this->direct();
        $this->policy()->answer = ChatClientFeatures::none();
        $me                     = $this->ok('GET', self::API . '/me', 'ana');
        self::assertSame([], $me['conversationKinds']);
        self::assertSame([], array_keys(array_filter($me['features'], static fn (mixed $value): bool => $value === true)));
        self::assertSame([], $this->ok('GET', self::API . '/conversations', 'ana')['conversations']);
        self::assertError($this->call('GET', self::API . '/support/tickets', 'ana'), 403, 'feature_unavailable', ['feature' => 'support']);
    }

    public function testARouteTheGateDoesNotKnowIsRefusedWhileThePolicyRestricts(): void
    {
        $request = static fn (): Request => Request::create('/elsewhere', 'GET', server: ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_AUTHORIZATION' => 'Bearer ana', 'HTTP_X_BEACON_CONTEXT' => 'personal']);
        $guard   = $this->get(ChatClientApiGuard::class);
        self::assertFalse($guard->authenticate($request())->features->restricted(), 'no restriction: every route');
        $this->policy()->answer = new ChatClientFeatures(ChatClientFeatures::FEATURES);
        try {
            $guard->authenticate($request());
            self::fail('refused');
        } catch (ChatApiException $refused) {
            self::assertSame('feature_unavailable', $refused->getMessage());
            self::assertSame(403, $refused->getCode());
            self::assertSame([], $refused->details, 'no feature to name');
        }
    }

    public function testAFeatureAddedToSupportOnlyStaysInTheSupportKind(): void
    {
        // Ana sends a file in a direct conversation while every feature is hers.
        $direct = $this->direct();
        $file   = $this->sentFile($direct, 'k-direct', 'direct.txt');
        $ticket = $this->ticket($this->ana, 'Wrong invoice');
        $url    = self::API . '/conversations/' . $direct->getUuid() . '/messages';
        $page   = $this->ok('GET', $url, 'ana')['messages'];
        $signed = $page[count($page) - 1]['attachments'][0]['urls']['original'];
        self::assertIsString($signed);

        // Support only plus `attachments`: the kinds are still [support], so files work in her own ticket only.
        $this->policy()->byPerson[$this->ana->getChatPublicId()] = new ChatClientFeatures([...ChatClientFeatures::SUPPORT_ONLY, 'attachments'], ['support']);
        self::assertTrue($this->ok('GET', self::API . '/me', 'ana')['features']['attachments']);
        self::assertError($this->call('GET', self::API . '/attachments/' . $file, 'ana'), 403, 'feature_unavailable');
        self::assertSame(404, $this->call('GET', $signed, 'ana')->getStatusCode(), 'the download of a direct conversation\'s file: the empty 404 of every refused download');
        self::assertError($this->upload($direct, 'k-up-direct', 'more.txt'), 403, 'feature_unavailable');
        self::assertError($this->call('DELETE', self::API . '/attachments/' . $file, 'ana'), 403, 'feature_unavailable');

        // In her own ticket: upload, send with the file, read it and download it.
        $own = $this->sentFile($ticket, 'k-ticket', 'invoice.txt');
        self::assertSame(200, $this->call('GET', self::API . '/attachments/' . $own, 'ana')->getStatusCode());
        $messages = $this->ok('GET', self::API . '/conversations/' . $ticket->getUuid() . '/messages', 'ana')['messages'];
        $mine     = $messages[count($messages) - 1]['attachments'][0]['urls']['original'];
        self::assertIsString($mine);
        self::assertSame(200, $this->call('GET', $mine, 'ana')->getStatusCode());
    }

    /** Ana uploads a file in the conversation, it is scanned and sent; its uuid. */
    private function sentFile(ChatConversation $conversation, string $key, string $name): string
    {
        $created = $this->upload($conversation, $key, $name);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $uuid = self::decode($created)['attachment']['uuid'];
        self::assertIsString($uuid);
        $this->get(ChatAttachmentScan::class)->scan((int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]));
        $sent = $this->send($conversation, 'ana', $key . '-send', ['text' => 'A file', 'attachments' => [$uuid]]);
        self::assertSame(201, $sent->getStatusCode(), (string) $sent->getContent());

        return $uuid;
    }

    private function upload(ChatConversation $conversation, string $key, string $name): Response
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-policy-');
        file_put_contents($path, 'hello');
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ana', 'HTTP_X_BEACON_CONTEXT' => 'personal', 'HTTP_IDEMPOTENCY_KEY' => $key];
        $kernel = $this->kernel->getContainer()->get('http_kernel');
        assert($kernel instanceof HttpKernelInterface && $kernel instanceof TerminableInterface);
        $request  = Request::create(self::API . '/conversations/' . $conversation->getUuid() . '/attachments', 'POST', [], [], ['file' => new UploadedFile($path, $name, null, null, true)], $server);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    private function policy(): TestClientFeaturePolicy
    {
        return $this->get(TestClientFeaturePolicy::class);
    }

    /** A direct conversation of Ana and Luis with one message. */
    private function direct(): ChatConversation
    {
        $direct = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $this->get(ChatService::class)->send($this->luis, $direct, 'Hi Ana');

        return $direct;
    }

    /** A ticket of the requester with one message. */
    private function ticket(TestUser $requester, string $text): ChatConversation
    {
        $tickets = $this->get(ChatSupportTickets::class);
        $ticket  = $tickets->open($requester);
        $tickets->chooseTopic($requester, $ticket, 'billing');
        $this->get(ChatService::class)->send($requester, $ticket, $text);

        return $ticket;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(ChatConversation $conversation, string $token, string $key, array $body): Response
    {
        return $this->call('POST', self::API . '/conversations/' . $conversation->getUuid() . '/messages', $token, 'personal', json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    /** The conversation's messages written by a person (not the bot lines). */
    private function messagesOf(ChatConversation $conversation): int
    {
        $this->em->clear();
        $fresh = $this->em->getRepository(ChatConversation::class)->findOneBy(['uuid' => $conversation->getUuid()]);
        self::assertInstanceOf(ChatConversation::class, $fresh);

        return count(array_filter($this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $fresh]), static fn (ChatMessage $message): bool => $message->getAuthor() !== null && !$message->isBot()));
    }
}
