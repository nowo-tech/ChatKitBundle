<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatChannelRef;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.19 (spec 010): ChatKit-owned channels for host code and MCP tools (a host's agent channel tools). Every method
 * takes the acting person and an origin (`mcp` for agent tools), runs the same voters, writes and events as the web UI
 * and the client API, and answers the same views (arrays of ids and plain values). Refusals throw
 * ChatChannelActionException with the same codes (an unknown, invisible or out-of-scope channel is `not_found`).
 * Channels are named by their public uuid (`channel.uuid`).
 *
 * Implemented by ChatKit; hosts consume it. Methods may be added in minor versions — do not implement it in host code
 * (decorate the service instead).
 */
interface ChatChannelsInterface
{
    /**
     * Whether ChatKit-owned channels are on.
     */
    public function enabled(): bool;

    /**
     * The channels the person is a member of now, in every scope of the person. Host code only: there is no client
     * context filter here — for a client bound to one context, keep the channels whose scope contextOf() maps to it.
     *
     * @param ChatUserInterface $actor The person
     *
     * @return list<array<string, mixed>> `channel` views
     */
    public function channelsFor(ChatUserInterface $actor): array;

    /**
     * 2.23: the channels the person is a member of now, light, for a host sidebar drawn on every page load. The same
     * channels as channelsFor() (archived ones included) in a constant number of queries whatever their number: no
     * member count, no permissions, no per-channel query. The group source is asked once per scope of the person.
     * Host code only: like channelsFor() there is no client context filter — for a client bound to one context, keep
     * the channels whose scope contextOf() maps to it. 2.24: while a main request is current and the host's
     * ChatWebContextResolverInterface answers a context for the person, only the channels of that context are listed
     * (the web lists' filter); null lists every channel. A client API request (Bearer, ChatClientCall::ATTRIBUTE on the
     * request) and the resolver's own call are never filtered.
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<ChatChannelRef> In channel creation order
     */
    public function channelRefsFor(ChatUserInterface $user): array;

    /**
     * Host code only (amendment E: alert channels, AI channels, list tools): every channel of a scope, archived ones
     * included, ordered by name, without a viewer (no permissions; never shown to a person as is).
     *
     * @param string $scopeKey The scope
     * @param int $limit At most this many
     *
     * @return list<array{uuid: string, key: string, conversationUuid: string, name: string, description: string|null, visibility: string, archived: bool}>
     */
    public function channelsOf(string $scopeKey, int $limit = 200): array;

    /**
     * Whether the person may write in the channel now (a member, not archived).
     *
     * @param ChatUserInterface $user The person
     * @param string $channelUuid The channel
     */
    public function canWrite(ChatUserInterface $user, string $channelUuid): bool;

    /**
     * One channel as the person sees it.
     *
     * @throws ChatChannelActionException
     *
     * @return array<string, mixed> The `channel` view
     */
    public function get(ChatUserInterface $actor, string $channelUuid): array;

    /**
     * Creates a channel.
     *
     * @param string|null $idempotencyKey The caller's key (scoped to the origin); null for none
     *
     * @throws ChatChannelActionException
     *
     * @return array{channel: array<string, mixed>, replayed: bool}
     */
    public function create(ChatUserInterface $actor, ChatChannelDraft $draft, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp, ?string $idempotencyKey = null): array;

    /**
     * Renames, describes or changes the visibility (null keeps a field; `$description` false keeps it, null removes it).
     *
     * @throws ChatChannelActionException
     *
     * @return array<string, mixed> The `channel` view
     */
    public function update(ChatUserInterface $actor, string $channelUuid, ?string $name = null, string|false|null $description = false, ?ChatChannelVisibility $visibility = null, ?int $expectedVersion = null, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array;

    /**
     * Archives for everyone (true) or unarchives (false).
     *
     * @throws ChatChannelActionException
     *
     * @return array<string, mixed> The `channel` view
     */
    public function archive(ChatUserInterface $actor, string $channelUuid, bool $archived = true, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array;

    /**
     * 2.40 (spec 025): puts the channel in the trash (its admins and the scope's moderators; the channel's name typed
     * again). It disappears for everyone at once; the same people may restore it until it is purged
     * (`channels.trash_days`).
     *
     * @param string $confirmName The channel's name, typed again (422 `name_mismatch` otherwise)
     *
     * @throws ChatChannelActionException `not_found`, `manage_forbidden`, `channel_undeletable`, `channel_busy`,
     *                                    `name_mismatch`
     *
     * @return array{uuid: string, deletedAt: string, purgeAt: string}
     */
    public function deleteChannel(ChatUserInterface $actor, string $channelUuid, string $confirmName, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array;

    /**
     * 2.40 (spec 025): takes a channel out of the trash (its admins and the scope's moderators, until the purge). Its
     * name comes back when it is still free; otherwise the first free `name-2`, `name-3` … (`renamed: true`).
     *
     * @throws ChatChannelActionException `not_found`, `channel_conflict`
     *
     * @return array{channel: array<string, mixed>, renamed: bool} The `channel` view
     */
    public function restoreChannel(ChatUserInterface $actor, string $channelUuid, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array;

    /**
     * 2.45 (FR-MG-207): moves a history snapshot (the history a `replace` import put aside) back into the channel:
     * natives come back read, imported rows stay, merged by time; a "previous history restored" line is posted and open
     * docks reload (`chat.history_reloaded`). The spec 025 restore rule, on the channel.
     *
     * @throws ChatChannelActionException `not_found`, `channel_busy`
     *
     * @return array{restored: int} The rows moved back
     */
    public function restoreHistory(ChatUserInterface $actor, string $channelUuid, string $snapshotUuid, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array;

    /**
     * 2.45 (Q-MG-15): the channel's history snapshots the person may restore, newest first ("Previous histories").
     *
     * @return list<array{uuid: string, replacedAt: string, purgeAt: string, messages: int}>
     */
    public function historySnapshots(ChatUserInterface $actor, string $channelUuid): array;

    /**
     * 2.40 (spec 025): the channels in the trash the person may restore, newest deletion first.
     *
     * @param string|null $scope One of the person's scopes; null: every one
     * @param int $limit At most this many (1–100)
     *
     * @return list<array{uuid: string, name: string, visibility: string, scope: string, deletedAt: string, purgeAt: string}>
     */
    public function trashedChannels(ChatUserInterface $actor, ?string $scope = null, int $limit = 50): array;

    /**
     * The person leaves the channel.
     *
     * @throws ChatChannelActionException
     */
    public function leave(ChatUserInterface $actor, string $channelUuid, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): void;

    /**
     * A page of the channel's rules.
     *
     * @param string|null $afterRuleId The last rule of the previous page; null for the first
     *
     * @throws ChatChannelActionException
     *
     * @return array{rules: list<array<string, mixed>>, next: string|null}
     */
    public function rules(ChatUserInterface $actor, string $channelUuid, ?string $afterRuleId = null, int $limit = 50): array;

    /**
     * Adds people (public id => role) and groups.
     *
     * @param array<string, ChatChannelRole> $people
     * @param list<ChatGroupRef> $groups
     *
     * @throws ChatChannelActionException
     *
     * @return array{added: list<array<string, mixed>>, unchanged: list<string>, replayed: bool}
     */
    public function addRules(ChatUserInterface $actor, string $channelUuid, array $people, array $groups, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp, ?string $idempotencyKey = null): array;

    /**
     * Removes a rule (one's own person rule: a leave).
     *
     * @throws ChatChannelActionException
     */
    public function removeRule(ChatUserInterface $actor, string $channelUuid, string $ruleId, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): void;

    /**
     * Promotes or demotes a person rule.
     *
     * @throws ChatChannelActionException
     *
     * @return array<string, mixed> The `ChannelRule` view
     */
    public function setRole(ChatUserInterface $actor, string $channelUuid, string $ruleId, ChatChannelRole $role, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array;

    /**
     * 2.21: a page of *Explore channels* — the public, unarchived channels of the person's scopes plus the channels they
     * are a member of (private and archived ones included), by name; `q` matched on the look-alike skeleton of the name
     * and the description. Rows: `{key, name, description, membersCount, joined, canJoin, uuid, conversationUuid,
     * visibility, archived}`. A page may hold fewer rows than `$limit`: follow `nextCursor` until it is null.
     *
     * @param ChatUserInterface $actor Who explores
     * @param string|null $query What they typed; null for every channel
     * @param string|null $cursor `nextCursor` of the previous page; null for the first
     * @param int $limit Rows per page (1–50)
     * @param string|null $clientContext Only the scopes ChatChannelPolicyInterface::contextOf() maps to it; null for all
     *
     * @throws ChatChannelActionException 404 while channels are off; 400 `invalid_cursor`
     *
     * @return array{channels: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function explore(ChatUserInterface $actor, ?string $query = null, ?string $cursor = null, int $limit = 50, ?string $clientContext = null): array;

    /**
     * 2.21: the person joins a public, unarchived channel of one of their scopes, named by its uuid or its key. Already a
     * member: nothing changes, the same answer. Private (not a member), archived, out of scope and unknown are the same
     * `not_found`. A replay (the same key) answers the membership now: `409 not_member` after a leave.
     *
     * @param string $channel The channel uuid or key
     * @param string|null $idempotencyKey The caller's key (scoped to the origin and the channel); null for none
     *
     * @throws ChatChannelActionException
     *
     * @return array{channel: array<string, mixed>, replayed: bool} The `channel` view; `replayed` when nothing was written
     */
    public function join(ChatUserInterface $actor, string $channel, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp, ?string $idempotencyKey = null): array;
}
