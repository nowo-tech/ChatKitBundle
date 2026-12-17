<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use JsonException;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelExplorer;
use Nowo\ChatKitBundle\Channel\ChatChannelInput;
use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_filter;
use function array_key_exists;
use function array_values;
use function count;
use function is_array;
use function json_decode;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * 2.19 (spec 010): ChatKit-owned channels in the client API v1, under `<prefix>/chat/v1` like ChatClientApiController
 * (same guard, budgets, audited 404s, `Cache-Control: no-store, private`). Offered when `me.features.channelManagement`
 * is true (channels on and client writes on; 404 otherwise). Same ChatChannels facade and codes as the web UI, origin
 * `client_api`.
 *
 * A context-bound token sees only the channels whose scope ChatChannelPolicyInterface::contextOf() maps to its context
 * (amendment B); any other channel is the same audited 404 as an unknown one. Create and add members need an
 * `Idempotency-Key` (scoped to the token). Stateless.
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientChannelsController
{
    /** Largest JSON body (bytes). */
    public const int MAX_BODY_BYTES = 65536;

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatChannels $channels The facade
     * @param ChatOwnedChannels $owned The store (feature flag, scope → context)
     * @param ChatClientApiController $conversations 2.21: the `conversation` object of the join answer
     * @param int $maxRules `channels.max_rules_per_request`
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatChannels $channels,
        private ChatOwnedChannels $owned,
        private ChatClientApiController $conversations,
        private int $maxRules = 50,
    ) {
    }

    /**
     * Whether the client API offers the channel routes (`me.features.channelManagement`).
     */
    public function offered(): bool
    {
        return $this->owned->enabled() && $this->guard->writes();
    }

    /**
     * The scopes the token may create channels in (only the token's context when it is bound).
     *
     * @return JsonResponse `{scopes: [{key, default, canCreate}]}`
     */
    #[Route('/channels/scopes', name: 'channel_scopes', methods: ['GET'])]
    public function scopes(Request $request): JsonResponse
    {
        $call = $this->call($request, false);
        $user = $call->principal->user;

        return $this->json(['scopes' => array_values(array_filter(
            $this->channels->scopes($user, null, $call->contextKey)['scopes'],
            fn (array $scope): bool => $this->inContext($call, $scope['key']),
        ))]);
    }

    /**
     * 2.21 (*Explore channels*, `chat:read`): the public, unarchived channels of the caller's scopes in the token's
     * context, plus the caller's own channels there (private and archived ones: `joined: true`, `canJoin: false`), by
     * name; `q` on the look-alike skeleton of the name and the description; `limit` 1–50; follow `nextCursor`.
     *
     * @return JsonResponse `{channels: [{key, name, description, membersCount, joined, canJoin, uuid, conversationUuid,
     *                      visibility, archived}], nextCursor}`
     */
    #[Route('/channels', name: 'channel_explore', methods: ['GET'])]
    public function explore(Request $request): JsonResponse
    {
        $call   = $this->call($request, false);
        $query  = $request->query->get('q');
        $cursor = $request->query->get('cursor');

        return $this->run($request, $call, fn (): JsonResponse => $this->json($this->channels->explore(
            $call->principal->user,
            $query === null ? null : (string) $query,
            $cursor === null ? null : (string) $cursor,
            $request->query->getInt('limit', ChatChannelExplorer::PAGE_MAX),
            $call->contextKey,
        )));
    }

    /**
     * 2.21: the caller joins a public channel, named by its uuid or its URL-encoded key (`channel%3A<uuid>`, Q-A-11),
     * `Idempotency-Key` required. Already a member: the same answer. Private (not a member), archived, out of the
     * token's context, unknown and look-alike keys are the same audited 404 (never 403).
     *
     * @return JsonResponse `{conversation}` (the object of GET conversations/{uuid})
     */
    #[Route('/channels/{channel}/join', name: 'channel_join', requirements: ['channel' => '.{1,120}'], methods: ['POST'])]
    public function join(string $channel, Request $request): JsonResponse
    {
        $call = $this->call($request, true);
        $key  = $this->idempotencyKey($request);
        $row  = $this->owned->enabled() ? $this->channels->byReference($channel) : null;
        if (!$row instanceof ChannelRow || !$this->inContext($call, $row->getScopeKey())) {
            $this->guard->notFound($request, $call);
        }

        return $this->run($request, $call, function () use ($request, $call, $row, $key): JsonResponse {
            // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
            $joined       = $this->channels->join($call->principal->user, $row->getUuid(), ChatChannelOrigin::ClientApi, $call->principal->tokenId . "\n" . $key);
            $conversation = (string) $joined['channel']['conversationUuid'];
            $this->guard->written($request, $call, ChatClientApiWriteEvent::CHANNEL_JOIN, $conversation, null, $joined['replayed']);

            return $this->json(['conversation' => $this->conversations->conversationView($request, $call, $conversation)]);
        });
    }

    /**
     * Creates a channel (`Idempotency-Key` required).
     *
     * @return JsonResponse 201 `{channel, replayed: false}` (200 with `replayed: true`)
     */
    #[Route('/channels', name: 'channel_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $call = $this->call($request, true);
        $key  = $this->idempotencyKey($request);

        return $this->run($request, $call, function () use ($request, $call, $key): JsonResponse {
            $body              = $this->body($request);
            [$people, $groups] = ChatChannelInput::members($body['members'] ?? null, $this->maxRules);
            $scope             = ChatChannelInput::optional($body, 'scope')
                ?? $this->owned->policy()->defaultScope($call->principal->user, null, $call->contextKey)
                ?? $this->onlyScopeInContext($call);
            if ($scope !== null && !$this->inContext($call, $scope)) {
                throw new ChatChannelActionException('create_forbidden', Response::HTTP_FORBIDDEN);
            }
            $draft = new ChatChannelDraft(
                ChatChannelInput::string($body, 'name'),
                ChatChannelInput::optional($body, 'description'),
                ChatChannelInput::visibility($body, ChatChannelVisibility::Public) ?? ChatChannelVisibility::Public,
                $scope,
                $people,
                $groups,
                null,
                $call->contextKey,
            );
            $result = $this->channels->create($call->principal->user, $draft, ChatChannelOrigin::ClientApi, $call->principal->tokenId . "\n" . $key);

            return $this->json(['channel' => $result['channel'], 'replayed' => $result['replayed']], $result['replayed'] ? Response::HTTP_OK : Response::HTTP_CREATED);
        });
    }

    /**
     * The channel's settings and the caller's permissions.
     *
     * @return JsonResponse `{channel}`
     */
    #[Route('/channels/{uuid}', name: 'channel', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function show(string $uuid, Request $request): JsonResponse
    {
        $call = $this->call($request, false);

        return $this->run($request, $call, fn (): JsonResponse => $this->json(['channel' => $this->channels->get($this->visible($request, $call, $uuid), $uuid)]));
    }

    /**
     * Renames, describes or changes the visibility.
     *
     * @return JsonResponse `{channel}`
     */
    #[Route('/channels/{uuid}', name: 'channel_update', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['PATCH'])]
    public function update(string $uuid, Request $request): JsonResponse
    {
        $call = $this->call($request, true);

        return $this->run($request, $call, function () use ($request, $call, $uuid): JsonResponse {
            $user = $this->visible($request, $call, $uuid);
            $body = $this->body($request);

            return $this->json(['channel' => $this->channels->update(
                $user,
                $uuid,
                ChatChannelInput::optional($body, 'name'),
                array_key_exists('description', $body) ? ChatChannelInput::optional($body, 'description') : false,
                ChatChannelInput::visibility($body, null),
                ChatChannelInput::integer($body, 'version'),
                ChatChannelOrigin::ClientApi,
            )]);
        });
    }

    /**
     * Archives for everyone (POST) or unarchives (DELETE).
     *
     * @return JsonResponse `{channel}`
     */
    #[Route('/channels/{uuid}/archive', name: 'channel_archive', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST', 'DELETE'])]
    public function archive(string $uuid, Request $request): JsonResponse
    {
        $call = $this->call($request, true);

        return $this->run($request, $call, fn (): JsonResponse => $this->json(['channel' => $this->channels->archive($this->visible($request, $call, $uuid), $uuid, $request->isMethod('POST'), ChatChannelOrigin::ClientApi)]));
    }

    /**
     * The caller leaves the channel.
     *
     * @return JsonResponse `{ok: true}`
     */
    #[Route('/channels/{uuid}/leave', name: 'channel_leave', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function leave(string $uuid, Request $request): JsonResponse
    {
        $call = $this->call($request, true);

        return $this->run($request, $call, function () use ($request, $call, $uuid): JsonResponse {
            $this->channels->leave($this->visible($request, $call, $uuid), $uuid, ChatChannelOrigin::ClientApi);

            return $this->json(['ok' => true]);
        });
    }

    /**
     * A page of the channel's people and groups (`?after=<ruleId>&limit=`).
     *
     * @return JsonResponse `{rules, next}`
     */
    #[Route('/channels/{uuid}/members', name: 'channel_members', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function members(string $uuid, Request $request): JsonResponse
    {
        $call  = $this->call($request, false);
        $after = $request->query->get('after');

        return $this->run($request, $call, fn (): JsonResponse => $this->json($this->channels->rules($this->visible($request, $call, $uuid), $uuid, $after === null || $after === '' ? null : (string) $after, $request->query->getInt('limit', 50))));
    }

    /**
     * Adds people and groups (`Idempotency-Key` required).
     *
     * @return JsonResponse `{added, unchanged, replayed}`
     */
    #[Route('/channels/{uuid}/members', name: 'channel_members_add', requirements: ['uuid' => ChatClientApiController::UUID], methods: ['POST'])]
    public function addMembers(string $uuid, Request $request): JsonResponse
    {
        $call = $this->call($request, true);
        $key  = $this->idempotencyKey($request);

        return $this->run($request, $call, function () use ($request, $call, $uuid, $key): JsonResponse {
            $user              = $this->visible($request, $call, $uuid);
            [$people, $groups] = ChatChannelInput::members($this->body($request)['members'] ?? null, $this->maxRules);

            // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
            return $this->json($this->channels->addRules($user, $uuid, $people, $groups, ChatChannelOrigin::ClientApi, $call->principal->tokenId . "\n" . $key));
        });
    }

    /**
     * Removes a rule (one's own person rule: a leave).
     *
     * @return JsonResponse `{ok: true}`
     */
    #[Route('/channels/{uuid}/members/{ruleId}', name: 'channel_member_remove', requirements: ['uuid' => ChatClientApiController::UUID, 'ruleId' => ChatClientApiController::UUID], methods: ['DELETE'])]
    public function removeMember(string $uuid, string $ruleId, Request $request): JsonResponse
    {
        $call = $this->call($request, true);

        return $this->run($request, $call, function () use ($request, $call, $uuid, $ruleId): JsonResponse {
            // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
            $this->channels->removeRule($this->visible($request, $call, $uuid), $uuid, $ruleId, ChatChannelOrigin::ClientApi);

            return $this->json(['ok' => true]);
        });
    }

    /**
     * Promotes or demotes a person (`{role}`).
     *
     * @return JsonResponse `{rule}`
     */
    #[Route('/channels/{uuid}/members/{ruleId}/role', name: 'channel_member_role', requirements: ['uuid' => ChatClientApiController::UUID, 'ruleId' => ChatClientApiController::UUID], methods: ['POST'])]
    public function role(string $uuid, string $ruleId, Request $request): JsonResponse
    {
        $call = $this->call($request, true);

        return $this->run($request, $call, function () use ($request, $call, $uuid, $ruleId): JsonResponse {
            $user = $this->visible($request, $call, $uuid);

            // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
            return $this->json(['rule' => $this->channels->setRole($user, $uuid, $ruleId, ChatChannelInput::role($this->body($request)['role'] ?? false), ChatChannelOrigin::ClientApi)]);
        });
    }

    /**
     * People the caller may add (`?scope=` or `?channel=`, `&q=`).
     *
     * @return JsonResponse `{people}`
     */
    #[Route('/channels/people', name: 'channel_people', methods: ['GET'])]
    public function people(Request $request): JsonResponse
    {
        $call = $this->call($request, false);

        return $this->run($request, $call, function () use ($request, $call): JsonResponse {
            [$scope, $channel] = $this->pickerScope($request, $call);
            $query             = $request->query->get('q');

            return $this->json(['people' => $this->channels->people($call->principal->user, $scope, $query === null ? null : (string) $query, 20, $channel)]);
        });
    }

    /**
     * Groups the caller may add, one level at a time (`?scope=|channel=`, `&q=`, `&parentType=&parentId=`).
     *
     * @return JsonResponse `{groups}`
     */
    #[Route('/channels/groups', name: 'channel_groups', methods: ['GET'])]
    public function groups(Request $request): JsonResponse
    {
        $call = $this->call($request, false);

        return $this->run($request, $call, function () use ($request, $call): JsonResponse {
            [$scope, $channel] = $this->pickerScope($request, $call);
            $query             = $request->query->get('q');

            return $this->json(['groups' => $this->channels->groups($call->principal->user, $scope, $query === null ? null : (string) $query, 20, ChatChannelInput::parent($request->query->get('parentType'), $request->query->get('parentId')), $channel)]);
        });
    }

    /**
     * The scope (or channel) a picker searches, inside the token's context.
     *
     * @return array{string, string|null}
     */
    private function pickerScope(Request $request, ChatClientCall $call): array
    {
        $channel = $request->query->get('channel');
        if ($channel !== null && $channel !== '') {
            $this->visible($request, $call, (string) $channel);

            return ['', (string) $channel];
        }
        $scope = (string) $request->query->get('scope', '');
        if (!$this->inContext($call, $scope)) {
            $this->guard->notFound($request, $call);
        }

        return [$scope, null];
    }

    /**
     * The caller, when the channel exists in the token's context (the audited 404 otherwise; the facade checks SEE).
     */
    private function visible(Request $request, ChatClientCall $call, string $uuid): ChatUserInterface
    {
        $row = $this->owned->enabled() ? $this->channels->row($uuid) : null;
        if (!$row instanceof ChannelRow || !$this->inContext($call, $row->getScopeKey())) {
            $this->guard->notFound($request, $call);
        }
        // Beacon condition 3: VIEW is checked before the body is read, so an invisible channel is a 404, never a 4xx
        // about the payload.
        try {
            $this->channels->visible($call->principal->user, $uuid);
        } catch (ChatChannelActionException) {
            $this->guard->notFound($request, $call);
        }

        return $call->principal->user;
    }

    /**
     * A bound token without a scope: the only scope of the caller in its context (none, or none to create in: 403
     * `create_forbidden`; several: 422 `scope_required` naming the scopes of the context only).
     *
     * @throws ChatChannelActionException
     */
    private function onlyScopeInContext(ChatClientCall $call): ?string
    {
        if ($call->contextKey === null) {
            return null;
        }
        $user   = $call->principal->user;
        $scopes = array_values(array_filter($this->owned->scopesOf($user), fn (string $scope): bool => $this->inContext($call, $scope)));
        if ($scopes === []) {
            throw new ChatChannelActionException('create_forbidden', Response::HTTP_FORBIDDEN);
        }
        if (count($scopes) === 1) {
            return $scopes[0];
        }
        // Audit ZKF-L2: the choice names only the scopes of the token's context, and none to create in is a 403.
        $creatable = array_values(array_filter($scopes, fn (string $scope): bool => $this->owned->policy()->canCreate($user, $scope)->allowed));
        if ($creatable === []) {
            throw new ChatChannelActionException('create_forbidden', Response::HTTP_FORBIDDEN);
        }

        throw new ChatChannelActionException('scope_required', Response::HTTP_UNPROCESSABLE_ENTITY, ['scopes' => $scopes]);
    }

    /** Whether a scope belongs to the token's context (always for an unbound token). */
    private function inContext(ChatClientCall $call, string $scope): bool
    {
        return $call->contextKey === null || $this->owned->policy()->contextOf($scope) === $call->contextKey;
    }

    private function call(Request $request, bool $write): ChatClientCall
    {
        $call = $this->guard->authenticate($request, $write ? ChatClientPrincipal::SCOPE_WRITE : ChatClientPrincipal::SCOPE_READ, $write ? ChatClientApiGuard::BUDGET_ACTION : ChatClientApiGuard::BUDGET_READ);
        if (!$this->offered()) {
            $this->guard->notFound($request, $call);
        }

        return $call;
    }

    /**
     * Runs an action: a 404 refusal is the guard's audited 404, any other the same code as the web UI.
     *
     * @param callable(): JsonResponse $action
     */
    private function run(Request $request, ChatClientCall $call, callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (ChatChannelActionException $refused) {
            if ($refused->status === Response::HTTP_NOT_FOUND) {
                $this->guard->notFound($request, $call);
            }

            throw new ChatApiException($refused->error, $refused->status, $refused, '', $refused->details);
        }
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
     * The JSON object body (422 `invalid_body` otherwise).
     *
     * @return array<array-key, mixed>
     */
    private function body(Request $request): array
    {
        $content = $request->getContent();
        try {
            $body = strlen($content) > self::MAX_BODY_BYTES ? null : json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ChatChannelActionException('invalid_body', 422, [], $invalid);
        }
        if (!is_array($body)) {
            throw new ChatChannelActionException('invalid_body', 422);
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
