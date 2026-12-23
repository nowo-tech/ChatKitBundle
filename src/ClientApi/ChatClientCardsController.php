<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Card\ChatCardActionRefused;
use Nowo\ChatKitBundle\Card\ChatCardActions;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatCardActionOption;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use function array_is_list;
use function array_keys;
use function array_map;
use function hash;
use function is_array;
use function is_string;
use function json_decode;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * 2.30 (client API v1, CK-CLIENT-CARD-ACTIONS): one card's current state and the `post` / `select` actions of typed
 * cards, under `<prefix>/chat/v1` like ChatClientApiController (same guard, budgets, audited 404s,
 * `Cache-Control: no-store, private`).
 *
 * - `GET conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}` (`chat:read`, `me.features.cards`): `{card}`,
 *   the card's `reference` token as the message body holds it for the reader, rendered now.
 * - `GET …/actions/{action}/options` (`chat:read`): `{options, truncated}` of a `select` action.
 * - `POST …/actions/{action}` (`chat:write`, `Idempotency-Key`): runs the action; `{ok, notice, replayed, card}`.
 *
 * One authorisation path with the dock: the conversation through ChatClientVisibility (ChatVoter::VIEW for the token's
 * person, then the host's context policy), the message matched byte for byte in it, then ChatCardActions (the same
 * service as the dock's route: the card must offer the action to this reader now and the host's handler must allow it),
 * with the request's context and `api: true` in ChatCardScope. The action routes answer 404 while
 * `client_api.card_actions` is off or no handler exists, and for a token or server that may not write (as the actions are
 * then not listed). Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientCardsController
{
    /** The card route's path requirements (the dock's). */
    public const array REQUIREMENTS = [
        'uuid'        => ChatClientApiController::UUID,
        'messageUuid' => ChatClientApiController::UUID,
        'type'        => '[a-z][a-z0-9_-]{0,31}',
        'id'          => '[A-Za-z0-9_-]{1,64}',
        'action'      => '[a-z][a-z0-9_-]{0,31}',
    ];

    /** Largest JSON body of a run (bytes). */
    private const int MAX_BODY_BYTES = 1_024;

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatMessageRepository $messages Messages by uuid
     * @param ChatClientCards $cards The offer, the card token and the actions service
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatClientCards $cards,
    ) {
    }

    /**
     * One card of the message as the reader sees it now (after a `message_updated` hint, or before acting on it).
     *
     * @return JsonResponse `{card}`: the `reference` token (a card the reader may not see answers 404, like one the message does not hold)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}', name: 'card', requirements: self::REQUIREMENTS, methods: ['GET'])]
    public function card(string $uuid, string $messageUuid, string $type, string $id, Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        if (!$this->cards->cardsEnabled()) {
            $this->guard->notFound($request, $call);
        }
        $token = $this->cards->token($call, $this->message($request, $call, $uuid, $messageUuid), $type, $id) ?? $this->guard->notFound($request, $call);

        return $this->json(['card' => $token]);
    }

    /**
     * The options of a `select` action for the caller, after the checks of a run.
     *
     * @return JsonResponse `{options: [{value, label}], truncated}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}/actions/{action}/options', name: 'card_action_options', requirements: self::REQUIREMENTS, methods: ['GET'])]
    public function options(string $uuid, string $messageUuid, string $type, string $id, string $action, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request);
        $actions = $this->cards->offered($call) ? $this->cards->actions() : null;
        if (!$actions instanceof ChatCardActions) {
            // Not listed for this token or server: as an action that does not exist.
            $this->guard->notFound($request, $call);
        }
        $message = $this->message($request, $call, $uuid, $messageUuid);
        try {
            $page = $actions->selectOptions($call->principal->user, $message, $type, $id, $action, $call->contextKey, true);
        } catch (ChatCardActionRefused $refused) {
            throw $this->refusal($request, $call, $message, $type, $id, $refused->error, $refused);
        }

        return $this->json([
            'options'   => array_map(static fn (ChatCardActionOption $option): array => $option->toArray(), $page['options']),
            'truncated' => $page['truncated'],
        ]);
    }

    /**
     * Runs a `post` action (empty body or `{}`) or a `select` action (`{value}`) for the caller, once per
     * `Idempotency-Key`.
     *
     * @return JsonResponse `{ok: true, notice, replayed, card}` (`card`: the card now, on a replay too; null when the message no longer shows it to the caller)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}/actions/{action}', name: 'card_action', requirements: self::REQUIREMENTS, methods: ['POST'])]
    public function run(string $uuid, string $messageUuid, string $type, string $id, string $action, Request $request): JsonResponse
    {
        // Authentication first: an anonymous caller gets 401 whatever the switch says. The guard answers 404 while
        // `client_api.writes` is off and 403 `insufficient_scope` without `chat:write`.
        $call    = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $actions = $this->cards->actions();
        if (!$actions instanceof ChatCardActions || !$this->cards->offered($call)) {
            $this->guard->notFound($request, $call);
        }
        $key     = $this->idempotencyKey($request);
        $value   = $this->value($request);
        $message = $this->message($request, $call, $uuid, $messageUuid);
        try {
            $result = $actions->run($call->principal->user, $message, $type, $id, $action, $value, self::scopedKey($call, $message, $key), $call->contextKey, true);
        } catch (ChatCardActionRefused $refused) {
            throw $this->refusal($request, $call, $message, $type, $id, $refused->error, $refused);
        } catch (InvalidArgumentException $mismatch) {
            // `idempotency_mismatch`: the key was used for another request.
            throw $this->refusal($request, $call, $message, $type, $id, $mismatch->getMessage(), $mismatch);
        }
        $this->guard->written($request, $call, ChatClientApiWriteEvent::CARD_ACTION, $message->getConversation()->getUuid(), $message->getUuid(), $result['replayed']);

        return $this->json(['ok' => true, 'notice' => $result['notice'], 'replayed' => $result['replayed'], 'card' => $this->cards->token($call, $message, $type, $id)]);
    }

    /**
     * The stored key: the client's key scoped to the token and the conversation, with the client prefix the dock refuses
     * (a key of the dock, of another device or of another conversation is another key).
     */
    private static function scopedKey(ChatClientCall $call, ChatMessage $message, string $key): string
    {
        return ChatIdempotency::CLIENT_PREFIX . hash('sha256', $call->principal->tokenId . "\n" . $message->getConversation()->getUuid() . "\n" . $key);
    }

    /**
     * The refusal's answer: 404 audited (no card), 403 `card_action_forbidden`, 422 `card_action_invalid_value`,
     * `card_action_failed` or `idempotency_mismatch`, each with the card as it is now.
     */
    private function refusal(Request $request, ChatClientCall $call, ChatMessage $message, string $type, string $id, string $error, Throwable $previous): ChatApiException
    {
        $status = match ($error) {
            ChatCardActions::FORBIDDEN                                                      => Response::HTTP_FORBIDDEN,
            ChatCardActions::INVALID_VALUE, ChatCardActions::FAILED, 'idempotency_mismatch' => Response::HTTP_UNPROCESSABLE_ENTITY,
            default                                                                         => null,
        };
        if ($status === null) {
            $this->guard->notFound($request, $call);
        }

        return new ChatApiException($error, $status, $previous, '', ['card' => $this->cards->token($call, $message, $type, $id)]);
    }

    /** The message of exactly this uuid in a conversation the caller may see in the request's context; else 404 (audited). */
    private function message(Request $request, ChatClientCall $call, string $uuid, string $messageUuid): ChatMessage
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$this->visibility->isVisible($call, $conversation)) {
            // 2.38 (spec 023): 403 feature_unavailable when only the host's client feature policy leaves it out.
            $this->visibility->refuse($request, $call, $conversation, $uuid);
        }
        $message = $this->messages->findOneInConversation($conversation, $messageUuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid) {
            $this->guard->notFound($request, $call);
        }

        return $message;
    }

    /** The required `Idempotency-Key` (400 when missing or malformed), as every client write. */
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
     * The `value` of the body: none for an empty body or `{}` (a `post`), a string for a `select`. 400 `invalid_json`
     * unless the body is a JSON object of at most 1 KB; 422 `unsupported_field` for any other field; 422
     * `card_action_invalid_value` for a value that is not a string.
     */
    private function value(Request $request): ?string
    {
        $content = $request->getContent();
        if ($content === '') {
            return null;
        }
        try {
            $data = strlen($content) > self::MAX_BODY_BYTES ? null : json_decode($content, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST, $invalid);
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST);
        }
        if ($data !== [] && array_keys($data) !== ['value']) {
            throw new ChatApiException('unsupported_field', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $value = $data['value'] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new ChatApiException(ChatCardActions::INVALID_VALUE, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
