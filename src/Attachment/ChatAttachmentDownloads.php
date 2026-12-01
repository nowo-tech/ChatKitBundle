<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Attachment;

use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;
use Nowo\ChatKitBundle\Enum\ChatAttachmentKind;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Event\ChatAttachmentDownloadedEvent;
use Nowo\ChatKitBundle\Model\ChatFileDelivery;
use Nowo\ChatKitBundle\Model\ChatFileDeliveryRequest;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Throwable;

use function flush;
use function in_array;
use function is_string;
use function preg_match;
use function preg_replace;

/**
 * 2.7 (spec 259 §10): serves one signed download, for the dock route and the client API route. Each request checks,
 * in order: the variant (`original`; 2.12: `preview` goes to ChatAttachmentPreviews), the signature and its expiry, the reader's live access (reachable,
 * member, may read the message, not deleted; a draft only to its uploader), the clean state and the reader's download
 * budget. Every refusal is the same empty `404` with `Cache-Control: no-store` (unknown, foreign, forbidden, expired and
 * quarantined look alike); a spent budget is `429`.
 *
 * The bytes come from the storage (2.12: {@see ChatAttachmentStorageInterface}; StorageKit's FileRangeDeliveryInterface in
 * the chat context by default): a `302` to a bucket URL pre-signed for `download.storage_ttl_seconds` (60 s), or a stream
 * with `Range` (`206`). Whatever the storage answers, ChatKit sets `nosniff`, `Cache-Control: private, no-store`, a
 * sandbox CSP, `Referrer-Policy: no-referrer` and the `Content-Disposition`: `attachment`, except audio and video, which
 * are served inline for the browser's player. Stateless.
 *
 * @internal
 */
