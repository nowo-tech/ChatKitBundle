<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Controller;

use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Card\ChatCardActionRefused;
use Nowo\ChatKitBundle\Card\ChatCardActions;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatCardActionOption;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatCurrentUserPort;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

use function array_keys;
use function array_map;
use function assert;
use function is_array;
use function is_string;
use function json_decode;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * 2.16 (Beacon spec 275): the dock's card action routes (session). 404 while no ChatCardActionHandlerInterface exists.
 *
 * - `GET …/messages/{messageUuid}/cards/{type}/{id}/actions/{action}/options`: the options of a `select` action for the
 *   caller (`{options: [{value, label}]}`).
 * - `POST …/messages/{messageUuid}/cards/{type}/{id}/actions/{action}`: runs a `post` action (body `{}`) or a `select`
 *   action (`{value}`), with the CSRF header and a required `Idempotency-Key` (400 `idempotency_key_required` /
 *   `idempotency_key_invalid`; the same key again answers `replayed: true` without a second run).
 *
 * A conversation the caller may not read, a message of another conversation, a card the message does not hold or a type
 * without a handler: 404 `not_found` (never an existence oracle). The card not offering the action to the caller, or the
 * handler refusing it: 403 `card_action_forbidden`. A value that is not offered: 422 `card_action_invalid_value`. The
 * handler failing: 422 `card_action_failed`.
 */
#[Route('/api', name: 'nowo_chat_api_')]
final class ChatCardActionsController extends AbstractController
{
    /** The card route's path requirements. */
    private const array REQUIREMENTS = [
        'uuid'        => ChatApiController::UUID,
        'messageUuid' => ChatApiController::UUID,
        'type'        => '[a-z][a-z0-9_-]{0,31}',
        'id'          => '[A-Za-z0-9_-]{1,64}',
        'action'      => '[a-z][a-z0-9_-]{0,31}',
    ];

    /** Largest JSON body (bytes). */
    private const int MAX_BODY_BYTES = 1_024;

    /**
     * @param ChatAccess $access Reachability of the signed-in person
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatMessageRepository $messages Messages by uuid
     * @param RateLimiterFactoryInterface $readLimiter The person's read budget
     * @param RateLimiterFactoryInterface $actionLimiter The person's action budget
     * @param ChatCardActions|null $actions The card actions; null offers none
     * @param ChatCurrentUserPort|null $currentUser Who the signed-in user is in the chat
     */
    public function __construct(
        private readonly ChatAccess $access,
        private readonly ChatConversationRepository $conversations,
        private readonly ChatMessageRepository $messages,
        #[Autowire(service: 'limiter.nowo_chat_read')]
        private readonly RateLimiterFactoryInterface $readLimiter,
        #[Autowire(service: 'limiter.nowo_chat_action')]
        private readonly RateLimiterFactoryInterface $actionLimiter,
        private readonly ?ChatCardActions $actions = null,
        private readonly ?ChatCurrentUserPort $currentUser = null,
    ) {
    }

