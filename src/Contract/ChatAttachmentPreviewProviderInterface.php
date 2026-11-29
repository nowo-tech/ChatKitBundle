<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Closure;
use Nowo\ChatKitBundle\Model\ChatAttachmentPreview;
use Nowo\ChatKitBundle\Model\ChatAttachmentPreviewSubject;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use Nowo\ChatKitBundle\Model\ChatPreviewDocument;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-006): previews of attachments drawn by the host (PDF pages, images, tables, text).
 * Optional (`attachments.previews.provider`); without it ChatKit shows its built-in image thumbnails only.
 *
 * ChatKit asks only about **clean** files the reader may see now (never a draft, never a quarantined, blocked or failed
 * file), signs one preview URL per reader and file (`<prefix>/files/{uuid}/preview`, `previews.url_ttl_seconds`, bound to
 * the reader and, on the client API, to the token and the context) and checks it again on every request like a download.
 * Only then does it call {@see self::render()}. The answer is served with a sandbox CSP and shown in the message in an
 * `<iframe sandbox="">` (nothing of the file runs in the host's origin) or as an `<img>`.
 *
 * Keep no per-request state (FrankenPHP worker mode) and never read the database once per file in
 * {@see self::previews()}: it is batched per message list (Beacon SC-003).
 */
interface ChatAttachmentPreviewProviderInterface
{
    /**
     * Which of these clean files have a preview, and how it is framed. Files left out show the plain file card.
     *
     * @param ChatUserInterface $viewer The reader
     * @param list<ChatAttachmentPreviewSubject> $subjects Clean files of messages the reader may read (at most 50 per call)
     *
     * @return array<string, ChatAttachmentPreview> attachment uuid => preview
     */
    public function previews(ChatUserInterface $viewer, array $subjects): array;

    /**
     * The preview of one file ({@see ChatPreviewDocument::html()}, a page drawn without scripts, or
     * {@see ChatPreviewDocument::image()}), after ChatKit checked the signed URL, the reader's live access and the clean
     * state. Throw for "no preview" (the reader gets the uniform 404).
     *
     * @param ChatAttachmentPreviewSubject $subject The file
     * @param Closure(): ChatFileStream $open Opens the stored bytes (bounded; closed by ChatKit after the call)
     */
    public function render(ChatAttachmentPreviewSubject $subject, Closure $open): ChatPreviewDocument;
}
