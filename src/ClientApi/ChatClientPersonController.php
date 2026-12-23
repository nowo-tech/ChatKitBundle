<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatQuickReply;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Realtime\ChatPresence;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatQuickReplyRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Sidebar\ChatSidebar;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

use function array_filter;
use function array_flip;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function date_create_immutable;
use function hash;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function json_decode;
use function max;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * 2.34 (client API v1, the person): what the web dock lets a person change about themselves, under `<prefix>/chat/v1`
 * like ChatClientApiController (same guard, budgets, audited 404s, `Cache-Control: no-store, private`):
 *
 * - `GET person`: the caller's status, automatic reply, chat settings, sidebar state and the allowed values;
 * - `PUT person/status`, `PUT person/auto-reply`, `PATCH person/settings`, `PATCH person/sidebar`;
 * - `GET|POST person/quick-replies`, `PATCH|DELETE person/quick-replies/{id}`;
 * - `POST conversations/close-read` ("Close all read" in the request's context);
 * - `POST conversations/{uuid}/typing` (ephemeral, no `Idempotency-Key`, the dock's typing budget);
 * - `POST conversations/{uuid}/buzz`.
 *
 * Every route acts on the token's person only: no route takes a person id. The rules are the dock's entities'
 * (ChatUserSettings, ChatQuickReply) and the dock's checks (ChatVoter::SEND, direct-only buzz, the dock's limiters and
 * keys). Writes run on the person's settings row read with a write lock (ChatUserSettingsRepository::locked()), with
 * the `Idempotency-Key` claimed as the unit's first statement. Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientPersonController
{
    /** Largest JSON body of a person write (bytes): a quick reply of 2000 characters fully `\uXXXX`-escaped fits. */
    public const int MAX_BODY_BYTES = 32_768;

    /** Fields of `PUT person/status`. */
    public const array STATUS_FIELDS = ['status', 'text', 'emoji', 'clearAfter'];

    /** Fields of `PUT person/auto-reply`. */
    public const array AUTO_REPLY_FIELDS = ['enabled', 'text', 'when', 'from', 'until', 'mentions'];

    /** Fields of a quick reply. */
    public const array QUICK_REPLY_FIELDS = ['title', 'body'];

    /** Fields of `PATCH person/sidebar`. */
    public const array SIDEBAR_FIELDS = ['collapsed', 'mode'];

    /** The path requirement of a quick reply id. */
    private const string ID = '[1-9]\d{0,17}';

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatConversationRepository $conversations Conversations by uuid, the caller's direct peers
     * @param ChatVoter $voter The dock's rules (SEND)
     * @param ChatAccess $access People by id, reachability
     * @param ChatClientApiController $api Whether writes are offered, message rows, the close-read candidates
     * @param ChatUserSettingsRepository $settings The person's settings row
     * @param ChatServiceInterface $chat Buzz and close (ChatKit's own service only: its unit takes the key)
     * @param ChatPresence $presence What others see of the person's status
     * @param ChatNotifier|null $notifier The dock's realtime signals (status, prefs, list, typing)
     * @param ChatReferences|null $references No typed card in an automatic reply
     * @param ChatIdempotency|null $idempotency The writes' `Idempotency-Key`; null: no write route
     * @param ChatQuickReplyRepository|null $quickReplies Quick replies; null: their routes answer 404
     * @param ChatSidebar|null $sidebar The sidebar sections (`web_ui.sidebar.state_storage: person`)
     * @param RateLimiterFactoryInterface|null $typingLimiter The person's typing budget (the dock's, same key)
     * @param RateLimiterFactoryInterface|null $buzzLimiter One buzz per conversation and interval (the dock's)
     * @param RateLimiterFactoryInterface|null $buzzGlobalLimiter Buzzes per person and minute (the dock's)
     * @param ClockInterface $clock The status expiry
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatConversationRepository $conversations,
        private ChatVoter $voter,
        private ChatAccess $access,
        private ChatClientApiController $api,
        private ChatUserSettingsRepository $settings,
        private ChatServiceInterface $chat,
        private ChatPresence $presence,
        private ?ChatNotifier $notifier = null,
        private ?ChatReferences $references = null,
        private ?ChatIdempotency $idempotency = null,
        private ?ChatQuickReplyRepository $quickReplies = null,
        private ?ChatSidebar $sidebar = null,
        #[Autowire(service: 'limiter.nowo_chat_typing')]
        private ?RateLimiterFactoryInterface $typingLimiter = null,
        #[Autowire(service: 'limiter.nowo_chat_buzz')]
        private ?RateLimiterFactoryInterface $buzzLimiter = null,
        #[Autowire(service: 'limiter.nowo_chat_buzz_global')]
        private ?RateLimiterFactoryInterface $buzzGlobalLimiter = null,
        private ClockInterface $clock = new Clock(),
    ) {
    }

    /**
     * The caller's own state, as their dock shows it, and the values the writes accept. `sidebar` is null unless
     * `web_ui.sidebar.state_storage: person`.
     *
     * @return JsonResponse `{status, autoReply, settings, sidebar, options}` (2.38: `options.sidebarKeys`)
     */
    #[Route('/person', name: 'person', methods: ['GET'])]
    public function person(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        $mine = $this->settings->forUser($call->principal->user);

        return $this->json([
            'status'    => $mine->statusView($this->clock->now()),
            'autoReply' => $mine->autoReplyView(),
            'settings'  => $mine->preferences(),
            'sidebar'   => $this->sidebar?->storesStateForPerson() === true ? $mine->getSidebarState() : null,
            'options'   => [
                'statuses'      => ChatUserSettings::STATUSES,
                'clearAfter'    => ChatUserSettings::CLEAR_AFTER,
                'autoReplyWhen' => ChatUserSettings::AUTO_REPLY_WHEN,
                'sounds'        => ChatUserSettings::SOUNDS,
                'sendKeys'      => ChatUserSettings::SEND_KEYS,
                'settingKeys'   => array_keys(ChatUserSettings::PREFERENCE_KEYS),
                'sidebarModes'  => ChatUserSettings::SIDEBAR_MODES,
                // 2.38 (spec 023): the section keys PATCH person/sidebar accepts for this person now (ChatSidebar::foldableKeys():
                // `recent`, `conversations` and the host's collapsible sections; a provider that depends on the context
                // reads the request's ChatClientCall::ATTRIBUTE). [] without the sidebar.
                'sidebarKeys' => $this->sidebar instanceof ChatSidebar ? $this->sidebar->foldableKeys($call->principal->user) : [],
            ],
        ]);
    }

    /**
     * Sets the caller's status (the dock's status menu): `{status, text?, emoji?, clearAfter?}`, the dock's values and
     * lengths (`422 invalid_status`). The person's direct contacts and devices get it live, as from the dock.
     *
     * @return JsonResponse `{status: {status, text, emoji, expiresAt}, replayed}`
     */
    #[Route('/person/status', name: 'person_status', methods: ['PUT'])]
    public function status(Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $data                       = $this->body($request, self::STATUS_FIELDS);
        $status                     = $data['status'] ?? null;
        $text                       = $data['text'] ?? null;
        $emoji                      = $data['emoji'] ?? null;
        $after                      = $data['clearAfter'] ?? 'never';
        $invalid                    = new ChatApiException('invalid_status', Response::HTTP_UNPROCESSABLE_ENTITY);
        if (!is_string($status) || !is_string($after) || ($text !== null && !is_string($text)) || ($emoji !== null && !is_string($emoji))) {
            throw $invalid;
        }
        $user = $call->principal->user;
        $now  = $this->clock->now();
        try {
            $expiry = ChatUserSettings::statusExpiry($after, $now);
        } catch (InvalidArgumentException) {
            throw $invalid;
        }
        [, $replayed] = $this->ownWrite($call, $idempotency, $key, 'status', $data, $invalid, static function (ChatUserSettings $row) use ($status, $text, $emoji, $expiry): void {
            // @igor-ignore - the caller's own settings row (a Doctrine entity), not a shared worker service.
            $row->setStatus($status, $text, $emoji, $expiry);
        });
        $own = $this->settings->forUser($user)->statusView($now);
        if (!$replayed) {
            // The dock's signal: the direct contacts see what a viewer may see, the person's devices the full status.
            $visible = ChatPresence::forViewer($this->presence->statusOf([$user])[$user->getChatPublicId()] ?? null, true);
            $this->notifier?->statusChanged($user, $visible, $own, $this->directPeers($user));
        }
        $this->guard->written($request, $call, ChatClientApiWriteEvent::STATUS, '', null, $replayed);

        return $this->json(['status' => $own, 'replayed' => $replayed]);
    }

    /**
     * Sets the caller's automatic reply (the dock's): `{enabled, text, when, from?, until?, mentions}` (`422
     * invalid_auto_reply`; `422 card_not_allowed` for a typed card in the text).
     *
     * @return JsonResponse `{autoReply, replayed}`
     */
    #[Route('/person/auto-reply', name: 'person_auto_reply', methods: ['PUT'])]
    public function autoReply(Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $data                       = $this->body($request, self::AUTO_REPLY_FIELDS);
        $invalid                    = new ChatApiException('invalid_auto_reply', Response::HTTP_UNPROCESSABLE_ENTITY);
        $enabled                    = $data['enabled'] ?? false;
        $mentions                   = $data['mentions'] ?? false;
        $text                       = $data['text'] ?? null;
        $when                       = $data['when'] ?? 'status';
        if (!is_bool($enabled) || !is_bool($mentions) || ($text !== null && !is_string($text)) || !is_string($when)) {
            throw $invalid;
        }
        $from  = self::date($data['from'] ?? null, $invalid);
        $until = self::date($data['until'] ?? null, $invalid);
        // The dock's rule since 2.16 (audit ZJK-1): an automatic reply holds no typed card.
        if ($text !== null && $this->references instanceof ChatReferences && $this->references->cardTokens($text) !== []) {
            throw new ChatApiException(ChatReferences::CARD_NOT_ALLOWED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        [, $replayed] = $this->ownWrite($call, $idempotency, $key, 'auto-reply', $data, $invalid, static function (ChatUserSettings $row) use ($enabled, $text, $when, $from, $until, $mentions): void {
            // @igor-ignore - the caller's own settings row (a Doctrine entity), not a shared worker service.
            $row->setAutoReply($enabled, $text, $when, $from, $until, $mentions);
        });
        $this->guard->written($request, $call, ChatClientApiWriteEvent::AUTO_REPLY, '', null, $replayed);

        return $this->json(['autoReply' => $this->settings->forUser($call->principal->user)->autoReplyView(), 'replayed' => $replayed]);
    }

    /**
     * Changes one or more of the caller's chat settings (ChatUserSettings::PREFERENCE_KEYS), all or nothing (`422
     * invalid_setting`: nothing stored). The person's other tabs and devices apply them at once, as from the dock.
     *
     * @return JsonResponse `{settings, replayed}` every setting after the change
     */
    #[Route('/person/settings', name: 'person_settings', methods: ['PATCH'])]
    public function settings(Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $invalid                    = new ChatApiException('invalid_setting', Response::HTTP_UNPROCESSABLE_ENTITY);
        $data                       = $this->body($request, null);
        if ($data === []) {
            throw $invalid;
        }
        foreach (array_keys($data) as $setting) {
            if (!array_key_exists((string) $setting, ChatUserSettings::PREFERENCE_KEYS)) {
                throw $invalid;
            }
        }
        [, $replayed] = $this->ownWrite($call, $idempotency, $key, 'settings', $data, $invalid, static function (ChatUserSettings $row) use ($data): void {
            foreach ($data as $setting => $value) {
                // @igor-ignore - the caller's own settings row (a Doctrine entity), not a shared worker service.
                $row->applyPreference((string) $setting, $value);
            }
        });
        $user        = $call->principal->user;
        $preferences = $this->settings->forUser($user)->preferences();
        if (!$replayed) {
            $this->notifier?->preferencesChanged($user, $preferences);
        }
        $this->guard->written($request, $call, ChatClientApiWriteEvent::SETTINGS, '', null, $replayed);

        return $this->json(['settings' => $preferences, 'replayed' => $replayed]);
    }

    /**
     * Stores the caller's sidebar state, as the dock's `PATCH sidebar/state` (`web_ui.sidebar.state_storage: person`;
     * 404 otherwise): `{collapsed?: {key: bool}, mode?: "recent"|"unread"}` merged into the stored state.
     *
     * @return JsonResponse `{sidebar: {collapsed, mode}, replayed}`
     */
    #[Route('/person/sidebar', name: 'person_sidebar', methods: ['PATCH'])]
    public function sidebar(Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $sidebar                    = $this->sidebar;
        if (!$sidebar instanceof ChatSidebar || !$sidebar->storesStateForPerson()) {
            $this->guard->notFound($request, $call);
        }
        $data    = $this->body($request, self::SIDEBAR_FIELDS);
        $invalid = new ChatApiException('invalid_sidebar_state', Response::HTTP_UNPROCESSABLE_ENTITY);
        $sent    = $data['collapsed'] ?? [];
        $mode    = $data['mode'] ?? null;
        if (!is_array($sent) || ($sent !== [] && array_is_list($sent)) || count($sent) > ChatUserSettings::SIDEBAR_STATE_MAX_KEYS || ($mode !== null && (!is_string($mode) || !in_array($mode, ChatUserSettings::SIDEBAR_MODES, true)))) {
            throw $invalid;
        }
        $user  = $call->principal->user;
        $keys  = $sent === [] ? [] : $sidebar->foldableKeys($user);
        $known = array_flip($keys);
        $folds = [];
        foreach ($sent as $section => $folded) {
            if (!isset($known[(string) $section]) || !is_bool($folded)) {
                throw $invalid;
            }
            $folds[(string) $section] = $folded;
        }
        $settings     = $this->settings;
        [, $replayed] = $this->recorded($idempotency, $call, $key, 'sidebar', $data, static function (Closure $claim, Closure $complete) use ($settings, $user, $folds, $mode, $keys): array {
            $settings->mergeSidebarState($user, $folds, $mode, $keys, $claim, static fn () => $complete([]));

            return [];
        });
        $this->guard->written($request, $call, ChatClientApiWriteEvent::SIDEBAR, '', null, $replayed);

        return $this->json(['sidebar' => $this->settings->forUser($user)->getSidebarState(), 'replayed' => $replayed]);
    }

    /**
     * The caller's quick replies, by title (at most 50). 404 without quick replies.
     *
     * @return JsonResponse `{quickReplies: [{id, title, body}]}`
     */
    #[Route('/person/quick-replies', name: 'person_quick_replies', methods: ['GET'])]
    public function quickReplies(Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request);
        $replies = $this->quickReplies;
        if (!$replies instanceof ChatQuickReplyRepository) {
            $this->guard->notFound($request, $call);
        }

        return $this->json(['quickReplies' => array_map(static fn (ChatQuickReply $reply): array => $reply->toArray(), $replies->forUser($call->principal->user))]);
    }

    /**
     * Adds a quick reply `{title, body}` (title ≤ 80, text ≤ 2000 characters; at most 50 per person, counted under the
     * person's row lock).
     *
     * @return JsonResponse `{quickReply, replayed}`: 201 (200 for a replay; `quickReply` null when it was removed since)
     */
    #[Route('/person/quick-replies', name: 'person_quick_reply_add', methods: ['POST'])]
    public function addQuickReply(Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $replies                    = $this->quickRepliesOr404($request, $call);
        $data                       = $this->body($request, self::QUICK_REPLY_FIELDS);
        [$title, $body]             = self::quickReplyFields($data);
        $user                       = $call->principal->user;
        $now                        = $this->clock->now();
        $settings                   = $this->settings;
        [$ids, $replayed]           = $this->recorded($idempotency, $call, $key, 'quick-reply-add', $data, static fn (Closure $claim, Closure $complete): array => $settings->locked($user, static function () use ($replies, $user, $title, $body, $now, $complete): array {
            // Under the person's row lock: two adds at once are counted one after the other. A plain read (audit
            // ZOX-v-M1: a locking read takes shared gap locks on MySQL/MariaDB and two first adds of different people
            // deadlock on their inserts).
            if (count($replies->forUser($user)) >= ChatQuickReply::MAX_PER_USER) {
                throw new InvalidArgumentException('too_many_quick_replies');
            }
            $ids = [(string) $replies->insertInUnit(new ChatQuickReply($user, $title, $body, $now))];
            $complete($ids);

            return $ids;
        }, $claim));
        $reply = isset($ids[0]) ? $replies->findOwned($user, (int) $ids[0]) : null;
        $this->guard->written($request, $call, ChatClientApiWriteEvent::QUICK_REPLY_ADD, '', null, $replayed);

        return $this->json(['quickReply' => $reply?->toArray(), 'replayed' => $replayed], $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * Changes one of the caller's quick replies `{title, body}`; another person's or an unknown id is the audited 404.
     *
     * @return JsonResponse `{quickReply, replayed}`
     */
    #[Route('/person/quick-replies/{id}', name: 'person_quick_reply_edit', requirements: ['id' => self::ID], methods: ['PATCH'])]
    public function editQuickReply(string $id, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $replies                    = $this->quickRepliesOr404($request, $call);
        $user                       = $call->principal->user;
        $replyId                    = (int) $id;
        $data                       = $this->body($request, self::QUICK_REPLY_FIELDS);
        [$title, $body]             = self::quickReplyFields($data);
        $this->writing(static fn (): ChatQuickReply => new ChatQuickReply($user, $title, $body));
        if (!$replies->findOwned($user, $replyId) instanceof ChatQuickReply) {
            $this->guard->notFound($request, $call);
        }
        $settings     = $this->settings;
        [, $replayed] = $this->ownQuickReply($request, $call, fn (): array => $this->recorded($idempotency, $call, $key, 'quick-reply-edit:' . $replyId, $data, static fn (Closure $claim, Closure $complete): array => $settings->locked($user, static function () use ($replies, $user, $replyId, $title, $body, $complete): array {
            // Read again under the lock: a delete committed meanwhile is a 404.
            $reply = $replies->lockOwned($user, $replyId) ?? throw new InvalidArgumentException('not_found');
            $reply->change($title, $body);
            $complete([(string) $replyId]);

            return [(string) $replyId];
        }, $claim)));
        $this->guard->written($request, $call, ChatClientApiWriteEvent::QUICK_REPLY_EDIT, '', null, $replayed);

        return $this->json(['quickReply' => $replies->findOwned($user, $replyId)?->toArray(), 'replayed' => $replayed]);
    }

    /**
     * Removes one of the caller's quick replies; another person's or an unknown id is the audited 404.
     *
     * @return JsonResponse `{deleted: true, replayed}`
     */
    #[Route('/person/quick-replies/{id}', name: 'person_quick_reply_remove', requirements: ['id' => self::ID], methods: ['DELETE'])]
    public function removeQuickReply(string $id, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $replies                    = $this->quickRepliesOr404($request, $call);
        $user                       = $call->principal->user;
        $replyId                    = (int) $id;
        $scoped                     = $this->scopedKey($call, 'quick-reply-remove:' . $replyId, $key);
        $hash                       = ChatIdempotency::hash(['client:person:quick-reply-remove', $replyId]);
        // A retry after the first delete committed replays; anything else must be the caller's own quick reply now.
        if (!$this->writing(static fn (): bool => $idempotency->hasRun($user, $scoped, $hash)) && !$replies->findOwned($user, $replyId) instanceof ChatQuickReply) {
            $this->guard->notFound($request, $call);
        }
        $settings     = $this->settings;
        [, $replayed] = $this->ownQuickReply($request, $call, fn (): array => $this->writing(static fn (): array => $idempotency->runRecorded($user, $scoped, $hash, static fn (Closure $claim, Closure $complete): array => $settings->locked($user, static function () use ($replies, $user, $replyId, $complete): array {
            // @igor-ignore - removes one database row in the unit; the repository keeps no state.
            $replies->removeInUnit($replies->lockOwned($user, $replyId) ?? throw new InvalidArgumentException('not_found'));
            $complete([(string) $replyId]);

            return [(string) $replyId];
        }, $claim))));
        $this->guard->written($request, $call, ChatClientApiWriteEvent::QUICK_REPLY_REMOVE, '', null, $replayed);

        return $this->json(['deleted' => true, 'replayed' => $replayed]);
    }

    /**
     * "Close all read" in the request's context: closes, in the caller's own list only, every conversation visible in
     * the request's context without unread messages (ChatClientApiController::closeReadCandidates(), the dock's rule).
     *
     * @return JsonResponse `{closed, replayed}` (a replay: the first request's count)
     */
    #[Route('/conversations/close-read', name: 'close_read', methods: ['POST'])]
    public function closeRead(Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $chat                       = $this->chat;
        if (!$chat instanceof ChatService) {
            $this->guard->notFound($request, $call); // @codeCoverageIgnore
        }
        $user               = $call->principal->user;
        $api                = $this->api;
        [$count, $replayed] = $this->recorded($idempotency, $call, $key, 'close-read', [], static function (Closure $claim, Closure $complete) use ($api, $call, $chat, $user): array {
            $candidates = $api->closeReadCandidates($call);
            $count      = [(string) count($candidates)];
            $chat->archiveWith($user, $candidates, true, $claim, static fn () => $complete($count));

            return $count;
        });
        if (!$replayed) {
            $this->notifier?->listChanged($user);
        }
        $this->guard->written($request, $call, ChatClientApiWriteEvent::CLOSE_READ, '', null, $replayed);

        return $this->json(['closed' => (int) ($count[0] ?? 0), 'replayed' => $replayed]);
    }

    /**
     * "Is typing": ephemeral, never stored, no `Idempotency-Key`. The person's typing budget (the dock's, same key)
     * instead of the action and write budgets; over it the ping is dropped (`sent: false`), as the dock. Within it the
     * conversation must be visible in the request's context (else the audited 404); one the caller may read but not
     * write drops the ping too (`sent: false`, no denial: the dock's typing never refuses). The signal goes to the
     * people who may read that conversation only.
     *
     * @return JsonResponse `{ok: true, sent}`
     */
    #[Route('/conversations/{uuid}/typing', name: 'typing', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function typing(string $uuid, Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_TYPING);
        if (!$this->api->offersMessageWrites($call)) {
            $this->guard->notFound($request, $call);
        }
        $user = $call->principal->user;
        // The dock's order: the budget before any database read; over it the ping is dropped.
        if ($this->typingLimiter instanceof RateLimiterFactoryInterface && !$this->typingLimiter->create('nowo_chat_typing_' . $user->getChatPublicId())->consume()->isAccepted()) {
            return $this->json(['ok' => true, 'sent' => false]);
        }
        $conversation = $this->conversation($request, $call, $uuid);
        if (!$this->voter->decide(ChatVoter::SEND, $conversation, $user)) {
            // Visible but read-only (a channel's write policy): nothing to signal, and nothing to refuse.
            return $this->json(['ok' => true, 'sent' => false]);
        }
        $this->notifier?->typing($conversation, $user);

        return $this->json(['ok' => true, 'sent' => true]);
    }

    /**
     * Buzz, as the dock's: a direct conversation visible in the request's context (404), where the caller may write
     * (`403 read_only`), direct only (`422 buzz_direct_only`), the dock's buzz budgets (`429 buzz_too_soon`; a replay
     * spends none). Needs an `Idempotency-Key`.
     *
     * @return JsonResponse `{message, replayed}`: 201 (200 for a replay)
     */
    #[Route('/conversations/{uuid}/buzz', name: 'buzz', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function buzz(string $uuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $chat                       = $this->chat;
        if (!$chat instanceof ChatService) {
            $this->guard->notFound($request, $call); // @codeCoverageIgnore
        }
        $user         = $call->principal->user;
        $conversation = $this->conversation($request, $call, $uuid);
        if (!$this->voter->decide(ChatVoter::SEND, $conversation, $user)) {
            throw new ChatApiException('read_only', Response::HTTP_FORBIDDEN);
        }
        // A buzz is a person-to-person nudge: never a channel- or support-wide alarm.
        if (!$conversation->isDirect()) {
            throw new ChatApiException('buzz_direct_only', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $scoped = $this->scopedKey($call, 'buzz:' . $conversation->getUuid(), $key);
        $hash   = ChatIdempotency::hash(['client:person:buzz', $conversation->getUuid()]);
        if (!$this->writing(static fn (): bool => $idempotency->hasRun($user, $scoped, $hash))) {
            $this->spendBuzz($user, $conversation);
        }
        [$messages, $replayed] = $this->writing(static fn (): array => $idempotency->run($user, $scoped, $hash, static fn (Closure $before, Closure $after): array => [$chat->buzzWith($user, $conversation, $before, $after)]));
        $message               = $messages[0] ?? null;
        $this->guard->written($request, $call, ChatClientApiWriteEvent::BUZZ, $conversation->getUuid(), $message?->getUuid(), $replayed);

        return $this->json([
            'message'  => $message instanceof ChatMessage ? ($this->api->presentMessagesFor($call, [$message])[0] ?? null) : null,
            'replayed' => $replayed,
        ], $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * The dock's two buzz budgets, under the dock's keys (`429 buzz_too_soon` with `Retry-After`).
     */
    private function spendBuzz(ChatUserInterface $user, ChatConversation $conversation): void
    {
        $limits = [];
        if ($this->buzzGlobalLimiter instanceof RateLimiterFactoryInterface) {
            $limits[] = $this->buzzGlobalLimiter->create('nowo_chat_buzz_global_' . $user->getChatPublicId())->consume();
        }
        if ($this->buzzLimiter instanceof RateLimiterFactoryInterface) {
            $limits[] = $this->buzzLimiter->create('nowo_chat_buzz_' . $user->getChatPublicId() . '_' . $conversation->getUuid())->consume();
        }
        $refused = array_values(array_filter($limits, static fn (RateLimit $limit): bool => !$limit->isAccepted()));
        if ($refused !== []) {
            $now   = $this->clock->now()->getTimestamp();
            $retry = max(array_map(static fn (RateLimit $limit): int => max(1, $limit->getRetryAfter()->getTimestamp() - $now), $refused));

            throw new ChatApiException('buzz_too_soon', Response::HTTP_TOO_MANY_REQUESTS, null, '', [], ['Retry-After' => (string) $retry]);
        }
    }

    /**
     * A write of the person's settings row (status, automatic reply, settings) under its row lock, with the key's claim
     * first and its completion last; the entity's refusal is `$invalid`.
     *
     * @param array<array-key, mixed> $data The body (the request hash)
     * @param Closure(ChatUserSettings): void $change
     *
     * @return array{list<string>, bool}
     */
    private function ownWrite(ChatClientCall $call, ChatIdempotency $idempotency, string $key, string $route, array $data, ChatApiException $invalid, Closure $change): array
    {
        $user = $call->principal->user;
        try {
            // Checked first on unsaved defaults: a refusal never leaves a half-changed row in the entity manager.
            $change(new ChatUserSettings($user));
        } catch (InvalidArgumentException) {
            throw $invalid;
        }
        $settings = $this->settings;
        try {
            return $this->recorded($idempotency, $call, $key, $route, $data, static fn (Closure $claim, Closure $complete): array => $settings->locked($user, static function (ChatUserSettings $row) use ($change, $complete): array {
                $change($row);
                $complete([]);

                return [];
            }, $claim));
        } catch (ChatApiException $refused) {
            if ($refused->getMessage() === 'invalid_request') {
                throw $invalid;
            }

            throw $refused;
        }
    }

    /**
     * Runs a keyed write whose result is recorded (ChatIdempotency::runRecorded()), scoped to the token, the context and
     * the route; the request hash covers the route and the body.
     *
     * @param array<array-key, mixed> $data
     * @param Closure(Closure(): bool, Closure(list<string>): void): list<string> $write
     *
     * @return array{list<string>, bool}
     */
    private function recorded(ChatIdempotency $idempotency, ChatClientCall $call, string $key, string $route, array $data, Closure $write): array
    {
        $user   = $call->principal->user;
        $scoped = $this->scopedKey($call, $route, $key);
        $hash   = ChatIdempotency::hash(['client:person:' . $route, $data]);

        return $this->writing(static fn (): array => $idempotency->runRecorded($user, $scoped, $hash, $write));
    }

    /**
     * A quick reply write: a quick reply gone meanwhile (read again under the lock) is the audited 404.
     *
     * @param Closure(): array{list<string>, bool} $write
     *
     * @return array{list<string>, bool}
     */
    private function ownQuickReply(Request $request, ChatClientCall $call, Closure $write): array
    {
        try {
            return $write();
        } catch (ChatApiException $refused) {
            if ($refused->getMessage() === 'not_found') {
                $this->guard->notFound($request, $call);
            }

            throw $refused;
        }
    }

    /**
     * Runs a write, answering the refusals of the entities and services as 422 with their codes (`not_found`: 404;
     * an entity's own message: `invalid_request`, mapped by the caller).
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

            throw match ($code) {
                'not_found'                                                             => new ChatApiException('not_found', Response::HTTP_NOT_FOUND, $refused),
                'idempotency_mismatch', 'too_many_quick_replies', 'invalid_quick_reply' => new ChatApiException($code, Response::HTTP_UNPROCESSABLE_ENTITY, $refused),
                default                                                                 => new ChatApiException('invalid_request', Response::HTTP_UNPROCESSABLE_ENTITY, $refused),
            };
        }
    }

    /**
     * The checks of every person write: `chat:write`, `client_api.writes` (404 otherwise), the action and write
     * budgets, ChatKit's idempotency service, and the required `Idempotency-Key`.
     *
     * @return array{ChatClientCall, ChatIdempotency, string}
     */
    private function writer(Request $request): array
    {
        $call        = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $idempotency = $this->idempotency;
        if (!$idempotency instanceof ChatIdempotency || !$this->api->offersMessageWrites($call)) {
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

    /** The quick replies (404 without them). */
    private function quickRepliesOr404(Request $request, ChatClientCall $call): ChatQuickReplyRepository
    {
        $replies = $this->quickReplies;
        if (!$replies instanceof ChatQuickReplyRepository) {
            $this->guard->notFound($request, $call);
        }

        return $replies;
    }

    /**
     * The title and text of a quick reply body (`422 invalid_quick_reply` when not strings; the entity checks them).
     *
     * @param array<string, mixed> $data
     *
     * @return array{string, string}
     */
    private static function quickReplyFields(array $data): array
    {
        $title = $data['title'] ?? null;
        $body  = $data['body'] ?? null;
        if (!is_string($title) || !is_string($body)) {
            throw new ChatApiException('invalid_quick_reply', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return [$title, $body];
    }

    /**
     * A date of the automatic reply: null or `""` is none; a string the parser cannot read is `$invalid`.
     */
    private static function date(mixed $value, ChatApiException $invalid): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $parsed = is_string($value) ? date_create_immutable($value) : false;

        return $parsed instanceof DateTimeImmutable ? $parsed : throw $invalid;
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

    /**
     * People with a direct conversation with the person, still reachable (the dock's status recipients).
     *
     * @return list<ChatUserInterface>
     */
    private function directPeers(ChatUserInterface $user): array
    {
        $peerIds = $this->conversations->findDirectPeerIds($user);

        return array_values(array_filter($peerIds === [] ? [] : $this->access->usersByIds($peerIds), $this->access->isReachable(...)));
    }

    /**
     * The JSON object of the body: at most {@see self::MAX_BODY_BYTES} (400 `invalid_json` otherwise); with `$fields`,
     * no other field (422 `unsupported_field`).
     *
     * @param list<string>|null $fields
     *
     * @return array<string, mixed>
     */
    private function body(Request $request, ?array $fields): array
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
        if ($fields !== null) {
            foreach (array_keys($data) as $field) {
                if (!in_array($field, $fields, true)) {
                    throw new ChatApiException('unsupported_field', Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }
        }

        /** @var array<string, mixed> $object */
        $object = $data;

        return $object;
    }

    /**
     * The stored key: the client's key scoped to the token, the request's context and the route, with the client
     * prefix the dock refuses.
     */
    private function scopedKey(ChatClientCall $call, string $route, string $key): string
    {
        return ChatIdempotency::CLIENT_PREFIX . hash('sha256', 'person:' . $route . "\n" . $call->principal->tokenId . "\n" . ($call->contextKey ?? '') . "\n" . $key);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
