<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatSharedFilesInterface;
use Nowo\ChatKitBundle\Event\ChatMessageDeletedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageEditedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageSentEvent;
use Nowo\ChatKitBundle\Link\ChatLinkUrls;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageUnfurlRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestUnfurlFetcher;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;
use Nowo\ChatKitBundle\Unfurl\Message\UnfurlChatMessageLinks;
use ReflectionProperty;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

use function array_column;
use function array_keys;
use function array_map;
use function assert;
use function count;
use function implode;
use function json_decode;
use function mb_strlen;

use const JSON_THROW_ON_ERROR;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-007): link unfurls — queued after a send or an edit, fetched by the host (ChatKit
 * never fetches), sanitized and cached per message and link, read per conversation the reader may read, removed by the
 * author (and never fetched again), dropped with a deleted message; web and client API routes.
 */
final class ChatLinkUnfurlsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private TestUser $ana;

    private TestUser $luis;

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'  => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'attachments' => ['enabled' => true, 'scanner' => TestScanner::class],
            'unfurls'     => ['enabled' => true, 'fetcher' => TestUnfurlFetcher::class, 'max_per_message' => 3],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
    }

    public function testCardsAreFetchedByTheHostSanitizedCachedAndRemovable(): void
    {
        $chat    = $this->get(ChatService::class);
        $dm      = $chat->openDirect($this->ana, $this->luis);
        $message = $chat->send($this->ana, $dm, 'read https://news.example/a, https://evil.example/x, https://fail.example/y, https://none.example/z and `https://code.example/q`');
        $queued  = $this->drain();
        self::assertSame([(int) $message->getId()], $queued, 'queued after the commit');
        $unfurls = $this->get(ChatLinkUnfurls::class);
        $fetcher = $this->get(TestUnfurlFetcher::class);

        self::assertSame(2, $unfurls->unfurl((int) $message->getId()));
        self::assertSame(['news.example', 'evil.example', 'fail.example'], array_map(static fn ($request): string => $request->host, $fetcher->requests), 'the first three links, code skipped');
        self::assertSame($message->getUuid(), $fetcher->requests[0]->messageUuid);
        self::assertSame($this->ana->getChatPublicId(), $fetcher->requests[0]->authorPublicId);
        self::assertSame(0, $unfurls->unfurl((int) $message->getId()), 'cached: never fetched twice');
        self::assertCount(3, $fetcher->requests);

        $cards = $unfurls->cardsFor($this->luis, $dm->getUuid(), [$message->getUuid(), 'junk']);
        self::assertSame([$message->getUuid()], array_keys($cards));
        self::assertSame('https://news.example/a', $cards[$message->getUuid()][0]['url']);
        self::assertSame(['url' => '/proxy/img/news.example.png', 'width' => 1200, 'height' => 630], $cards[$message->getUuid()][0]['image']);
        $evil = $cards[$message->getUuid()][1];
        self::assertSame('<script>x</script> Title more', $evil['title'], 'control and format characters removed (text, escaped by clients)');
        self::assertSame(300, mb_strlen((string) $evil['description']));
        self::assertNull($evil['image'], 'a third-party image is dropped');

        $eve = $this->user('Eve');
        $this->expectNotFound(static fn () => $unfurls->cardsFor($eve, $dm->getUuid(), [$message->getUuid()]));
        try {
            $unfurls->remove($this->luis, $dm->getUuid(), $message->getUuid());
            self::fail('only the author');
        } catch (InvalidArgumentException $forbidden) {
            self::assertSame('unfurl_forbidden', $forbidden->getMessage());
        }
        $this->expectNotFound(fn () => $unfurls->remove($this->ana, $dm->getUuid(), '00000000-0000-7000-8000-000000000000'));
        $unfurls->remove($this->ana, $dm->getUuid(), $message->getUuid());
        $unfurls->remove($this->ana, $dm->getUuid(), $message->getUuid());
        self::assertSame([], $unfurls->cardsFor($this->luis, $dm->getUuid(), [$message->getUuid()]));
        // An edit adds a link: a removed preview stays removed.
        $chat->edit($message, $message->getBody() . ' https://later.example/n');
        self::assertSame([(int) $message->getId()], $this->drain());
        self::assertSame(0, $unfurls->unfurl((int) $message->getId()));
        self::assertCount(3, $fetcher->requests);
    }

    public function testEditsDeletionsAndNonTextMessages(): void
    {
        $chat    = $this->get(ChatService::class);
        $dm      = $chat->openDirect($this->ana, $this->luis);
        $message = $chat->send($this->ana, $dm, 'plain text');
        $unfurls = $this->get(ChatLinkUnfurls::class);
        self::assertSame(0, $unfurls->unfurl((int) $message->getId()));
        $chat->edit($message, 'now https://news.example/b');
        self::assertSame(1, $unfurls->unfurl((int) $message->getId()));
        self::assertCount(1, $unfurls->cardsFor($this->luis, $dm->getUuid(), [$message->getUuid()])[$message->getUuid()]);
        $chat->delete($this->ana, $message);
        self::assertSame([], $unfurls->cardsFor($this->luis, $dm->getUuid(), [$message->getUuid()]));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl'));
        self::assertSame(0, $unfurls->unfurl((int) $message->getId()), 'a deleted message gets none');
        self::assertSame(0, $unfurls->unfurl(999_999));
        self::assertSame([], $unfurls->cardsOf($dm, []));
        // The Messenger entry point.
        $other = $chat->send($this->ana, $dm, 'https://news.example/c');
        ($unfurls)(new UnfurlChatMessageLinks((int) $other->getId()));
        self::assertArrayHasKey($other->getUuid(), $unfurls->cardsFor($this->ana, $dm->getUuid(), [$other->getUuid()]));
    }

    public function testAnEditThatRemovesALinkRemovesItsCardAndCardsNeverExceedTheCap(): void
    {
        $chat    = $this->get(ChatService::class);
        $dm      = $chat->openDirect($this->ana, $this->luis);
        $unfurls = $this->get(ChatLinkUnfurls::class);
        $fetcher = $this->get(TestUnfurlFetcher::class);
        $message = $chat->send($this->ana, $dm, 'oops https://secret.example/doc?key=abc');
        self::assertSame(1, $unfurls->unfurl((int) $message->getId()));
        self::assertCount(1, $unfurls->cardsFor($this->luis, $dm->getUuid(), [$message->getUuid()])[$message->getUuid()]);

        // The edit is committed before the worker runs: the card is already gone for every reader.
        $chat->edit($message, 'fixed: no link here');
        self::assertSame([], $unfurls->cardsFor($this->luis, $dm->getUuid(), [$message->getUuid()]));
        self::assertSame([], $unfurls->cardsFor($this->ana, $dm->getUuid(), [$message->getUuid()]));
        self::assertSame(0, $unfurls->unfurl((int) $message->getId()));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl WHERE url = ?', ['https://secret.example/doc?key=abc']), 'the row goes with the link');

        foreach ([['a', 'b', 'c'], ['d', 'e', 'f'], ['d', 'g', 'h', 'i']] as $round) {
            $chat->edit($message, implode(' ', array_map(static fn (string $host): string => 'https://' . $host . '.example/', $round)));
            $unfurls->unfurl((int) $message->getId());
            $cards = $unfurls->cardsFor($this->luis, $dm->getUuid(), [$message->getUuid()])[$message->getUuid()] ?? [];
            self::assertLessThanOrEqual(3, count($cards));
            self::assertLessThanOrEqual(3, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl WHERE message_id = ?', [$message->getId()]));
        }
        self::assertSame(['https://d.example/', 'https://g.example/', 'https://h.example/'], array_column($unfurls->cardsFor($this->luis, $dm->getUuid(), [$message->getUuid()])[$message->getUuid()], 'url'), 'the first three links of the text now');
        self::assertCount(1 + 3 + 3 + 2, $fetcher->requests, 'a link already carded is never fetched again');
    }

    public function testAMessageDeletedOrErasedWhileTheHostFetchesKeepsNoRow(): void
    {
        $chat            = $this->get(ChatService::class);
        $dm              = $chat->openDirect($this->ana, $this->luis);
        $unfurls         = $this->get(ChatLinkUnfurls::class);
        $fetcher         = $this->get(TestUnfurlFetcher::class);
        $deleted         = $chat->send($this->ana, $dm, 'https://news.example/slow');
        $fetcher->during = function () use ($chat, $deleted): void {
            $chat->delete($this->ana, $deleted);
        };
        self::assertSame(0, $unfurls->unfurl((int) $deleted->getId()));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl'));

        $erased          = $chat->send($this->luis, $dm, 'https://none.example/mine');
        $luis            = $this->luis;
        $fetcher->during = function () use ($luis): void {
            $this->get(ChatPersonalData::class)->erase($luis);
        };
        self::assertSame(0, $unfurls->unfurl((int) $erased->getId()));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl'), 'not even a "none" row with the URL');
        $fetcher->during = null;

        // A host transaction around a delete: the cards go in a savepoint and the host's unit stays usable.
        $kept = $chat->send($this->ana, $dm, 'https://news.example/kept');
        $unfurls->unfurl((int) $kept->getId());
        $connection = $this->get(ChatMessageUnfurlRepository::class)->createQueryBuilder('u')->getEntityManager()->getConnection();
        $connection->beginTransaction();
        $unfurls->onDeleted(new ChatMessageDeletedEvent($kept, $this->ana, false));
        self::assertTrue($connection->isTransactionActive());
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl'));
        $connection->rollBack();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl'), 'rolled back with the host');
    }

    public function testRemovePreviewOnAMessageWithoutLinksKeepsLaterLinksUnfetched(): void
    {
        $chat    = $this->get(ChatService::class);
        $dm      = $chat->openDirect($this->ana, $this->luis);
        $unfurls = $this->get(ChatLinkUnfurls::class);
        $message = $chat->send($this->ana, $dm, 'no link yet');
        $unfurls->remove($this->ana, $dm->getUuid(), $message->getUuid());
        $chat->edit($message, 'now https://news.example/later');
        self::assertSame(0, $unfurls->unfurl((int) $message->getId()));
        self::assertSame([], $this->get(TestUnfurlFetcher::class)->requests);
    }

    public function testAFormerMemberGetsNothing(): void
    {
        $chat    = $this->get(ChatService::class);
        $channel = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $chat->openChannel($this->luis, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $message = $chat->send($this->ana, $channel, 'https://news.example/team');
        $unfurls = $this->get(ChatLinkUnfurls::class);
        $unfurls->unfurl((int) $message->getId());
        self::assertArrayHasKey($message->getUuid(), $unfurls->cardsFor($this->luis, $channel->getUuid(), [$message->getUuid()]));
        self::assertSame([], $this->get(ChatSharedFilesInterface::class)->sharedFiles($this->luis, $channel->getUuid())->items);
        // Luis leaves the project: the channel's provider no longer lets him use it.
        (new ReflectionProperty(TestUser::class, 'name'))->setValue($this->luis, 'Stranger Luis');
        $this->expectNotFound(fn () => $unfurls->cardsFor($this->luis, $channel->getUuid(), [$message->getUuid()]));
        $this->expectNotFound(fn () => $this->get(ChatSharedFilesInterface::class)->sharedFiles($this->luis, $channel->getUuid()));
        $this->expectNotFound(fn () => $unfurls->remove($this->luis, $channel->getUuid(), $message->getUuid()));
    }

    public function testTheWebAndClientApiRoutes(): void
    {
        $chat    = $this->get(ChatService::class);
        $dm      = $chat->openDirect($this->ana, $this->luis);
        $message = $chat->send($this->ana, $dm, 'https://news.example/d');
        $this->get(ChatLinkUnfurls::class)->unfurl((int) $message->getId());
        $base = '/chat/api/conversations/' . $dm->getUuid();

        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $client->loginUser($this->luis);
        $client->request('GET', $base . '/unfurls?messages=' . $message->getUuid());
        self::assertSame(200, $client->getResponse()->getStatusCode());
        /** @var array{unfurls: array<string, list<array{title: string}>>} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Article on news.example', $body['unfurls'][$message->getUuid()][0]['title']);
        $client->request('GET', '/chat/api/conversations/00000000-0000-7000-8000-000000000000/unfurls');
        self::assertSame(404, $client->getResponse()->getStatusCode());
        $client->request('DELETE', $base . '/messages/' . $message->getUuid() . '/unfurls');
        self::assertSame(403, $client->getResponse()->getStatusCode(), 'no CSRF token');
        $csrf = $this->csrf($client);
        $client->request('DELETE', $base . '/messages/' . $message->getUuid() . '/unfurls', server: ['HTTP_X_CSRF_TOKEN' => $csrf]);
        self::assertSame(403, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('unfurl_forbidden', (string) $client->getResponse()->getContent());
        $client->request('DELETE', $base . '/messages/00000000-0000-7000-8000-000000000000/unfurls', server: ['HTTP_X_CSRF_TOKEN' => $csrf]);
        self::assertSame(404, $client->getResponse()->getStatusCode());
        $own = $chat->send($this->luis, $dm, 'mine https://news.example/own');
        $client->request('DELETE', $base . '/messages/' . $own->getUuid() . '/unfurls', server: ['HTTP_X_CSRF_TOKEN' => $csrf]);
        self::assertSame(200, $client->getResponse()->getStatusCode(), 'the author removes (idempotent, nothing fetched yet)');
        self::assertSame(0, $this->get(ChatLinkUnfurls::class)->unfurl((int) $own->getId()), 'never fetched after a removal');

        $this->tokens()->grant('ana', $this->ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $this->tokens()->grant('luis', $this->luis, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-luis');
        self::assertTrue($this->ok('GET', self::API . '/me', 'ana')['features']['unfurls']);
        $api   = self::API . '/conversations/' . $dm->getUuid();
        $cards = $this->ok('GET', $api . '/unfurls?messages=' . $message->getUuid(), 'luis');
        self::assertSame(['https://news.example/d'], array_column($cards['unfurls'][$message->getUuid()], 'url'));
        self::assertError($this->call('DELETE', $api . '/messages/' . $message->getUuid() . '/unfurls', 'luis'), 403, 'unfurl_forbidden');
        self::assertSame(404, $this->call('DELETE', $api . '/messages/00000000-0000-7000-8000-000000000000/unfurls', 'ana')->getStatusCode());
        self::assertSame(200, $this->call('DELETE', $api . '/messages/' . $message->getUuid() . '/unfurls', 'ana')->getStatusCode());
        $empty = $this->call('GET', $api . '/unfurls?messages=' . $message->getUuid(), 'luis');
        self::assertSame('{"unfurls":{},"states":{"' . $message->getUuid() . '":[{"url":"https:\\/\\/news.example\\/d","status":"none","reason":"removed"}]}}', $empty->getContent(), 'objects, never lists; 2.15: the removed link is terminal');
        self::assertSame('{"unfurls":{},"states":{}}', $this->call('GET', $api . '/unfurls', 'luis')->getContent(), 'no message: empty objects');
    }

    public function testAFailingBusOrStoreIsOnlyLogged(): void
    {
        $chat    = $this->get(ChatService::class);
        $dm      = $chat->openDirect($this->ana, $this->luis);
        $message = $chat->send($this->ana, $dm, 'https://news.example/z');
        $failing = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new RuntimeException('transport down');
            }
        };
        $rows = new class extends ChatMessageUnfurlRepository {
            public function __construct()
            {
            }

            public function removeForMessages(array $messageIds): int
            {
                throw new RuntimeException('database down');
            }
        };
        $logger  = new RecordingLogger();
        $unfurls = new ChatLinkUnfurls($this->get(ChatMessageRepository::class), $this->get(ChatConversationRepository::class), $rows, $this->get(ChatLinkUrls::class), $this->get(TestUnfurlFetcher::class), $this->get(ChatVoter::class), $this->get(ChatAccess::class), 3, $failing, null, new Clock(), $logger);
        $unfurls->onSent(new ChatMessageSentEvent($message));
        $unfurls->onEdited(new ChatMessageEditedEvent($message, null));
        $unfurls->onDeleted(new ChatMessageDeletedEvent($message, $this->ana, false));
        self::assertCount(3, $logger->lines);
        self::assertSame(0, $this->get(ChatMessageUnfurlRepository::class)->removeForMessages([]));
        self::assertSame([], $this->get(ChatAttachmentRepository::class)->sentRows([]));
    }

    /**
     * Drains the in-memory transport and returns the queued unfurl message ids.
     *
     * @return list<int>
     */
    private function drain(): array
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);
        $transport = $container->get('messenger.transport.chat_attachments');
        assert($transport instanceof InMemoryTransport);
        $ids = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof UnfurlChatMessageLinks) {
                $ids[] = $message->messageId;
            }
        }
        $transport->reset();

        return $ids;
    }

    private function csrf(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/page');
        /** @var array{csrf: string} $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);

        return $config['csrf'];
    }

    private function expectNotFound(callable $call): void
    {
        try {
            $call();
            self::fail('not found expected');
        } catch (ChatNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }
}
