<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Attachment;

use Closure;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Contract\ChatAttachmentScopeResolverInterface;
use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;
use Nowo\ChatKitBundle\Model\ChatAttachmentPut;
use Nowo\ChatKitBundle\Model\ChatComposerScope;
use Nowo\ChatKitBundle\Model\ChatFileDeliveryRequest;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use Nowo\ChatKitBundle\Model\ChatStorageTarget;
use Nowo\ChatKitBundle\Model\ChatStoredFile;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function assert;
use function file_get_contents;
use function fopen;
use function fwrite;
use function hash;
use function rewind;
use function strlen;

/**
 * 2.12: a host storage in memory (per-organization "buckets" keyed by the scope resolver's target), and the scope
 * resolver that names them. Records every call; `fail*` flags make the next calls fail.
 */
final class TestHostStorage implements ChatAttachmentStorageInterface, ChatAttachmentScopeResolverInterface
{
    /** @var array<string, array{bytes: string, bucket: string, conversation: string, attachment: string}> */
    public array $objects = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var list<ChatAttachmentPut> */
    public array $puts = [];

    /** @var list<ChatFileDeliveryRequest> */
    public array $deliveries = [];

    public bool $failPut = false;

    /** The refusal code of a failed put. */
    public string $failCode = ChatAttachmentRefused::STORAGE_UNAVAILABLE;

    /** Stores transformed bytes (like a storage that strips EXIF data). */
    public bool $transform = false;

    public bool $failDelete = false;

    public bool $keepOnDelete = false;

    public bool $failOpen = false;

    public bool $redirect = false;

    /** Status of a streamed delivery (a 4xx is "not deliverable"). */
    public int $status = 200;

    /** @var (Closure(): void)|null Runs once the bytes are stored (race tests). */
    public ?Closure $afterPut = null;

    private int $sequence = 0;

    public function targetFor(ChatComposerScope $scope): ChatStorageTarget
    {
        return new ChatStorageTarget('org-' . ($scope->channelKey ?? 'personal'), 'owner-' . $scope->conversationUuid);
    }

    public function put(ChatAttachmentPut $put): ChatStoredFile
    {
        $this->calls[] = 'put';
        $this->puts[]  = $put;
        if ($this->failPut) {
            throw new ChatAttachmentRefused($this->failCode);
        }
        $bytes = (string) file_get_contents($put->path);
        if ($this->transform) {
            $bytes = 'stripped:' . $bytes;
        }
        $key                 = 'host-' . ++$this->sequence;
        $this->objects[$key] = ['bytes' => $bytes, 'bucket' => (string) $put->target->scope, 'conversation' => $put->conversationUuid, 'attachment' => $put->attachmentUuid];
        if ($this->afterPut instanceof Closure) {
            ($this->afterPut)();
        }

        return new ChatStoredFile($key, strlen($bytes), hash('sha256', $bytes));
    }

    public function open(ChatStoredFileRef $file): ChatFileStream
    {
        $this->calls[] = 'open';
        $object        = $this->objects[$file->key] ?? null;
        if ($this->failOpen || $object === null || $object['attachment'] !== $file->attachmentUuid) {
            throw new RuntimeException('not readable');
        }
        // A host storage builds the stream over its own read stream (2.12: the public factory).
        $handle = fopen('php://memory', 'r+');
        assert($handle !== false);
        fwrite($handle, $object['bytes'] . 'TRAILING BYTES NEVER READ');
        rewind($handle);

        return ChatFileStream::fromResource($handle, strlen($object['bytes']));
    }

    public function deliver(ChatStoredFileRef $file, ChatFileDeliveryRequest $request): Response
    {
        $this->calls[]      = 'deliver';
        $this->deliveries[] = $request;
        $object             = $this->objects[$file->key] ?? throw new RuntimeException('gone');
        if ($this->redirect) {
            return new Response('', 302, ['Location' => 'https://bucket.example/' . $object['bucket'] . '/' . $file->key]);
        }

        return new Response($object['bytes'], $this->status, ['Content-Type' => $request->mediaType, 'Content-Disposition' => 'inline; filename="evil.html"']);
    }

    public function delete(ChatStoredFileRef $file): void
    {
        $this->calls[] = 'delete';
        if ($this->failDelete) {
            throw new RuntimeException('bucket down');
        }
        if (!$this->keepOnDelete) {
            unset($this->objects[$file->key]);
        }
    }

    public function exists(ChatStoredFileRef $file): bool
    {
        $this->calls[] = 'exists';

        return isset($this->objects[$file->key]);
    }
}
