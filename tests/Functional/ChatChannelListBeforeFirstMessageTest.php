<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\ChatQueryInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function assert;
use function is_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.18.1 (Beacon, owner-confirmed on 2.16.1): a channel whose members come from its audience (here every TestUser but
 * the "Stranger …" ones, as a group audience would) is listed before anyone posts — web page, JSON API, client API and
 * ChatQueryInterface::conversationsFor() — with no unread message and no last message, and never for a non-member.
 */
final class ChatChannelListBeforeFirstMessageTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private KernelBrowser $client;

    private TestUser $ana;

    private TestUser $eve;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
        $this->ana    = $this->user('Ana');
        $this->eve    = $this->user('Stranger Eve');
        $this->tokens()->grant('ana-token', $this->ana);
        $this->tokens()->grant('eve-token', $this->eve);
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true, $this->eve->getChatPublicId() => true];
    }

    public function testANonMemberNeverSeesTheChannelAndNothingIsCreatedForThem(): void
    {
        $heard = $this->listen(static function (): void {
        });

        self::assertSame([], $this->ok('GET', self::API . '/conversations', 'eve-token', 'org:acme')['conversations']);
        self::assertSame([], $this->get(ChatQueryInterface::class)->conversationsFor($this->eve));
        $this->client->loginUser($this->eve);
        self::assertSame([], $this->webList()['conversations']);
        $this->client->request(Request::METHOD_GET, '/chat/');
        self::assertStringNotContainsString('Acme', (string) $this->client->getResponse()->getContent());

        self::assertSame([], $heard->events, 'no opening is asked for a channel the viewer may not use');
        self::assertSame(0, $this->conversationRows());
    }

    public function testAGroupMemberSeesTheChannelInTheClientApiBeforeAnyMessage(): void
    {
        $list = $this->ok('GET', self::API . '/conversations', 'ana-token', 'org:acme');
        self::assertCount(1, $list['conversations']);
        $row = $list['conversations'][0];
        self::assertSame('channel', $row['kind']);
        self::assertSame('#Acme', $row['title']);
        self::assertSame(0, $row['unread']);
        self::assertNull($row['lastMessage']);
        self::assertFalse($row['archived']);
        self::assertSame(0, $list['unreadTotal']);
        self::assertNull($list['nextCursor']);
        self::assertSame(1, $this->conversationRows());
        self::assertSame(0, $this->em->getRepository(ChatParticipant::class)->count([]), 'no participant row is written');

        // The context filter still applies (the channel belongs to org:acme only) and ?closed=1 does not list it.
        self::assertSame([], $this->ok('GET', self::API . '/conversations', 'ana-token')['conversations']);
        self::assertSame([], $this->ok('GET', self::API . '/conversations?closed=1', 'ana-token', 'org:acme')['conversations']);
        // A second list reuses the row.
        self::assertSame([$row['uuid']], array_column($this->ok('GET', self::API . '/conversations', 'ana-token', 'org:acme')['conversations'], 'uuid'));
        self::assertSame(1, $this->conversationRows());
    }

    public function testAGroupMemberSeesTheChannelInTheWebListAndThePageBeforeAnyMessage(): void
    {
        $heard = $this->listen(static function (): void {
        });
        $this->client->loginUser($this->ana);

        $list = $this->webList();
        self::assertCount(1, $list['conversations']);
        self::assertSame('channel', $list['conversations'][0]['kind']);
        self::assertSame(0, $list['conversations'][0]['unread']);
        self::assertSame(0, $list['unreadTotal']);
        self::assertCount(1, $heard->events, 'the opening event runs once, for the first list');
        self::assertSame(TestChannelProvider::KEY, $heard->events[0]->channelKey);

        $this->client->request(Request::METHOD_GET, '/chat/');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Acme', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $heard->events);
        self::assertSame(1, $this->conversationRows());
    }

    public function testConversationsForListsTheChannelWithNoLastMessage(): void
    {
        $items = $this->get(ChatQueryInterface::class)->conversationsFor($this->ana);
        self::assertCount(1, $items);
        self::assertSame('channel', $items[0]->conversation->kind);
        self::assertSame(0, $items[0]->unread);
        self::assertNull($items[0]->lastMessage);
        self::assertFalse($items[0]->archived);
        self::assertSame([], $this->get(ChatQueryInterface::class)->conversationsFor($this->ana, kinds: ['direct']));
    }

    public function testARefusedOpeningLeavesTheChannelOutOfTheListWithoutAnError(): void
    {
        $heard = $this->listen(static fn (ChatChannelOpeningEvent $event) => $event->deny('Your plan allows 3 channels.'));

        self::assertSame([], $this->ok('GET', self::API . '/conversations', 'ana-token', 'org:acme')['conversations']);
        $this->client->loginUser($this->ana);
        self::assertSame([], $this->webList()['conversations']);
        self::assertSame([], $this->get(ChatQueryInterface::class)->conversationsFor($this->ana));
        self::assertCount(3, $heard->events, 'every list asks again');
        self::assertSame(0, $this->conversationRows());
    }

    public function testLaterPagesCreateNothing(): void
    {
        $heard = $this->listen(static function (): void {
        });
        self::assertSame([], $this->get(ChatQueryInterface::class)->conversationsFor($this->ana, before: new DateTimeImmutable('+1 hour')));
        self::assertSame([], $heard->events);
        self::assertSame(0, $this->conversationRows());
    }

    /**
     * @return array<string, mixed>
     */
    private function webList(): array
    {
        $this->client->request(Request::METHOD_GET, '/chat/api/conversations');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($data));

        /* @var array<string, mixed> $data */
        return $data;
    }

    private function conversationRows(): int
    {
        $this->em->clear();

        return $this->em->getRepository(ChatConversation::class)->count(['channelKey' => TestChannelProvider::KEY]);
    }

    /**
     * @param callable(ChatChannelOpeningEvent): void $listener
     *
     * @return object{events: list<ChatChannelOpeningEvent>}
     */
    private function listen(callable $listener): object
    {
        $heard = new class {
            /** @var list<ChatChannelOpeningEvent> */
            public array $events = [];
        };
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatChannelOpeningEvent::class, static function (ChatChannelOpeningEvent $event) use ($heard, $listener): void {
            $heard->events[] = $event;
            $listener($event);
        });

        return $heard;
    }
}
