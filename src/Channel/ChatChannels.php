<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Nowo\ChatKitBundle\ClientApi\ChatWebContext;
use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatGroupSourceInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatChannelRef;
use Nowo\ChatKitBundle\Model\ChatChannelScope;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatRequestContext;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageMentionRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Service\ChatIdempotency;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function max;
use function mb_substr;
use function min;
use function preg_match;
use function trim;

use const DATE_ATOM;

/**
 * 2.19 (spec 010): the default ChatChannelsInterface (aliased to it) — the manager, the voter and the views by channel
 * uuid. Stateless.
 */
final readonly class ChatChannels implements ChatChannelsInterface, ChatChannelHistoryInterface
{
    /**
     * @param ChatOwnedChannels $owned The owned-channel store (feature switch, ownership, membership)
     * @param ChatChannelManager $manager The write side (locks, audit, events)
     * @param ChatChannelVoter $voter The per-channel rights
     * @param ChatChannelViews $views The JSON shapes
     * @param ChatChannelRepository $channels The channel rows
     * @param ChatChannelRuleRepository $rules The membership rules
     * @param ChatChannelExplorer $explorer 2.21: *Explore channels*
     * @param ChatWebContext|null $webContext 2.24: the host's web context narrows channelRefsFor()
     * @param ChatChannelTrash|null $trash 2.40: delete, restore and the *Deleted channels* list
     */
    public function __construct(
        private ChatOwnedChannels $owned,
        private ChatChannelManager $manager,
        private ChatChannelVoter $voter,
        private ChatChannelViews $views,
        private ChatChannelRepository $channels,
        private ChatChannelRuleRepository $rules,
        private ChatChannelExplorer $explorer,
        private ChatMessageRepository $messages,
        private ChatMessageMentionRepository $mentions,
        private ?ChatWebContext $webContext = null,
        private ?ChatChannelTrash $trash = null,
    ) {
    }

    /**
     * 2.40 (spec 025): the trash (always wired in the container).
     */
    private function trash(): ChatChannelTrash
    {
        return $this->trash ?? throw ChatChannelActionException::notFound();
    }

    /**
     * {@inheritDoc}
     */
    public function enabled(): bool
    {
        return $this->owned->enabled();
    }

    /**
     * The store behind the facade (the client API's visibility rule).
     *
     * @internal
     */
    public function owned(): ChatOwnedChannels
    {
        return $this->owned;
    }

    /**
     * {@inheritDoc}
     */
    public function channelsFor(ChatUserInterface $actor): array
    {
        $rows = $this->owned->rowsFor($actor);

        // 2.43: one batch delete-policy question for the whole list (every `permissions.delete`), not one per channel.
        return $this->owned->withUndeletableScope($rows, fn (): array => array_map(fn (ChannelRow $row): array => $this->views->channel($row, $actor), $rows));
    }

    /**
     * {@inheritDoc}
     */
    public function channelRefsFor(ChatUserInterface $user): array
    {
        $rows = $this->owned->rowsFor($user);
        // 2.24: while a request with a host context is current (ChatWebContextResolverInterface), only its channels.
        $context = $this->webContext?->keyFor($user);
        if ($context !== null && $rows !== []) {
            $shown = [];
            foreach ($this->webContext->split($user, $context, array_map(static fn (ChannelRow $row): ChatConversation => $row->getConversation(), $rows))[0] as $conversation) {
                $shown[(int) $conversation->getId()] = true;
            }
            $rows = array_values(array_filter($rows, static fn (ChannelRow $row): bool => isset($shown[(int) $row->getConversation()->getId()])));
        }
        if ($rows === []) {
            return [];
        }
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row->getConversation()->getId();
        }
        // One query each, whatever the number of channels (the conversation list's own counts).
        $unread    = $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), $ids);
        $mentioned = $this->mentions->countUnreadByConversation($user, $ids);

        return array_map(static function (ChannelRow $row) use ($unread, $mentioned): ChatChannelRef {
            $id = (int) $row->getConversation()->getId();

            return new ChatChannelRef(
                $row->getKey(),
                $row->getUuid(),
                $row->getConversation()->getUuid(),
                $row->getName(),
                $row->getVisibility()->value,
                $row->isArchived(),
                $unread[$id] ?? 0,
                ($mentioned[$id] ?? 0) > 0,
                $row->getKind()->value,
            );
        }, $rows);
    }

    /**
     * {@inheritDoc}
     */
    public function channelsOf(string $scopeKey, int $limit = 200): array
    {
        if (!$this->owned->enabled()) {
            return [];
        }

        return array_values(array_map(static fn (ChannelRow $row): array => [
            'uuid'             => $row->getUuid(),
            'key'              => $row->getKey(),
            'conversationUuid' => $row->getConversation()->getUuid(),
            'name'             => $row->getName(),
            'description'      => $row->getDescription(),
            'visibility'       => $row->getVisibility()->value,
            'archived'         => $row->isArchived(),
            'kind'             => $row->getKind()->value,
        ], array_values(array_filter($this->channels->findInScope($scopeKey, min(1000, max(1, $limit))), fn (ChannelRow $row): bool => $this->owned->owns($row->getKey())))));
    }

    /**
     * {@inheritDoc}
     */
    public function canWrite(ChatUserInterface $user, string $channelUuid): bool
    {
        $row = $this->owned->rowByUuid($channelUuid);

        return $row instanceof ChannelRow && !$row->isArchived() && $this->owned->isMember($user, $row);
    }

    /**
     * {@inheritDoc}
     */
    public function get(ChatUserInterface $actor, string $channelUuid): array
    {
        return $this->views->channel($this->visible($actor, $channelUuid), $actor);
    }

    /**
     * {@inheritDoc}
     */
    public function create(ChatUserInterface $actor, ChatChannelDraft $draft, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp, ?string $idempotencyKey = null): array
    {
        $this->assertEnabled();
        $hash             = ChatIdempotency::hash(['channel_create', $draft->name, $draft->description, $draft->visibility->value, $draft->scope, array_map(static fn (ChatChannelRole $role): string => $role->value, $draft->people), array_map(static fn (ChatGroupRef $group): array => [$group->type, $group->id], $draft->groups)]);
        [$row, $replayed] = $this->manager->create($actor, $draft, $origin, $idempotencyKey === null ? null : ChatChannelManager::idempotencyKey($origin->value, $idempotencyKey), $hash);

        return ['channel' => $this->views->channel($row, $actor), 'replayed' => $replayed];
    }

    /**
     * {@inheritDoc}
     */
    public function update(ChatUserInterface $actor, string $channelUuid, ?string $name = null, string|false|null $description = false, ?ChatChannelVisibility $visibility = null, ?int $expectedVersion = null, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array
    {
        return $this->views->channel($this->manager->update($actor, $this->visible($actor, $channelUuid), $name, $description, $visibility, $expectedVersion, $origin), $actor);
    }

    /**
     * {@inheritDoc}
     */
    public function archive(ChatUserInterface $actor, string $channelUuid, bool $archived = true, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array
    {
        return $this->views->channel($this->manager->archive($actor, $this->visible($actor, $channelUuid), $archived, $origin), $actor);
    }

    /**
     * {@inheritDoc}
     */
    public function deleteChannel(ChatUserInterface $actor, string $channelUuid, string $confirmName, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array
    {
        // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
        $done = $this->trash()->delete($actor, $this->visible($actor, $channelUuid), $confirmName, $origin);

        return ['uuid' => $channelUuid, 'deletedAt' => $done['deletedAt']->format(DATE_ATOM), 'purgeAt' => $done['purgeAt']->format(DATE_ATOM)];
    }

    /**
     * {@inheritDoc}
     */
    public function restoreChannel(ChatUserInterface $actor, string $channelUuid, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array
    {
        $this->assertEnabled();
        // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
        $done = $this->trash()->restore($actor, $channelUuid, $origin);

        return ['channel' => $this->views->channel($done['channel'], $actor), 'renamed' => $done['renamed']];
    }

    /**
     * {@inheritDoc}
     */
    public function restoreHistory(ChatUserInterface $actor, string $channelUuid, string $snapshotUuid, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array
    {
        // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
        return $this->trash()->restoreHistory($actor, $this->visible($actor, $channelUuid), $snapshotUuid, $origin);
    }

    /**
     * {@inheritDoc}
     */
    public function historySnapshots(ChatUserInterface $actor, string $channelUuid): array
    {
        return $this->trash()->historySnapshots($actor, $this->visible($actor, $channelUuid));
    }

    /**
     * {@inheritDoc}
     */
    public function trashedChannels(ChatUserInterface $actor, ?string $scope = null, int $limit = 50): array
    {
        return $this->owned->enabled() ? $this->trash()->list($actor, $scope, $limit) : [];
    }

    /**
     * {@inheritDoc}
     */
    public function leave(ChatUserInterface $actor, string $channelUuid, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): void
    {
        $this->manager->leave($actor, $this->visible($actor, $channelUuid), $origin);
    }

    /**
     * {@inheritDoc}
     */
    public function rules(ChatUserInterface $actor, string $channelUuid, ?string $afterRuleId = null, int $limit = 50): array
    {
        $row   = $this->visible($actor, $channelUuid);
        $limit = min(100, max(1, $limit));
        $after = $afterRuleId === null ? null : $this->rules->findOneInChannel($row, $afterRuleId);
        $page  = $this->rules->pageOf($row, (int) $after?->getId(), $limit + 1);
        $more  = count($page) > $limit;
        $page  = array_slice($page, 0, $limit);

        return ['rules' => $this->views->rules($row, $page, $actor), 'next' => $more && $page !== [] ? $page[count($page) - 1]->getUuid() : null];
    }

    /**
     * {@inheritDoc}
     */
    public function addRules(ChatUserInterface $actor, string $channelUuid, array $people, array $groups, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp, ?string $idempotencyKey = null): array
    {
        $row  = $this->visible($actor, $channelUuid);
        $hash = ChatIdempotency::hash(['channel_members', $channelUuid, array_map(static fn (ChatChannelRole $role): string => $role->value, $people), array_map(static fn (ChatGroupRef $group): array => [$group->type, $group->id], $groups)]);
        // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
        $result = $this->manager->addRules($actor, $row, $people, $groups, $origin, $idempotencyKey === null ? null : ChatChannelManager::idempotencyKey($origin->value . "\n" . $channelUuid, $idempotencyKey), $hash);

        return [
            'added'     => $this->views->rules($row, $result['added'], $actor),
            'unchanged' => array_map(static fn (ChatChannelRule $rule): string => $rule->getUuid(), $result['unchanged']),
            'replayed'  => $result['replayed'],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function removeRule(ChatUserInterface $actor, string $channelUuid, string $ruleId, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): void
    {
        // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
        $this->manager->removeRule($actor, $this->visible($actor, $channelUuid), $ruleId, $origin);
    }

    /**
     * {@inheritDoc}
     */
    public function setRole(ChatUserInterface $actor, string $channelUuid, string $ruleId, ChatChannelRole $role, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp): array
    {
        $row = $this->visible($actor, $channelUuid);

        // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
        return $this->views->rules($row, [$this->manager->setRole($actor, $row, $ruleId, $role, $origin)], $actor)[0];
    }

    /**
     * {@inheritDoc}
     *
     * 2.26: `$scope`, `$archived` and `$facets` narrow the page and add the scope labels (ChatChannelExplorer::explore()).
     *
     * @param string|null $scope 2.26: one explorable scope only; null: every one
     * @param bool|null $archived 2.26: false leaves the archived channels out; null / true list them
     * @param bool $facets 2.26: answer `scopes` on the first page
     */
    public function explore(ChatUserInterface $actor, ?string $query = null, ?string $cursor = null, int $limit = 50, ?string $clientContext = null, ?string $scope = null, ?bool $archived = null, bool $facets = false): array
    {
        return $this->explorer->explore($actor, $query, $cursor, $limit, $clientContext, $scope, $archived, $facets);
    }

    /**
     * {@inheritDoc}
     */
    public function join(ChatUserInterface $actor, string $channel, ChatChannelOrigin $origin = ChatChannelOrigin::Mcp, ?string $idempotencyKey = null): array
    {
        $row = $this->owned->enabled() ? $this->byReference($channel) : null;
        if (!$row instanceof ChannelRow) {
            throw ChatChannelActionException::notFound();
        }
        $key = $idempotencyKey === null ? null : ChatChannelManager::idempotencyKey($origin->value . "\njoin\n" . $row->getUuid(), $idempotencyKey);
        // @igor-ignore - a write of the channel rows (database), not a change of the service's state.
        [$row, $replayed] = $this->manager->join($actor, $row, $origin, $key, ChatIdempotency::hash(['channel_join', $row->getUuid()]));

        return ['channel' => $this->views->channel($row, $actor), 'replayed' => $replayed];
    }

    /**
     * 2.21 (Q-A-11): the owned channel of a uuid or of a key (byte for byte: a look-alike key is unknown); no access
     * check.
     */
    public function byReference(string $channel): ?ChannelRow
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $channel) === 1) {
            return $this->row($channel);
        }

        return $this->owned->row($channel);
    }

    /**
     * The scopes the person may create channels in, with the policy's default first-class flag.
     *
     * @param ChatUserInterface $actor The person
     * @param ChatRequestContext|null $page The page the request comes from (web)
     * @param string|null $clientContext The client API context (client API)
     *
     * @return array{scopes: list<array{key: string, default: bool, canCreate: bool, canCreatePublic: bool}>} 2.22:
     *                                                                                                        `canCreatePublic` (a create may be public there)
     */
    public function scopes(ChatUserInterface $actor, ?ChatRequestContext $page = null, ?string $clientContext = null): array
    {
        if (!$this->owned->enabled()) {
            return ['scopes' => []];
        }
        $default = $this->owned->policy()->defaultScope($actor, $page, $clientContext);
        $scopes  = [];
        foreach ($this->owned->scopesOf($actor) as $scope) {
            $create   = $this->voter->decide(ChatChannelVoter::CREATE, new ChatChannelScope($scope), $actor);
            $scopes[] = ['key' => $scope, 'default' => $scope === $default, 'canCreate' => $create, 'canCreatePublic' => $create && $this->owned->allowsPublic($actor, $scope)];
        }

        return ['scopes' => $scopes];
    }

    /**
     * 2.26.1 (ZNM-I2): scopes() of the web, narrowed to the context the person chose in the host's header (2.24,
     * ChatWebContext::keyFor()): only the scopes whose ChatChannelPolicyInterface::contextOf() is that context, like
     * *Explore channels*. The dock's *Create channel* entry, the Create dialog's scope list and the built-in actions
     * use it, so a dialog opened in one context never offers a scope of another. Creating still asks the policy per
     * scope.
     *
     * @param ChatUserInterface $actor The person
     * @param string|null $context The web context; null: every scope (no resolver, no context)
     *
     * @return array{scopes: list<array{key: string, default: bool, canCreate: bool, canCreatePublic: bool}>}
     */
    public function scopesIn(ChatUserInterface $actor, ?string $context): array
    {
        $scopes = $this->scopes($actor)['scopes'];
        if ($context === null) {
            return ['scopes' => $scopes];
        }

        return ['scopes' => array_values(array_filter($scopes, fn (array $scope): bool => $this->contextOf($scope['key']) === $context))];
    }

    /**
     * People the actor may add in a scope (the host's ChatChannelPolicyInterface::peopleFor(), checked again: in the
     * scope, reachable; without the people who already have a person rule in `$channelUuid`).
     *
     * @throws ChatChannelActionException 404 for a scope the actor is not in or a channel they cannot see
     *
     * @return list<array{uuid: string, name: string, initials: string, avatarUrl: string|null}>
     */
    public function people(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit = 20, ?string $channelUuid = null): array
    {
        $scopeKey = $this->scope($actor, $scopeKey, $channelUuid);
        $row      = $channelUuid === null ? null : $this->visible($actor, $channelUuid);
        $limit    = min(50, max(1, $limit));
        $people   = [];
        foreach ($this->owned->policy()->peopleFor($actor, $scopeKey, $query === null ? null : mb_substr(trim($query), 0, 100), $limit) as $person) {
            if (count($people) >= $limit || !$this->owned->inScope($person, $scopeKey) || !$this->owned->isReachable($person)
                || ($row instanceof ChannelRow && $this->rules->personRule($row, $person) instanceof ChatChannelRule)) {
                continue;
            }
            $people[$person->getChatPublicId()] = $this->views->person($person);
        }

        return array_values($people);
    }

    /**
     * Groups the actor may add in a scope, one level at a time (amendment B: project, then its roles; never a flat list).
     *
     * @throws ChatChannelActionException 404 for a scope the actor is not in
     *
     * @return list<array<string, mixed>>
     */
    public function groups(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit = 20, ?ChatGroupRef $parent = null, ?string $channelUuid = null): array
    {
        $scopeKey = $this->scope($actor, $scopeKey, $channelUuid);
        $source   = $this->owned->groupSource();
        if (!$source instanceof ChatGroupSourceInterface) {
            return [];
        }
        $views = [];
        foreach ($source->search($actor, $scopeKey, $query === null ? null : mb_substr(trim($query), 0, 100), min(50, max(1, $limit)), $parent) as $view) {
            $views[$view->ref->key()] = $view->toArray();
        }

        return array_values($views);
    }

    /**
     * The scope a picker searches: the channel's (when given) or the asked one, which must be one of the actor's.
     *
     * @throws ChatChannelActionException
     */
    private function scope(ChatUserInterface $actor, string $scopeKey, ?string $channelUuid): string
    {
        if ($channelUuid !== null) {
            $row = $this->visible($actor, $channelUuid);
            if (!$this->voter->decide(ChatChannelVoter::MANAGE, $row, $actor)) {
                throw ChatChannelActionException::forbidden();
            }

            return $row->getScopeKey();
        }
        if (!$this->owned->enabled() || !$this->owned->inScope($actor, $scopeKey)) {
            throw ChatChannelActionException::notFound();
        }

        return $scopeKey;
    }

    /**
     * The client API context of a scope (ChatChannelPolicyInterface::contextOf()); null while channels are off.
     */
    public function contextOf(string $scopeKey): ?string
    {
        return $this->owned->enabled() ? $this->owned->policy()->contextOf($scopeKey) : null;
    }

    /**
     * The owned channel row of a public uuid (no access check: callers check SEE through the other methods).
     */
    public function row(string $channelUuid): ?ChannelRow
    {
        return $this->owned->rowByUuid($channelUuid);
    }

    /**
     * The `channel` block of a conversation for the viewer (null when it is not a ChatKit-owned channel).
     */
    /**
     * @return array{uuid: string, visibility: string, archived: bool, myRole: string|null}|null
     */
    public function blockFor(ChatConversation $conversation, ChatUserInterface $viewer): ?array
    {
        $key = $conversation->isChannel() ? (string) $conversation->getChannelKey() : '';
        $row = $this->owned->enabled() && $this->owned->owns($key) ? $this->owned->row($key) : null;

        return $row instanceof ChannelRow ? $this->views->block($row, $viewer) : null;
    }

    /**
     * The channel when the actor may see it (unknown, invisible, out of scope and feature off are the same 404).
     *
     * @throws ChatChannelActionException
     */
    public function visible(ChatUserInterface $actor, string $channelUuid): ChannelRow
    {
        $row = $this->owned->rowByUuid($channelUuid);
        if (!$row instanceof ChannelRow || !$this->voter->decide(ChatChannelVoter::SEE, $row, $actor)) {
            throw ChatChannelActionException::notFound();
        }

        return $row;
    }

    private function assertEnabled(): void
    {
        if (!$this->owned->enabled()) {
            throw ChatChannelActionException::notFound();
        }
    }
}
