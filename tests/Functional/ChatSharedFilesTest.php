<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\Attachment\ChatSharedFiles;
use Nowo\ChatKitBundle\Contract\ChatSharedFilesInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatAttachmentKind;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatSharedFilesPage;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

use function array_column;
use function array_map;
use function assert;
use function base64_decode;
use function file_put_contents;
use function json_decode;
use function sys_get_temp_dir;
use function tempnam;

use const JSON_THROW_ON_ERROR;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-008): the "Files and links" tab — clean files of messages that are not deleted, in
 * conversations the reader may read, newest message first and keyset paged, filtered by kind; links shared in messages;
 * the same on the client API (with signed URLs and the context policy).
 */
final class ChatSharedFilesTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private TestUser $ana;

    private TestUser $luis;

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'  => ['limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000]],
            'attachments' => ['enabled' => true, 'scanner' => TestScanner::class],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
    }

    public function testFilesNewestFirstPagedFilteredAndWithoutDeletedMessages(): void
    {
        $dm     = $this->get(ChatService::class)->openDirect($this->ana, $this->luis)->getUuid();
        $first  = $this->clean($dm, 'one.txt', 'one');
        $second = $this->clean($dm, 'two.png', (string) base64_decode(self::PNG, true));
        $third  = $this->clean($dm, 'three.txt', 'three');
        $this->get(ChatAttachments::class)->send($this->ana, $dm, 'first', [$first, $second]);
        $this->get(ChatAttachments::class)->send($this->ana, $dm, 'second', [$third]);
        $gone    = $this->clean($dm, 'gone.txt', 'gone');
        $deleted = $this->get(ChatAttachments::class)->send($this->ana, $dm, 'deleted', [$gone]);
        $this->get(ChatService::class)->delete($this->ana, $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $deleted->uuid]) ?? self::fail('message'));
        $this->clean($dm, 'draft.txt', 'never listed');
        $shared = $this->get(ChatSharedFilesInterface::class);

        $page = $shared->sharedFiles($this->luis, $dm, null, null, 2);
        self::assertSame([$third, $first], self::uuids($page));
        self::assertNotNull($page->nextCursor);
        $next = $shared->sharedFiles($this->luis, $dm, null, $page->nextCursor, 2);
        self::assertSame([$second], self::uuids($next));
        self::assertNull($next->nextCursor);
        self::assertSame([$second], self::uuids($shared->sharedFiles($this->luis, $dm, ChatAttachmentKind::Image)));
        self::assertSame([$third, $first, $second], self::uuids($shared->sharedFiles($this->luis, $dm, null, null, 500)), 'the limit is capped, not refused');

        $eve = $this->user('Eve');
        $this->expectNotFound(static fn () => $shared->sharedFiles($eve, $dm));
        $this->expectNotFound(fn () => $shared->sharedFiles($this->luis, '00000000-0000-7000-8000-000000000000'));
        foreach (['', 'not base64!', 'djEuMC4w', ChatSharedFiles::cursor(1, 0) . 'x'] as $bad) {
            try {
                $shared->sharedFiles($this->luis, $dm, null, $bad);
                self::fail('invalid cursor ' . $bad);
            } catch (InvalidArgumentException $invalid) {
                self::assertSame('invalid_cursor', $invalid->getMessage());
            }
        }
        self::assertSame([12, 3], ChatSharedFiles::readCursor(ChatSharedFiles::cursor(12, 3)));
    }

    public function testTheWebRouteAndTheClientApiRoutes(): void
    {
        $dm   = $this->get(ChatService::class)->openDirect($this->ana, $this->luis)->getUuid();
        $file = $this->clean($dm, 'one.txt', 'one');
        $this->get(ChatAttachments::class)->send($this->ana, $dm, 'see https://example.com/a and https://example.org/b', [$file]);

        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $client->loginUser($this->luis);
        $client->request('GET', '/chat/api/conversations/' . $dm . '/files');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        /** @var array{files: list<array{uuid: string, messageUuid: string, name: string}>, nextCursor: string|null} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$file], array_column($body['files'], 'uuid'));
        self::assertSame('one.txt', $body['files'][0]['name']);
        self::assertNull($body['nextCursor']);
        $client->request('GET', '/chat/api/conversations/' . $dm . '/files?kind=nope');
        self::assertSame(400, $client->getResponse()->getStatusCode());
        $client->request('GET', '/chat/api/conversations/' . $dm . '/files?cursor=bad!');
        self::assertSame(400, $client->getResponse()->getStatusCode());
        $client->request('GET', '/chat/api/conversations/00000000-0000-7000-8000-000000000000/files');
        self::assertSame(404, $client->getResponse()->getStatusCode());

        $this->tokens()->grant('luis', $this->luis, [ChatClientPrincipal::SCOPE_READ], null, 'tok-luis');
        $this->tokens()->grant('eve', $this->user('Eve'), [ChatClientPrincipal::SCOPE_READ], null, 'tok-eve');
        $files = $this->ok('GET', self::API . '/conversations/' . $dm . '/files?kind=text', 'luis');
        self::assertSame([$file], array_column($files['files'], 'uuid'));
        self::assertStringStartsWith(self::API . '/files/' . $file . '/original?e=', $files['files'][0]['urls']['original']);
        self::assertArrayNotHasKey('preview', $files['files'][0]);
        self::assertSame(200, $this->call('GET', $files['files'][0]['urls']['original'], 'luis')->getStatusCode());
        self::assertSame(404, $this->call('GET', self::API . '/conversations/' . $dm . '/files', 'eve')->getStatusCode());
        $this->contexts()->hidden = [$dm];
        self::assertSame(404, $this->call('GET', self::API . '/conversations/' . $dm . '/files', 'luis')->getStatusCode(), 'the context policy applies');
        self::assertSame(404, $this->call('GET', self::API . '/conversations/' . $dm . '/links', 'luis')->getStatusCode());
        $this->contexts()->hidden = [];

        $links = $this->ok('GET', self::API . '/conversations/' . $dm . '/links?limit=1', 'luis');
        self::assertSame(['https://example.org/b'], array_column($links['links'], 'url'));
        self::assertTrue($links['hasMore']);
        $older = $this->ok('GET', self::API . '/conversations/' . $dm . '/links?before=' . $links['next'], 'luis');
        self::assertSame(['https://example.com/a'], array_column($older['links'], 'url'));
        self::assertFalse($older['hasMore']);
        self::assertError($this->call('GET', self::API . '/conversations/' . $dm . '/links?before=-4', 'luis'), 400, 'invalid_cursor');
        self::assertSame(404, $this->call('GET', self::API . '/conversations/' . $dm . '/unfurls', 'luis')->getStatusCode(), 'unfurls are off');
        $message = $this->ok('GET', self::API . '/conversations/' . $dm . '/files', 'luis')['files'][0]['messageUuid'] ?? '00000000-0000-7000-8000-000000000000';
        self::assertSame(404, $this->call('DELETE', self::API . '/conversations/' . $dm . '/messages/' . $message . '/unfurls', 'luis')->getStatusCode(), 'no removal while unfurls are off');
    }

    /**
     * @return list<string>
     */
    private static function uuids(ChatSharedFilesPage $page): array
    {
        return array_map(static fn ($view): string => $view->uuid, $page->items);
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

    private function clean(string $conversation, string $name, string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-shared-');
        file_put_contents($path, $bytes);
        $uuid = $this->get(ChatAttachments::class)->upload($this->ana, $conversation, $path, $name)->uuid;
        $this->get(ChatAttachmentScan::class)->scan((int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]));

        return $uuid;
    }
}
