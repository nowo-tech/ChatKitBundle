<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatConversationMarkedUnreadEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function assert;
use function count;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.30: "Mark unread from here" and the thread read marker through the client API, with the web UI's services and
 * rules: ChatVoter::MARK_UNREAD for the token's person (not their own message, a conversation they may read), the
 * request's context, threads on. Scope `chat:read` (the reader's own state, as `POST conversations/{uuid}/read`).
 */
final class ChatClientApiReadMarkersTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private TestUser $ana;

    private TestUser $luis;

    private ChatConversation $dm;

    /** @var list<ChatMessage> Luis's messages */
    private array $sent = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['message_menu' => ['threads' => ['enabled' => true]]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $chat       = $this->get(ChatService::class);
        $this->dm   = $chat->openDirect($this->ana, $this->luis);
        foreach (['one', 'two', 'three'] as $text) {
            $this->sent[] = $chat->send($this->luis, $this->dm, $text);
        }
        // A read-only token is enough: both markers are the reader's own state.
        $this->tokens()->grant('ana', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana');
        $this->listenToDenials();
    }

    public function testMarkUnreadFromAMessage(): void
    {
        $events     = [];
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatConversationMarkedUnreadEvent::class, static function (ChatConversationMarkedUnreadEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $me = $this->ok('GET', self::API . '/me', 'ana');
        self::assertTrue($me['features']['markUnread']);
        self::assertTrue($me['features']['threadRead']);
        $this->ok('POST', $this->conversation() . '/read', 'ana', 'personal', json_encode(['messageId' => (int) $this->sent[2]->getId()], JSON_THROW_ON_ERROR));

        $answer = $this->ok('POST', $this->messageUrl($this->sent[1]) . '/unread', 'ana');
        self::assertSame(['ok' => true, 'readUpTo' => (int) $this->sent[0]->getId()], $answer);
        self::assertSame((int) $this->sent[0]->getId(), $this->ok('GET', $this->conversation() . '/messages', 'ana')['readUpTo']);
        self::assertSame(2, $this->ok('GET', $this->conversation(), 'ana')['conversation']['unread']);
        self::assertCount(1, $events);
        // Again: nothing moves, same answer.
        self::assertSame($answer, $this->ok('POST', $this->messageUrl($this->sent[1]) . '/unread', 'ana'));
    }

    public function testMarkUnreadFollowsTheWebRules(): void
    {
        $chat = $this->get(ChatService::class);
        $mine = $chat->send($this->ana, $this->dm, 'my own');
        $eve  = $this->user('Eve');
        $this->tokens()->grant('eve', $eve, [ChatClientPrincipal::SCOPE_READ], null, 'tok-eve');
        $other = $chat->send($eve, $chat->openDirect($eve, $this->luis), 'elsewhere');
        $cases = [
            // The caller's own message (the web hides the item there).
            ['ana', $this->messageUrl($mine), 'personal'],
            // A conversation the caller is not in.
            ['eve', $this->messageUrl($this->sent[1]), 'personal'],
            // The message of another conversation under this conversation's uuid.
            ['ana', $this->conversation() . '/messages/' . $other->getUuid(), 'personal'],
            // Unknown ids.
            ['ana', self::API . '/conversations/00000000-0000-4000-8000-000000000000/messages/' . $this->sent[1]->getUuid(), 'personal'],
            ['ana', $this->conversation() . '/messages/00000000-0000-4000-8000-000000000000', 'personal'],
        ];
        foreach ($cases as [$token, $url]) {
            self::assertError($this->call('POST', $url . '/unread', $token), 404, 'not_found');
        }
        // Outside the request's context.
        $this->contexts()->hidden[] = $this->dm->getUuid();
        self::assertError($this->call('POST', $this->messageUrl($this->sent[1]) . '/unread', 'ana'), 404, 'not_found');
        self::assertCount(count($cases) + 1, array_filter($this->denied, static fn ($denied): bool => $denied->reason === 'not_found'));
    }

    public function testMarkAThreadAsRead(): void
    {
        $threads = $this->get(ChatThreads::class);
        $root    = $this->sent[0];
        $replies = [];
        foreach (['r1', 'r2', 'r3'] as $text) {
            $replies[] = $threads->reply($this->luis, $root, $text, 'seed-' . $text)[0];
        }
        [$r1, $r2, $r3] = array_map(static fn (ChatMessage $reply): int => (int) $reply->getId(), $replies);
        $url            = $this->messageUrl($root) . '/thread/read';

        self::assertSame(['ok' => true, 'readUpTo' => $r2], $this->ok('POST', $url, 'ana', 'personal', json_encode(['messageId' => $r2], JSON_THROW_ON_ERROR)));
        // Never back.
        self::assertSame(['ok' => true, 'readUpTo' => $r2], $this->ok('POST', $url, 'ana', 'personal', json_encode(['messageId' => $r1], JSON_THROW_ON_ERROR)));
        // A reply's uuid names its root's thread; never past the newest reply.
        self::assertSame(['ok' => true, 'readUpTo' => $r3], $this->ok('POST', $this->messageUrl($replies[0]) . '/thread/read', 'ana', 'personal', json_encode(['messageId' => $r3 + 1000], JSON_THROW_ON_ERROR)));
        self::assertSame($r3, $this->ok('GET', $this->messageUrl($root) . '/thread', 'ana')['readUpTo']);

        foreach (['{}', '{"messageId":0}', '{"messageId":"' . $r1 . '"}', '{"messageId":1.5}'] as $body) {
            self::assertError($this->call('POST', $url, 'ana', 'personal', $body), 422, 'invalid_message_id');
        }
        self::assertError($this->call('POST', $url, 'ana', 'personal', '['), 400, 'invalid_json');

        // A thread the caller may not read, or outside the request's context.
        $eve = $this->user('Eve');
        $this->tokens()->grant('eve', $eve, [ChatClientPrincipal::SCOPE_READ], null, 'tok-eve');
        self::assertError($this->call('POST', $url, 'eve', 'personal', json_encode(['messageId' => $r1], JSON_THROW_ON_ERROR)), 404, 'not_found');
        $this->contexts()->hidden[] = $this->dm->getUuid();
        self::assertError($this->call('POST', $url, 'ana', 'personal', json_encode(['messageId' => $r1], JSON_THROW_ON_ERROR)), 404, 'not_found');
    }

    public function testAChannelThreadIsReadOnlyInItsContext(): void
    {
        $chat    = $this->get(ChatService::class);
        $channel = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $root    = $chat->send($this->luis, $chat->openChannel($this->luis, new ChatChannel(TestChannelProvider::KEY, 'Acme')), 'in acme');
        $reply   = $this->get(ChatThreads::class)->reply($this->luis, $root, 'reply', 'seed-acme')[0];
        $body    = json_encode(['messageId' => (int) $reply->getId()], JSON_THROW_ON_ERROR);
        $url     = self::API . '/conversations/' . $channel->getUuid() . '/messages/' . $root->getUuid();
        self::assertError($this->call('POST', $url . '/thread/read', 'ana', 'personal', $body), 404, 'not_found');
        self::assertError($this->call('POST', $url . '/unread', 'ana', 'personal'), 404, 'not_found');
        $this->contexts()->acmeMembers[$this->ana->getChatPublicId()] = true;
        self::assertSame((int) $reply->getId(), $this->ok('POST', $url . '/thread/read', 'ana', 'org:acme', $body)['readUpTo']);
        self::assertTrue($this->ok('POST', $url . '/unread', 'ana', 'org:acme')['ok']);
    }

    private function conversation(): string
    {
        return self::API . '/conversations/' . $this->dm->getUuid();
    }

    private function messageUrl(ChatMessage $message): string
    {
        return self::API . '/conversations/' . $message->getConversation()->getUuid() . '/messages/' . $message->getUuid();
    }
}
