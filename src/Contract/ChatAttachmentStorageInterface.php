<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Model\ChatAttachmentPut;
use Nowo\ChatKitBundle\Model\ChatFileDelivery;
use Nowo\ChatKitBundle\Model\ChatFileDeliveryRequest;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use Nowo\ChatKitBundle\Model\ChatStoredFile;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use RuntimeException;

/**
 * 2.12 (spec 008, Beacon spec 259 block B follow-up): where the bytes of chat attachments live. Optional
 * (`attachments.storage`); the default adapter stores them through nowo-tech/storage-kit-bundle (its generic-file ports,
 * context `chat`). A host that keeps files in its own storage (per-organization buckets) implements this port instead and
 * does not need StorageKit installed.
 *
 * What never changes with the storage: the scan stays mandatory (a file is quarantined until the host scanner says clean),
 * every download and preview is signed for one reader and checked live by ChatKit (membership, clean state, budget), and
 * every refusal is the same empty 404. The port only moves bytes: it must not decide who may read a file.
 *
 * Every call runs outside ChatKit's transactions and locks (REQ-RUNTIME-003 rule 9). Implementations keep no per-file or
 * per-request state (FrankenPHP worker mode) and compare keys byte for byte.
 */
interface ChatAttachmentStorageInterface
{
    /**
     * Stores the bytes of a new attachment (a draft, not yet scanned). Called before the attachment row is written; when
     * the row cannot be written ChatKit calls {@see self::delete()} for the returned file.
     *
     * @param ChatAttachmentPut $put The file to store (a local file ChatKit owns), its conversation, uploader and target
     *
     * The stored bytes may differ from the upload (e.g. EXIF data stripped): ChatKit keeps the size and the SHA-256 returned
     * here everywhere (row, client API, scan subject) and never compares them with the upload.
     *
     * @throws ChatAttachmentRefused `storage_full` (507: the plan's storage is full), `storage_unavailable` (503), or `file_too_large`, `type_mismatch`, `empty_file`
     *
     * @return ChatStoredFile The storage key (1–36 characters of `[A-Za-z0-9._-]`), the size and the SHA-256 of the stored bytes
     */
    public function put(ChatAttachmentPut $put): ChatStoredFile;

    /**
     * A bounded read stream of the stored bytes, for the scan and for host previews (build it with
     * {@see ChatFileStream::fromResource()}). ChatKit closes it.
     *
     * @throws RuntimeException When the file cannot be read now (the scan retries; a preview answers 404)
     */
    public function open(ChatStoredFileRef $file): ChatFileStream;

    /**
     * How to deliver the bytes, after ChatKit checked the signed URL and the reader: {@see ChatFileDelivery::redirect()}
     * to a short-lived storage URL (pre-signed for at most `$request->ttlSeconds`), {@see ChatFileDelivery::stream()} with
     * every byte, or {@see ChatFileDelivery::partial()} only when `$request->range` is set (total = the stored size; else
     * the uniform 404). For streamed bytes ChatKit builds the answer: the allow-listed `Content-Type`, `nosniff`,
     * `Cache-Control: private, no-store`, a sandbox CSP, `Referrer-Policy` and the `Content-Disposition` (`attachment`,
     * `inline` only for audio and video). A redirect target serves the bytes with its own headers, so it must send
     * `$request->mediaType`, `nosniff`, `Content-Disposition: attachment` (`inline` only when `$request->inline`),
     * `no-store` and a sandbox CSP itself (response-header overrides of a pre-signed URL); a root-relative target on the
     * host's origin must never serve stored bytes inline.
     *
     * @throws RuntimeException When the file cannot be delivered (answered with the uniform 404)
     */
    public function deliver(ChatStoredFileRef $file, ChatFileDeliveryRequest $request): ChatFileDelivery;

    /**
     * Removes the stored bytes. Idempotent: an unknown key is not an error. A storage that cannot remove now throws; the
     * sweep calls it again later.
     */
    public function delete(ChatStoredFileRef $file): void;

    /**
     * Whether the stored bytes exist (the sweep checks that a removal took effect).
     */
    public function exists(ChatStoredFileRef $file): bool;
}
