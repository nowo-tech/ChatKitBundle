<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentOptions;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentPreviews;
use Nowo\ChatKitBundle\Contract\ChatSharedFilesInterface;
use Nowo\ChatKitBundle\Controller\ChatAttachmentController;
use Nowo\ChatKitBundle\Controller\ChatUnfurlsController;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_column;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function max;
use function min;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-008 / FR-009): the client API's "Files and links" tab and link unfurls, with the
 * same checks as every client API route (Bearer token, scopes, budgets, the context policy on every conversation; one
 * uniform 404).
 *
 * - `GET conversations/{uuid}/files?kind=&cursor=&limit=`: shared files (keyset), each with `urls.original` and, when
 *   it has one, `urls.preview` and `preview`, signed for the token and the context.
 * - `GET conversations/{uuid}/links?before=&limit=`: links shared in messages (newest first; `next` is the cursor).
 * - `GET conversations/{uuid}/unfurls?messages=<uuid,…>`: the link cards of up to 50 messages (2.15: more answers 400
 *   `too_many_messages`; `states` gives each link's state, `none` being terminal).
 * - `DELETE conversations/{uuid}/messages/{messageUuid}/unfurls`: *Remove preview* (author; `chat:write`, writes on;
 *   2.15: with writes off a member gets 403 `feature_disabled`, anybody else the uniform 404). `me.features.unfurlRemove`
 *   says whether it is offered ({@see self::unfurlRemoveOffered()}).
 *
 * Stateless (FrankenPHP worker mode).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientFilesController
{
    /** Links per page by default, and at most. */
    public const int LINKS_PAGE     = 30;
    public const int LINKS_PAGE_MAX = 100;

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatLinks $links The link index (`links.enabled`)
     * @param ChatSharedFilesInterface|null $sharedFiles The shared files; null while attachments are off
     * @param ChatAttachmentPreviews|null $previews Previews and signed download URLs of the listed files
     * @param ChatAttachmentOptions|null $attachmentOptions `files_tab`
     * @param ChatLinkUnfurls|null $unfurls Link cards; null while unfurls are off
     * @param bool|null $linksTab 2.14: whether `GET conversations/{uuid}/links` answers (`links.enabled` and
     *                            `attachments.files_tab`, attachments on or off; the same value as `me.features.links`);
     *                            null: the 2.13 rule
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatConversationRepository $conversations,
        private ChatLinks $links,
        private ?ChatSharedFilesInterface $sharedFiles = null,
        private ?ChatAttachmentPreviews $previews = null,
        private ?ChatAttachmentOptions $attachmentOptions = null,
        private ?ChatLinkUnfurls $unfurls = null,
        private ?bool $linksTab = null,
    ) {
    }

    /**
     * One page of the files shared in the conversation.
     *
     * @return JsonResponse `{files, nextCursor}`
     */
    #[Route('/conversations/{uuid}/files', name: 'files', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function files(string $uuid, Request $request): JsonResponse
    {
        $call   = $this->guard->authenticate($request);
        $shared = $this->sharedFiles;
        if (!$shared instanceof ChatSharedFilesInterface || $this->attachmentOptions?->filesTab !== true) {
            $this->guard->notFound($request, $call);
        }
        $conversation = $this->find($request, $call, $uuid);
        $user         = $call->principal->user;
        $page         = ChatAttachmentController::filesPage($shared, $user, $conversation->getUuid(), $request);
        $tokenId      = $call->principal->tokenId;
        $uuids        = array_map('strval', array_column($page['files'], 'uuid'));
        $previews     = $this->previews?->forViewer($user, $uuids, $tokenId, $call->contextKey) ?? [];
        $signed       = $this->previews?->originals($user, $uuids, $tokenId, $call->contextKey) ?? [];
        $files        = [];
        foreach ($page['files'] as $file) {
            $id = (string) $file['uuid'];
            // A file blocked while the page was read is left out (no URL is signed for it).
            if (isset($signed[$id])) {
                $files[] = $file + self::urls($signed[$id], $previews[$id] ?? null);
            }
        }

        return $this->json(['files' => $files, 'nextCursor' => $page['nextCursor']]);
    }

    /**
     * One page of the links shared in messages of the conversation (deleted messages left out).
     *
     * @return JsonResponse `{links, hasMore, next}`
     */
    #[Route('/conversations/{uuid}/links', name: 'links', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function links(string $uuid, Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        if (!($this->linksTab ?? ($this->links->isEnabled() && $this->attachmentOptions?->filesTab !== false))) {
            $this->guard->notFound($request, $call);
        }
        $conversation = $this->find($request, $call, $uuid);
        $before       = $request->query->getInt('before') ?: null;
        if ($before !== null && $before < 1) {
            throw new ChatApiException('invalid_cursor', Response::HTTP_BAD_REQUEST);
        }
        $limit   = max(1, min(self::LINKS_PAGE_MAX, $request->query->getInt('limit', self::LINKS_PAGE)));
        $rows    = $this->links->shared($conversation, null, null, $before, $limit + 1);
        $hasMore = count($rows) > $limit;
        $rows    = array_slice($rows, 0, $limit);
        $last    = $rows === [] ? null : $rows[count($rows) - 1];

        return $this->json([
            'links'   => array_map(fn (ChatMessageLink $link): array => $this->links->presentShared($link), $rows),
            'hasMore' => $hasMore,
            'next'    => $hasMore && $last instanceof ChatMessageLink ? $last->getId() : null,
        ]);
    }

    /**
     * 2.15: whether *Remove preview* is offered (`me.features.unfurlRemove`): unfurls on and client API writes on. The
     * DELETE route answers from the same two values.
     */
    public static function unfurlRemoveOffered(?ChatLinkUnfurls $unfurls, ChatClientApiGuard $guard): bool
    {
        return $unfurls instanceof ChatLinkUnfurls && $guard->writes();
    }

    /**
     * The link cards of messages of the conversation, and (2.15) the state of each of their links.
     *
     * @return JsonResponse `{unfurls: {messageUuid: [cards]}, states: {messageUuid: [{url, status, reason?}]}}`
     */
    #[Route('/conversations/{uuid}/unfurls', name: 'unfurls', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function unfurls(string $uuid, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request);
        $unfurls = $this->unfurls;
        if (!$unfurls instanceof ChatLinkUnfurls) {
            $this->guard->notFound($request, $call);
        }
        $conversation = $this->find($request, $call, $uuid);
        $messages     = array_values(array_unique(ChatUnfurlsController::uuids((string) $request->query->get('messages', ''))));
        // 2.15: more messages than one call answers is refused (they were silently left out before).
        if (count($messages) > ChatLinkUnfurls::MAX_MESSAGES) {
            throw new ChatApiException('too_many_messages', Response::HTTP_BAD_REQUEST);
        }
        $result = $unfurls->statesOf($conversation, $messages);

        return $this->json(['unfurls' => (object) $result['cards'], 'states' => (object) $result['states']]);
    }

    /**
     * *Remove preview* of a message by its author.
     *
     * @return JsonResponse `{ok: true}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/unfurls', name: 'unfurls_remove', requirements: ['uuid' => ChatClientApiController::UUID, 'messageUuid' => ChatClientApiController::UUID], methods: ['DELETE'])]
    public function removeUnfurls(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        // 2.15: with writes off the caller is still identified (read scope), so a member learns why (403) and anybody
        // else gets the uniform 404.
        $writes  = self::unfurlRemoveOffered($this->unfurls, $this->guard);
        $call    = $writes ? $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION) : $this->guard->authenticate($request);
        $unfurls = $this->unfurls;
        if (!$unfurls instanceof ChatLinkUnfurls) {
            $this->guard->notFound($request, $call);
        }
        $conversation = $this->find($request, $call, $uuid);
        if (!$writes) {
            throw new ChatApiException('feature_disabled', Response::HTTP_FORBIDDEN);
        }
        try {
            // @igor-ignore - a write of the unfurl rows (database), not a change of the service's state.
            $unfurls->remove($call->principal->user, $conversation->getUuid(), $messageUuid);
        } catch (ChatNotFoundException) {
            $this->guard->notFound($request, $call);
        } catch (InvalidArgumentException) {
            throw new ChatApiException('unfurl_forbidden', Response::HTTP_FORBIDDEN);
        }

        return $this->json(['ok' => true]);
    }

    /**
     * The `urls` (and `preview`, `expiresAt`) of one listed file.
     *
     * @param array{url: string, expiresAt: string} $original
     * @param array{mode: string, url: string, width: int|null, height: int|null, expiresAt: string}|null $preview
     *
     * @return array<string, mixed>
     */
    public static function urls(array $original, ?array $preview): array
    {
        if ($preview === null) {
            return ['urls' => ['original' => $original['url']], 'expiresAt' => $original['expiresAt']];
        }

        return [
            'urls'      => ['original' => $original['url'], 'preview' => $preview['url']],
            'preview'   => ['mode' => $preview['mode'], 'width' => $preview['width'], 'height' => $preview['height']],
            'expiresAt' => min($original['expiresAt'], $preview['expiresAt']),
        ];
    }

    /** The conversation the caller may see in the request's context; the uniform 404 otherwise. */
    private function find(Request $request, ChatClientCall $call, string $uuid): ChatConversation
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$this->visibility->isVisible($call, $conversation)) {
            // 2.38 (spec 023): 403 feature_unavailable when only the host's client feature policy leaves it out.
            $this->visibility->refuse($request, $call, $conversation, $uuid);
        }

        return $conversation;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): JsonResponse
    {
        return new JsonResponse($data, Response::HTTP_OK, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
