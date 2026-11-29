<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\StorageKitChatAttachmentStorage;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatFileDeliveryRequest;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\InMemoryStorage;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use RuntimeException;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;

/**
 * 2.12 (spec 008): the default storage adapter over StorageKit — a reference that cannot be written expires the copy
 * (StorageKit's purge removes it) and the upload fails with nothing written; `exists()` asks StorageKit's reader.
 */
final class StorageKitChatAttachmentStorageTest extends DatabaseTestCase
{
    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['attachments' => ['enabled' => true, 'scanner' => TestScanner::class]]]];
    }

    public function testAFailedReferenceExpiresTheCopyAndExistsAsksTheReader(): void
    {
        $ana                   = $this->user('Ana');
        $channel               = $this->get(ChatService::class)->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $storage               = $this->get(InMemoryStorage::class);
        $storage->failNextSync = true;
        try {
            $this->get(ChatAttachments::class)->upload($ana, $channel->getUuid(), $this->file('bytes'), 'a.txt');
            self::fail('the reference failure propagates');
        } catch (RuntimeException $failure) {
            self::assertSame('references down', $failure->getMessage());
        }
        self::assertContains('expire', $storage->calls);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_attachment'));

        $view    = $this->get(ChatAttachments::class)->upload($ana, $channel->getUuid(), $this->file('kept'), 'b.txt');
        $key     = (string) $this->em->getConnection()->fetchOne('SELECT storage_uuid FROM nowo_chat_attachment WHERE uuid = ?', [$view->uuid]);
        $adapter = $this->get(StorageKitChatAttachmentStorage::class);
        self::assertTrue($adapter->exists(new ChatStoredFileRef($key, $view->uuid, $channel->getUuid())));
        self::assertFalse($adapter->exists(new ChatStoredFileRef('0190a0a0-0000-7000-8000-000000000000', $view->uuid, $channel->getUuid())));

        // StorageKit's answers become ChatKit's delivery values: the bytes, a redirect, and a refusal for a 416.
        $ref      = new ChatStoredFileRef($key, $view->uuid, $channel->getUuid());
        $request  = new ChatFileDeliveryRequest(null, false, 60, 'b.txt', 'text/plain', 4);
        $delivery = $adapter->deliver($ref, $request);
        self::assertSame([200, 4, null], [$delivery->status, $delivery->length, $delivery->contentRange]);
        $bytes = '';
        $delivery->writeTo(static function (string $chunk) use (&$bytes): void {
            $bytes .= $chunk;
        });
        self::assertSame('kept', $bytes);
        $storage->redirect = true;
        self::assertTrue($adapter->deliver($ref, $request)->isRedirect());
        $storage->redirect      = false;
        $storage->unsatisfiable = true;
        $this->expectException(RuntimeException::class);
        $adapter->deliver($ref, new ChatFileDeliveryRequest('bytes=9-12', false, 60, 'b.txt', 'text/plain', 4));
    }

    private function file(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-sk-');
        file_put_contents($path, $bytes);

        return $path;
    }
}
