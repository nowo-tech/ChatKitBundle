<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use JsonException;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_is_list;
use function array_keys;
use function is_array;
use function json_decode;
use function mb_scrub;
use function mb_substr;
use function preg_match;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * 2.28 (client API v1): search people and open a direct conversation, under `<prefix>/chat/v1` like
 * ChatClientApiController (same guard, budgets, audited 404s, `Cache-Control: no-store, private`). In a request with a
 * context the host's ChatContextDirectoryInterface decides who is offered; without that port, and while
 * `client_api.contacts` is off, both routes answer 404.
 * Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientDirectController
{
    /** People per answer by default ({@see ChatClientPeople::CONTACTS_MAX} at most). */
    public const int CONTACTS_DEFAULT = 20;

    /** Longest search text (characters), as the web UI. */
    public const int QUERY_MAX = 80;

    private const int MAX_BODY_BYTES = 4096;

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientPeople $people Whom the caller may find and write to
     * @param ChatClientDirectOpener $opener Opens under an `Idempotency-Key`
     * @param ChatClientApiController $conversations The `conversation` object, and whether writes are offered
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientPeople $people,
        private ChatClientDirectOpener $opener,
        private ChatClientApiController $conversations,
    ) {
    }

    /**
     * The people the caller may write to in the request's context, in the host's order (`?q=` search, at most 80
     * characters; `?limit=` 1–30, 20 by default; no cursor). `email` only on rows whose name another row shares.
     *
     * @param Request $request The request (query `q`, `limit`)
     *
     * @return JsonResponse `{contacts: [{uuid, name, initials, avatarUrl, source, via, email, conversationUuid}], truncated}`
     */
    #[Route('/contacts', name: 'contacts', methods: ['GET'])]
    public function contacts(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, ChatClientApiGuard::BUDGET_CONTACTS);
        if (!$this->people->offered($call->contextKey)) {
            $this->guard->notFound($request, $call);
        }
        $query = mb_substr(trim(mb_scrub((string) $request->query->get('q', ''), 'UTF-8')), 0, self::QUERY_MAX);
        $limit = (string) $request->query->get('limit', (string) self::CONTACTS_DEFAULT);
        if (preg_match('/^[1-9]\d?$/D', $limit) !== 1 || (int) $limit > ChatClientPeople::CONTACTS_MAX) {
            throw new ChatApiException('invalid_limit', Response::HTTP_BAD_REQUEST);
        }

        return $this->json($this->people->search($call, $query === '' ? null : $query, (int) $limit));
    }

    /**
     * Opens the direct conversation with a person: 201 when this request created it, 200 when it existed (also for the
     * loser of a race); a replay of the key answers as the first time. Access is checked before anything is written, on a
     * replay too; every refusal of the person is the same audited 404. No message is sent and nobody is notified.
     *
     * @param Request $request JSON body `{userUuid}`, header `Idempotency-Key`
     *
     * @return JsonResponse `{conversation}` (the object of `GET conversations/{uuid}`)
     */
    #[Route('/direct', name: 'open_direct', methods: ['POST'])]
    public function openDirect(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        if (!$this->conversations->offersWrites()) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }
        if (!$this->people->offered($call->contextKey)) {
            $this->guard->notFound($request, $call);
        }
        $key    = $this->idempotencyKey($request);
        $target = $this->people->writable($call, $this->userUuid($request)) ?? $this->guard->notFound($request, $call);
        $opened = $this->opener->open($call->principal->user, $target[0], $target[1], $call->principal->tokenId, $key);
        $this->guard->written($request, $call, ChatClientApiWriteEvent::OPEN_DIRECT, $opened['uuid'], null, $opened['replayed']);

        return $this->json(['conversation' => $this->conversations->conversationView($request, $call, $opened['uuid'])], $opened['created'] ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /** The required `Idempotency-Key` (400 when missing or malformed). */
    private function idempotencyKey(Request $request): string
    {
        $key = $request->headers->get(ChatIdempotency::HEADER);
        if ($key === null) {
            throw new ChatApiException('idempotency_key_required', Response::HTTP_BAD_REQUEST);
        }
        if (!ChatIdempotency::isValidKey($key)) {
            throw new ChatApiException('idempotency_key_invalid', Response::HTTP_BAD_REQUEST);
        }

        return $key;
    }

    /**
     * The `userUuid` of the body, whatever it is (null when absent); 400 `invalid_json` unless the body is a JSON object
     * of at most 4 KB, 422 `unsupported_field` for any other field, as every write.
     */
    private function userUuid(Request $request): mixed
    {
        $content = $request->getContent();
        try {
            $data = strlen($content) > self::MAX_BODY_BYTES ? null : json_decode($content, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST, $invalid);
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST);
        }
        if ($data !== [] && array_keys($data) !== ['userUuid']) {
            throw new ChatApiException('unsupported_field', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $data['userUuid'] ?? null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
