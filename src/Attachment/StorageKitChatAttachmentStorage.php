<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Attachment;

use Closure;
use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;
use Nowo\ChatKitBundle\Model\ChatAttachmentPut;
use Nowo\ChatKitBundle\Model\ChatFileDelivery;
use Nowo\ChatKitBundle\Model\ChatFileDeliveryRequest;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use Nowo\ChatKitBundle\Model\ChatStoredFile;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\StorageKitBundle\Download\FileRangeDeliveryInterface;
use Nowo\StorageKitBundle\Download\FileReaderInterface;
use Nowo\StorageKitBundle\Lifecycle\FileRemoverInterface;
use Nowo\StorageKitBundle\Reference\FileReferencesInterface;
use Nowo\StorageKitBundle\Reference\FileUris;
use Nowo\StorageKitBundle\Upload\FileUploaderInterface;
use Nowo\StorageKitBundle\Upload\StoredFileSource;
use Nowo\StorageKitBundle\Upload\UploadRefused;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

use function is_string;

/**
 * 2.12 (spec 008): the default {@see ChatAttachmentStorageInterface}, StorageKit's generic-file ports in the file context
 * `chat` (context id = the conversation uuid), exactly as 2.7 stored chat files. The bucket scope and the usage owner come
 * from ChatAttachmentFileContext (the host's ChatAttachmentScopeResolverInterface), so the put's target is not used here.
 *
 * - `put()`: StorageKit's upload, then the reference that keeps StorageKit's purge away from the file (files are born
 *   orphaned); a reference that fails expires the copy. StorageKit's refusals map to ChatKit's codes.
 * - `delete()`: removes the objects; a bucket that refuses leaves the file expired for StorageKit's purge (never throws).
 * - `expire()`: a copy whose row was never written (no bucket call, never throws).
 *
 * Stateless (FrankenPHP worker mode).
 *
 * @internal
 */
final readonly class StorageKitChatAttachmentStorage implements ChatAttachmentStorageInterface
{
    /** The only StorageKit variant of a chat file. */
    private const string VARIANT = 'original';

    /**
     * @param FileUploaderInterface $uploader StorageKit's generic upload
     * @param FileRemoverInterface $remover StorageKit's remover
     * @param FileReferencesInterface $references StorageKit's references
     * @param FileUris $uris StorageKit's `storage-file:` URIs
     * @param FileReaderInterface $reader StorageKit's server-side reader
     * @param FileRangeDeliveryInterface $delivery StorageKit's delivery port
     * @param LoggerInterface|null $logger Logs a bucket refusal (ids only)
     */
    public function __construct(
        private FileUploaderInterface $uploader,
        private FileRemoverInterface $remover,
        private FileReferencesInterface $references,
        private FileUris $uris,
        private FileReaderInterface $reader,
        private FileRangeDeliveryInterface $delivery,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function put(ChatAttachmentPut $put): ChatStoredFile
    {
        try {
            $stored = $this->uploader->uploadFile($put->uploader, ChatAttachmentObjects::CONTEXT, $put->conversationUuid, new StoredFileSource($put->path, $put->size), $put->name, $put->mediaType);
        } catch (UploadRefused $refused) {
            throw match ($refused->reason) {
                UploadRefused::CONTEXT                    => new ChatNotFoundException('conversation', $put->conversationUuid),
                UploadRefused::TYPE                       => new ChatAttachmentRefused(ChatAttachmentRefused::TYPE_MISMATCH, $refused),
                UploadRefused::SIZE, UploadRefused::LIMIT => new ChatAttachmentRefused(ChatAttachmentRefused::FILE_TOO_LARGE, $refused),
                UploadRefused::EMPTY                      => new ChatAttachmentRefused(ChatAttachmentRefused::EMPTY_FILE, $refused),
                UploadRefused::SOURCE                     => new ChatAttachmentRefused(ChatAttachmentRefused::INVALID_FILE, $refused),
                default                                   => new ChatAttachmentRefused(ChatAttachmentRefused::STORAGE_UNAVAILABLE, $refused),
            };
        }
        $file = new ChatStoredFileRef($stored->uuid, $put->attachmentUuid, $put->conversationUuid);
        try {
            $this->references->sync(ChatAttachments::REFERENCE_TYPE, $put->attachmentUuid, '![](' . $this->uris->uri($stored->uuid) . ')', [ChatAttachmentObjects::CONTEXT, $put->conversationUuid]);
        } catch (Throwable $failure) {
            $this->expire($file);

            throw $failure;
        }

        return new ChatStoredFile($stored->uuid, $stored->size, $stored->sha256);
    }

    /**
     * {@inheritDoc}
     */
    public function open(ChatStoredFileRef $file): ChatFileStream
    {
        $source = $this->reader->open($file->key, ChatAttachmentObjects::CONTEXT, $file->conversationUuid, self::VARIANT);

        return new ChatFileStream($source->size, $source->read(...), $source->eof(...), $source->close(...));
    }

    /**
     * {@inheritDoc}
     */
    public function deliver(ChatStoredFileRef $file, ChatFileDeliveryRequest $request): ChatFileDelivery
    {
        $delivery = $this->delivery->deliverInContext($file->key, ChatAttachmentObjects::CONTEXT, $file->conversationUuid, self::VARIANT, $request->range, $request->inline, $request->ttlSeconds);
        if ($delivery->isRedirect()) {
            return ChatFileDelivery::redirect($delivery->location());
        }
        if ($delivery->statusCode !== 200 && $delivery->statusCode !== 206) {
            // An unsatisfiable range: the uniform 404, as before.
            throw new RuntimeException('The chat file cannot be delivered for this request.');
        }
        $range = $delivery->headers['Content-Range'] ?? null;

        return ChatFileDelivery::written(
            static function (Closure $write) use ($delivery): void {
                $delivery->writeTo($write);
            },
            $delivery->statusCode,
            (int) $delivery->size,
            $delivery->statusCode === 206 && is_string($range) ? $range : null,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function delete(ChatStoredFileRef $file): void
    {
        try {
            // @igor-ignore - a StorageKit call (deletes a bucket object), not a change of the injected service's state.
            $this->remover->remove($file->key, ChatAttachmentObjects::CONTEXT, $file->conversationUuid);
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: an attachment object could not be removed; it is expired for StorageKit\'s purge.', ['attachment' => $file->attachmentUuid, 'exception' => $exception::class]);
            $this->expire($file);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function exists(ChatStoredFileRef $file): bool
    {
        try {
            $this->reader->open($file->key, ChatAttachmentObjects::CONTEXT, $file->conversationUuid, self::VARIANT, 1)->close();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A copy whose row was not written: expired for StorageKit's purge (no bucket call, never throws).
     */
    public function expire(ChatStoredFileRef $file): void
    {
        try {
            $this->remover->expire($file->key, ChatAttachmentObjects::CONTEXT, $file->conversationUuid);
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: a stored attachment copy could not be expired; StorageKit\'s purge removes orphans.', ['exception' => $exception::class]);
        }
    }
}
