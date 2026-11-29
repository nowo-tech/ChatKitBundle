<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Attachment;

use Nowo\ChatKitBundle\Attachment\Message\RemoveChatAttachmentObjects;
use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * 2.7 (spec 259): removes the stored objects of `deleted` and `blocked` attachments, outside any transaction (bucket
 * calls), then drops the `deleted` rows. With StorageKit a bucket that refuses leaves the file expired (no longer served,
 * deleted by StorageKit's purge). 2.12: through {@see ChatAttachmentStorageInterface}; a host storage that throws keeps
 * the row waiting, and the sweep tries again (a removal that did not take effect is logged). Handles {@see RemoveChatAttachmentObjects}; the sweep calls it too. Idempotent and stateless.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class ChatAttachmentObjects
{
    /** StorageKit context type of the chat files (the default storage). */
    public const string CONTEXT = 'chat';

    /**
     * @param ChatAttachmentRepository $rows The attachment rows
     * @param ChatAttachmentStorageInterface $storage 2.12: where the bytes live
     * @param ClockInterface $clock Removal time of blocked files' objects
     * @param LoggerInterface|null $logger Logs a storage refusal (no file name)
     */
    public function __construct(
        private ChatAttachmentRepository $rows,
        private ChatAttachmentStorageInterface $storage,
        private ClockInterface $clock = new Clock(),
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Messenger entry point.
     */
    public function __invoke(RemoveChatAttachmentObjects $message): void
    {
        $this->remove($message->attachmentIds);
    }

    /**
     * Removes the objects of these rows (or of up to `$limit` waiting rows when null).
     *
     * @param list<int>|null $ids
     *
     * @return int Rows handled
     */
    public function remove(?array $ids, int $limit = 200): int
    {
        $handled = 0;
        foreach ($this->rows->objectsToRemove($limit, $ids) as $row) {
            $file = new ChatStoredFileRef($row['storage_uuid'], $row['uuid'], $row['conversation_uuid']);
            try {
                // @igor-ignore - a storage call (deletes the stored bytes), not a change of the injected service's state.
                $this->storage->delete($file);
            } catch (Throwable $exception) {
                $this->logger?->warning('ChatKit: an attachment object could not be removed; the sweep tries again.', ['attachment' => $row['uuid'], 'exception' => $exception::class]);

                continue;
            }
            if (!$this->storage instanceof StorageKitChatAttachmentStorage && $this->storage->exists($file)) {
                $this->logger?->warning('ChatKit: the host storage still holds a removed attachment object; the sweep tries again.', ['attachment' => $row['uuid']]);

                continue;
            }
            $this->rows->objectsRemoved($row['id'], $this->clock->now());
            ++$handled;
        }

        return $handled;
    }
}
