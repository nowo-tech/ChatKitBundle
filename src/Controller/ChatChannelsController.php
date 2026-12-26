<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Controller;

use JsonException;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelExplorer;
use Nowo\ChatKitBundle\Channel\ChatChannelInput;
use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\Channel\ChatChannelSettingsLinks;
use Nowo\ChatKitBundle\ClientApi\ChatWebContext;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatCurrentUserPort;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

use function array_key_exists;
use function assert;
use function is_array;
use function is_string;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.19 (spec 010): the dock's routes for ChatKit-owned channels (session; `X-CSRF-TOKEN` on every change; 404 while
 * `channels.enabled` is false). The same ChatChannels facade as the client API v1 and MCP, origin `web`:
 *
 * - `GET /api/channels/scopes`: where the person may create channels (the Create dialog; 2.26.1: in the web context).
 * - 2.21 `GET /api/channels?q=&cursor=&limit=`: *Explore channels*; `POST /api/channels/{uuid|key}/join`: join one.
 * - `POST /api/channels`: create (`{name, description?, visibility?, scope?, members?: {people: [{uuid, role?}], groups:
 *   [{type, id}]}}`, optional `Idempotency-Key`) → 201 `{channel}` (200 on a replay).
 * - `GET|PATCH /api/channels/{uuid}`: the settings / change name, description, visibility (`version` → 409 on a stale one).
 *   2.46: the GET also answers `links` (the host's ChatChannelSettingsLinksInterface links) when a provider exists.
 * - `POST|DELETE /api/channels/{uuid}/archive`: archive for everyone / unarchive.
 * - 2.40 `DELETE /api/channels/{uuid}` (`{name}`: the channel's name typed again): into the trash;
 *   `GET /api/channels/trash?scope=&limit=`: the channels the person may restore; `POST /api/channels/{uuid}/restore`.
 * - `POST /api/channels/{uuid}/leave`.
 * - `GET|POST /api/channels/{uuid}/members`, `DELETE /api/channels/{uuid}/members/{ruleId}`,
 *   `POST /api/channels/{uuid}/members/{ruleId}/role`.
 * - `GET /api/channels/people`, `GET /api/channels/groups`: the member pickers (`scope` or `channel`, `q`; groups one
 *   level at a time with `parentType` / `parentId`).
 *
 * Unknown, invisible and out-of-scope channels are the same 404 (403 only for a channel the caller can see).
 */
#[Route('/api', name: 'nowo_chat_api_')]
final class ChatChannelsController extends AbstractController
{
    /**
     * @param ChatChannels $channels The facade
     * @param ChatAccess $access Reachability of the signed-in person
     * @param RateLimiterFactoryInterface $readLimiter The person's read budget
     * @param RateLimiterFactoryInterface $actionLimiter The person's action budget
     * @param int $maxRules `channels.max_rules_per_request`
     * @param ChatCurrentUserPort|null $currentUser Who the signed-in user is in the chat
     * @param ChatWebContext|null $webContext 2.24: the host's context narrows Explore
     * @param ChatChannelSettingsLinks|null $links 2.46: the host links of the settings
     */
    public function __construct(
        private readonly ChatChannels $channels,
        private readonly ChatAccess $access,
        #[Autowire(service: 'limiter.nowo_chat_read')]
        private readonly RateLimiterFactoryInterface $readLimiter,
        #[Autowire(service: 'limiter.nowo_chat_action')]
        private readonly RateLimiterFactoryInterface $actionLimiter,
        #[Autowire(param: 'nowo_chat_kit.channels.max_rules_per_request')]
        private readonly int $maxRules = 50,
        private readonly ?ChatCurrentUserPort $currentUser = null,
        private readonly ?ChatWebContext $webContext = null,
        private readonly ?ChatChannelSettingsLinks $links = null,
    ) {
    }

    /**
     * Where the person may create channels. 2.26.1 (ZNM-I2): with a ChatWebContextResolverInterface context, only the
     * scopes of that context (like Explore).
     *
     * @return JsonResponse `{scopes: [{key, default, canCreate, canCreatePublic}]}`
     */
    #[Route('/channels/scopes', name: 'channel_scopes', methods: ['GET'])]
    public function scopes(): JsonResponse
    {
        $user = $this->reader();

        return $this->json($this->channels->scopesIn($user, $this->webContext?->keyFor($user)));
    }

    /**
     * 2.21 (*Explore channels*): public channels of the person's scopes and their own channels (`?q=&cursor=&limit=`).
     * 2.24: with a ChatWebContextResolverInterface context, only the scopes and channels of that context. 2.26: `scope`
     * (one explorable scope), `archived=0` (without the archived channels) and `facets=1` (`scopes` on the first page).
     *
     * @return JsonResponse `{channels: [{key, name, description, membersCount, joined, canJoin, uuid, conversationUuid,
     *                      visibility, archived}], nextCursor, scopes?: [{key, label}]}`
     */
    #[Route('/channels', name: 'channel_explore', methods: ['GET'])]
    public function explore(Request $request): JsonResponse
    {
        $user   = $this->reader();
        $cursor = $request->query->get('cursor');

        // 2.24: the host's context (ChatWebContextResolverInterface) narrows Explore like a client API context does.
        // 2.26: `scope`, `archived=0|1` and `facets=1` (the filter bar of web_ui.explore.filter_bar).
        $scope    = $request->query->get('scope');
        $archived = $request->query->get('archived');

        return $this->run(fn (): JsonResponse => $this->json($this->channels->explore(
            $user,
            $this->query($request),
            $cursor === null ? null : (string) $cursor,
            $request->query->getInt('limit', ChatChannelExplorer::PAGE_MAX),
            $this->webContext?->keyFor($user),
            is_string($scope) && $scope !== '' ? $scope : null,
            $archived === null || $archived === '' ? null : $request->query->getBoolean('archived'),
            $request->query->getBoolean('facets'),
        )));
    }

    /**
     * 2.21: joins a public channel, named by its uuid or its URL-encoded key (optional `Idempotency-Key`). Already a
     * member: the same answer.
     *
     * @return JsonResponse `{channel}`
     */
    #[Route('/channels/{channel}/join', name: 'channel_join', requirements: ['channel' => '.{1,120}'], methods: ['POST'])]
    public function join(string $channel, Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $key  = $this->idempotencyKey($request);

        // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
        return $this->run(fn (): JsonResponse => $this->json(['channel' => $this->channels->join($user, $channel, ChatChannelOrigin::Web, $key)['channel']]));
    }

    /**
     * Creates a channel.
     *
     * @return JsonResponse 201 `{channel}` (200 `{channel, replayed: true}` on a replay)
     */
    #[Route('/channels', name: 'channel_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $key  = $this->idempotencyKey($request);

        return $this->run(function () use ($request, $user, $key): JsonResponse {
            $body              = $this->body($request);
            [$people, $groups] = ChatChannelInput::members($body['members'] ?? null, $this->maxRules);
            $draft             = new ChatChannelDraft(
                ChatChannelInput::string($body, 'name'),
                ChatChannelInput::optional($body, 'description'),
                ChatChannelInput::visibility($body, ChatChannelVisibility::Public) ?? ChatChannelVisibility::Public,
                ChatChannelInput::optional($body, 'scope'),
                $people,
                $groups,
            );
            $result = $this->channels->create($user, $draft, ChatChannelOrigin::Web, $key);

            return $result['replayed'] ? $this->json(['channel' => $result['channel'], 'replayed' => true]) : $this->json(['channel' => $result['channel']], Response::HTTP_CREATED);
        });
    }

    /**
     * The channel's settings and the caller's permissions. 2.46: with a ChatChannelSettingsLinksInterface provider, also
     * `links: [{label, url, icon}]` (at most ChatChannelSettingsLinks::MAX_LINKS; a failing provider shows none of its
     * own); without one the answer is unchanged.
     *
     * @return JsonResponse `{channel}` or `{channel, links}`
     */
    #[Route('/channels/{uuid}', name: 'channel', requirements: ['uuid' => ChatApiController::UUID], methods: ['GET'])]
    public function show(string $uuid): JsonResponse
    {
        $user = $this->reader();

        return $this->run(function () use ($user, $uuid): JsonResponse {
            $channel = $this->channels->get($user, $uuid);
            $links   = $this->links?->linksFor($user, $channel);

            return $this->json(['channel' => $channel] + ($links === null ? [] : ['links' => $links]));
        });
    }

    /**
     * Renames, describes or changes the visibility (`description: null` removes it; absent fields are kept).
     *
     * @return JsonResponse `{channel}`
     */
    #[Route('/channels/{uuid}', name: 'channel_update', requirements: ['uuid' => ChatApiController::UUID], methods: ['PATCH'])]
    public function update(string $uuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return $this->run(function () use ($request, $user, $uuid): JsonResponse {
            $this->channels->visible($user, $uuid); // Beacon condition 3: 404 before reading the body
            $body = $this->body($request);

            return $this->json(['channel' => $this->channels->update(
                $user,
                $uuid,
                ChatChannelInput::optional($body, 'name'),
                array_key_exists('description', $body) ? ChatChannelInput::optional($body, 'description') : false,
                ChatChannelInput::visibility($body, null),
                ChatChannelInput::integer($body, 'version'),
                ChatChannelOrigin::Web,
            )]);
        });
    }

    /**
     * Archives for everyone (POST) or unarchives (DELETE).
     *
     * @return JsonResponse `{channel}`
     */
    #[Route('/channels/{uuid}/archive', name: 'channel_archive', requirements: ['uuid' => ChatApiController::UUID], methods: ['POST', 'DELETE'])]
    public function archive(string $uuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return $this->run(fn (): JsonResponse => $this->json(['channel' => $this->channels->archive($user, $uuid, $request->isMethod('POST'), ChatChannelOrigin::Web)]));
    }

    /**
     * 2.40 (spec 025): puts the channel in the trash. Body `{name}`: the channel's name typed again.
     *
     * @return JsonResponse `{deleted: {uuid, deletedAt, purgeAt}}`
     */
    #[Route('/channels/{uuid}', name: 'channel_delete', requirements: ['uuid' => ChatApiController::UUID], methods: ['DELETE'])]
    public function delete(string $uuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return $this->run(function () use ($request, $user, $uuid): JsonResponse {
            $this->channels->visible($user, $uuid); // 404 before reading the body
            $name = ChatChannelInput::optional($this->body($request), 'name');

            return $this->json(['deleted' => $this->channels->deleteChannel($user, $uuid, $name ?? '', ChatChannelOrigin::Web)]);
        });
    }

    /**
     * 2.40 (spec 025): the channels in the trash the caller may restore (`?scope=&limit=`), newest deletion first.
     *
     * @return JsonResponse `{channels: [{uuid, name, visibility, scope, deletedAt, purgeAt}]}`
     */
    #[Route('/channels/trash', name: 'channel_trash', methods: ['GET'])]
    public function trash(Request $request): JsonResponse
    {
        $user  = $this->reader();
        $scope = $request->query->get('scope');

        return $this->json(['channels' => $this->channels->trashedChannels($user, $scope === null || $scope === '' ? null : (string) $scope, $request->query->getInt('limit', 50))]);
    }

    /**
     * 2.40 (spec 025): takes the channel out of the trash.
     *
     * @return JsonResponse `{channel, renamed}`
     */
    #[Route('/channels/{uuid}/restore', name: 'channel_restore', requirements: ['uuid' => ChatApiController::UUID], methods: ['POST'])]
    public function restore(string $uuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return $this->run(fn (): JsonResponse => $this->json($this->channels->restoreChannel($user, $uuid, ChatChannelOrigin::Web)));
    }

    /**
     * 2.45 (Q-MG-15): the channel's history snapshots the caller may restore.
     *
     * @return JsonResponse `{snapshots: [{uuid, replacedAt, purgeAt, messages}]}`
     */
    #[Route('/channels/{uuid}/history', name: 'channel_history', requirements: ['uuid' => ChatApiController::UUID], methods: ['GET'])]
    public function history(string $uuid): JsonResponse
    {
        $user = $this->reader();

        return $this->run(fn (): JsonResponse => $this->json(['snapshots' => $this->channels->historySnapshots($user, $uuid)]));
    }

    /**
     * 2.45 (FR-MG-207): moves a history snapshot back into the channel.
     *
     * @return JsonResponse `{restored}`
     */
    #[Route('/channels/{uuid}/history/{snapshotUuid}/restore', name: 'channel_history_restore', requirements: ['uuid' => ChatApiController::UUID, 'snapshotUuid' => ChatApiController::UUID], methods: ['POST'])]
    public function restoreHistory(string $uuid, string $snapshotUuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return $this->run(fn (): JsonResponse => $this->json($this->channels->restoreHistory($user, $uuid, $snapshotUuid, ChatChannelOrigin::Web)));
    }

    /**
     * The caller leaves the channel.
     *
     * @return JsonResponse `{ok: true}`
     */
    #[Route('/channels/{uuid}/leave', name: 'channel_leave', requirements: ['uuid' => ChatApiController::UUID], methods: ['POST'])]
    public function leave(string $uuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return $this->run(function () use ($user, $uuid): JsonResponse {
            $this->channels->leave($user, $uuid, ChatChannelOrigin::Web);

            return $this->json(['ok' => true]);
        });
    }

    /**
     * A page of the channel's people and groups (`?after=<ruleId>&limit=`).
     *
     * @return JsonResponse `{rules, next}`
     */
    #[Route('/channels/{uuid}/members', name: 'channel_members', requirements: ['uuid' => ChatApiController::UUID], methods: ['GET'])]
    public function members(string $uuid, Request $request): JsonResponse
    {
        $user  = $this->reader();
        $after = $request->query->get('after');

        return $this->run(fn (): JsonResponse => $this->json($this->channels->rules($user, $uuid, $after === null || $after === '' ? null : (string) $after, $request->query->getInt('limit', 50))));
    }

    /**
     * Adds people and groups (`{members: {people, groups}}`, optional `Idempotency-Key`).
     *
     * @return JsonResponse `{added, unchanged}`
     */
    #[Route('/channels/{uuid}/members', name: 'channel_members_add', requirements: ['uuid' => ChatApiController::UUID], methods: ['POST'])]
    public function addMembers(string $uuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $key  = $this->idempotencyKey($request);

        return $this->run(function () use ($request, $user, $uuid, $key): JsonResponse {
            $this->channels->visible($user, $uuid); // Beacon condition 3: 404 before reading the body
            [$people, $groups] = ChatChannelInput::members($this->body($request)['members'] ?? null, $this->maxRules);
            // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
            $result = $this->channels->addRules($user, $uuid, $people, $groups, ChatChannelOrigin::Web, $key);

            return $this->json(['added' => $result['added'], 'unchanged' => $result['unchanged']]);
        });
    }

    /**
     * Removes a rule (one's own person rule: a leave).
     *
     * @return JsonResponse `{ok: true}`
     */
    #[Route('/channels/{uuid}/members/{ruleId}', name: 'channel_member_remove', requirements: ['uuid' => ChatApiController::UUID, 'ruleId' => ChatApiController::UUID], methods: ['DELETE'])]
    public function removeMember(string $uuid, string $ruleId, Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return $this->run(function () use ($user, $uuid, $ruleId): JsonResponse {
            // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
            $this->channels->removeRule($user, $uuid, $ruleId, ChatChannelOrigin::Web);

            return $this->json(['ok' => true]);
        });
    }

    /**
     * Promotes or demotes a person (`{role: admin|member}`).
     *
     * @return JsonResponse `{rule}`
     */
    #[Route('/channels/{uuid}/members/{ruleId}/role', name: 'channel_member_role', requirements: ['uuid' => ChatApiController::UUID, 'ruleId' => ChatApiController::UUID], methods: ['POST'])]
    public function role(string $uuid, string $ruleId, Request $request): JsonResponse
    {
        $user = $this->writer($request);

        return $this->run(function () use ($request, $user, $uuid, $ruleId): JsonResponse {
            $this->channels->visible($user, $uuid); // Beacon condition 3: 404 before reading the body

            // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
            return $this->json(['rule' => $this->channels->setRole($user, $uuid, $ruleId, ChatChannelInput::role($this->body($request)['role'] ?? false), ChatChannelOrigin::Web)]);
        });
    }

    /**
     * People the caller may add (`?scope=` for a new channel or `?channel=<uuid>`, `&q=`).
     *
     * @return JsonResponse `{people: [{uuid, name, initials, avatarUrl}]}`
     */
    #[Route('/channels/people', name: 'channel_people', methods: ['GET'])]
    public function people(Request $request): JsonResponse
    {
        $user = $this->reader();

        return $this->run(fn (): JsonResponse => $this->json(['people' => $this->channels->people($user, (string) $request->query->get('scope', ''), $this->query($request), 20, $this->channel($request))]));
    }

    /**
     * Groups the caller may add, one level at a time (`?scope=|channel=`, `&q=`, `&parentType=&parentId=`).
     *
     * @return JsonResponse `{groups: [{type, id, label, memberCount, icon, hasChildren, assignable}]}`
     */
    #[Route('/channels/groups', name: 'channel_groups', methods: ['GET'])]
    public function groups(Request $request): JsonResponse
    {
        $user = $this->reader();

        return $this->run(fn (): JsonResponse => $this->json(['groups' => $this->channels->groups(
            $user,
            (string) $request->query->get('scope', ''),
            $this->query($request),
            20,
            ChatChannelInput::parent($request->query->get('parentType'), $request->query->get('parentId')),
            $this->channel($request),
        )]));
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

    private function query(Request $request): ?string
    {
        $query = $request->query->get('q');

        return $query === null ? null : (string) $query;
    }

    private function channel(Request $request): ?string
    {
        $channel = $request->query->get('channel');

        return $channel === null || $channel === '' ? null : (string) $channel;
    }

    /**
     * Runs an action and turns its refusal into the API error (same codes as the client API).
     *
     * @param callable(): JsonResponse $action
     */
    private function run(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (ChatChannelActionException $refused) {
            throw new ChatApiException($refused->error, $refused->status, $refused, '', $refused->details);
        }
    }

    /**
     * The JSON object body (422 `invalid_body` otherwise).
     *
     * @return array<array-key, mixed>
     */
    private function body(Request $request): array
    {
        try {
            $body = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ChatChannelActionException('invalid_body', 422, [], $invalid);
        }
        if (!is_array($body)) {
            throw new ChatChannelActionException('invalid_body', 422);
        }

        return $body;
    }

    /** The optional `Idempotency-Key` (400 `idempotency_key_invalid` when malformed). */
    private function idempotencyKey(Request $request): ?string
    {
        $key = $request->headers->get(ChatIdempotency::HEADER);
        $this->deny($key !== null && (!ChatIdempotency::isValidKey($key) || ChatIdempotency::isClientKey($key)), 'idempotency_key_invalid', Response::HTTP_BAD_REQUEST);

        return $key;
    }

    private function reader(): ChatUserInterface
    {
        $this->on();
        $user = $this->user();
        $this->deny(!$this->readLimiter->create('nowo_chat_read_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);

        return $user;
    }

    private function writer(Request $request): ChatUserInterface
    {
        $this->on();
        $user = $this->user();
        $this->deny(!$this->isCsrfTokenValid(ChatApiController::CSRF_ID, (string) $request->headers->get('X-CSRF-TOKEN', '')), 'invalid_csrf', Response::HTTP_FORBIDDEN);
        $this->deny(!$this->actionLimiter->create('nowo_chat_action_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);

        return $user;
    }

    private function on(): void
    {
        $this->deny(!$this->channels->enabled(), 'not_found', Response::HTTP_NOT_FOUND);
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
