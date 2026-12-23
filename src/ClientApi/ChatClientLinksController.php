<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Closure;
use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Card\ChatCards;
use Nowo\ChatKitBundle\Contract\ChatLinkPreviewProviderInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\LinkPreview\ChatLinkPreviewUrls;
use Nowo\ChatKitBundle\LinkPreview\NullLinkPreviewProvider;
use Nowo\ChatKitBundle\Model\ChatCardText;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatLinkPreview;
use Nowo\ChatKitBundle\Repository\ChatConversationLinkRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function explode;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function max;
use function parse_url;
use function rawurlencode;
use function strlen;
use function urldecode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.35 (client API v1, links and composer): what the web dock offers around links and the composer, under
 * `<prefix>/chat/v1` like ChatClientApiController (same guard, budgets, audited 404s, `Cache-Control: no-store,
 * private`):
 *
 * - `GET conversations/{uuid}/pinned-links` (`chat:read`) and `POST conversations/{uuid}/pinned-links`, `PATCH|DELETE
 *   conversations/{uuid}/pinned-links/{linkUuid}` (`chat:write`, `Idempotency-Key`): the dock's ChatLinksController
 *   rules — the conversation visible in the request's context, ChatVoter::SEND and ChatAccess::canManageLinks() (403
 *   `links_forbidden`), ChatLinks' validation, limit, events and `links` signal;
 * - `GET link-previews?url=…` (`chat:read`, `client_api.link_previews`): the host's ChatLinkPreviewProviderInterface for
 *   the token's person, the shared URL rule (ChatLinkPreviewUrls) and batch of 10 (ChatKit fetches nothing);
 * - `GET conversations/{uuid}/host-entries` (`chat:read`, `client_api.host_entries`): the host's composer actions and
 *   message menu slots with the host page each one opens (`path`), asked with ChatComposerScope::$api true.
 *
 * Keyed pinned link writes claim the key as the unit's first statement and lock the conversation row (ChatLinks).
 * Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientLinksController
{
    /** Largest JSON body of a pinned link write (bytes): a URL of 2048 characters fully `\uXXXX`-escaped fits. */
    public const int MAX_BODY_BYTES = 16_384;

    /** Fields of a pinned link write. */
    public const array LINK_FIELDS = ['url', 'title'];

    /** Distinct URLs of one `GET link-previews` (the dock's batch). */
    public const int PREVIEWS_MAX = ChatLinkPreviewUrls::MAX_PER_REQUEST;

    /** Longest URL `GET link-previews` passes to the provider (bytes), as the dock. */
    public const int PREVIEW_URL_MAX_LENGTH = ChatLinkPreviewUrls::MAX_LENGTH;

    /** Query parameters `GET link-previews` reads at most before it refuses the request. */
    private const int PREVIEW_PARAMETERS_MAX = 50;

    /** The pinned link routes' path requirements. */
    private const array LINK_REQUIREMENTS = ['uuid' => ChatClientApiController::UUID, 'linkUuid' => ChatClientApiController::UUID];

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatConversationLinkRepository $pinned Pinned links by uuid
     * @param ChatLinks $links Pinned links (`links.enabled`, validation, limit, events, the `links` signal)
     * @param ChatAccess $access Who manages the pinned links
     * @param ChatVoter $voter The dock's rules (SEND)
     * @param ChatClientApiController $api Whether writes are offered
     * @param ChatLinkPreviewProviderInterface $linkPreviews The host's link previews (NullLinkPreviewProvider: none)
     * @param ChatIdempotency|null $idempotency The writes' `Idempotency-Key`; null: no write route
     * @param ChatCards|null $cards The host's composer actions and menu slots
     * @param ChatReferences|null $references Keys a slash alias may not take
     * @param RateLimiterFactoryInterface|null $slotsLimiter The dock's slots budget (the reference limiter, its own key)
     * @param bool $hostEntries `client_api.host_entries`
     * @param ClockInterface $clock The `Retry-After` seconds
     * @param bool $linkPreviewsEnabled `client_api.link_previews`
     * @param LoggerInterface|null $logger Where a failing link preview provider is reported
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatConversationRepository $conversations,
        private ChatConversationLinkRepository $pinned,
        private ChatLinks $links,
        private ChatAccess $access,
        private ChatVoter $voter,
        private ChatClientApiController $api,
        private ChatLinkPreviewProviderInterface $linkPreviews,
        private ?ChatIdempotency $idempotency = null,
        private ?ChatCards $cards = null,
        private ?ChatReferences $references = null,
        #[Autowire(service: 'limiter.nowo_chat_reference')]
        private ?RateLimiterFactoryInterface $slotsLimiter = null,
        private bool $hostEntries = false,
        private ClockInterface $clock = new Clock(),
        private bool $linkPreviewsEnabled = false,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Whether the host entries route answers (`me.features.hostEntries`): `client_api.host_entries` on and a card,
     * composer action or menu slot provider.
     */
    public function hostEntriesOffered(): bool
    {
        return $this->hostEntries && $this->cards?->hasSlots() === true;
    }

    /**
     * Whether `GET link-previews` answers (`me.features.linkPreviews`): `client_api.link_previews` on and a provider
     * aliased by the host.
     */
    public function linkPreviewsOffered(): bool
    {
        return $this->linkPreviewsEnabled && !$this->linkPreviews instanceof NullLinkPreviewProvider;
    }

    /**
     * The conversation's pinned links (oldest first), whether the caller may manage them through this API now and the
     * limit. 404 while `links.enabled` is off.
     *
     * @return JsonResponse `{links, canManage, max}`
     */
    #[Route('/conversations/{uuid}/pinned-links', name: 'pinned_links', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function pinnedLinks(string $uuid, Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        if (!$this->links->isEnabled()) {
            $this->guard->notFound($request, $call);
        }

        return $this->json($this->state($call, $this->conversation($request, $call, $uuid)));
    }

    /**
     * Pins a link `{url, title?}`, as the dock: 403 `links_forbidden`, 422 `invalid_link_url`, `invalid_link_title`,
     * `too_many_links` (counted again under the conversation's row lock).
     *
     * @return JsonResponse `{link, links, canManage, max, replayed}`: 201 (200 for a replay; `link` null when removed since)
     */
    #[Route('/conversations/{uuid}/pinned-links', name: 'pinned_link_add', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function addPinnedLink(string $uuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $conversation               = $this->manageable($request, $call, $uuid);
        [$url, $title, $data]       = $this->linkBody($request);
        $user                       = $call->principal->user;
        $links                      = $this->links;
        [$ids, $replayed]           = $this->written($request, $call, fn (): array => $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            self::scopedKey($call, $conversation, 'add', $key),
            ChatIdempotency::hash(['client:pinned-link:add', $conversation->getUuid(), $data]),
            // @igor-ignore - a database write through a stateless service, not worker state.
            static fn (Closure $claim, Closure $complete): array => [$links->add($user, $conversation, $url, $title, $claim, $complete)->getUuid()],
        )));
        $link = isset($ids[0]) ? $this->pinned->findOneInConversation($conversation, $ids[0]) : null;
        $this->guard->written($request, $call, ChatClientApiWriteEvent::PINNED_LINK_ADD, $conversation->getUuid(), null, $replayed);

        return $this->json(['link' => $link instanceof ChatConversationLink ? $this->links->presentPinned($link) : null] + $this->state($call, $conversation) + ['replayed' => $replayed], $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * Changes a pinned link `{url, title?}`; another conversation's or an unknown link (or one removed meanwhile, read
     * again under the conversation's row lock) is the audited 404.
     *
     * @return JsonResponse `{link, links, canManage, max, replayed}`
     */
    #[Route('/conversations/{uuid}/pinned-links/{linkUuid}', name: 'pinned_link_edit', requirements: self::LINK_REQUIREMENTS, methods: ['PATCH'])]
    public function editPinnedLink(string $uuid, string $linkUuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $conversation               = $this->manageable($request, $call, $uuid);
        $link                       = $this->pinnedLink($request, $call, $conversation, $linkUuid);
        [$url, $title, $data]       = $this->linkBody($request);
        $user                       = $call->principal->user;
        $links                      = $this->links;
        [, $replayed]               = $this->written($request, $call, fn (): array => $this->writing(static fn (): array => $idempotency->runRecorded(
            $user,
            self::scopedKey($call, $conversation, 'edit:' . $linkUuid, $key),
            ChatIdempotency::hash(['client:pinned-link:edit', $conversation->getUuid(), $linkUuid, $data]),
            static function (Closure $claim, Closure $complete) use ($links, $user, $link, $url, $title, $linkUuid): array {
                // @igor-ignore - a database write through a stateless service, not worker state.
                $links->update($user, $link, $url, $title, $claim, $complete);

                return [$linkUuid];
            },
        )));
        $current = $this->pinned->findOneInConversation($conversation, $linkUuid);
        $this->guard->written($request, $call, ChatClientApiWriteEvent::PINNED_LINK_EDIT, $conversation->getUuid(), null, $replayed);

        return $this->json(['link' => $current instanceof ChatConversationLink ? $this->links->presentPinned($current) : null] + $this->state($call, $conversation) + ['replayed' => $replayed]);
    }

    /**
     * Removes a pinned link; another conversation's or an unknown link is the audited 404 (a retry of a removal that
     * committed replays).
     *
     * @return JsonResponse `{links, canManage, max, replayed}`
     */
    #[Route('/conversations/{uuid}/pinned-links/{linkUuid}', name: 'pinned_link_remove', requirements: self::LINK_REQUIREMENTS, methods: ['DELETE'])]
    public function removePinnedLink(string $uuid, string $linkUuid, Request $request): JsonResponse
    {
        [$call, $idempotency, $key] = $this->writer($request);
        $conversation               = $this->manageable($request, $call, $uuid);
        $user                       = $call->principal->user;
        $scoped                     = self::scopedKey($call, $conversation, 'remove:' . $linkUuid, $key);
        $hash                       = ChatIdempotency::hash(['client:pinned-link:remove', $conversation->getUuid(), $linkUuid]);
        // A retry after the first removal committed replays; anything else must be a pinned link of this conversation now.
        $link         = $this->writing(static fn (): bool => $idempotency->hasRun($user, $scoped, $hash)) ? null : $this->pinnedLink($request, $call, $conversation, $linkUuid);
        $links        = $this->links;
        [, $replayed] = $this->written($request, $call, fn (): array => $this->writing(static fn (): array => $idempotency->runRecorded($user, $scoped, $hash, static function (Closure $claim, Closure $complete) use ($links, $user, $link, $linkUuid): array {
            // Only reached without a recorded run, so the link was read above.
            // @igor-ignore - a database write through a stateless service, not worker state.
            $links->remove($user, $link ?? throw new InvalidArgumentException('not_found'), $claim, $complete);

            return [$linkUuid];
        })));
        $this->guard->written($request, $call, ChatClientApiWriteEvent::PINNED_LINK_REMOVE, $conversation->getUuid(), null, $replayed);

        return $this->json($this->state($call, $conversation) + ['replayed' => $replayed]);
    }

    /**
     * The host's previews of up to 10 links for the token's person (the composer's links while writing, or any link the
     * client shows): `url` repeated (or `url[]`), each at most 500 bytes, `https?://` or root-relative, as the dock's
     * `GET link-previews`; other values are left out, more than 10 distinct values is 400 `too_many_urls`. Only the host's
     * ChatLinkPreviewProviderInterface is asked (ChatKit fetches nothing; what the provider does is the host's); keys it
     * was not asked are dropped; a provider that throws answers no previews (logged). 404 unless
     * `client_api.link_previews` is on and the host aliased a provider.
     *
     * @return JsonResponse `{previews: {url: {title, subtitle, badge}}}`
     */
    #[Route('/link-previews', name: 'link_previews', methods: ['GET'])]
    public function linkPreviews(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        if (!$this->linkPreviewsOffered()) {
            $this->guard->notFound($request, $call);
        }
        $urls = self::previewUrls($request);
        if ($urls === []) {
            return $this->json(['previews' => (object) []]);
        }
        try {
            $previews = array_intersect_key($this->linkPreviews->previews($call->principal->user, $urls), array_flip($urls));
        } catch (Throwable $exception) {
            // A provider written for the web may need the web session (absent here). Class names only: a provider's
            // message could hold ids or texts.
            $this->logger?->error('Chat link preview provider {provider} failed on the client API ({exception}).', ['provider' => $this->linkPreviews::class, 'exception' => $exception::class]);
            $previews = [];
        }

        return $this->json(['previews' => (object) array_map(static fn (ChatLinkPreview $preview): array => $preview->toArray(), $previews)]);
    }

    /**
     * The host's composer actions and message menu slots for the caller in the conversation, with the host page each
     * one opens (`path`, root-relative, with `conversation` set as the dock sets it). Composer actions only where the
     * caller may write through this API; menu slots with target `selection` are left out (their payload only exists in
     * the browser). `client_api.host_entries` on (404 otherwise); the dock's slots budget (429 `rate_limited`).
     *
     * @return JsonResponse `{composerActions: list<{key, label, icon, slash, path}>, menuSlots: list<{key, label, icon, target, cardTypes, ownOnly, path}>}`
     */
    #[Route('/conversations/{uuid}/host-entries', name: 'host_entries', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function hostEntries(string $uuid, Request $request): JsonResponse
    {
        $call  = $this->guard->authenticate($request);
        $cards = $this->cards;
        if (!$cards instanceof ChatCards || !$this->hostEntriesOffered()) {
            $this->guard->notFound($request, $call);
        }
        $conversation = $this->conversation($request, $call, $uuid);
        $user         = $call->principal->user;
        // The dock's budget of its slots route (audit ZCI-I3 / ZCI-v-I1: every provider is asked per request).
        $limit = $this->slotsLimiter?->create('nowo_chat_slots_' . $user->getChatPublicId())->consume();
        if ($limit instanceof RateLimit && !$limit->isAccepted()) {
            throw new ChatApiException('rate_limited', Response::HTTP_TOO_MANY_REQUESTS, headers: ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp())]);
        }
        $canSend = $this->api->offersMessageWrites($call) && $this->voter->decide(ChatVoter::SEND, $conversation, $user);
        $scope   = ChatCards::composerScope($user, $conversation, $canSend, $call->contextKey, true);
        $params  = ['conversation' => $conversation->getUuid()];
        $actions = [];
        foreach ($cards->composerActions($scope, $this->references?->typeKeys() ?? []) as $action) {
            $path = self::dialogPath($action['dialogUrl'], $params);
            if ($path !== null) {
                $actions[] = ['key' => $action['key'], 'label' => $action['label'], 'icon' => $action['icon'], 'slash' => $action['slash'], 'path' => $path];
            }
        }
        $slots = [];
        foreach ($cards->menuSlots($scope) as $slot) {
            $path = $slot['target'] === 'selection' ? null : self::dialogPath($slot['dialogUrl'], $params);
            if ($path !== null) {
                $slots[] = ['key' => $slot['key'], 'label' => $slot['label'], 'icon' => $slot['icon'], 'target' => $slot['target'], 'cardTypes' => $slot['cardTypes'], 'ownOnly' => $slot['ownOnly'], 'path' => $path];
            }
        }

        return $this->json(['composerActions' => $actions, 'menuSlots' => $slots]);
    }

    /**
     * A host page path with the given query parameters set (the dock's dialogUrl()): null when it is not a same-origin
     * path. The host's own query pairs are kept as written (names are not rewritten, as the dock's
     * URLSearchParams); pairs named like a given parameter are replaced. The fragment is dropped.
     *
     * @param array<string, string> $params
     */
    public static function dialogPath(string $base, array $params): ?string
    {
        $parts = ChatCardText::isPath($base) ? parse_url($base) : false;
        if (!is_array($parts) || !isset($parts['path']) || isset($parts['host']) || isset($parts['scheme'])) {
            return null;
        }
        $pairs = [];
        foreach (explode('&', $parts['query'] ?? '') as $pair) {
            if ($pair !== '' && !array_key_exists(urldecode(explode('=', $pair, 2)[0]), $params)) {
                $pairs[] = $pair;
            }
        }
        foreach ($params as $name => $value) {
            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }

        return $parts['path'] . '?' . implode('&', $pairs);
    }

    /**
     * The distinct URLs of `GET link-previews` that follow the dock's rule, in order (`url` repeated or `url[]`).
     *
     * @return list<string>
     */
    private static function previewUrls(Request $request): array
    {
        $given = [];
        $query = $request->server->getString('QUERY_STRING');
        $count = 0;
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            if (++$count > self::PREVIEW_PARAMETERS_MAX) {
                throw new ChatApiException('too_many_urls', Response::HTTP_BAD_REQUEST);
            }
            $parts = explode('=', $pair, 2);
            if (!in_array(urldecode($parts[0]), ['url', 'url[]'], true)) {
                continue;
            }
            $given[urldecode($parts[1] ?? '')] = true;
        }
        if (count($given) > self::PREVIEWS_MAX) {
            throw new ChatApiException('too_many_urls', Response::HTTP_BAD_REQUEST);
        }

        return array_values(array_filter(array_map('strval', array_keys($given)), ChatLinkPreviewUrls::accepts(...)));
    }

    /**
     * `{links, canManage, max}` of the conversation for the caller through this API.
     *
     * @return array{links: list<array<string, mixed>>, canManage: bool, max: int}
     */
    private function state(ChatClientCall $call, ChatConversation $conversation): array
    {
        return [
            'links'     => array_map($this->links->presentPinned(...), $this->links->pinned($conversation)),
            'canManage' => $this->api->offersMessageWrites($call) && $this->canManage($call, $conversation),
            'max'       => $this->links->maxPinned(),
        ];
    }

    /** The dock's rule: write access to the conversation and the right to manage its pinned links. */
    private function canManage(ChatClientCall $call, ChatConversation $conversation): bool
    {
        $user = $call->principal->user;

        return $this->voter->decide(ChatVoter::SEND, $conversation, $user) && $this->access->canManageLinks($conversation, $user, $this->links->channelMembersManage());
    }

    /** A conversation visible in the request's context whose pinned links the caller manages (403 `links_forbidden`). */
    private function manageable(Request $request, ChatClientCall $call, string $uuid): ChatConversation
    {
        $conversation = $this->conversation($request, $call, $uuid);
        if (!$this->canManage($call, $conversation)) {
            throw new ChatApiException('links_forbidden', Response::HTTP_FORBIDDEN);
        }

        return $conversation;
    }

    /** The pinned link of exactly this uuid in the conversation; else 404 (audited). */
    private function pinnedLink(Request $request, ChatClientCall $call, ChatConversation $conversation, string $linkUuid): ChatConversationLink
    {
        $link = $this->pinned->findOneInConversation($conversation, $linkUuid);
        if (!$link instanceof ChatConversationLink || $link->getUuid() !== $linkUuid) {
            $this->guard->notFound($request, $call);
        }

        return $link;
    }

    /**
     * The checks of every pinned link write: `chat:write`, `client_api.writes` (404 otherwise), the action and write
     * budgets, `links.enabled`, ChatKit's idempotency service, and the required `Idempotency-Key`.
     *
     * @return array{ChatClientCall, ChatIdempotency, string}
     */
    private function writer(Request $request): array
    {
        $call        = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $idempotency = $this->idempotency;
        if (!$idempotency instanceof ChatIdempotency || !$this->links->isEnabled() || !$this->api->offersMessageWrites($call)) {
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
     * The body of a pinned link write: a JSON object of at most {@see self::MAX_BODY_BYTES} (400 `invalid_json`), only
     * `url` (a string: 422 `invalid_link_url`) and `title` (a string or null: 422 `invalid_link_title`); 422
     * `unsupported_field` for any other field.
     *
     * @return array{string, string|null, array<string, mixed>}
     */
    private function linkBody(Request $request): array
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
        foreach (array_keys($data) as $field) {
            if (!in_array($field, self::LINK_FIELDS, true)) {
                throw new ChatApiException('unsupported_field', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        $url   = $data['url'] ?? null;
        $title = $data['title'] ?? null;
        if (!is_string($url)) {
            throw new ChatApiException('invalid_link_url', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($title !== null && !is_string($title)) {
            throw new ChatApiException('invalid_link_title', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var array<string, mixed> $object */
        $object = $data;

        return [$url, $title, $object];
    }

    /**
     * Runs a write; a link removed meanwhile (`not_found`, read again under the lock) is the audited 404.
     *
     * @param Closure(): array{list<string>, bool} $write
     *
     * @return array{list<string>, bool}
     */
    private function written(Request $request, ChatClientCall $call, Closure $write): array
    {
        try {
            return $write();
        } catch (ChatApiException $refused) {
            if ($refused->getCode() === Response::HTTP_NOT_FOUND) {
                $this->guard->notFound($request, $call);
            }

            throw $refused;
        }
    }

    /**
     * Runs a write, answering ChatLinks' and the key's refusals with their codes (`not_found` 404; `invalid_link_url`,
     * `invalid_link_title`, `too_many_links`, `idempotency_mismatch` 422).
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

            if ($code === 'not_found') {
                throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND, $refused);
            }

            throw new ChatApiException(in_array($code, ['invalid_link_url', 'invalid_link_title', 'too_many_links', 'idempotency_mismatch'], true) ? $code : 'invalid_request', Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
        }
    }

    /**
     * The stored key: the client's key scoped to the token, the request's context, the conversation and the route, with
     * the client prefix the dock refuses.
     */
    private static function scopedKey(ChatClientCall $call, ChatConversation $conversation, string $route, string $key): string
    {
        return ChatIdempotency::CLIENT_PREFIX . hash('sha256', 'pinned-link:' . $route . "\n" . $call->principal->tokenId . "\n" . ($call->contextKey ?? '') . "\n" . $conversation->getUuid() . "\n" . $key);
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
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
