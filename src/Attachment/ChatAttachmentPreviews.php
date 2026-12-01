<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Attachment;

use Nowo\ChatKitBundle\Contract\ChatAttachmentPreviewProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatAttachmentKind;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Model\ChatAttachmentPreview;
use Nowo\ChatKitBundle\Model\ChatAttachmentPreviewSubject;
use Nowo\ChatKitBundle\Model\ChatFileStream;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

use function array_shift;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function preg_split;
use function strtolower;
use function trim;

use const DATE_ATOM;
use const PREG_SPLIT_NO_EMPTY;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-006): previews of attachments in messages.
 *
 * - {@see self::forViewer()}: for a message list, which clean files the reader may see now have a preview — the host's
 *   ChatAttachmentPreviewProviderInterface (one batched call) and, with `previews.builtin_images`, ChatKit's built-in
 *   image thumbnails from the signed original — each with a URL signed for this reader (and on the client API for the
 *   token and the context), `previews.url_ttl_seconds`. One query for the files, one per conversation for the access.
 * - {@see self::respond()}: the `preview` variant of the file routes. Signature and expiry, the reader's live access
 *   (`ChatAttachments::visible()`), the clean state and the download budget are checked on every request, then the host
 *   renders it. The answer is framed by a sandbox CSP (`sandbox`, no script, images only as `data:` / `blob:`), `nosniff`,
 *   `no-store`, `no-referrer`, same-origin resource policy, `inline`. Every refusal is the uniform 404.
 *
 * Stateless (FrankenPHP worker mode).
 *
 * @internal
 */
