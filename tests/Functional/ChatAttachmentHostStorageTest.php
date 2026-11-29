<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Attachment\ChatAttachmentDownloads;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentFileContext;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentObjects;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\Attachment\StorageKitChatAttachmentStorage;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\InMemoryStorage;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestHostStorage;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_key_first;
use function assert;
use function file_put_contents;
use function hash;
use function ob_get_clean;
use function ob_start;
use function parse_str;
use function parse_url;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;

use const PHP_URL_QUERY;

/**
 * 2.12 (spec 008): attachments kept in the host's own storage (ChatAttachmentStorageInterface) instead of StorageKit —
 * the bytes go to the tenant bucket the scope resolver names, the scan stays mandatory and reads through the port, the
 * signed per-reader downloads keep their checks and hardened headers, and removals go through the port (a removal that
 * did not take effect is tried again).
 */
final class ChatAttachmentHostStorageTest extends DatabaseTestCase
{
    private TestUser $ana;

    private TestUser $luis;

    private ChatConversation $channel;

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => [
            'attachments' => ['enabled' => true, 'scanner' => TestScanner::class, 'storage' => TestHostStorage::class, 'scope_resolver' => TestHostStorage::class],
        ]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana     = $this->user('Ana');
        $this->luis    = $this->user('Luis');
        $chat          = $this->get(ChatService::class);
        $this->channel = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $chat->openChannel($this->luis, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
    }

    public function testFilesLiveInTheTenantBucketAndAreServedThroughThePort(): void
    {
        $host      = $this->get(TestHostStorage::class);
        $container = $this->kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);
        self::assertFalse($container->has(ChatAttachmentFileContext::class), 'no StorageKit file context with a host storage');
        self::assertFalse($container->has(StorageKitChatAttachmentStorage::class));

