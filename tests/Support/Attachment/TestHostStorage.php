<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Attachment;

use Closure;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Contract\ChatAttachmentScopeResolverInterface;
use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;
use Nowo\ChatKitBundle\Model\ChatAttachmentPut;
use Nowo\ChatKitBundle\Model\ChatComposerScope;
use Nowo\ChatKitBundle\Model\ChatFileDelivery;
use Nowo\ChatKitBundle\Model\ChatFileDeliveryRequest;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use Nowo\ChatKitBundle\Model\ChatStorageTarget;
use Nowo\ChatKitBundle\Model\ChatStoredFile;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use RuntimeException;

use function assert;
use function file_get_contents;
use function fopen;
use function fwrite;
use function hash;
use function preg_match;
use function rewind;
use function strlen;
use function substr;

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

    /** The storage cannot deliver now (throws). */
    public bool $failDeliver = false;

    /** Honours a `bytes=a-b` range with a 206. */
    public bool $ranges = false;

    /** A buggy adapter: answers the first 3 bytes as a 206 whatever was asked. */
    public bool $alwaysPartial = false;

    /** A buggy adapter: the total of its 206 (null: the real size). */
    public ?int $partialTotal = null;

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

    public function deliver(ChatStoredFileRef $file, ChatFileDeliveryRequest $request): ChatFileDelivery
    {
        $this->calls[]      = 'deliver';
        $this->deliveries[] = $request;
        $object             = $this->objects[$file->key] ?? throw new RuntimeException('gone');
        if ($this->failDeliver) {
            throw new RuntimeException('not deliverable now');
        }
        if ($this->redirect) {
            return ChatFileDelivery::redirect('https://bucket.example/' . $object['bucket'] . '/' . $file->key);
        }
        $bytes = $object['bytes'];
        if ($this->alwaysPartial) {
            return ChatFileDelivery::partial(self::stream(substr($bytes, 0, 3)), 0, 2, $this->partialTotal ?? strlen($bytes));
        }
        if ($this->ranges && $request->range !== null && preg_match('/^bytes=(\d+)-(\d+)$/', $request->range, $match) === 1) {
            [$first, $last] = [(int) $match[1], (int) $match[2]];

            return ChatFileDelivery::partial(self::stream(substr($bytes, $first, $last - $first + 1)), $first, $last, $this->partialTotal ?? strlen($bytes));
        }

        return ChatFileDelivery::stream(self::stream($bytes));
    }

    private static function stream(string $bytes): ChatFileStream
    {
        $handle = fopen('php://memory', 'r+');
        assert($handle !== false);
        fwrite($handle, $bytes);
        rewind($handle);

        return ChatFileStream::fromResource($handle, strlen($bytes));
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
