<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Search\ChatMessageSearchHit;
use Nowo\ChatKitBundle\Search\ChatMessageSearchQuery;
use Nowo\ChatKitBundle\Search\ChatSearchQueryException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_map;
use function filter_var;
use function is_string;
use function preg_match;

use const FILTER_VALIDATE_BOOL;

/**
 * 2.31 (client API v1, CK-CLIENT-SEARCH): message search for native clients, under `<prefix>/chat/v1` like
 * ChatClientApiController (same guard, audited 404s, `Cache-Control: no-store, private`).
 *
 * `GET search/messages` (`chat:read`) runs the web search itself (ChatMessageSearch: the same viewer, permission filter in
 * SQL, retention window, kinds, deleted rows, per-row checks, text the viewer sees, snippets and rounds), narrowed by the
 * client API's rule for every conversation (ChatClientVisibility: ChatVoter::VIEW for the token's person, then the host's
 * context policy). A client therefore never finds a message the same person does not find on the web; it finds less when
 * the request's context leaves conversations out. Answers 404 while `search.enabled` is off. Spends the token's request
 * budget and the person's search budget shared with the web search (`limits.searches_per_minute`). No total, no count;
 * the query text is never logged nor put in an event. Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientSearchController
{
    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatMessageSearch $search The web's message search
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatMessageSearch $search,
    ) {
    }

    /**
     * Whether `GET search/messages` answers (`me.features.search`): search on and the client API on. Every token may call
     * it (`chat:read` is the scope every token holds).
     *
     * @return bool True when offered
     */
    public function offered(): bool
    {
        return $this->search->enabled() && $this->guard->enabled();
    }

    /**
     * One page of the messages the caller finds in the request's context, newest first.
     *
     * @param Request $request Query `q`, `conversation`, `from`, `after`, `before`, `link`, `cursor`, `limit`
     *
     * @return JsonResponse `{messages: [{uuid, threadRootUuid, conversation: {uuid, kind, title}, author: {name, publicId}|null, createdAt, snippet, segments, origin?}], nextCursor}`
     */
    #[Route('/search/messages', name: 'search_messages', methods: ['GET'])]
    public function messages(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, ChatClientApiGuard::BUDGET_SEARCH);
        if (!$this->search->enabled()) {
            $this->guard->notFound($request, $call);
        }
        $limit  = $this->limit($request);
        $cursor = $this->string($request, 'cursor');
        $before = null;
        if ($cursor !== null) {
            $before = ChatClientCursor::readSearch($cursor);
            if ($before === null) {
                throw new ChatApiException('invalid_cursor', Response::HTTP_BAD_REQUEST);
            }
        }
        $day = static fn (?string $value): ?DateTimeImmutable => ChatMessageSearchQuery::day($value);
        try {
            $query = $this->search->query(
                $this->string($request, 'q') ?? '',
                $this->string($request, 'conversation'),
                $this->string($request, 'from'),
                $day($this->string($request, 'after')),
                // As on the web: "before" includes that day.
                $day($this->string($request, 'before'))?->modify('+1 day'),
                filter_var($this->string($request, 'link'), FILTER_VALIDATE_BOOL),
            );
        } catch (ChatSearchQueryException $exception) {
            throw new ChatApiException($exception->errorCode, Response::HTTP_BAD_REQUEST, $exception);
        }
        $run = $this->search->searchWithin(
            $call->principal->user,
            $query,
            fn (ChatConversation $conversation): bool => $this->visibility->isVisible($call, $conversation),
            $before,
            $limit,
        );

        return new JsonResponse([
            'messages'   => array_map(static fn (ChatMessageSearchHit $hit): array => $hit->toArray() + ['segments' => $hit->segments], $run->page->hits),
            'nextCursor' => $run->nextId === null ? null : ChatClientCursor::search($run->nextId),
        ], Response::HTTP_OK, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** `limit` 1–{@see ChatMessageSearch::MAX_PAGE_SIZE}; null: `search.page_size`. Anything else 400 `invalid_limit`. */
    private function limit(Request $request): ?int
    {
        if (!$request->query->has('limit')) {
            return null;
        }
        $value = $this->string($request, 'limit');
        if ($value === null || preg_match('/^[1-9]\d?$/D', $value) !== 1 || (int) $value > ChatMessageSearch::MAX_PAGE_SIZE) {
            throw new ChatApiException('invalid_limit', Response::HTTP_BAD_REQUEST);
        }

        return (int) $value;
    }

    /** A query parameter that is a string (an array such as `q[]=` counts as absent). */
    private function string(Request $request, string $key): ?string
    {
        $value = $request->query->all()[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
