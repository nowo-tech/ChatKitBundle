<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.19 (spec 010): ChatKit-owned channels for host code and MCP tools (Beacon's `chat_channel_*` tools). Every method
 * takes the acting person and an origin (`mcp` for agent tools), runs the same voters, writes and events as the web UI
 * and the client API, and answers the same views (arrays of ids and plain values). Refusals throw
 * ChatChannelActionException with the same codes (an unknown, invisible or out-of-scope channel is `not_found`).
 * Channels are named by their public uuid (`channel.uuid`).
 */
interface ChatChannelsInterface
{
    /**
     * Whether ChatKit-owned channels are on.
     */
    public function enabled(): bool;

    /**
     * The channels the person is a member of now.
     *
     * @param ChatUserInterface $actor The person
     *
     * @return list<array<string, mixed>> `channel` views
     */
    public function channelsFor(ChatUserInterface $actor): array;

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
}