        $uuid = $this->get(ChatAttachments::class)->upload($this->ana, $this->channel->getUuid(), $this->file('quarterly numbers'), 'report.txt')->uuid;
        self::assertSame('org-' . TestChannelProvider::KEY, $host->puts[0]->target->scope);
        self::assertSame('owner-' . $this->channel->getUuid(), $host->puts[0]->target->owner);
        self::assertSame($uuid, $host->puts[0]->attachmentUuid);
        self::assertSame('channel', $host->puts[0]->conversationKind);
        self::assertSame(TestChannelProvider::KEY, $host->puts[0]->channelKey);
        self::assertSame('host-1', $this->em->getConnection()->fetchOne('SELECT storage_uuid FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]));
        self::assertSame([], $this->get(InMemoryStorage::class)->calls, 'StorageKit is never asked');

        // The scan stays mandatory: nothing is served before it, and it reads through the port.
        $this->expectNotFound(fn () => $this->get(ChatAttachments::class)->downloadUrl($this->ana, $uuid));
        self::assertSame(ChatAttachmentState::Clean, $this->get(ChatAttachmentScan::class)->scan($this->id($uuid)));
        self::assertContains('open', $host->calls);
        $this->get(ChatAttachments::class)->send($this->ana, $this->channel->getUuid(), 'numbers', [$uuid]);

        $downloads = $this->get(ChatAttachmentDownloads::class);
        $url       = $this->get(ChatAttachments::class)->downloadUrl($this->luis, $uuid)->url;
        $response  = $downloads->respond($this->signed($url), $uuid, 'original', $this->luis);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('quarterly numbers', self::body($response));
        self::assertSame('text/plain', $response->headers->get('Content-Type'), 'the allow-listed type, never the storage\'s');
        self::assertSame('17', $response->headers->get('Content-Length'));
        // Whatever the storage set, ChatKit's headers win.
        self::assertSame('attachment; filename=report.txt', $response->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($host->deliveries[0]->inline);
        self::assertSame('text/plain', $host->deliveries[0]->mediaType);
        self::assertSame('report.txt', $host->deliveries[0]->name);
        // Signed for Luis only: Ana's session cannot use it.
        self::assertSame(404, $downloads->respond($this->signed($url), $uuid, 'original', $this->ana)->getStatusCode());

        // A redirect to a short-lived bucket URL keeps no body headers; a storage that refuses is the uniform 404.
        $host->redirect = true;
        $redirect       = $downloads->respond($this->signed($url), $uuid, 'original', $this->luis);
        self::assertSame(302, $redirect->getStatusCode());
        self::assertNull($redirect->headers->get('Content-Disposition'));
        self::assertSame('https://bucket.example/' . $host->objects[array_key_first($host->objects)]['bucket'] . '/' . array_key_first($host->objects), $redirect->headers->get('Location'));
        $host->redirect = false;
        // A range the storage honours is a 206 with its Content-Range.
        $host->ranges = true;
        $partial      = $downloads->respond($this->signed($url, 'bytes=0-8'), $uuid, 'original', $this->luis);
        self::assertSame(206, $partial->getStatusCode());
        self::assertSame('bytes 0-8/17', $partial->headers->get('Content-Range'));
        self::assertSame('quarterly', self::body($partial));
        // Audit ZEU-I2: a 206 nobody asked for, or for another size, is an adapter bug: the uniform 404.
        $host->partialTotal = 99;
        self::assertSame(404, $downloads->respond($this->signed($url, 'bytes=0-8'), $uuid, 'original', $this->luis)->getStatusCode());
        $host->partialTotal  = null;
        $host->ranges        = false;
        $host->alwaysPartial = true;
        self::assertSame(404, $downloads->respond($this->signed($url), $uuid, 'original', $this->luis)->getStatusCode());
        $host->alwaysPartial = false;
        $host->failDeliver   = true;
        self::assertSame(404, $downloads->respond($this->signed($url), $uuid, 'original', $this->luis)->getStatusCode());
        $host->failDeliver = false;
        $host->objects     = [];
        self::assertSame(404, $downloads->respond($this->signed($url), $uuid, 'original', $this->luis)->getStatusCode());
    }

    public function testRemovalsGoThroughThePortAndAreRetriedUntilTheyTakeEffect(): void
    {
        $host = $this->get(TestHostStorage::class);
        $uuid = $this->clean('to remove');
        $id   = $this->id($uuid);
        $this->get(ChatAttachments::class)->remove($this->ana, $uuid);

        // The storage throws: the row keeps waiting for the sweep.
        $host->failDelete = true;
        self::assertSame(0, $this->get(ChatAttachmentObjects::class)->remove([$id]));
        self::assertSame(1, $this->rows());
        // The storage says it removed it but still holds it: logged, waiting.
        $host->failDelete   = false;
        $host->keepOnDelete = true;
        self::assertSame(0, $this->get(ChatAttachmentObjects::class)->remove([$id]));
        self::assertContains('exists', $host->calls);
        // Removed for real: the deleted row goes.
        $host->keepOnDelete = false;
        self::assertSame(1, $this->get(ChatAttachmentObjects::class)->remove([$id]));
        self::assertSame(0, $this->rows());
        self::assertSame([], $host->objects);
    }

    public function testACopyWhoseRowWasNotWrittenIsDeletedAndARefusedPutStoresNothing(): void
    {
        $host           = $this->get(TestHostStorage::class);
        $channel        = $this->channel;
        $connection     = $this->em->getConnection();
        $host->afterPut = static function () use ($connection, $channel): void {
            $connection->executeStatement('DELETE FROM nowo_chat_conversation WHERE id = ?', [$channel->getId()]);
        };
        $this->expectNotFound(fn () => $this->get(ChatAttachments::class)->upload($this->ana, $channel->getUuid(), $this->file('orphan'), 'o.txt'));
        self::assertSame(['put', 'delete'], $host->calls);
        self::assertSame([], $host->objects);
        self::assertSame(0, $this->rows());
    }

    public function testAFailingDeleteOfAnOrphanCopyIsOnlyLoggedAndAFailedReadIsARetry(): void
    {
        $host             = $this->get(TestHostStorage::class);
        $channel          = $this->channel;
        $connection       = $this->em->getConnection();
        $host->failDelete = true;
        $host->afterPut   = static function () use ($connection, $channel): void {
            $connection->executeStatement('DELETE FROM nowo_chat_conversation WHERE id = ?', [$channel->getId()]);
        };
        $this->expectNotFound(fn () => $this->get(ChatAttachments::class)->upload($this->ana, $channel->getUuid(), $this->file('orphan'), 'o.txt'));
        self::assertCount(1, $host->objects, 'left to the host');

        $host->afterPut   = null;
        $host->failDelete = false;
        $other            = $this->get(ChatService::class)->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Beta'));
        $host->failOpen   = true;
        $uuid             = $this->get(ChatAttachments::class)->upload($this->ana, $other->getUuid(), $this->file('later'), 'l.txt')->uuid;
        self::assertSame(ChatAttachmentState::Uploaded, $this->get(ChatAttachmentScan::class)->scan($this->id($uuid)));

        $host->failPut = true;
        try {
            $this->get(ChatAttachments::class)->upload($this->ana, $other->getUuid(), $this->file('refused'), 'r.txt');
            self::fail('refused');
        } catch (ChatAttachmentRefused $refused) {
            self::assertSame(ChatAttachmentRefused::STORAGE_UNAVAILABLE, $refused->error);
        }
    }

    public function testTransformedBytesKeepTheStoragesSizeAndHashEverywhere(): void
    {
        $host            = $this->get(TestHostStorage::class);
        $host->transform = true;
        $view            = $this->get(ChatAttachments::class)->upload($this->ana, $this->channel->getUuid(), $this->file('photo bytes'), 'p.txt');
        $stored          = 'stripped:photo bytes';
        self::assertSame(strlen($stored), $view->size, 'the size put() answered, not the upload\'s');
        $row = $this->em->getConnection()->fetchAssociative('SELECT size_bytes, sha256 FROM nowo_chat_attachment WHERE uuid = ?', [$view->uuid]);
        self::assertSame([strlen($stored), hash('sha256', $stored)], [(int) ($row['size_bytes'] ?? 0), $row['sha256'] ?? null]);
        self::assertSame(ChatAttachmentState::Clean, $this->get(ChatAttachmentScan::class)->scan($this->id($view->uuid)));
        $scanned = $this->get(TestScanner::class)->scanned[0];
        self::assertSame([strlen($stored), hash('sha256', $stored)], [$scanned['size'], $scanned['sha256']], 'the scan subject too');
        self::assertSame(strlen($stored), $this->get(ChatAttachments::class)->find($this->ana, $view->uuid)->size);

        $host->transform = false;
        $host->failPut   = true;
        $host->failCode  = ChatAttachmentRefused::STORAGE_FULL;
        try {
            $this->get(ChatAttachments::class)->upload($this->ana, $this->channel->getUuid(), $this->file('more'), 'm.txt');
            self::fail('storage full');
        } catch (ChatAttachmentRefused $refused) {
            self::assertSame(ChatAttachmentRefused::STORAGE_FULL, $refused->error);
            self::assertSame(507, $refused->status);
        }
    }

    private function clean(string $bytes): string
    {
        $uuid = $this->get(ChatAttachments::class)->upload($this->ana, $this->channel->getUuid(), $this->file($bytes), 'f.txt')->uuid;
        self::assertSame(ChatAttachmentState::Clean, $this->get(ChatAttachmentScan::class)->scan($this->id($uuid)));

        return $uuid;
    }

    private function id(string $uuid): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]);
    }

    private function rows(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_attachment');
    }

    private function signed(string $url, ?string $range = null): Request
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return new Request($query, server: $range === null ? [] : ['HTTP_RANGE' => $range]);
    }

    /** The bytes of a streamed answer. */
    private static function body(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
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

    private function file(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-host-');
        file_put_contents($path, $bytes);

        return $path;
    }
}