    /**
     * The options of a `select` action for the caller.
     *
     * @return JsonResponse `{options: [{value, label}]}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}/actions/{action}/options', name: 'card_action_options', requirements: self::REQUIREMENTS, methods: ['GET'])]
    public function options(string $uuid, string $messageUuid, string $type, string $id, string $action): JsonResponse
    {
        $actions = $this->on();
        $user    = $this->user();
        $this->deny(!$this->readLimiter->create('nowo_chat_read_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        $message = $this->message($uuid, $messageUuid);
        try {
            $options = $actions->options($user, $message, $type, $id, $action);
        } catch (ChatCardActionRefused $refused) {
            throw $this->refusal($refused);
        }

        return $this->json(['options' => array_map(static fn (ChatCardActionOption $option): array => $option->toArray(), $options)]);
    }

    /**
     * Runs a `post` or `select` action for the caller.
     *
     * @return JsonResponse `{ok: true, notice, replayed}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}/actions/{action}', name: 'card_action', requirements: self::REQUIREMENTS, methods: ['POST'])]
    public function run(string $uuid, string $messageUuid, string $type, string $id, string $action, Request $request): JsonResponse
    {
        $actions = $this->on();
        $user    = $this->user();
        $this->deny(!$this->isCsrfTokenValid(ChatApiController::CSRF_ID, (string) $request->headers->get('X-CSRF-TOKEN', '')), 'invalid_csrf', Response::HTTP_FORBIDDEN);
        $this->deny(!$this->actionLimiter->create('nowo_chat_action_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        $key = $request->headers->get(ChatIdempotency::HEADER);
        $this->deny($key === null, 'idempotency_key_required', Response::HTTP_BAD_REQUEST);
        $this->deny(!ChatIdempotency::isValidKey($key) || ChatIdempotency::isClientKey((string) $key), 'idempotency_key_invalid', Response::HTTP_BAD_REQUEST);
        $value   = $this->value($request);
        $message = $this->message($uuid, $messageUuid);
        try {
            $result = $actions->run($user, $message, $type, $id, $action, $value, (string) $key);
        } catch (ChatCardActionRefused $refused) {
            throw $this->refusal($refused);
        } catch (InvalidArgumentException $mismatch) {
            // `idempotency_mismatch`: the key was used for another request.
            throw new ChatApiException($mismatch->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $mismatch);
        }

        return $this->json(['ok' => true, 'notice' => $result['notice'], 'replayed' => $result['replayed']]);
    }

    /**
     * Never cached.
     *
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $context
     */
    protected function json(mixed $data, int $status = 200, array $headers = [], array $context = []): JsonResponse
    {
        $response = new JsonResponse($data, $status, $headers);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * The HTTP answer of a refusal.
     */
    private function refusal(ChatCardActionRefused $refused): ChatApiException
    {
        return new ChatApiException($refused->error, match ($refused->error) {
            ChatCardActions::FORBIDDEN     => Response::HTTP_FORBIDDEN,
            ChatCardActions::INVALID_VALUE => Response::HTTP_UNPROCESSABLE_ENTITY,
            ChatCardActions::FAILED        => Response::HTTP_UNPROCESSABLE_ENTITY,
            default                        => Response::HTTP_NOT_FOUND,
        }, $refused);
    }

    /**
     * The `value` of the JSON body: absent or null for a `post`, a string for a `select` (400 `invalid_body` otherwise).
     */
    private function value(Request $request): ?string
    {
        $content = $request->getContent();
        if ($content === '') {
            return null;
        }
        $this->deny(strlen($content) > self::MAX_BODY_BYTES, 'invalid_body', Response::HTTP_BAD_REQUEST);
        try {
            $body = json_decode($content, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = false;
        }
        $this->deny(!is_array($body) || array_keys($body) !== [] && array_keys($body) !== ['value'], 'invalid_body', Response::HTTP_BAD_REQUEST);
        assert(is_array($body));
        $value = $body['value'] ?? null;
        $this->deny($value !== null && !is_string($value), 'invalid_body', Response::HTTP_BAD_REQUEST);

        return is_string($value) ? $value : null;
    }

    /**
     * The message of a conversation the caller may read (byte for byte; unknown, foreign and forbidden are one 404).
     */
    private function message(string $uuid, string $messageUuid): ChatMessage
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        $this->deny(!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$this->isGranted(ChatVoter::VIEW, $conversation), 'not_found', Response::HTTP_NOT_FOUND);
        assert($conversation instanceof ChatConversation);
        $message = $this->messages->findOneInConversation($conversation, $messageUuid);
        $this->deny(!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid, 'not_found', Response::HTTP_NOT_FOUND);
        assert($message instanceof ChatMessage);

        return $message;
    }

    private function on(): ChatCardActions
    {
        $actions = $this->actions;
        $this->deny($actions?->isEnabled() !== true, 'not_found', Response::HTTP_NOT_FOUND);
        assert($actions instanceof ChatCardActions);

        return $actions;
    }

    private function user(): ChatUserInterface
    {
        $user = $this->getUser();
        $user = $this->currentUser instanceof ChatCurrentUserPort ? $this->currentUser->resolve($user) : $user;
        $this->deny(!$user instanceof ChatUserInterface || !$this->access->isReachable($user), 'unauthorized', Response::HTTP_UNAUTHORIZED);
        assert($user instanceof ChatUserInterface);

        return $user;
    }

    private function deny(bool $condition, string $error, int $status): void
    {
        if ($condition) {
            throw new ChatApiException($error, $status);
        }
    }
}
