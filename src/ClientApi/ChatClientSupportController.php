<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Closure;
use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Contract\ChatClientContextPolicyInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatSupportScope;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Support\ChatSupportPolicy;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Nowo\ChatKitBundle\Support\ChatSupportTopics;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_filter;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function hash;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function preg_match;
use function strlen;
use function usort;

use const JSON_THROW_ON_ERROR;

/**
 * 2.36 (client API v1, own support tickets, spec 021): the requester's side of support as the web dock offers it, under
 * `<prefix>/chat/v1` like ChatClientApiController (same guard, budgets, audited 404s, `Cache-Control: no-store,
 * private`), behind `client_api.support` (off by default: 404):
 *
 * - `GET support/topics`, `GET support/tickets` (`chat:read`): the topics and the person's own tickets shown in the
 *   request's context;
 * - `POST support`, `POST support/{uuid}/topic`, `POST support/{uuid}/resume`, `POST support/{uuid}/status` (`chat:write`,
 *   `Idempotency-Key`): open support, choose the draft's topic, continue a ticket, reopen a ticket — ChatSupportTickets'
 *   rules, lines, events and realtime updates.
 *
 * Only the token's person's own support conversations: being a support agent grants nothing here (the agents' inbox is
 * 2.37). Keyed writes claim the key as the unit's first statement; ChatSupportTickets then locks the ticket's row and
 * reads it again under the lock. Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientSupportController
{
    /** Largest JSON body of a support write (bytes): a context of 500 + 120 characters fully `\uXXXX`-escaped fits. */
    public const int MAX_BODY_BYTES = 4096;

    /** Tickets of `GET support/tickets` and of an intake (the dock's list). */
    public const int TICKETS_MAX = ChatSupportTickets::TICKETS_LIMIT;

    /**
     * 2.36 (audit ZOY-I4): the person's newest tickets read before the request's context filters them (then capped at
     * TICKETS_MAX), so a context that shows only some of them still lists up to 10 of its own.
     */
    public const int TICKETS_SCAN = 50;

    /** Longest page path and label of `context` the ticket keeps (ChatConversation::setSupportContext()). */
    public const int CONTEXT_URL_MAX_LENGTH = 500;

    public const int CONTEXT_LABEL_MAX_LENGTH = 120;

    /** Longest topic key (`support.topics[].key`). */
    public const int TOPIC_KEY_MAX_LENGTH = 64;

    /** What a key of `POST support` keeps next to the conversation's uuid. */
    private const string CREATED = 'created';

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatConversationRepository $conversations Conversations by uuid, the person's tickets
     * @param ChatMessageRepository $messages The lines a topic choice posted
     * @param ChatSupportTickets $tickets The dock's ticket rules (open, topic, resume, status)
     * @param ChatSupportTopics $topics The topics
     * @param ChatSupportPolicy $policy Read-only and resume rules
     * @param ChatPresenter $presenter Ticket blocks
     * @param ChatAccess $access The host's context rule of a support conversation not created yet
     * @param ChatClientApiController $api The `conversation` object, message rows, and whether writes are offered
     * @param ChatIdempotency|null $idempotency The writes' `Idempotency-Key`; null: no write route
     * @param bool $enabled `client_api.support`
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatSupportTickets $tickets,
        private ChatSupportTopics $topics,
        private ChatSupportPolicy $policy,
        private ChatPresenter $presenter,
        private ChatAccess $access,
        private ChatClientApiController $api,
        private ?ChatIdempotency $idempotency = null,
        private bool $enabled = false,
    ) {
    }

    /**
     * The topics a ticket may open with, in order, and the idle days after which opening support asks "continue or
     * new?".
     *
     * @return JsonResponse `{topics: list<{key, label, icon, emoji}>, resumeAfterDays}`
     */
    #[Route('/support/topics', name: 'support_topics', methods: ['GET'])]
    public function topics(Request $request): JsonResponse
    {
        $this->reader($request);

        return $this->json(['topics' => $this->topics->options(), 'resumeAfterDays' => $this->policy->resumeAfterDays()]);
    }

    /**
     * The person's own tickets shown in the request's context, newest activity first (at most 10, the dock's list).
     *
     * @return JsonResponse `{tickets}`
     */
    #[Route('/support/tickets', name: 'support_tickets', methods: ['GET'])]
    public function ownTickets(Request $request): JsonResponse
    {
        $call = $this->reader($request);

        return $this->json(['tickets' => $this->rows($call, array_slice($this->shown($call, $this->conversations->findTickets($call->principal->user, self::TICKETS_SCAN)), 0, self::TICKETS_MAX))]);
    }

    /**
     * Opens support, as the dock's Support button: the latest ticket while it is active and recent, otherwise the
     * intake draft (created on first use). The conversation it opens must be shown in the request's context (checked
     * before anything is written).
     *
     * @return JsonResponse `{conversation, intake, replayed}`: 201 when this request created the draft, 200 otherwise
     */
    #[Route('/support', name: 'support_open', methods: ['POST'])]
    public function open(Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $data                       = $this->body($request, ['context']);
        $context                    = self::context($data['context'] ?? null);
        $user                       = $call->principal->user;
        $target                     = $this->tickets->peek($user) ?? ChatConversation::support($user);
        if (!$this->opensHere($call, $target)) {
            $this->guard->notFound($request, $call);
        }
        // 2.36 (audit ZOY-I2): checked again on the conversation openKeyed() writes on (it may differ from the one above
        // when the person's tickets changed meanwhile), before anything is written.
        $shown = function (ChatConversation $conversation) use ($request, $call): void {
            if (!$this->opensHere($call, $conversation)) {
                $this->guard->notFound($request, $call);
            }
        };
        $tickets             = $this->tickets;
        [$values, $replayed] = $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            self::scopedKey($call, 'open', '', $key),
            ChatIdempotency::hash(['client:support:open', $data]),
            static function (Closure $claim, Closure $complete) use ($tickets, $user, $context, $shown): array {
                // @igor-ignore - a database write through a stateless service, not worker state.
                [$conversation, $created] = $tickets->openKeyed($user, $context, $claim, $complete, $shown);

                return [$conversation->getUuid(), $created ? self::CREATED : 'existing'];
            },
        ));
        $uuid = (string) ($values[0] ?? '');
        $view = $this->api->conversationView($request, $call, $uuid);
        $this->guard->written($request, $call, ChatClientApiWriteEvent::SUPPORT_OPEN, $uuid, null, $replayed);
        $opened = $this->conversations->findOneByUuid($uuid);
        $intake = $opened instanceof ChatConversation && $opened->isSupportDraft() && self::owns($opened, $user) ? $this->intake($call) : null;

        return $this->json(['conversation' => $view, 'intake' => $intake, 'replayed' => $replayed], !$replayed && ($values[1] ?? '') === self::CREATED ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Chooses the topic of the person's draft: it becomes a ticket (number, default assignee, "ticket opened" line, the
     * topic's automatic reply), as on the web. A ticket (its topic is the agents'), another person's or an unknown
     * draft is the audited 404; an unknown topic 422 `topic`.
     *
     * @return JsonResponse `{conversation, messages, replayed}` (`messages`: the lines posted)
     */
    #[Route('/support/{uuid}/topic', name: 'support_topic', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function topic(string $uuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $draft                      = $this->own($request, $call, $uuid);
        $data                       = $this->body($request, ['topic']);
        $topic                      = $data['topic'] ?? null;
        if (!is_string($topic) || $topic === '' || strlen($topic) > self::TOPIC_KEY_MAX_LENGTH) {
            throw new ChatApiException('topic', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $user   = $call->principal->user;
        $scoped = self::scopedKey($call, 'topic', $uuid, $key);
        $hash   = ChatIdempotency::hash(['client:support:topic', $uuid, $data]);
        // A retry after the first request committed replays (the draft is a ticket now); anything else needs the draft.
        if (!$draft->isSupportDraft() && !$this->writing(static fn (): bool => $idempotency->hasRun($user, $scoped, $hash))) {
            $this->guard->notFound($request, $call);
        }
        $tickets             = $this->tickets;
        $guard               = $this->guard;
        [$values, $replayed] = $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            $scoped,
            $hash,
            static function (Closure $claim, Closure $complete) use ($tickets, $guard, $request, $call, $user, $draft, $topic): array {
                $scope = new ChatSupportScope(true, $call->contextKey);
                // 2.36 (audit ZOY-I3): only a draft's topic here, even when the key was purged between hasRun() and
                // this run: a ticket's topic is the agents' (ChatSupportTickets' other branch).
                if (!$draft->isSupportDraft()) {
                    $guard->notFound($request, $call);
                }

                // @igor-ignore - a database write through a stateless service, not worker state.
                return array_map(static fn (ChatMessage $line): string => $line->getUuid(), $tickets->chooseTopic($user, $draft, $topic, $claim, $complete, $scope));
            },
        ));
        $view = $this->api->conversationView($request, $call, $uuid);
        $this->guard->written($request, $call, ChatClientApiWriteEvent::SUPPORT_TOPIC, $uuid, null, $replayed);

        return $this->json(['conversation' => $view, 'messages' => $this->api->presentMessagesFor($call, $this->lines($draft, $values)), 'replayed' => $replayed]);
    }

    /**
     * Continues the person's earlier ticket: the messages of the person's draft (`draftUuid`, optional; any other value
     * is ignored, as the dock ignores it) move into it and it is open again. 422 `read_only` when the ticket is
     * read-only (checked again under the ticket's row lock), 422 `invalid_draft` when `draftUuid` is not a uuid.
     *
     * @return JsonResponse `{conversation, replayed}`
     */
    #[Route('/support/{uuid}/resume', name: 'support_resume', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function resume(string $uuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $ticket                     = $this->ownTicket($request, $call, $uuid);
        $data                       = $this->body($request, ['draftUuid']);
        $draftUuid                  = $data['draftUuid'] ?? null;
        if ($draftUuid !== null && (!is_string($draftUuid) || preg_match('/^' . ChatClientApiController::UUID . '$/D', $draftUuid) !== 1)) {
            throw new ChatApiException('invalid_draft', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $user         = $call->principal->user;
        $draft        = is_string($draftUuid) ? $this->conversations->findOneByUuid($draftUuid) : null;
        $draft        = $draft instanceof ChatConversation && $draft->getUuid() === $draftUuid && $draft->isSupportDraft() && self::owns($draft, $user) && $this->visibility->isVisible($call, $draft) ? $draft : null;
        $tickets      = $this->tickets;
        $scope        = new ChatSupportScope(true, $call->contextKey);
        [, $replayed] = $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            self::scopedKey($call, 'resume', $uuid, $key),
            ChatIdempotency::hash(['client:support:resume', $uuid, $data]),
            static function (Closure $claim, Closure $complete) use ($tickets, $user, $ticket, $draft, $scope): array {
                $recorded = [];
                // @igor-ignore - a database write through a stateless service, not worker state.
                $tickets->resume($user, $ticket, $draft, $claim, static function (array $values) use ($complete, &$recorded): void {
                    $recorded = $values;
                    $complete($values);
                }, $scope);

                return $recorded;
            },
        ));
        $view = $this->api->conversationView($request, $call, $uuid);
        $this->guard->written($request, $call, ChatClientApiWriteEvent::SUPPORT_RESUME, $uuid, null, $replayed);

        return $this->json(['conversation' => $view, 'replayed' => $replayed]);
    }

    /**
     * Reopens the person's ticket (`{status: "open"}`, the only status a requester may set: anything else 422 `status`)
     * from waiting or resolved; 422 `read_only` when the ticket is read-only (checked again under the ticket's row
     * lock). Already open: nothing written, `changed` false.
     *
     * @return JsonResponse `{conversation, changed, replayed}`
     */
    #[Route('/support/{uuid}/status', name: 'support_status', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function status(string $uuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $ticket                     = $this->ownTicket($request, $call, $uuid);
        $data                       = $this->body($request, ['status']);
        if (($data['status'] ?? null) !== SupportStatus::Open->value) {
            throw new ChatApiException('status', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $user                = $call->principal->user;
        $tickets             = $this->tickets;
        $scope               = new ChatSupportScope(true, $call->contextKey);
        [$values, $replayed] = $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            self::scopedKey($call, 'status', $uuid, $key),
            ChatIdempotency::hash(['client:support:status', $uuid, $data]),
            static function (Closure $claim, Closure $complete) use ($tickets, $user, $ticket, $scope): array {
                $recorded = [];
                // A requester only reopens (never as an agent here: the agents' inbox has routes of its own, 2.37).
                // @igor-ignore - a database write through a stateless service, not worker state.
                $tickets->changeStatus($user, $ticket, SupportStatus::Open, false, $claim, static function (array $values) use ($complete, &$recorded): void {
                    $recorded = $values;
                    $complete($values);
                }, $scope);

                return $recorded;
            },
        ));
        $view = $this->api->conversationView($request, $call, $uuid);
        $this->guard->written($request, $call, ChatClientApiWriteEvent::SUPPORT_STATUS, $uuid, null, $replayed);

        return $this->json(['conversation' => $view, 'changed' => $values !== [], 'replayed' => $replayed]);
    }

    /**
     * The intake of the person's draft, as the dock's panel: the topic question, or "continue or new?" when the latest
     * ticket can be continued (and is shown in the request's context); the person's earlier tickets shown here.
     *
     * @return array{prompt: string, topics: list<array{key: string, label: string, icon: string|null, emoji: string}>, resume: array<string, mixed>|null, tickets: list<array<string, mixed>>, resumeAfterDays: int}
     */
    private function intake(ChatClientCall $call): array
    {
        $tickets = $this->conversations->findTickets($call->principal->user, self::TICKETS_SCAN);
        $latest  = $tickets[0] ?? null;
        $shown   = array_slice($this->shown($call, $tickets), 0, self::TICKETS_MAX);
        $resume  = $latest instanceof ChatConversation && ($shown[0] ?? null) === $latest && !$this->policy->isReadOnly($latest) ? $this->row($call, $latest) : null;

        return [
            'prompt'          => $resume === null ? 'topic' : 'resume',
            'topics'          => $this->topics->options(),
            'resume'          => $resume,
            'tickets'         => $this->rows($call, $shown),
            'resumeAfterDays' => $this->policy->resumeAfterDays(),
        ];
    }

    /**
     * @param list<ChatConversation> $tickets
     *
     * @return list<ChatConversation> The tickets the request's context shows
     */
    private function shown(ChatClientCall $call, array $tickets): array
    {
        return array_values(array_filter($tickets, fn (ChatConversation $ticket): bool => $this->visibility->isVisible($call, $ticket)));
    }

    /**
     * @param list<ChatConversation> $tickets
     *
     * @return list<array<string, mixed>>
     */
    private function rows(ChatClientCall $call, array $tickets): array
    {
        return array_values(array_filter(array_map(fn (ChatConversation $ticket): ?array => $this->row($call, $ticket), $tickets)));
    }

    /**
     * The dock's ticket block and whether the caller may reopen it through this API now.
     *
     * @return array<string, mixed>|null
     */
    private function row(ChatClientCall $call, ChatConversation $ticket): ?array
    {
        $row = $this->presenter->ticket($ticket);
        if ($row === null) {
            return null;
        }
        $status = $ticket->getSupportStatus() ?? SupportStatus::Open;

        return $row + ['canReopen' => $this->api->offersMessageWrites($call) && $status !== SupportStatus::Open && !$this->policy->isReadOnly($ticket)];
    }

    /** The conversation `POST support` would open is shown in the request's context (a new draft: as unsaved). */
    private function opensHere(ChatClientCall $call, ChatConversation $conversation): bool
    {
        return $conversation->getId() === null ? $this->newSupportShown($call) : $this->visibility->isVisible($call, $conversation);
    }

    /**
     * Whether the request's context shows a support conversation of the person that does not exist yet (the host's
     * context policy, asked about a new, unsaved support conversation; nothing is written).
     */
    private function newSupportShown(ChatClientCall $call): bool
    {
        $policy = $this->guard->contexts();
        if (!$policy instanceof ChatClientContextPolicyInterface || $call->contextKey === null) {
            return true;
        }

        return ChatClientVisibility::inContext($policy, $this->access, null, $call->principal, $call->contextKey, ChatConversation::support($call->principal->user));
    }

    /**
     * The lines of the recorded uuids that still exist, in the order posted.
     *
     * @param list<string> $uuids
     *
     * @return list<ChatMessage>
     */
    private function lines(ChatConversation $conversation, array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }
        /** @var list<ChatMessage> $found */
        $found = $this->messages->findBy(['uuid' => $uuids, 'conversation' => $conversation]);
        $found = array_values(array_filter($found, static fn (ChatMessage $message): bool => in_array($message->getUuid(), $uuids, true)));
        usort($found, static fn (ChatMessage $a, ChatMessage $b): int => $a->getId() <=> $b->getId());

        return $found;
    }

    /** The checks of every read: the API's (`chat:read`, read budget), then `client_api.support` (404 otherwise). */
    private function reader(Request $request): ChatClientCall
    {
        $call = $this->guard->authenticate($request);
        if (!$this->enabled) {
            $this->guard->notFound($request, $call);
        }

        return $call;
    }

    /**
     * The checks of every write: `chat:write`, `client_api.writes` (404 otherwise), the action and write budgets,
     * `client_api.support`, ChatKit's idempotency service, and the required `Idempotency-Key`.
     *
     * @return array{ChatClientCall, ChatIdempotency, string}
     */
    private function writer(Request $request): array
    {
        $call        = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $idempotency = $this->idempotency;
        if (!$this->enabled || !$idempotency instanceof ChatIdempotency || !$this->api->offersMessageWrites($call)) {
            $this->guard->notFound($request, $call);
        }
        $key = $request->headers->get(ChatIdempotency::HEADER);
        if ($key === null) {
            throw new ChatApiException('idempotency_key_required', Response::HTTP_BAD_REQUEST);
        }
        if (!ChatIdempotency::isValidKey($key)) {
            throw new ChatApiException('idempotency_key_invalid', Response::HTTP_BAD_REQUEST);
        }

        return [$call, $idempotency, $key];
    }

    /**
     * The body of a write: empty, or a JSON object of at most {@see self::MAX_BODY_BYTES} (400 `invalid_json`) with only
     * the given fields (422 `unsupported_field`).
     *
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    private function body(Request $request, array $fields): array
    {
        $content = $request->getContent();
        if ($content === '') {
            return [];
        }
        try {
            $data = strlen($content) > self::MAX_BODY_BYTES ? null : json_decode($content, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST, $invalid);
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST);
        }
        foreach (array_keys($data) as $field) {
            if (!in_array($field, $fields, true)) {
                throw new ChatApiException('unsupported_field', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        /** @var array<string, mixed> $object */
        $object = $data;

        return $object;
    }

    /**
     * `context` of `POST support`: null, or an object with an optional `url` and `label`, each a string or null (422
     * `invalid_page_context` otherwise). The ticket keeps a root-relative path and a short label only (the dock's rule).
     *
     * @return array{url?: string|null, label?: string|null}|null
     */
    private static function context(mixed $context): ?array
    {
        if ($context === null) {
            return null;
        }
        if (!is_array($context) || ($context !== [] && array_is_list($context))) {
            throw new ChatApiException('invalid_page_context', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        foreach ($context as $field => $value) {
            if (!in_array($field, ['url', 'label'], true) || ($value !== null && !is_string($value))) {
                throw new ChatApiException('invalid_page_context', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        /* @var array{url?: string|null, label?: string|null} $context */
        return $context;
    }

    /**
     * Runs a write, answering ChatSupportTickets' and the key's refusals with their codes (`topic`, `read_only`,
     * `status`, `idempotency_mismatch`: 422).
     *
     * @template T
     *
     * @param Closure(): T $write
     *
     * @return T
     */
    private function writing(Closure $write): mixed
    {
        try {
            return $write();
        } catch (InvalidArgumentException $refused) {
            $code = $refused->getMessage();

            throw new ChatApiException(in_array($code, ['topic', 'read_only', 'status', 'idempotency_mismatch'], true) ? $code : 'invalid_request', Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
        }
    }

    /** The person's own support conversation of exactly this uuid, shown in the request's context; else 404 (audited). */
    private function own(Request $request, ChatClientCall $call, string $uuid): ChatConversation
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !self::owns($conversation, $call->principal->user) || !$this->visibility->isVisible($call, $conversation)) {
            $this->guard->notFound($request, $call);
        }

        return $conversation;
    }

    /** {@see self::own()}, a numbered ticket (not the draft); else 404 (audited). */
    private function ownTicket(Request $request, ChatClientCall $call, string $uuid): ChatConversation
    {
        $ticket = $this->own($request, $call, $uuid);
        if (!$ticket->isTicket()) {
            $this->guard->notFound($request, $call);
        }

        return $ticket;
    }

    /** Whether the person is the requester of the support conversation (byte for byte, house rule LQ). */
    private static function owns(ChatConversation $conversation, ChatUserInterface $user): bool
    {
        return $conversation->isSupport() && ChatUserReferences::same($conversation->getSupportOwner(), $user);
    }

    /**
     * The stored key: the client's key scoped to the token, the request's context, the route and the conversation, with
     * the client prefix the dock refuses.
     */
    private static function scopedKey(ChatClientCall $call, string $route, string $uuid, string $key): string
    {
        return ChatIdempotency::CLIENT_PREFIX . hash('sha256', 'support:' . $route . "\n" . $call->principal->tokenId . "\n" . ($call->contextKey ?? '') . "\n" . $uuid . "\n" . $key);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
