<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Closure;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageRevision;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRevisionRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatEditHistory;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\WebUrl\ChatWebUrls;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function hash;
use function is_array;
use function is_string;
use function parse_str;
use function parse_url;
use function preg_match;
use function preg_match_all;
use function strlen;
use function strtolower;

use const DATE_ATOM;

/**
 * 2.32 (client API v1, message tools): what the web dock offers for one message, under `<prefix>/chat/v1` like
 * ChatClientApiController (same guard, budgets, audited 404s, `Cache-Control: no-store, private`):
 *
 * - `GET conversations/{uuid}/messages/{messageUuid}/info` (`chat:read`): who read it, the dock's ChatMessageActions::info()
 *   behind ChatVoter::INFO (own messages unless a moderator, the read receipts and read times of the web);
 * - `GET …/revisions` (`chat:read`): the previous texts, behind ChatVoter::HISTORY (403 `history_forbidden` as the web);
 * - `PUT|DELETE …/save` (`chat:write`, `Idempotency-Key`) and `GET saved` (`chat:read`): the Saved list;
 * - `GET conversations/{uuid}/pins` (`chat:read`) and `POST|DELETE …/pin` (`chat:write`, `Idempotency-Key`);
 * - `GET …/link` (`chat:read`) and `GET links/resolve?url=` (`chat:read`): a message's link, and the message of a link.
 *
 * One authorisation path with the dock: the conversation through ChatClientVisibility (ChatVoter::VIEW for the token's
 * person, then the host's context policy), the message matched byte for byte in it, then the dock's voter attribute or
 * check. The token's scope and `client_api.writes` come on top. Lists (saved, pins) only show conversations the caller may
 * see now in the request's context: a saved message of a conversation the person left or lost is hidden (not removed: it
 * comes back with the access), as on the web. Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientMessageToolsController
{
    /** The message routes' path requirements. */
    public const array REQUIREMENTS = ['uuid' => ChatClientApiController::UUID, 'messageUuid' => ChatClientApiController::UUID];

    /** Longest link `GET links/resolve` reads (bytes), as the `webUrl` ChatKit hands out. */
    public const int LINK_MAX_LENGTH = ChatWebUrls::MAX_LENGTH;

    /** Uuids of a link tried as a message (in order: the `message` query parameter first). */
    public const int LINK_CANDIDATES = 4;

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatMessageRepository $messages Messages by uuid, pins
     * @param ChatVoter $voter The dock's rules (INFO, SAVE, HISTORY)
     * @param ChatAccess $access Who may pin
     * @param ChatClientApiController $api The message rows, conversation titles and whether writes are offered
     * @param ChatMessageTokens $tokens Bodies as tokens (edit history)
     * @param ChatMessageRevisionRepository $revisions Previous texts
     * @param UrlGeneratorInterface $router The path of ChatKit's full-page chat (the dock's "Copy link")
     * @param ChatServiceInterface $chat Pins (ChatKit's own service only: its unit takes the `Idempotency-Key`)
     * @param ChatMessageActions|null $menu Save for later and message info (`message_menu`); null: their routes answer 404
     * @param ChatEditHistory|null $history Edit history; null: `revisions` answers 404 and info has no `edits`
     * @param ChatIdempotency|null $idempotency The writes' `Idempotency-Key`; null: no write route
     * @param ChatClientCards|null $cards Card actions are never listed in a previous text
     * @param ChatWebUrls|null $webUrls The host's web URL of a message
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatVoter $voter,
        private ChatAccess $access,
        private ChatClientApiController $api,
        private ChatMessageTokens $tokens,
        private ChatMessageRevisionRepository $revisions,
        private UrlGeneratorInterface $router,
        private ChatServiceInterface $chat,
        private ?ChatMessageActions $menu = null,
        private ?ChatEditHistory $history = null,
        private ?ChatIdempotency $idempotency = null,
        private ?ChatClientCards $cards = null,
        private ?ChatWebUrls $webUrls = null,
    ) {
    }

    /**
     * Message info, as the dock's: who read the message (with the time when both share read times) in conversations up
     * to `per_person_max_members` people, counts above; when it was edited (and each edit, with edit history on).
     * ChatVoter::INFO decides (`message_menu.message_info` on, a text message not deleted, the caller's own unless a
     * moderator, every message with `own_messages_only` off); anything else is the audited 404.
     *
     * @return JsonResponse `{mode, memberCount, readCount, readTimes, readers: [{uuid, name, initials, avatarUrl, read, readAt}], editedAt, edits?}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/info', name: 'message_info', requirements: self::REQUIREMENTS, methods: ['GET'])]
    public function info(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request);
        $menu    = $this->menu;
        $message = $this->message($request, $call, $uuid, $messageUuid);
        if (!$menu instanceof ChatMessageActions || !$this->voter->decide(ChatVoter::INFO, $message, $call->principal->user)) {
            $this->guard->notFound($request, $call);
        }

        return $this->json($menu->info($call->principal->user, $message) + ($this->history?->enabled() === true ? ['edits' => $this->history->edits($message)] : []));
    }

    /**
     * The previous texts of a message, newest first, as the dock's edit history: the author, moderators and whom the
     * host's ChatHistoryPolicyInterface allows (403 `history_forbidden` for another reader of the message, as the web).
     * 404 while edit history is off and for a deleted message. Each text is a body of tokens rendered now for the caller
     * with the API scope and the request's context (a #reference they may not open is the neutral placeholder); a card
     * in a previous text lists no `post` / `select` action.
     *
     * @return JsonResponse `{revisions: [{editedAt, body}]}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/revisions', name: 'message_revisions', requirements: self::REQUIREMENTS, methods: ['GET'])]
    public function revisions(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request);
        $user    = $call->principal->user;
        $message = $this->message($request, $call, $uuid, $messageUuid);
        if ($this->history?->enabled() !== true || $message->isDeleted()) {
            $this->guard->notFound($request, $call);
        }
        if (!$this->voter->decide(ChatVoter::HISTORY, $message, $user)) {
            throw new ChatApiException('history_forbidden', Response::HTTP_FORBIDDEN);
        }
        $conversation = $message->getConversation();

        return $this->json(['revisions' => array_map(function (ChatMessageRevision $revision) use ($user, $conversation, $call, $message): array {
            $body = $this->tokens->of($revision->getBody(), $user, $conversation, $call->contextKey, $message->getBotKey());
            if ($this->cards instanceof ChatClientCards) {
                /** @var array{format: string, blocks: list<array<string, mixed>>} $body */
                $body = $this->cards->withoutHandledActions($body, false);
            }

            return ['editedAt' => $revision->getEditedAt()->format(DATE_ATOM), 'body' => $body];
        }, $this->revisions->forMessage($message))]);
    }

    /**
     * Saves the message for later (`PUT`) or removes it from the caller's Saved list (`DELETE`), as the dock's "Save for
     * later": `PUT` behind ChatVoter::SAVE (a text message of a conversation the caller may read; anything else 404),
     * `DELETE` on any message of the conversation (a message deleted since can still leave the list). Idempotent target
     * state; never two rows for one person and message (unique key, savepoint insert). Needs `chat:write`,
     * `client_api.writes`, `message_menu.save` and an `Idempotency-Key` (a retry after a lost answer replays, so a later
     * unsave on another device is not undone). 422 `too_many_saved` over `message_menu.save.max_per_user`.
     *
     * @return JsonResponse `{saved, replayed}` (`saved`: whether the message is in the caller's list now)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/save', name: 'message_save', requirements: self::REQUIREMENTS, methods: ['PUT', 'DELETE'])]
    public function save(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call        = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $menu        = $this->menu;
        $idempotency = $this->idempotency;
        if (!$menu instanceof ChatMessageActions || !$menu->saveEnabled() || !$idempotency instanceof ChatIdempotency || !$this->api->offersMessageWrites($call)) {
            $this->guard->notFound($request, $call);
        }
        $key     = $this->idempotencyKey($request);
        $user    = $call->principal->user;
        $on      = $request->getMethod() === Request::METHOD_PUT;
        $message = $this->message($request, $call, $uuid, $messageUuid);
        if ($on && !$this->voter->decide(ChatVoter::SAVE, $message, $user)) {
            $this->guard->notFound($request, $call);
        }
        [, $replayed] = $this->writing(static fn (): array => $idempotency->run(
            $user,
            self::scopedKey($call, $message->getConversation(), $key),
            ChatIdempotency::hash(['client:save', $message->getUuid(), $on]),
            static function (Closure $before, Closure $after) use ($menu, $user, $message, $on): array {
                $menu->markSaved($user, $message, $on, $before, $after);

                return [$message];
            },
        ));
        $this->guard->written($request, $call, $on ? ChatClientApiWriteEvent::SAVE : ChatClientApiWriteEvent::UNSAVE, $message->getConversation()->getUuid(), $message->getUuid(), $replayed);

        return $this->json(['saved' => $menu->savedUuids($user, [$message]) !== [], 'replayed' => $replayed]);
    }

    /**
     * The caller's Saved list, newest save first, 30 per page (`cursor` from `nextCursor`): only messages of
     * conversations the caller may see now in the request's context, never deleted ones. A row of a conversation the
     * person left, lost or that the context leaves out is hidden, not removed (the web keeps it too: it comes back with
     * the access). A page may hold fewer rows, or none, with a cursor (the scan is bounded); follow `nextCursor` until it
     * is null. 404 while `message_menu.save` is off.
     *
     * @return JsonResponse `{items: [{savedAt, conversation: {uuid, kind, title}, message}], nextCursor}`
     */
    #[Route('/saved', name: 'saved', methods: ['GET'])]
    public function saved(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        $menu = $this->menu;
        if (!$menu instanceof ChatMessageActions || !$menu->saveEnabled()) {
            $this->guard->notFound($request, $call);
        }
        $before = null;
        $cursor = $request->query->all()['cursor'] ?? null;
        if ($cursor !== null) {
            $before = is_string($cursor) ? ChatClientCursor::readSaved($cursor) : null;
            if ($before === null) {
                throw new ChatApiException('invalid_cursor', Response::HTTP_BAD_REQUEST);
            }
        }
        $page     = $menu->savedPage($call->principal->user, $before, fn (ChatConversation $conversation): bool => $this->visibility->isVisible($call, $conversation));
        $messages = $this->api->presentMessagesFor($call, array_map(static fn (ChatSavedMessage $row): ChatMessage => $row->getMessage(), $page['rows']));
        $refs     = [];
        $items    = [];
        foreach ($page['rows'] as $index => $row) {
            $conversation = $row->getMessage()->getConversation();
            $items[]      = [
                'savedAt'      => $row->getSavedAt()->format(DATE_ATOM),
                'conversation' => $refs[$conversation->getUuid()] ??= $this->api->conversationRef($call, $conversation),
                'message'      => $messages[$index],
            ];
        }

        return $this->json(['items' => $items, 'nextCursor' => $page['next'] === null ? null : ChatClientCursor::saved($page['next'])]);
    }

    /**
     * The conversation's pinned messages, latest pin first (at most 50), and whether the caller may pin or unpin here
     * through this API now (`canPin`: the dock's rule — both people of a direct conversation, agents in tickets, whom the
     * host's ChatPinPolicyInterface allows in channels — and the write routes offered to the token).
     *
     * @return JsonResponse `{pins: [message], canPin}`
     */
    #[Route('/conversations/{uuid}/pins', name: 'pins', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function pins(string $uuid, Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);

        return $this->json($this->pinsOf($call, $this->conversation($request, $call, $uuid)));
    }

    /**
     * Pins the message (`POST`) or unpins it (`DELETE`), as the dock: 403 `pin_forbidden` for whom may not pin here,
     * 422 `not_pinnable` (a line, a bot message, a tombstone or a thread reply), 422 `too_many_pins` (`max_pins`). A pin
     * posts the "pinned a message" line and refreshes every reader's pinned bar. Idempotent target state: under the
     * conversation's row lock the message is read again, so two pins at once write one line. Needs `chat:write`,
     * `client_api.writes` and an `Idempotency-Key`.
     *
     * @return JsonResponse `{pins, canPin, replayed}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/pin', name: 'message_pin', requirements: self::REQUIREMENTS, methods: ['POST', 'DELETE'])]
    public function pin(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call        = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $chat        = $this->chat;
        $idempotency = $this->idempotency;
        if (!$chat instanceof ChatService || !$idempotency instanceof ChatIdempotency || !$this->api->offersMessageWrites($call)) {
            $this->guard->notFound($request, $call);
        }
        $key     = $this->idempotencyKey($request);
        $user    = $call->principal->user;
        $on      = $request->getMethod() === Request::METHOD_POST;
        $message = $this->message($request, $call, $uuid, $messageUuid);
        if (!$this->access->canPin($message->getConversation(), $user)) {
            throw new ChatApiException('pin_forbidden', Response::HTTP_FORBIDDEN);
        }
        [, $replayed] = $this->writing(static fn (): array => $idempotency->run(
            $user,
            self::scopedKey($call, $message->getConversation(), $key),
            ChatIdempotency::hash(['client:pin', $message->getUuid(), $on]),
            static function (Closure $before, Closure $after) use ($chat, $user, $message, $on): array {
                $chat->pinWith($user, $message, $on, $before, $after);

                return [$message];
            },
        ));
        $this->guard->written($request, $call, $on ? ChatClientApiWriteEvent::PIN : ChatClientApiWriteEvent::UNPIN, $message->getConversation()->getUuid(), $message->getUuid(), $replayed);

        return $this->json($this->pinsOf($call, $message->getConversation()) + ['replayed' => $replayed]);
    }

    /**
     * The links of a message the caller may read: `webUrl` (the host's web UI, through ChatWebUrlResolverInterface; null
     * without a resolver) and `path` (ChatKit's full-page chat at the message, root-relative, the dock's "Copy link"; null
     * when the host did not import the page routes). 404 for a deleted message, as the dock's "Copy link".
     *
     * @return JsonResponse `{webUrl, path}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/link', name: 'message_link', requirements: self::REQUIREMENTS, methods: ['GET'])]
    public function link(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request);
        $message = $this->message($request, $call, $uuid, $messageUuid);
        if ($message->isDeleted()) {
            $this->guard->notFound($request, $call);
        }

        return $this->json(['webUrl' => $this->webUrls?->message($call->principal->user, $message, $call->contextKey), 'path' => $this->pagePath($message)]);
    }

    /**
     * The message a link points to, for a client that opens chat links itself: the `webUrl` this API answers for the
     * message to this caller in this context (exactly), or ChatKit's full-page chat path with `?message=` (with or without
     * an origin). The link must name the message's uuid; anything else — a link of another kind, a message the caller
     * may not read or outside the request's context, an unknown uuid — is the audited 404. A deleted message answers its
     * tombstone (the conversation still opens). 400 `invalid_url` without `url` or over 2048 bytes.
     *
     * @return JsonResponse `{conversation: {uuid, kind, title}, message}`
     */
    #[Route('/links/resolve', name: 'link_resolve', methods: ['GET'])]
    public function resolve(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        $url  = $request->query->all()['url'] ?? null;
        if (!is_string($url) || $url === '' || strlen($url) > self::LINK_MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            throw new ChatApiException('invalid_url', Response::HTTP_BAD_REQUEST);
        }
        $candidates = self::candidates($url);
        if ($candidates === []) {
            // Audit ZOU-L2: a link without any uuid names no message; the plain 404, no denial event.
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }
        foreach ($candidates as $candidate) {
            $message = $this->messages->findOneByUuid($candidate);
            if (!$message instanceof ChatMessage || $message->getUuid() !== $candidate || !$this->visibility->isVisible($call, $message->getConversation())) {
                continue;
            }
            if ($this->links($call, $message, $url)) {
                return $this->json([
                    'conversation' => $this->api->conversationRef($call, $message->getConversation()),
                    'message'      => $this->api->presentMessagesFor($call, [$message])[0],
                ]);
            }
        }
        $this->guard->notFound($request, $call);
    }

    /**
     * Whether the link is one of this message's: the `webUrl` this API gives the caller for it in this context, or the
     * path of ChatKit's full-page chat with `?message=` (any origin; the path and the `message` parameter must match).
     */
    private function links(ChatClientCall $call, ChatMessage $message, string $url): bool
    {
        if ($this->webUrls?->message($call->principal->user, $message, $call->contextKey) === $url) {
            return true;
        }
        $path  = $this->pagePath($message, false);
        $parts = parse_url($url);
        if ($path === null || !is_array($parts) || ($parts['path'] ?? '') !== $path) {
            return false;
        }
        $query = [];
        parse_str($parts['query'] ?? '', $query);

        return ($query['message'] ?? null) === $message->getUuid();
    }

    /**
     * The uuids of a link, lower case, the `message` query parameter first, at most {@see self::LINK_CANDIDATES}.
     *
     * @return list<string>
     */
    private static function candidates(string $url): array
    {
        $found = [];
        $parts = parse_url($url);
        if (is_array($parts)) {
            $query = [];
            parse_str($parts['query'] ?? '', $query);
            if (is_string($query['message'] ?? null) && preg_match('/^' . ChatClientApiController::UUID . '$/Di', $query['message']) === 1) {
                $found[] = strtolower($query['message']);
            }
        }
        preg_match_all('/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/', $url, $matches);
        foreach ($matches[0] as $match) {
            $found[] = strtolower($match);
        }

        return array_slice(array_values(array_unique($found)), 0, self::LINK_CANDIDATES);
    }

    /**
     * The path of ChatKit's full-page chat at the message (null without the page routes); `$withMessage` false: without
     * the query.
     */
    private function pagePath(ChatMessage $message, bool $withMessage = true): ?string
    {
        try {
            return $this->router->generate('nowo_chat_page_conversation', ['uuid' => $message->getConversation()->getUuid()] + ($withMessage ? ['message' => $message->getUuid()] : []), UrlGeneratorInterface::ABSOLUTE_PATH);
        } catch (RoutingException) {
            return null;
        }
    }

    /**
     * @return array{pins: list<array<string, mixed>>, canPin: bool}
     */
    private function pinsOf(ChatClientCall $call, ChatConversation $conversation): array
    {
        return [
            'pins'   => $this->api->presentMessagesFor($call, $this->messages->findPinned($conversation)),
            'canPin' => $this->api->offersMessageWrites($call) && $this->chat instanceof ChatService && $this->access->canPin($conversation, $call->principal->user),
        ];
    }

    /**
     * Runs a write, answering the services' refusals as 422 with the dock's codes (`not_savable`, `too_many_saved`,
     * `not_pinnable`, `too_many_pins`, `idempotency_mismatch`).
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
            throw new ChatApiException($refused->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
        }
    }

    /**
     * The stored key: the client's key scoped to the token and the conversation, with the client prefix the dock refuses.
     */
    private static function scopedKey(ChatClientCall $call, ChatConversation $conversation, string $key): string
    {
        return ChatIdempotency::CLIENT_PREFIX . hash('sha256', $call->principal->tokenId . "\n" . $conversation->getUuid() . "\n" . $key);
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

    /** The conversation of exactly this uuid the caller may see in the request's context; else 404 (audited). */
    private function conversation(Request $request, ChatClientCall $call, string $uuid): ChatConversation
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$this->visibility->isVisible($call, $conversation)) {
            // 2.38 (spec 023): 403 feature_unavailable when only the host's client feature policy leaves it out.
            $this->visibility->refuse($request, $call, $conversation, $uuid);
        }

        return $conversation;
    }

    /** The message of exactly this uuid in a conversation the caller may see in the request's context; else 404 (audited). */
    private function message(Request $request, ChatClientCall $call, string $uuid, string $messageUuid): ChatMessage
    {
        $message = $this->messages->findOneInConversation($this->conversation($request, $call, $uuid), $messageUuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid) {
            $this->guard->notFound($request, $call);
        }

        return $message;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