final readonly class ChatAttachmentPreviews
{
    /** The variant of a preview URL. */
    public const string VARIANT = 'preview';

    /** 2.12 (audit ZEU-I3): the built-in thumbnail of an image (its original, on its own budget, never audited as a download). */
    public const string THUMBNAIL = 'thumbnail';

    /** Files per batch at most. */
    public const int MAX_BATCH = 50;

    /** The Content-Security-Policy of every preview answer (the document is also framed with an empty `sandbox`). */
    public const string POLICY = "default-src 'none'; img-src data: blob:; style-src 'unsafe-inline'; font-src data:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'; sandbox";

    /**
     * @param ChatAttachmentRepository $rows The attachment rows
     * @param ChatConversationRepository $conversations Conversations by id
     * @param ChatVoter $voter Read access, checked live
     * @param ChatAccess $access Reachability
     * @param ChatAttachments $attachments Who may see one file (the preview request)
     * @param ChatAttachmentSigner $signer URL signatures
     * @param ChatAttachmentOptions $options TTLs, built-in image previews, session binding
     * @param ChatAttachmentStorageInterface $storage The stored bytes (opened for the host's render)
     * @param UrlGeneratorInterface $urls The file routes
     * @param ChatAttachmentPreviewProviderInterface|null $provider The host's previews; null: built-in image thumbnails only
     * @param ClockInterface $clock Expiry times
     * @param LoggerInterface|null $logger Logs provider failures (class names only)
     */
    public function __construct(
        private ChatAttachmentRepository $rows,
        private ChatConversationRepository $conversations,
        private ChatVoter $voter,
        private ChatAccess $access,
        private ChatAttachments $attachments,
        private ChatAttachmentSigner $signer,
        private ChatAttachmentOptions $options,
        private ChatAttachmentStorageInterface $storage,
        private UrlGeneratorInterface $urls,
        private ?ChatAttachmentPreviewProviderInterface $provider = null,
        private ClockInterface $clock = new Clock(),
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The previews of these files for the reader: files the reader may not see now, drafts and files that are not clean
     * are left out.
     *
     * @param list<string> $uuids Attachment uuids (at most {@see self::MAX_BATCH} are looked at)
     * @param string|null $tokenId The client API token the URLs are bound to (null on the web)
     * @param string|null $contextKey The client API context the URLs are bound to
     *
     * @return array<string, array{mode: string, url: string, width: int|null, height: int|null, expiresAt: string}>
     */
    public function forViewer(ChatUserInterface $viewer, array $uuids, ?string $tokenId = null, ?string $contextKey = null): array
    {
        $subjects = $this->visibleSubjects($viewer, $uuids);
        if ($subjects === []) {
            return [];
        }
        $expires = $this->clock->now()->getTimestamp() + $this->options->now()->previewUrlTtlSeconds;
        $out     = [];
        foreach ($this->hostPreviews($viewer, array_values($subjects)) as $uuid => $preview) {
            if (isset($subjects[$uuid])) {
                $out[$uuid] = $this->entry($preview, $this->url($uuid, self::VARIANT, $viewer, $tokenId, $contextKey, $expires), $expires);
            }
        }
        if ($this->options->builtinImagePreviews) {
            foreach ($subjects as $uuid => $subject) {
                if (!isset($out[$uuid]) && $subject->kind === ChatAttachmentKind::Image) {
                    $out[$uuid] = $this->entry(new ChatAttachmentPreview(ChatAttachmentPreview::IMAGE), $this->url($uuid, self::THUMBNAIL, $viewer, $tokenId, $contextKey, $expires), $expires);
                }
            }
        }

        return $out;
    }

    /**
     * Download URLs of the originals of these files (the same batched checks as {@see self::forViewer()},
     * `download.url_ttl_seconds`), for lists such as the client API's shared files.
     *
     * @param list<string> $uuids Attachment uuids (at most {@see self::MAX_BATCH} are looked at)
     *
     * @return array<string, array{url: string, expiresAt: string}>
     */
    public function originals(ChatUserInterface $viewer, array $uuids, ?string $tokenId = null, ?string $contextKey = null): array
    {
        $expires = $this->clock->now()->getTimestamp() + $this->options->now()->urlTtlSeconds;
        $out     = [];
        foreach ($this->visibleSubjects($viewer, $uuids) as $uuid => $subject) {
            $out[$uuid] = ['url' => $this->url($uuid, ChatAttachments::ORIGINAL, $viewer, $tokenId, $contextKey, $expires), 'expiresAt' => $this->clock->now()->setTimestamp($expires)->format(DATE_ATOM)];
        }

        return $out;
    }

    /**
     * The response of one preview request (the `preview` variant of the file routes).
     *
     * @param ChatUserInterface|null $viewer The reader the URL must be signed for; null refuses
     * @param string|null $tokenId The client API token the URL is bound to (null on the web)
     * @param string|null $contextKey The client API context the URL is bound to
     * @param RateLimiterFactoryInterface|null $limiter The reader's download budget
     */
    public function respond(Request $request, string $uuid, ?ChatUserInterface $viewer, ?string $tokenId = null, ?string $contextKey = null, ?RateLimiterFactoryInterface $limiter = null): Response
    {
        $provider = $this->provider;
        if (!$provider instanceof ChatAttachmentPreviewProviderInterface || !$viewer instanceof ChatUserInterface
            || !$this->signer->verify($uuid, self::VARIANT, $viewer->getChatPublicId(), $contextKey, $tokenId, $request->query->get('e'), $request->query->get('s'), $this->clock->now()->getTimestamp())) {
            return ChatAttachmentDownloads::notFound();
        }
        try {
            [$row, $message] = $this->attachments->visible($viewer, $uuid);
        } catch (ChatNotFoundException) {
            return ChatAttachmentDownloads::notFound();
        }
        // Never a draft (even to its uploader) and never a file that is not clean.
        if ($message === null || $row['state'] !== ChatAttachmentState::Clean->value) {
            return ChatAttachmentDownloads::notFound();
        }
        if ($limiter instanceof RateLimiterFactoryInterface && !$limiter->create('nowo_chat_download_' . $viewer->getChatPublicId())->consume()->isAccepted()) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS, ['Cache-Control' => 'no-store', 'Retry-After' => '60']);
        }
        $stream = null;
        $file   = new ChatStoredFileRef($row['storage_uuid'], $row['uuid'], $row['conversation_uuid']);
        $open   = function () use ($file, &$stream): ChatFileStream {
            $stream?->close();

            return $stream = $this->storage->open($file);
        };
        try {
            $document = $provider->render($this->subject($row, $message->getUuid(), $viewer), $open);
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: the attachment preview provider failed; the preview answers 404.', ['provider' => $provider::class, 'exception' => $exception::class]);

            return ChatAttachmentDownloads::notFound();
        } finally {
            if ($stream instanceof ChatFileStream) {
                $stream->close();
            }
        }
        $response = new Response($document->body, Response::HTTP_OK, ['Content-Type' => $document->mediaType, 'Cross-Origin-Resource-Policy' => 'same-origin']);

        return ChatAttachmentDownloads::harden($response, HeaderUtils::DISPOSITION_INLINE, $row['name'], $document->mediaType === 'text/html; charset=UTF-8' ? self::policyFor($document->policy) : self::POLICY);
    }

    /** Directives a kept provider policy may use (anything else, e.g. `report-uri` or `connect-src`, falls back). */
    private const array KEPT_DIRECTIVES = ['default-src', 'img-src', 'style-src', 'font-src', 'media-src', 'base-uri', 'form-action', 'sandbox'];

    /**
     * The provider's own policy when it is at least as strict: `default-src 'none'`, a bare `sandbox` (no `allow-*`
     * token), only the directives of {@see self::KEPT_DIRECTIVES} and only local sources (`'none'`, `data:`, `blob:`,
     * hashes, nonces, and `'unsafe-inline'` for styles; never a host, a scheme such as `https:`, `'self'` or `*`), so a
     * preview never loads or sends anything to another origin. Its `frame-ancestors` is replaced by `'self'`;
     * {@see self::POLICY} otherwise.
     */
    public static function policyFor(?string $policy): string
    {
        if ($policy === null || preg_match('/[\x00-\x1f\x7f]/', $policy) === 1) {
            return self::POLICY;
        }
        $kept = [];
        $seen = [];
        foreach (explode(';', $policy) as $directive) {
            $tokens = preg_split('/[ \t]+/', trim($directive), -1, PREG_SPLIT_NO_EMPTY);
            if ($tokens === false || $tokens === []) {
                continue;
            }
            $name = strtolower(array_shift($tokens));
            if ($name === 'frame-ancestors') {
                continue;
            }
            if (!in_array($name, self::KEPT_DIRECTIVES, true) || isset($seen[$name]) || !self::localSources($name, $tokens)) {
                return self::POLICY;
            }
            $seen[$name] = true;
            $kept[]      = implode(' ', [$name, ...$tokens]);
        }
        if (!isset($seen['sandbox']) || !in_array("default-src 'none'", $kept, true)) {
            return self::POLICY;
        }

        return implode('; ', [...$kept, "frame-ancestors 'self'"]);
    }

    /**
     * @param list<string> $tokens The sources of one directive
     */
    private static function localSources(string $name, array $tokens): bool
    {
        if ($name === 'sandbox') {
            return $tokens === [];
        }
        if ($tokens === []) {
            return false;
        }
        foreach ($tokens as $token) {
            $token = strtolower($token);
            if ($token === "'none'" ? count($tokens) !== 1 : ($name === 'default-src'
                || ($token !== 'data:' && $token !== 'blob:' && ($token !== "'unsafe-inline'" || $name !== 'style-src')
                    && preg_match("/^'(sha256|sha384|sha512)-[a-z0-9+\/]+={0,2}'$|^'nonce-[a-z0-9+\/_-]+={0,2}'$/", $token) !== 1))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The clean, sent files among these uuids that the reader may see now (one query for the files, one access check per
     * conversation).
     *
     * @param list<string> $uuids
     *
     * @return array<string, ChatAttachmentPreviewSubject> uuid => subject, in message order
     */
    private function visibleSubjects(ChatUserInterface $viewer, array $uuids): array
    {
        $uuids = array_slice(array_values(array_unique($uuids)), 0, self::MAX_BATCH);
        if ($uuids === [] || !$this->access->isReachable($viewer)) {
            return [];
        }
        $subjects = [];
        $readable = [];
        foreach ($this->rows->sentRows($uuids) as [$row, $messageUuid]) {
            $conversationId = (int) $row['conversation_id'];
            if (!isset($readable[$conversationId])) {
                $conversation              = $this->conversations->find($conversationId);
                $readable[$conversationId] = $conversation instanceof ChatConversation && $conversation->getUuid() === $row['conversation_uuid'] && $this->voter->decide(ChatVoter::VIEW, $conversation, $viewer);
            }
            if ($readable[$conversationId]) {
                $subjects[$row['uuid']] = $this->subject($row, $messageUuid, $viewer);
            }
        }

        return $subjects;
    }

    /**
     * The host's previews (an exception or a wrong answer is "none").
     *
     * @param list<ChatAttachmentPreviewSubject> $subjects
     *
     * @return array<string, ChatAttachmentPreview>
     */
    private function hostPreviews(ChatUserInterface $viewer, array $subjects): array
    {
        if (!$this->provider instanceof ChatAttachmentPreviewProviderInterface) {
            return [];
        }
        try {
            $answer = $this->provider->previews($viewer, $subjects);
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: the attachment preview provider failed; no previews for this list.', ['provider' => $this->provider::class, 'exception' => $exception::class]);

            return [];
        }
        $previews = [];
        foreach ($answer as $uuid => $preview) {
            // @phpstan-ignore instanceof.alwaysTrue (a host answer is checked, not trusted)
            if ($preview instanceof ChatAttachmentPreview) {
                $previews[(string) $uuid] = $preview;
            }
        }

        return $previews;
    }

    /**
     * @return array{mode: string, url: string, width: int|null, height: int|null, expiresAt: string}
     */
    private function entry(ChatAttachmentPreview $preview, string $url, int $expires): array
    {
        return ['mode' => $preview->mode, 'url' => $url, 'width' => $preview->width, 'height' => $preview->height, 'expiresAt' => $this->clock->now()->setTimestamp($expires)->format(DATE_ATOM)];
    }

    private function url(string $uuid, string $variant, ChatUserInterface $viewer, ?string $tokenId, ?string $contextKey, int $expires): string
    {
        $api   = $tokenId !== null;
        $query = ['e' => (string) $expires, 's' => $this->signer->sign($uuid, $variant, $viewer->getChatPublicId(), $contextKey, $tokenId, $expires)];
        if (!$api && !$this->options->bindSession) {
            $query['v'] = $viewer->getChatPublicId();
        }

        return $this->urls->generate($api ? 'nowo_chat_api_v1_file' : 'nowo_chat_file', ['uuid' => $uuid, 'variant' => $variant] + $query);
    }

    /**
     * @param array{uuid: string, conversation_uuid: string, name: string, extension: string, media_type: string, kind: string, size_bytes: int, storage_uuid: string, sha256: string} $row
     */
    private function subject(array $row, string $messageUuid, ChatUserInterface $viewer): ChatAttachmentPreviewSubject
    {
        return new ChatAttachmentPreviewSubject($row['uuid'], $row['conversation_uuid'], $messageUuid, $viewer->getChatPublicId(), $row['name'], $row['extension'], $row['media_type'], ChatAttachmentKind::tryFrom($row['kind']) ?? ChatAttachmentKind::Other, $row['size_bytes'], $row['storage_uuid'], $row['sha256']);
    }
}