final readonly class ChatAttachmentDownloads
{
    /**
     * @param ChatAttachments $attachments Who may see a file
     * @param ChatAttachmentSigner $signer The URL signatures
     * @param ChatAttachmentOptions $options TTLs, session binding, download audit
     * @param ChatAttachmentStorageInterface $storage 2.12: where the bytes live
     * @param RateLimiterFactoryInterface|null $limiter Downloads per reader and minute
     * @param EventDispatcherInterface|null $events ChatAttachmentDownloadedEvent (with `audit_downloads`)
     * @param ClockInterface $clock The expiry check
     * @param ChatAttachmentPreviews|null $previews 2.12: the `preview` variant (the host's previews)
     */
    public function __construct(
        private ChatAttachments $attachments,
        private ChatAttachmentSigner $signer,
        private ChatAttachmentOptions $options,
        private ChatAttachmentStorageInterface $storage,
        private ?RateLimiterFactoryInterface $limiter = null,
        private ?EventDispatcherInterface $events = null,
        private ClockInterface $clock = new Clock(),
        private ?ChatAttachmentPreviews $previews = null,
    ) {
    }

    /**
     * The response of one download request.
     *
     * @param ChatUserInterface|null $viewer The reader the URL must be signed for (the session's user, the token's user, or with `bind_session: false` the `v` reader); null refuses
     * @param string|null $tokenId The client API token id the URL is bound to (null on the web)
     * @param string|null $contextKey The client API context the URL is bound to
     */
    public function respond(Request $request, string $uuid, string $variant, ?ChatUserInterface $viewer, ?string $tokenId = null, ?string $contextKey = null): Response
    {
        if ($variant === ChatAttachmentPreviews::VARIANT && $this->previews instanceof ChatAttachmentPreviews) {
            // 2.12: same checks, then the host renders it in a sandbox.
            return $this->previews->respond($request, $uuid, $viewer, $tokenId, $contextKey, $this->limiter);
        }
        $thumbnail = $variant === ChatAttachmentPreviews::THUMBNAIL;
        // 2.13 (audit ZEU-v-I3): with `previews.builtin_images: false` no thumbnail is served, not even for a URL signed
        // before the switch, so every image view goes through the audited `original`.
        if (($variant !== ChatAttachments::ORIGINAL && !$thumbnail) || ($thumbnail && !$this->options->builtinImagePreviews) || !$viewer instanceof ChatUserInterface
            || !$this->signer->verify($uuid, $variant, $viewer->getChatPublicId(), $contextKey, $tokenId, $request->query->get('e'), $request->query->get('s'), $this->clock->now()->getTimestamp())) {
            return self::notFound();
        }
        try {
            [$row, $message] = $this->attachments->visible($viewer, $uuid);
        } catch (ChatNotFoundException) {
            return self::notFound();
        }
        // 2.12 (audit ZEU-I3): a built-in thumbnail is the original of a sent image, on its own budget and never audited
        // as a download (every message list shows it).
        if ($row['state'] !== ChatAttachmentState::Clean->value || ($thumbnail && ($message === null || $row['kind'] !== ChatAttachmentKind::Image->value))) {
            return self::notFound();
        }
        if ($this->limiter instanceof RateLimiterFactoryInterface && !$this->limiter->create(($thumbnail ? 'nowo_chat_thumbnail_' : 'nowo_chat_download_') . $viewer->getChatPublicId())->consume()->isAccepted()) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS, ['Cache-Control' => 'no-store', 'Retry-After' => '60']);
        }
        $range = $request->headers->has('If-Range') ? null : $request->headers->get('Range');
        $media = in_array($row['kind'], [ChatAttachmentKind::Audio->value, ChatAttachmentKind::Video->value], true);
        try {
            $delivery = $this->storage->deliver(
                new ChatStoredFileRef($row['storage_uuid'], $row['uuid'], $row['conversation_uuid']),
                new ChatFileDeliveryRequest(is_string($range) ? $range : null, $media, $this->options->now()->storageTtlSeconds, $row['name'], $row['media_type'], $row['size_bytes']),
            );
        } catch (Throwable) {
            return self::notFound();
        }
        // Audit ZEU-I2: a range answer only for a range request, and for the stored file's size.
        if ($delivery->status === 206 && (!is_string($range) || preg_match('~/(\d+)\z~', (string) $delivery->contentRange, $total) !== 1 || (int) $total[1] !== $row['size_bytes'])) {
            return self::notFound();
        }
        $response = self::toResponse($delivery, $row['media_type']);
        if ($this->options->auditDownloads && !$thumbnail) {
            $this->events?->dispatch(new ChatAttachmentDownloadedEvent($row['uuid'], $row['conversation_uuid'], $viewer->getChatPublicId(), $tokenId !== null));
        }

        return self::harden($response, $media ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $row['name'], "default-src 'none'; sandbox");
    }

    /**
     * 2.12: the answer of a storage's delivery: a `302` to its URL, or the bytes (`200` / `206`) served as the
     * allow-listed media type of the attachment (never a type the storage chose).
     */
    public static function toResponse(ChatFileDelivery $delivery, string $mediaType): Response
    {
        if ($delivery->isRedirect()) {
            return new RedirectResponse((string) $delivery->location, Response::HTTP_FOUND);
        }
        $headers = ['Content-Type' => $mediaType, 'Content-Length' => (string) $delivery->length, 'Accept-Ranges' => 'bytes'];
        if ($delivery->contentRange !== null) {
            $headers['Content-Range'] = $delivery->contentRange;
        }

        return new StreamedResponse(static function () use ($delivery): void {
            $delivery->writeTo(static function (string $chunk): void {
                echo $chunk;
                flush();
            });
        }, $delivery->status, $headers);
    }

    /**
     * 2.12: the headers every chat file answer carries, whatever the storage or the preview provider set.
     *
     * @param string $disposition `attachment` or `inline`
     * @param string $name The sanitized file name
     * @param string $policy The Content-Security-Policy
     */
    public static function harden(Response $response, string $disposition, string $name, string $policy): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', $policy);
        $response->headers->set('Referrer-Policy', 'no-referrer');
        if (!$response->isRedirection()) {
            $fallback = (string) preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', $name);
            $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition($disposition, $name, $fallback === '' ? 'file' : $fallback));
        }

        return $response;
    }

    /** The one refusal: an empty 404 nobody caches. */
    public static function notFound(): Response
    {
        return new Response('', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
