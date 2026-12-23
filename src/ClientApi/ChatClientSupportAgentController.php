<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Closure;
use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Contract\ChatClientContextPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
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
use Nowo\ChatKitBundle\Service\ChatSupportInbox;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function ctype_digit;
use function hash;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function mb_substr;
use function preg_match;
use function strlen;
use function trim;
use function usort;

use const JSON_THROW_ON_ERROR;

/**
 * 2.37 (client API v1, the support agents' inbox, spec 022): the agents' side of support as the web offers it, under
 * `<prefix>/chat/v1` like ChatClientApiController (same guard, budgets, audited 404s, `Cache-Control: no-store,
 * private`), behind `client_api.support` and `client_api.support_agents` (both off by default: 404) and the token scope
 * `chat:support` (403 `insufficient_scope`):
 *
 * - `GET support/inbox`, `GET support/inbox/{uuid}`, `GET support/agents` (`chat:read`): the inbox with the web's
 *   filters and counters, one ticket with the requester's other tickets, the people a ticket may be assigned to;
 * - `POST support/inbox/{uuid}/status`, `/assign`, `/topic` (`chat:write`, `Idempotency-Key`): an agent's status,
 *   assignment and topic changes — ChatSupportTickets' rules, lines, events and realtime updates.
 *
 * Only for a support agent (the web's check, ChatAccessPolicyInterface::isSupportAgent(), for the token's person on
 * every request; anybody else: the audited 404), and only tickets the request's context shows (ChatClientVisibility).
 * Keyed writes claim the key as the unit's first statement; ChatSupportTickets then locks the ticket's row and reads it
 * again under the lock. Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientSupportAgentController
{
    /** Largest JSON body of an agent's change (bytes): an assignee of 190 characters fully `\uXXXX`-escaped fits. */
    public const int MAX_BODY_BYTES = 2048;

    /** Rows of one inbox page (the web's page). */
    public const int PAGE_MAX = 50;

    /** Threads read per batch, and the most each counter counts in a context (the web's scan). */
    public const int SCAN = 200;

    /**
     * Most threads one list or one counter reads in a request, newest activity first, in batches of SCAN, before the
     * search and the request's context (audit ZOZ-L1: a context's tickets are found behind other contexts' newer ones).
     */
    public const int SCAN_MAX = 1000;

    /** Longest search text (the web's inbox). */
    public const int SEARCH_MAX_LENGTH = 80;

    /** Most people of `GET support/agents`. */
    public const int AGENTS_MAX = 200;

    /** Longest assignee public id (the 2.28 rule of `POST direct`). */
    public const int ASSIGNEE_MAX_LENGTH = 190;

    /** The requester's other tickets of `GET support/inbox/{uuid}` (the web's list). */
    public const int OTHER_TICKETS_MAX = 10;

    /** A public id: 1–190 visible characters (no space, control or separator; the 2.28 rule). */
    private const string PUBLIC_ID = '/^[^\s\p{C}\p{Z}]{1,190}$/Du';

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatConversationRepository $conversations Conversations by uuid, the inbox scans, the requesters' tickets
     * @param ChatMessageRepository $messages Whether a draft holds a message, the line a topic change posted
     * @param ChatSupportInbox $inbox The web's inbox (filters, search, counters)
     * @param ChatSupportTickets $tickets The web's ticket rules (status, assignment, topic)
     * @param ChatPresenter $presenter Ticket blocks
     * @param ChatAccess $access Who is a support agent, who is reachable
     * @param ChatDirectoryInterface $directory The agents, an assignee by public id
     * @param ChatClientApiController $api The `conversation` objects, message rows, and whether writes are offered
     * @param ChatIdempotency|null $idempotency The writes' `Idempotency-Key`; null: no write route
     * @param bool $enabled `client_api.support` and `client_api.support_agents`
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatSupportInbox $inbox,
        private ChatSupportTickets $tickets,
        private ChatPresenter $presenter,
        private ChatAccess $access,
        private ChatDirectoryInterface $directory,
        private ChatClientApiController $api,
        private ?ChatIdempotency $idempotency = null,
        private bool $enabled = false,
    ) {
    }

    /**
     * The inbox as the web's: support threads holding a message, newest activity first, by status (`open` default,
     * `waiting`, `resolved`, `closed`, `mine`, `unassigned`, `all`), topic (`none`: without one) and the requester's name
     * or e-mail (`q`), that the request's context shows, among the SCAN_MAX newest threads of the filter (read in
     * batches until the page is full); `capped`: more such tickets were found than the page holds. And the counters.
     *
     * @return JsonResponse `{tickets, capped, counts: {open, topics, capped}}`
     */
    #[Route('/support/inbox', name: 'support_inbox', methods: ['GET'])]
    public function inbox(Request $request): JsonResponse
    {
        $call  = $this->reader($request);
        $limit = $this->limit($request);
        $query = mb_substr(trim((string) $request->query->get('q', '')), 0, self::SEARCH_MAX_LENGTH);
        $topic = mb_substr(trim((string) $request->query->get('topic', '')), 0, ChatConversation::TOPIC_MAX_LENGTH);
        $found = $this->inbox->scan($call->principal->user, (string) $request->query->get('status', 'open'), $query === '' ? null : $query, $topic === '' ? null : $topic, $this->keep($call), $limit + 1, self::SCAN_MAX);

        return $this->json([
            'tickets' => $this->rows($call, array_slice($found, 0, $limit)),
            'capped'  => count($found) > $limit,
            'counts'  => $this->counts($call),
        ]);
    }

    /**
     * One support thread of the inbox (a ticket, or an intake draft holding a message) shown in the request's context,
     * with the requester's other tickets shown there.
     *
     * @return JsonResponse `{conversation, ticket, requester, requesterTickets, supportContext, otherTickets}`
     */
    #[Route('/support/inbox/{uuid}', name: 'support_inbox_ticket', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function ticket(string $uuid, Request $request): JsonResponse
    {
        $call   = $this->reader($request);
        $thread = $this->thread($request, $call, $uuid);
        if (!$thread->isTicket() && $this->messages->findLatestByConversationIds([(int) $thread->getId()]) === []) {
            // An empty intake draft is not in the inbox (the web lists threads holding a message).
            $this->guard->notFound($request, $call);
        }
        $owner  = $thread->getSupportOwner();
        $others = [];
        if ($owner instanceof ChatUserInterface) {
            foreach ($this->shown($call, $this->conversations->findTickets($owner, ChatClientSupportController::TICKETS_SCAN)) as $other) {
                if ($other->getId() !== $thread->getId() && count($others) < self::OTHER_TICKETS_MAX) {
                    $others[] = (array) $this->presenter->ticket($other);
                }
            }
        }

        return $this->json($this->rows($call, [$thread])[0] + ['otherTickets' => $others]);
    }

    /**
     * The people a ticket may be assigned to: the directory's support agents that are reachable and still agents.
     *
     * @return JsonResponse `{agents: list<{uuid, name}>, truncated}`
     */
    #[Route('/support/agents', name: 'support_agents', methods: ['GET'])]
    public function agents(Request $request): JsonResponse
    {
        $this->reader($request);
        $agents = [];
        $seen   = [];
        $more   = false;
        foreach ($this->directory->supportAgents() as $agent) {
            $id = $agent->getChatPublicId();
            if ($id === '' || isset($seen[$id]) || !$this->access->isReachable($agent) || !$this->access->isSupportAgent($agent)) {
                continue;
            }
            if (count($agents) === self::AGENTS_MAX) {
                $more = true;

                break;
            }
            $seen[$id] = true;
            $agents[]  = ['uuid' => $id, 'name' => $agent->getChatDisplayName()];
        }

        return $this->json(['agents' => $agents, 'truncated' => $more]);
    }

    /**
     * Sets a ticket's status as an agent (`open`, `waiting`, `resolved`, `closed`; anything else 422 `status`). The status
     * already set: nothing written, `changed` false.
     *
     * @return JsonResponse `{conversation, ticket, changed, replayed}`
     */
    #[Route('/support/inbox/{uuid}/status', name: 'support_inbox_status', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function status(string $uuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $ticket                     = $this->ticketOf($request, $call, $uuid);
        $data                       = $this->body($request, ['status']);
        $status                     = is_string($data['status'] ?? null) ? SupportStatus::tryFrom($data['status']) : null;
        if (!$status instanceof SupportStatus) {
            throw new ChatApiException('status', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $user                = $call->principal->user;
        $tickets             = $this->tickets;
        $scope               = new ChatSupportScope(true, $call->contextKey);
        [$values, $replayed] = $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            self::scopedKey($call, 'status', $uuid, $key),
            ChatIdempotency::hash(['client:support-agent:status', $uuid, $data]),
            static function (Closure $claim, Closure $complete) use ($tickets, $user, $ticket, $status, $scope): array {
                $recorded = [];
                // @igor-ignore - a database write through a stateless service, not worker state.
                $tickets->changeStatus($user, $ticket, $status, true, $claim, static function (array $values) use ($complete, &$recorded): void {
                    $recorded = $values;
                    $complete($values);
                }, $scope);

                return $recorded;
            },
        ));

        return $this->changed($request, $call, $uuid, ChatClientApiWriteEvent::SUPPORT_AGENT_STATUS, $values !== [], $replayed);
    }

    /**
     * Assigns a ticket (`assignee`: a support agent's public id) or unassigns it (`assignee: null`). Unknown, look-alike,
     * inactive or not an agent: 422 `assignee`. The assignee already set: nothing written, `changed` false.
     *
     * @return JsonResponse `{conversation, ticket, changed, replayed}`
     */
    #[Route('/support/inbox/{uuid}/assign', name: 'support_inbox_assign', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function assign(string $uuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $ticket                     = $this->ticketOf($request, $call, $uuid);
        $data                       = $this->body($request, ['assignee']);
        if (!array_key_exists('assignee', $data)) {
            throw new ChatApiException('assignee', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $given               = $data['assignee'];
        $assignee            = $given === null ? null : $this->assignee($given);
        $user                = $call->principal->user;
        $tickets             = $this->tickets;
        $scope               = new ChatSupportScope(true, $call->contextKey);
        [$values, $replayed] = $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            self::scopedKey($call, 'assign', $uuid, $key),
            ChatIdempotency::hash(['client:support-agent:assign', $uuid, $data]),
            static function (Closure $claim, Closure $complete) use ($tickets, $user, $ticket, $assignee, $scope): array {
                $recorded = [];
                // @igor-ignore - a database write through a stateless service, not worker state.
                $tickets->assign($user, $ticket, $assignee, $claim, static function (array $values) use ($complete, &$recorded): void {
                    $recorded = $values;
                    $complete($values);
                }, $scope);

                return $recorded;
            },
        ));

        return $this->changed($request, $call, $uuid, ChatClientApiWriteEvent::SUPPORT_AGENT_ASSIGN, $values !== [], $replayed);
    }

    /**
     * Changes a ticket's topic as an agent (`topic`: a topic key; unknown 422 `topic`) and posts the web's line. The
     * topic already set: nothing written, `changed` false. A draft's topic is the requester's (2.36): 404.
     *
     * @return JsonResponse `{conversation, ticket, changed, messages, replayed}`
     */
    #[Route('/support/inbox/{uuid}/topic', name: 'support_inbox_topic', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function topic(string $uuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $ticket                     = $this->ticketOf($request, $call, $uuid);
        $data                       = $this->body($request, ['topic']);
        $topic                      = $data['topic'] ?? null;
        if (!is_string($topic) || $topic === '' || strlen($topic) > ChatClientSupportController::TOPIC_KEY_MAX_LENGTH) {
            throw new ChatApiException('topic', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $user                = $call->principal->user;
        $tickets             = $this->tickets;
        $scope               = new ChatSupportScope(true, $call->contextKey);
        [$values, $replayed] = $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            self::scopedKey($call, 'topic', $uuid, $key),
            ChatIdempotency::hash(['client:support-agent:topic', $uuid, $data]),
            // @igor-ignore - a database write through a stateless service, not worker state.
            static fn (Closure $claim, Closure $complete): array => array_map(static fn (ChatMessage $line): string => $line->getUuid(), $tickets->chooseTopic($user, $ticket, $topic, $claim, $complete, $scope)),
        ));
        $answer = $this->answer($request, $call, $uuid, ChatClientApiWriteEvent::SUPPORT_AGENT_TOPIC, $values !== [], $replayed);

        return $this->json($answer + ['messages' => $this->api->presentMessagesFor($call, $this->lines($ticket, $values))]);
    }

    /**
     * Rows of the inbox: the client API's `conversation` object, the web's ticket block, the requester (`{uuid, name,
     * email}`, the web's inbox row), the requester's ticket count (null in a context: it would count tickets of other
     * contexts) and the page context the ticket keeps.
     *
     * @param list<ChatConversation> $threads Support threads shown in the request's context
     *
     * @return list<array<string, mixed>>
     */
    private function rows(ChatClientCall $call, array $threads): array
    {
        $views  = $this->api->presentConversationsFor($call, $threads);
        $counts = [];
        if (!$this->narrowed($call)) {
            $owners = array_values(array_unique(array_filter(array_map(self::ownerKey(...), $threads), static fn (string $key): bool => $key !== '')));
            $counts = $this->conversations->countTicketsByOwner($owners);
        }
        $rows = [];
        foreach ($threads as $index => $thread) {
            $owner  = $thread->getSupportOwner();
            $rows[] = [
                'conversation'     => $views[$index],
                'ticket'           => $this->presenter->ticket($thread),
                'requester'        => $owner instanceof ChatUserInterface ? ['uuid' => $owner->getChatPublicId(), 'name' => $owner->getChatDisplayName(), 'email' => $owner->getChatEmail()] : null,
                'requesterTickets' => $this->narrowed($call) ? null : ($counts[self::ownerKey($thread)] ?? 0),
                'supportContext'   => $thread->getSupportContext(),
            ];
        }

        return $rows;
    }

    /**
     * The counters: the web's (every ticket) without a context; in a context, counted over the open and the waiting
     * threads it shows, at most SCAN of each, among the SCAN_MAX newest of each status (`capped`: a counter reached
     * SCAN). Every number, `capped` included, counts only tickets the context shows.
     *
     * @return array{open: int, topics: list<array{key: string, label: string, icon: string|null, emoji: string, count: int}>, capped: bool}
     */
    private function counts(ChatClientCall $call): array
    {
        if (!$this->narrowed($call)) {
            return ['open' => $this->inbox->countOpen(), 'topics' => $this->inbox->countByTopic(), 'capped' => false];
        }
        $agent   = $call->principal->user;
        $open    = $this->inbox->scan($agent, SupportStatus::Open->value, null, null, $this->keep($call), self::SCAN, self::SCAN_MAX);
        $waiting = $this->inbox->scan($agent, SupportStatus::Waiting->value, null, null, $this->keep($call), self::SCAN, self::SCAN_MAX);
        $topics  = [];
        foreach ([...$open, ...$waiting] as $thread) {
            $key          = $thread->getTicketTopic() ?? 'none';
            $topics[$key] = ($topics[$key] ?? 0) + 1;
        }

        return ['open' => count($open), 'topics' => $this->inbox->topicRows($topics), 'capped' => count($open) >= self::SCAN || count($waiting) >= self::SCAN];
    }

    /**
     * Which threads the request's context shows (ChatClientVisibility), for a scan.
     *
     * @return Closure(ChatConversation): bool
     */
    private function keep(ChatClientCall $call): Closure
    {
        return fn (ChatConversation $thread): bool => $this->visibility->isVisible($call, $thread);
    }

    /** Whether the request's context filters the tickets (a context policy and a context in the request). */
    private function narrowed(ChatClientCall $call): bool
    {
        return $this->guard->contexts() instanceof ChatClientContextPolicyInterface && $call->contextKey !== null;
    }

    /**
     * @param list<ChatConversation> $threads
     *
     * @return list<ChatConversation> The threads the request's context shows
     */
    private function shown(ChatClientCall $call, array $threads): array
    {
        return array_values(array_filter($threads, fn (ChatConversation $thread): bool => $this->visibility->isVisible($call, $thread)));
    }

    /**
     * The answer of a change: the ticket now, `changed` and `replayed`; dispatches the write event.
     *
     * @return array{conversation: array<string, mixed>, ticket: array<string, mixed>|null, changed: bool, replayed: bool}
     */
    private function answer(Request $request, ChatClientCall $call, string $uuid, string $action, bool $changed, bool $replayed): array
    {
        $view = $this->api->conversationView($request, $call, $uuid);
        $this->guard->written($request, $call, $action, $uuid, null, $replayed);
        $now = $this->conversations->findOneByUuid($uuid);

        return ['conversation' => $view, 'ticket' => $now instanceof ChatConversation ? $this->presenter->ticket($now) : null, 'changed' => $changed, 'replayed' => $replayed];
    }

    private function changed(Request $request, ChatClientCall $call, string $uuid, string $action, bool $changed, bool $replayed): JsonResponse
    {
        return $this->json($this->answer($request, $call, $uuid, $action, $changed, $replayed));
    }

    /**
     * The assignee of exactly this public id: the directory's exact match, reachable and a support agent (else 422
     * `assignee`, one answer for every refusal).
     */
    private function assignee(mixed $given): ChatUserInterface
    {
        if (!is_string($given) || preg_match(self::PUBLIC_ID, $given) !== 1) {
            throw new ChatApiException('assignee', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $person = $this->directory->findByPublicId($given);
        if (!$person instanceof ChatUserInterface || $person->getChatPublicId() !== $given || !$this->access->isReachable($person) || !$this->access->isSupportAgent($person)) {
            throw new ChatApiException('assignee', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $person;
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

    /** `limit` 1–50 (default 50); anything else 400 `invalid_limit`. */
    private function limit(Request $request): int
    {
        $given = $request->query->get('limit');
        if ($given === null) {
            return self::PAGE_MAX;
        }
        $given = (string) $given;
        if (!ctype_digit($given) || (int) $given < 1 || (int) $given > self::PAGE_MAX) {
            throw new ChatApiException('invalid_limit', Response::HTTP_BAD_REQUEST);
        }

        return (int) $given;
    }

    /**
     * The checks of every read: the API's (`chat:read` and `chat:support`, read budget), then both switches and the web's
     * agent check (404 otherwise, audited).
     */
    private function reader(Request $request): ChatClientCall
    {
        $call = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, ChatClientApiGuard::BUDGET_READ, [ChatClientPrincipal::SCOPE_SUPPORT]);
        if (!$this->enabled || !$this->access->isSupportAgent($call->principal->user)) {
            $this->guard->notFound($request, $call);
        }

        return $call;
    }

    /**
     * The checks of every change: `chat:write` and `chat:support`, `client_api.writes` (404 otherwise), the action and
     * write budgets, both switches, ChatKit's idempotency service, the web's agent check, and the required
     * `Idempotency-Key`.
     *
     * @return array{ChatClientCall, ChatIdempotency, string}
     */
    private function writer(Request $request): array
    {
        $call        = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION, [ChatClientPrincipal::SCOPE_SUPPORT]);
        $idempotency = $this->idempotency;
        if (!$this->enabled || !$idempotency instanceof ChatIdempotency || !$this->api->offersMessageWrites($call) || !$this->access->isSupportAgent($call->principal->user)) {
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
     * The body of a change: empty, or a JSON object of at most {@see self::MAX_BODY_BYTES} (400 `invalid_json`) with only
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
     * Runs a change, answering ChatSupportTickets' and the key's refusals with their codes (`topic`, `status`,
     * `assignee`, `idempotency_mismatch`: 422).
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

            throw new ChatApiException(in_array($code, ['topic', 'status', 'assignee', 'idempotency_mismatch'], true) ? $code : 'invalid_request', Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
        }
    }

    /** The support conversation of exactly this uuid shown in the request's context; else 404 (audited). */
    private function thread(Request $request, ChatClientCall $call, string $uuid): ChatConversation
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$conversation->isSupport() || !$this->visibility->isVisible($call, $conversation)) {
            $this->guard->notFound($request, $call);
        }

        return $conversation;
    }

    /** {@see self::thread()}, a numbered ticket (not an intake draft); else 404 (audited). */
    private function ticketOf(Request $request, ChatClientCall $call, string $uuid): ChatConversation
    {
        $ticket = $this->thread($request, $call, $uuid);
        if (!$ticket->isTicket()) {
            $this->guard->notFound($request, $call);
        }

        return $ticket;
    }

    private static function ownerKey(ChatConversation $conversation): string
    {
        $owner = $conversation->getSupportOwner();

        return $owner instanceof ChatUserInterface ? (string) ChatUserReferences::key($owner) : '';
    }

    /**
     * The stored key: the client's key scoped to the token, the request's context, the route and the ticket, with the
     * client prefix the dock refuses.
     */
    private static function scopedKey(ChatClientCall $call, string $route, string $uuid, string $key): string
    {
        return ChatIdempotency::CLIENT_PREFIX . hash('sha256', 'support-agent:' . $route . "\n" . $call->principal->tokenId . "\n" . ($call->contextKey ?? '') . "\n" . $uuid . "\n" . $key);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
