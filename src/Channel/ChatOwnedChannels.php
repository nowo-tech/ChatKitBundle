<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Closure;
use LogicException;
use Nowo\ChatKitBundle\Contract\ChatAccessPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelBatchDeletePolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelDeletePolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelDeleteRef;
use Nowo\ChatKitBundle\Contract\ChatChannelExplorePolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelVisibilityPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatGroupSourceInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Doctrine\UnresolvedChatUser;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_filter;
use function array_is_list;
use function array_map;
use function array_values;
use function count;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function mb_substr;
use function sort;
use function str_starts_with;
use function strlen;

/**
 * 2.19 (spec 010): the store of ChatKit-owned channels. It answers the questions of the channel port
 * (ChatChannelSourceInterface: channels of a person, a channel by key, may use, members) from ChatKit's own rows, the
 * host policy (scopes) and the host group port, so the rest of the bundle keeps one code path.
 *
 * A person is a member when they are reachable, the channel's scope is one of their scopes now, and a person rule names
 * them or a group rule names one of their groups (exact `(type, id)` match). Membership is never cached across
 * requests (ChatChannelRequestMemo) and never read from `nowo_chat_participant`.
 */
final readonly class ChatOwnedChannels
{
    /** Audit ZMH-L1: the most candidates `memberCount()` examines. */
    public const int MEMBERS_COUNT_CAP = 1000;

    /** 2.23.1: the request's channel rows and rules (one read per channel, in batches). */
    private ChatChannelRowMap $map;

    /** 2.43: the undeletable marks of the channel list being built (call scoped, see withUndeletableScope()). */
    private ChatChannelUndeletableScope $undeletable;

    /**
     * @param bool $enabled `channels.enabled`
     * @param string $prefix `channels.key_prefix`
     * @param ChatChannelRowMap|null $rows 2.23.1: the request's channel rows and rules; null reads the database each time
     * @param list<string> $undeletableNames 2.40: `channels.undeletable_names`
     * @param int $trashDays 2.40: `channels.trash_days`
     */
    public function __construct(
        private ChatChannelRepository $channels,
        ChatChannelRuleRepository $rules,
        private ChatChannelRequestMemo $memo,
        private ChatAccessPolicyInterface $access,
        private bool $enabled = false,
        private string $prefix = 'chatkit:',
        private ?ChatChannelPolicyInterface $policy = null,
        private ?ChatGroupSourceInterface $groups = null,
        private ?LoggerInterface $logger = null,
        ?ChatChannelRowMap $rows = null,
        private array $undeletableNames = [],
        private int $trashDays = 30,
    ) {
        $this->map         = $rows ?? new ChatChannelRowMap($channels, $rules);
        $this->undeletable = new ChatChannelUndeletableScope();
    }

    /**
     * Whether ChatKit owns channels (`channels.enabled` with a policy).
     */
    public function enabled(): bool
    {
        return $this->enabled && $this->policy instanceof ChatChannelPolicyInterface;
    }

    /**
     * Whether a key is ChatKit's (it starts with `channels.key_prefix` while channels are on): only ChatKit answers it.
     *
     * @param string $key A channel key
     */
    public function owns(string $key): bool
    {
        return $this->enabled() && $this->prefix !== '' && str_starts_with($key, $this->prefix);
    }

    /**
     * The key prefix.
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * The host policy (channels on only).
     */
    public function policy(): ChatChannelPolicyInterface
    {
        return $this->policy ?? throw new LogicException('nowo_chat_kit: channels.enabled needs a ChatChannelPolicyInterface service.');
    }

    /**
     * The host group port, when there is one.
     */
    public function groupSource(): ?ChatGroupSourceInterface
    {
        return $this->groups;
    }

    /**
     * The user's scopes now (memoised for the request; invalid keys dropped).
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<string>
     */
    public function scopesOf(ChatUserInterface $user): array
    {
        if (!$this->enabled()) {
            return [];
        }

        return $this->memo->remember('scopes:' . $this->userKey($user), fn (): array => array_values(array_filter(
            $this->policy()->scopesOf($user),
            static fn (mixed $scope): bool => is_string($scope) && ChatChannelKey::isValid($scope),
        )));
    }

    /**
     * 2.22: the scopes whose public channels the person may find, open and join now: scopesOf(), narrowed by the
     * optional ChatChannelExplorePolicyInterface (only scopes that are also in scopesOf() are kept).
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<string> Scope keys
     */
    public function explorableScopesOf(ChatUserInterface $user): array
    {
        $scopes = $this->scopesOf($user);
        $policy = $this->policy;
        if ($scopes === [] || !$policy instanceof ChatChannelExplorePolicyInterface) {
            return $scopes;
        }

        return $this->memo->remember('explorable:' . $this->userKey($user), function () use ($policy, $user, $scopes): array {
            try {
                $answer = $policy->explorableScopesOf($user);
            } catch (Throwable $failure) {
                // Audit ZMI-L1: a failing port denies (no public channel to find or join); the class only is logged.
                $this->logger?->warning('ChatKit: the channel explore policy failed; no public channel is explorable.', ['policy' => get_debug_type($policy), 'exception' => $failure::class]);

                return [];
            }
            $explorable = [];
            foreach ($answer as $scope) {
                if (is_string($scope)) {
                    $explorable[$scope] = true;
                }
            }

            return array_values(array_filter($scopes, static fn (string $scope): bool => isset($explorable[$scope])));
        });
    }

    /**
     * 2.22: whether the scope is one of the user's explorable scopes now (explorableScopesOf()).
     *
     * @param ChatUserInterface $user The person
     * @param string $scopeKey The scope
     */
    public function isExplorable(ChatUserInterface $user, string $scopeKey): bool
    {
        return in_array($scopeKey, $this->explorableScopesOf($user), true);
    }

    /**
     * 2.22: whether a channel of the scope may be public (the optional ChatChannelVisibilityPolicyInterface; true
     * without it). Never memoised.
     *
     * @param ChatUserInterface|null $actor Who creates or changes the channel; null for the import
     * @param string $scopeKey The scope
     */
    public function allowsPublic(?ChatUserInterface $actor, string $scopeKey): bool
    {
        if (!$this->policy instanceof ChatChannelVisibilityPolicyInterface) {
            return true;
        }
        try {
            return $this->policy->allowsPublic($actor, $scopeKey);
        } catch (Throwable $failure) {
            // Audit ZMI-L1: a failing port denies (private only); the class only is logged.
            $this->logger?->warning('ChatKit: the channel visibility policy failed; the channel stays private.', ['policy' => get_debug_type($this->policy), 'exception' => $failure::class]);

            return false;
        }
    }

    /**
     * Whether the scope is one of the user's scopes now.
     *
     * @param ChatUserInterface $user The person
     * @param string $scopeKey The scope
     */
    public function inScope(ChatUserInterface $user, string $scopeKey): bool
    {
        return in_array($scopeKey, $this->scopesOf($user), true);
    }

    /**
     * The user's group refs in the scope (memoised for the request).
     *
     * @param ChatUserInterface $user The person
     * @param string $scopeKey The scope
     *
     * @return list<ChatGroupRef>
     */
    public function groupsOf(ChatUserInterface $user, string $scopeKey): array
    {
        if (!$this->groups instanceof ChatGroupSourceInterface) {
            return [];
        }
        $groups = $this->groups;

        return $this->memo->remember('groups:' . $this->userKey($user) . ':' . strlen($scopeKey) . '#' . $scopeKey, static fn (): array => array_values(array_filter(
            $groups->groupsOf($user, $scopeKey),
            static fn (mixed $ref): bool => $ref instanceof ChatGroupRef,
        )));
    }

    /**
     * Whether the user moderates the channel's scope (host policy; asked on every request).
     *
     * @param ChatUserInterface $user The person
     * @param ChannelRow $channel The channel
     */
    public function isModerator(ChatUserInterface $user, ChannelRow $channel): bool
    {
        return $this->enabled() && $this->reachable($user)
            && $this->memo->remember('moderator:' . $this->userKey($user) . ':' . strlen($channel->getScopeKey()) . '#' . $channel->getScopeKey(), fn (): bool => $this->policy()->isModerator($user, $channel->getScopeKey()));
    }

    /**
     * The ChatKit channel of a key (owned keys only).
     *
     * @param string $key A channel key
     */
    public function row(string $key): ?ChannelRow
    {
        $row = $this->owns($key) ? $this->map->byKey($key) : null;

        // 2.25 (spec 011): a channel an import is writing does not exist for anyone until it is sealed; 2.40 (spec
        // 025): nor one in the trash.
        return $row instanceof ChannelRow && !$row->isHidden() ? $row : null;
    }

    /**
     * 2.23.1: the ChatKit channel of a public uuid (owned keys only), from the request's identity map.
     *
     * @param string $uuid The channel uuid
     */
    public function rowByUuid(string $uuid): ?ChannelRow
    {
        $row = $this->enabled() ? $this->map->byUuid($uuid) : null;

        return $row instanceof ChannelRow && $this->owns($row->getKey()) && !$row->isHidden() ? $row : null;
    }

    /**
     * 2.23.1: keeps rows a list already loaded in the request's identity map, so the per-channel checks that follow
     * read neither the row nor (after the first one, in one batch) the rules again.
     *
     * @param iterable<ChannelRow> $rows The rows
     */
    public function prime(iterable $rows): void
    {
        if ($this->enabled()) {
            $this->map->prime($rows);
        }
    }

    /**
     * 2.23.1: loads the owned channels of these keys the request has not read yet, in one query (other keys are
     * ignored), before a list checks them one by one.
     *
     * @param iterable<string> $keys Channel keys
     */
    public function primeKeys(iterable $keys): void
    {
        $owned = [];
        foreach ($keys as $key) {
            if ($this->owns($key)) {
                $owned[] = $key;
            }
        }
        if ($owned !== []) {
            $this->map->primeKeys($owned);
        }
    }

    /**
     * The channel value of an owned key, as the port answers it.
     *
     * @param string $key A channel key
     */
    public function find(string $key): ?ChatChannel
    {
        $row = $this->row($key);

        return $row instanceof ChannelRow ? self::value($row) : null;
    }

    /**
     * Channels the user is a member of now.
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<ChatChannel>
     */
    public function channelsFor(ChatUserInterface $user): array
    {
        return array_map(self::value(...), $this->rowsFor($user));
    }

    /**
     * Channel rows the user is a member of now.
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<ChannelRow>
     */
    public function rowsFor(ChatUserInterface $user): array
    {
        if (!$this->enabled() || !$this->reachable($user)) {
            return [];
        }
        $scopes = $this->scopesOf($user);
        $groups = [];
        foreach ($scopes as $scope) {
            $groups[$scope] = $this->groupsOf($user, $scope);
        }

        $rows = array_values(array_filter(
            $this->channels->findForMember($scopes, $user, $groups),
            fn (ChannelRow $row): bool => $this->owns($row->getKey()),
        ));
        $this->map->prime($rows);

        return $rows;
    }

    /**
     * Whether the user is a member of the channel now.
     *
     * @param ChatUserInterface $user The person
     * @param ChannelRow $channel The channel
     */
    public function isMember(ChatUserInterface $user, ChannelRow $channel): bool
    {
        return $this->membershipOf($user, $channel) instanceof ChatChannelRule;
    }

    /**
     * How the user is a member now: their person rule, or the first group rule of one of their groups; null when not.
     *
     * @param ChatUserInterface $user The person
     * @param ChannelRow $channel The channel
     */
    public function membershipOf(ChatUserInterface $user, ChannelRow $channel): ?ChatChannelRule
    {
        if (!$this->enabled() || !$this->reachable($user) || !$this->inScope($user, $channel->getScopeKey())) {
            return null;
        }
        $mine = [];
        foreach ($channel->isImportedDirect() ? [] : $this->groupsOf($user, $channel->getScopeKey()) as $ref) {
            $mine[$ref->key()] = true;
        }
        $viaGroup = null;
        foreach ($this->map->rulesOf($channel) as $rule) {
            if ($rule->isPerson() && $rule->getUserReference() !== null && $rule->getUserReference() === ChatUserReferences::reference($user)) {
                return $rule;
            }
            // 2.47: an imported direct conversation has person members only (a group rule grants nothing there).
            $group = $channel->isImportedDirect() ? null : $rule->getGroup();
            if ($viaGroup === null && $group instanceof ChatGroupRef && isset($mine[$group->key()])) {
                $viaGroup = $rule;
            }
        }

        return $viaGroup;
    }

    /**
     * Whether the user is an admin of the channel now (a member whose person rule is `admin`).
     *
     * @param ChatUserInterface $user The person
     * @param ChannelRow $channel The channel
     */
    public function isAdmin(ChatUserInterface $user, ChannelRow $channel): bool
    {
        $rule = $this->membershipOf($user, $channel);

        return $rule instanceof ChatChannelRule && $rule->isPerson() && $rule->isAdmin();
    }

    /**
     * Audit ZMH-L1: how many people are members now, for lists (Explore). It examines at most `$cap` distinct
     * candidates (the people of the person rules first, then the people the group port answers), so the reachability
     * checks are bounded; `capped` is true when more candidates were left and the count is then a lower bound.
     * Memoised on the main request per channel (the answer does not depend on who asks; never across requests).
     *
     * @param ChannelRow $channel The channel
     * @param int $cap The most candidates examined
     *
     * @return array{count: int, capped: bool}
     */
    public function memberCount(ChannelRow $channel, int $cap = self::MEMBERS_COUNT_CAP): array
    {
        if (!$this->enabled()) {
            return ['count' => 0, 'capped' => false];
        }

        return $this->memo->remember('count:' . $channel->getUuid() . ':' . $cap, function () use ($channel, $cap): array {
            $people = [];
            $groups = [];
            foreach ($this->map->rulesOf($channel) as $rule) {
                $user  = $rule->getUser();
                $group = $channel->isImportedDirect() ? null : $rule->getGroup();
                if ($user instanceof ChatUserInterface) {
                    $people[] = $user;
                } elseif ($group instanceof ChatGroupRef) {
                    $groups[] = $group;
                }
            }
            $people = [...$people, ...$this->groupMembers($groups, $channel->getScopeKey())];
            $seen   = [];
            $count  = 0;
            foreach ($people as $person) {
                $key = $person instanceof ChatUserInterface ? ChatUserReferences::key($person) : null;
                if ($key === null || isset($seen[$key])) {
                    continue;
                }
                if (count($seen) >= $cap) {
                    return ['count' => $count, 'capped' => true];
                }
                $seen[$key] = true;
                if ($this->reachable($person) && $this->inScope($person, $channel->getScopeKey())) {
                    ++$count;
                }
            }

            return ['count' => $count, 'capped' => false];
        });
    }

    /**
     * Everyone who is a member now: the people of the person rules and of the group rules (through the group port),
     * reachable and in the channel's scope, once each.
     *
     * @param ChannelRow $channel The channel
     *
     * @return list<ChatUserInterface>
     */
    public function members(ChannelRow $channel): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $people = [];
        $groups = [];
        foreach ($this->map->rulesOf($channel) as $rule) {
            $user  = $rule->getUser();
            $group = $channel->isImportedDirect() ? null : $rule->getGroup(); // 2.47: person members only there.
            if ($user instanceof ChatUserInterface) {
                $people[] = $user;
            } elseif ($group instanceof ChatGroupRef) {
                $groups[] = $group;
            }
        }
        $people  = [...$people, ...$this->groupMembers($groups, $channel->getScopeKey())];
        $members = [];
        foreach ($people as $person) {
            $key = $person instanceof ChatUserInterface ? ChatUserReferences::key($person) : null;
            if ($key !== null && !isset($members[$key]) && $this->reachable($person) && $this->inScope($person, $channel->getScopeKey())) {
                $members[$key] = $person;
            }
        }

        return array_values($members);
    }

    /**
     * The channel value the port answers for a row: label = name, subtitle = description, read only = archived.
     *
     * @param ChannelRow $row The channel
     */
    public static function value(ChannelRow $row): ChatChannel
    {
        $description = $row->getDescription();

        return new ChatChannel($row->getKey(), $row->getName(), $row->isArchived(), $description === null ? null : mb_substr($description, 0, ChatChannel::SUBTITLE_MAX_LENGTH));
    }

    /**
     * 2.40 (spec 025): whether the channel may never be deleted: its name is one of `channels.undeletable_names`
     * (compared by look-alike skeleton), or the optional ChatChannelDeletePolicyInterface of `channels.policy` marks
     * it. A failing port answers "undeletable" (fail closed; the class only is logged). Never memoised across calls:
     * 2.43: inside withUndeletableScope() the marks of that list answer the channels it holds, every other channel asks
     * the port.
     *
     * @param ChannelRow $channel The channel
     */
    public function isUndeletable(ChannelRow $channel): bool
    {
        if ($this->undeletableByName($channel)) {
            return true;
        }
        if (!$this->policy instanceof ChatChannelDeletePolicyInterface) {
            return false;
        }
        // 2.43: a row of the list being built: its marks, resolved by the first question (one batch call per scope).
        if ($this->undeletable->holds($channel->getUuid())) {
            $marks = $this->undeletable->marks();
            if ($marks === null) {
                // Audit L-1: a policy that calls back into ChatKit during its batch call gets "undeletable", no port call.
                if ($this->undeletable->resolving()) {
                    return true;
                }
                $rows  = $this->undeletable->rows();
                $marks = $this->undeletable->resolveWith(fn (): array => $this->marksOf($rows));
            }

            return $marks[$channel->getUuid()] ?? true;
        }
        try {
            return $this->policy->isUndeletable($channel->getScopeKey(), $channel->getKey(), $channel->getUuid());
        } catch (Throwable $failure) {
            $this->logger?->warning('ChatKit: the channel delete policy failed; the channel cannot be deleted.', ['policy' => get_debug_type($this->policy), 'exception' => $failure::class]);

            return true;
        }
    }

    /**
     * 2.43: the undeletable channels among these rows: the names of `channels.undeletable_names` first (look-alike
     * skeleton, no port question for them), then ONE ChatChannelBatchDeletePolicyInterface::undeletableUuids() call for
     * the rest. A policy with only ChatChannelDeletePolicyInterface is asked once per remaining row, as before. A failing
     * batch, or one that answers anything but a list of strings, marks every row asked (fail closed; the class only is
     * logged); uuids that were not asked are ignored.
     *
     * @param list<ChannelRow> $rows The channels
     *
     * @return array<string, true> channel uuid => true, for the undeletable ones
     */
    public function undeletableAmong(array $rows): array
    {
        $undeletable = [];
        $asked       = [];
        foreach ($rows as $row) {
            if ($this->undeletableByName($row)) {
                $undeletable[$row->getUuid()] = true;
            } else {
                $asked[] = $row;
            }
        }
        $policy = $this->policy;
        if ($asked === [] || !$policy instanceof ChatChannelDeletePolicyInterface) {
            return $undeletable;
        }
        if (!$policy instanceof ChatChannelBatchDeletePolicyInterface) {
            foreach ($asked as $row) {
                if ($this->isUndeletable($row)) {
                    $undeletable[$row->getUuid()] = true;
                }
            }

            return $undeletable;
        }
        $marked = $this->askBatch($policy, $asked);
        foreach ($asked as $row) {
            if (isset($marked[$row->getUuid()])) {
                $undeletable[$row->getUuid()] = true;
            }
        }

        return $undeletable;
    }

    /**
     * 2.43: runs `$build` (a channel list) with these rows in an undeletable scope, so every isUndeletable() of the list
     * (ChatChannelVoter::DELETE, `permissions.delete`) answers from one undeletableAmong() of all its rows. Lazy: the
     * port is asked only by the first question for a row of the scope that no configured name answers (a viewer who
     * manages nothing asks nothing), at most once per scope; a failing batch keeps every row undeletable for the rest
     * of the scope, with no retry. Call scoped: the state is put back in a `finally` (an exception too), a nested scope
     * puts back the outer one, and nothing is kept across calls or requests. With no batch policy the list asks per
     * row, as before. A question asked while the batch call runs (a policy calling back into ChatKit) answers
     * "undeletable" for the rows of the scope, without a port call.
     *
     * `$build` must evaluate eagerly (build the arrays, not generators or closures run later): a value evaluated after
     * the scope ends asks the single port again.
     *
     * @template T
     *
     * @param list<ChannelRow> $rows The channels of the list
     * @param Closure(): T $build Builds the list
     *
     * @return T
     */
    public function withUndeletableScope(array $rows, Closure $build): mixed
    {
        if ($rows === [] || !$this->policy instanceof ChatChannelBatchDeletePolicyInterface) {
            return $build();
        }
        $previous = $this->undeletable->enter($rows);
        try {
            return $build();
        } finally {
            $this->undeletable->restore($previous);
        }
    }

    /**
     * 2.40 (spec 025): days a deleted channel stays in the trash before the purge (`channels.trash_days`).
     */
    public function trashDays(): int
    {
        return $this->trashDays;
    }

    /**
     * Whether the person is reachable now (persisted, resolved, allowed by ChatAccessPolicyInterface::isReachable()).
     *
     * @param ChatUserInterface $user The person
     */
    public function isReachable(ChatUserInterface $user): bool
    {
        return $this->reachable($user);
    }

    /**
     * 2.23.1: the people of these groups in the scope (host group port), memoised for the request by scope and group
     * set, so channels of a list that share their groups ask the port once.
     *
     * @param list<ChatGroupRef> $groups The channel's group rules
     * @param string $scopeKey The channel's scope
     *
     * @return array<mixed>
     */
    private function groupMembers(array $groups, string $scopeKey): array
    {
        $source = $this->groups;
        if ($groups === [] || !$source instanceof ChatGroupSourceInterface) {
            return [];
        }
        $keys = [];
        foreach ($groups as $group) {
            $keys[] = strlen($group->key()) . '#' . $group->key();
        }
        sort($keys);

        return $this->memo->remember('group-members:' . strlen($scopeKey) . '#' . $scopeKey . ':' . implode(',', $keys), static fn (): array => $source->members($groups, $scopeKey));
    }

    /**
     * 2.43: the marks of a scope's rows (channel uuid => undeletable), from one undeletableAmong().
     *
     * @param list<ChannelRow> $rows The scope's rows
     *
     * @return array<string, bool>
     */
    private function marksOf(array $rows): array
    {
        $undeletable = $this->undeletableAmong($rows);
        $marks       = [];
        foreach ($rows as $row) {
            $marks[$row->getUuid()] = isset($undeletable[$row->getUuid()]);
        }

        return $marks;
    }

    /**
     * Whether the channel's name is one of `channels.undeletable_names` (look-alike skeleton).
     */
    private function undeletableByName(ChannelRow $channel): bool
    {
        $skeleton = ChatChannelName::skeleton($channel->getName());
        foreach ($this->undeletableNames as $name) {
            if (ChatChannelName::skeleton($name) === $skeleton) {
                return true;
            }
        }

        return false;
    }

    /**
     * 2.43: the batch question for these rows; every row asked when it fails or answers anything but a list of strings.
     *
     * @param list<ChannelRow> $asked The rows asked
     *
     * @return array<string, true> channel uuid => true (uuids that were not asked included; the caller drops them)
     */
    private function askBatch(ChatChannelBatchDeletePolicyInterface $policy, array $asked): array
    {
        $refs = array_map(static fn (ChannelRow $row): ChatChannelDeleteRef => new ChatChannelDeleteRef($row->getScopeKey(), $row->getKey(), $row->getUuid()), $asked);
        try {
            $answer = self::uuidList($policy->undeletableUuids($refs));
            if ($answer !== null) {
                $marked = [];
                foreach ($answer as $uuid) {
                    $marked[$uuid] = true;
                }

                return $marked;
            }
            $this->logger?->warning('ChatKit: the channel delete policy answered something else than a list of uuids; the channels cannot be deleted.', ['policy' => get_debug_type($policy)]);
        } catch (Throwable $failure) {
            $this->logger?->warning('ChatKit: the channel delete policy failed; the channels cannot be deleted.', ['policy' => get_debug_type($policy), 'exception' => $failure::class]);
        }
        $marked = [];
        foreach ($asked as $row) {
            $marked[$row->getUuid()] = true;
        }

        return $marked;
    }

    /**
     * 2.43: the answer of a batch policy when it is a list of strings; null for anything else (the port is host code).
     *
     * @return list<string>|null
     */
    private static function uuidList(mixed $answer): ?array
    {
        if (!is_array($answer) || !array_is_list($answer)) {
            return null;
        }
        foreach ($answer as $uuid) {
            if (!is_string($uuid)) {
                return null;
            }
        }

        return $answer;
    }

    private function reachable(ChatUserInterface $user): bool
    {
        return ChatUserReferences::key($user) !== null && !$user instanceof UnresolvedChatUser && $this->access->isReachable($user);
    }

    private function userKey(ChatUserInterface $user): string
    {
        $key = (string) ChatUserReferences::key($user);

        return strlen($key) . '#' . $key;
    }

    /**
     * 2.19 (amendment B): the client API context of an owned channel (ChatChannelPolicyInterface::contextOf() of its
     * scope); null for an unknown key, without a policy, or when the scope maps to no context.
     *
     * @param string $key The channel key
     */
    public function contextOfKey(string $key): ?string
    {
        $row = $this->policy instanceof ChatChannelPolicyInterface ? $this->row($key) : null;

        return $row instanceof ChannelRow ? $this->policy?->contextOf($row->getScopeKey()) : null;
    }
}
