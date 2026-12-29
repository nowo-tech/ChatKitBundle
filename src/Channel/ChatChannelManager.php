<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatGroupSourceInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatIdempotencyKey;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Model\ChatChannel as ChannelValue;
use Nowo\ChatKitBundle\Model\ChatChannelDecision;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Realtime\ChatPublisher;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatIdempotencyKeyRepository;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Service\ChatIdempotencyConflict;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_map;
use function array_merge;
use function array_values;
use function count;
use function is_string;
use function mb_strlen;
use function preg_replace;
use function sort;
use function trim;

/**
 * 2.19 (spec 010): every change to a ChatKit-owned channel — create, rename / description / visibility, archive for
 * everyone, leave, add / remove rules, promote / demote. The web UI, the client API v1, the MCP facade and the import
 * share it, so they answer the same codes (ChatChannelActionException).
 *
 * Each action is one unit of work on ChatKit's private manager (ChatKitWrites::runRecovering(): the lost-savepoint
 * recovery of the house runner); realtime hints, ChatChannelChangedEvent and the recipient cache drop come after the
 * commit. Create needs no lock: the `(scope_key, name_key)` unique key decides a race (the loser answers 409
 * `name_taken`). Every other action locks the channel row first, then the conversation row (send locks only the
 * conversation: no deadlock), and reads the last-admin count, the archived flag and the actor's role under that lock.
 */
final readonly class ChatChannelManager
{
    /** Prefix of the stored `Idempotency-Key` of channel writes (the caller's key is hashed with its scope). */
    public const string IDEMPOTENCY_PREFIX = 'chan:';

    private TransactionRunnerInterface $transactions;

    /**
     * @param int $maxRulesPerRequest `channels.max_rules_per_request`
     * @param ChatChannelRowMap|null $rowMap The request's channel rows and rules (dropped under the lock)
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatOwnedChannels $owned,
        private ChatChannelVoter $voter,
        private ChatChannelRepository $channels,
        private ChatChannelRuleRepository $rules,
        private ChatConversationRepository $conversations,
        private ChatIdempotencyKeyRepository $keys,
        private ChatDirectoryInterface $directory,
        private ChatChannelRequestMemo $memo,
        private ?ChatRecipients $recipients = null,
        private ?ChatPublisher $publisher = null,
        private ?EventDispatcherInterface $events = null,
        private ClockInterface $clock = new Clock(),
        ?TransactionRunnerInterface $transactions = null,
        private int $maxRulesPerRequest = 50,
        private ?ChatChannelRowMap $rowMap = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * The stored form of a client's `Idempotency-Key` (hashed with where it came from: `web`, a token id, `mcp`).
     *
     * @param string $scope Where the key came from
     * @param string $key The client's key
     */
    public static function idempotencyKey(string $scope, string $key): string
    {
        return self::IDEMPOTENCY_PREFIX . hash('sha256', $scope . "\n" . $key);
    }

    /**
     * Creates a channel: the channel row, its conversation (ChatChannelOpeningEvent `create` first: a veto refuses),
     * the creator as admin, the members, the "created" line and the idempotency claim, in one unit of work.
     *
     * @param ChatUserInterface $actor The creator
     * @param ChatChannelDraft $draft What they asked for
     * @param ChatChannelOrigin $origin Where the request came from
     * @param string|null $idempotencyKey The stored key (idempotencyKey()); null for none
     * @param string|null $requestHash The request's hash (ChatIdempotency::hash()); with a key
     *
     * @throws ChatChannelActionException On any refusal (nothing is written)
     *
     * @return array{ChannelRow, bool} The channel, and whether an earlier request with the same key created it
     */
    public function create(ChatUserInterface $actor, ChatChannelDraft $draft, ChatChannelOrigin $origin, ?string $idempotencyKey = null, ?string $requestHash = null): array
    {
        if ($idempotencyKey !== null) {
            $replay = $this->replayCreate($actor, $idempotencyKey, (string) $requestHash);
            if ($replay instanceof ChannelRow) {
                return [$replay, true];
            }
        }
        $name        = $this->name($draft->name);
        $description = $this->description($draft->description);
        $scope       = $this->scope($actor, $draft, $origin);
        $decision    = $this->owned->policy()->canCreate($actor, $scope);
        if (!$decision->allowed) {
            $error = $decision->reason === ChatChannelDecision::LIMIT_REACHED ? 'limit_reached' : 'create_forbidden';
            $this->denied($error, $actor, null, $scope, $origin);

            throw new ChatChannelActionException($error, 403);
        }
        $this->assertVisibilityAllowed($actor, $scope, $draft->visibility, $origin);
        if (count($draft->people) + count($draft->groups) > $this->maxRulesPerRequest) {
            throw new ChatChannelActionException('too_many_rules', 422, ['max' => $this->maxRulesPerRequest]);
        }
        $people = $this->people($actor, $draft->people, $scope);
        $groups = $this->groups($actor, $draft->groups, $scope);
        $this->assertNameFree($actor, $scope, $name, null, $origin);

        $uuid = Uuid::v7()->toRfc4122();
        $key  = $this->owned->prefix() . $uuid;
        $now  = $this->clock->now();
        try {
            [$row, $added] = $this->write(function () use ($actor, $draft, $scope, $name, $description, $people, $groups, $uuid, $key, $now, $idempotencyKey, $requestHash): array {
                if ($idempotencyKey !== null && !$this->keys->claim($actor, $idempotencyKey, (string) $requestHash, $now)) {
                    throw new ChatIdempotencyConflict();
                }
                $conversation = $this->openConversation($actor, $key, $name, $now, ChatChannelOpeningEvent::ORIGIN_CREATE);
                $row          = new ChannelRow($conversation, $scope, $name, $description, $draft->visibility, $actor, $now, $uuid);
                $this->entityManager->persist($row);
                $added = [ChatChannelRule::person($row, $actor, ChatChannelRole::Admin, $actor, $now)];
                foreach ($people as [$person, $role]) {
                    if (!ChatUserReferences::same($person, $actor)) {
                        $added[] = ChatChannelRule::person($row, $person, $role, $actor, $now);
                    }
                }
                foreach ($groups as $group) {
                    $added[] = ChatChannelRule::group($row, $group, $actor, $now);
                }
                foreach ($added as $rule) {
                    $this->entityManager->persist($rule);
                }
                $this->entityManager->persist(ChatMessage::channelLine($conversation, $actor, 'chat.channel_line.created', NowoChatKitBundle::TRANSLATION_DOMAIN, ['name' => $name], $now));
                if ($idempotencyKey !== null) {
                    $this->entityManager->flush();
                    $this->keys->complete($actor, $idempotencyKey, [$uuid]);
                }

                return [$row, $added];
            });
        } catch (ChatIdempotencyConflict $conflict) {
            return [$this->replayCreate($actor, (string) $idempotencyKey, (string) $requestHash, true) ?? throw new ChatChannelActionException('idempotency_conflict', 409, [], $conflict), true];
        } catch (UniqueConstraintViolationException $lost) {
            // Another create of a look-alike name in the scope committed first (the unique key decided).
            $this->assertNameFree($actor, $scope, $name, null, $origin);

            throw new ChatChannelActionException('name_taken', 409, [], $lost);
        }
        $this->after($row, $actor, ChatChannelCapacity::Admin, $origin, array_merge(
            [[ChatChannelChange::Created, ['visibility' => $row->getVisibility()->value]]],
            array_map(fn (ChatChannelRule $rule): array => [ChatChannelChange::MemberAdded, $this->ruleDetails($rule)], $added),
        ), []);

        return [$row, false];
    }

    /**
     * Changes the name, the description and / or the visibility (admins and moderators). A stale `expectedVersion`
     * answers 409 `channel_conflict`; a rename to a look-alike of another channel of the scope answers 409 `name_taken`
     * (a rename to the same skeleton — case, separators — is allowed).
     *
     * @param ChatUserInterface $actor Who changes it
     * @param ChannelRow $channel The channel
     * @param string|null $name The new name; null keeps it
     * @param false|string|null $description The new description (null removes it); false keeps it
     * @param ChatChannelVisibility|null $visibility The new visibility; null keeps it
     * @param int|null $expectedVersion The version the actor saw; null: the last writer wins
     * @param ChatChannelOrigin $origin Where the request came from
     *
     * @throws ChatChannelActionException On any refusal (nothing is written)
     */
    public function update(ChatUserInterface $actor, ChannelRow $channel, ?string $name, string|false|null $description, ?ChatChannelVisibility $visibility, ?int $expectedVersion, ChatChannelOrigin $origin): ChannelRow
    {
        $this->assertNotLocked($actor, $channel, $origin);
        $this->assertCan(ChatChannelVoter::MANAGE, $actor, $channel, $origin);
        if ($visibility === ChatChannelVisibility::Public) {
            $this->assertMayOpen($actor, $channel, $origin);
        }
        $name        = $name === null ? null : $this->name($name);
        $description = $description === false ? false : $this->description($description);
        if ($name !== null && ChatChannelName::skeleton($name) !== $channel->getNameKey()) {
            $this->assertNameFree($actor, $channel->getScopeKey(), $name, $channel, $origin);
        }
        if ($visibility !== $channel->getVisibility()) {
            $this->assertVisibilityAllowed($actor, $channel->getScopeKey(), $visibility, $origin, $channel->getUuid());
        }
        try {
            [$capacity, $changes] = $this->write(function () use ($actor, &$channel, $name, $description, $visibility, $expectedVersion, $origin): array {
                $capacity = $this->lockFor(ChatChannelVoter::MANAGE, $actor, $channel, $origin);
                if ($visibility === ChatChannelVisibility::Public) {
                    $this->assertMayOpen($actor, $channel, $origin); // Read again under the lock (a leave committed meanwhile).
                }
                if ($channel->isArchived()) {
                    // Audit ZKF-I4: an archived channel is read only, its settings too (unarchive first).
                    throw new ChatChannelActionException('archived', 409);
                }
                if ($expectedVersion !== null && $expectedVersion !== $channel->getVersion()) {
                    throw new ChatChannelActionException('channel_conflict', 409, ['version' => $channel->getVersion()]);
                }
                if ($visibility instanceof ChatChannelVisibility && $visibility !== $channel->getVisibility()) {
                    // 2.22: asked again under the lock (the host rule may have changed meanwhile); audited (ZMI-L2).
                    // 2.22.1: before any other change, so a refused PATCH saves nothing (the name and description
                    // stay as they were: the request is all or nothing).
                    $this->assertVisibilityAllowed($actor, $channel->getScopeKey(), $visibility, $origin, $channel->getUuid());
                }
                $now     = $this->clock->now();
                $changes = [];
                if ($name !== null && $name !== $channel->getName()) {
                    $old = $channel->getName();
                    $channel->rename($name, $now);
                    $this->line($channel, $actor, $capacity, 'renamed', ['name' => $name], $now);
                    $changes[] = [ChatChannelChange::Renamed, ['old' => $old, 'new' => $name]];
                }
                if ($description !== false && $description !== $channel->getDescription()) {
                    $channel->describe($description, $now);
                    $this->line($channel, $actor, $capacity, 'description', [], $now);
                    $changes[] = [ChatChannelChange::DescriptionChanged, []];
                }
                if ($visibility instanceof ChatChannelVisibility && $visibility !== $channel->getVisibility()) {
                    $old = $channel->getVisibility();
                    $channel->changeVisibility($visibility, $now);
                    $this->line($channel, $actor, $capacity, $visibility === ChatChannelVisibility::Private ? 'private' : 'public', [], $now);
                    $changes[] = [ChatChannelChange::VisibilityChanged, ['old' => $old->value, 'new' => $visibility->value]];
                }

                return [$capacity, $changes];
            });
        } catch (UniqueConstraintViolationException $lost) {
            throw new ChatChannelActionException('name_taken', 409, [], $lost);
        }
        $this->after($channel, $actor, $capacity, $origin, $changes, []);

        return $channel;
    }

    /**
     * Archives the channel for everyone (read only for every member; no new rule), or unarchives it (admins and
     * moderators). Archiving an archived channel changes nothing. 2.22: unarchiving a public channel of a scope where
     * the actor may no longer make channels public (ChatChannelVisibilityPolicyInterface) makes it private (a system
     * line and a `visibility_changed` change).
     *
     * @param ChatUserInterface $actor Who does it
     * @param ChannelRow $channel The channel
     * @param bool $archived True to archive, false to unarchive
     * @param ChatChannelOrigin $origin Where the request came from
     *
     * @throws ChatChannelActionException On any refusal
     */
    public function archive(ChatUserInterface $actor, ChannelRow $channel, bool $archived, ChatChannelOrigin $origin): ChannelRow
    {
        $this->assertNotLocked($actor, $channel, $origin);
        $this->assertCan(ChatChannelVoter::ARCHIVE, $actor, $channel, $origin);
        [$capacity, $changes] = $this->write(function () use ($actor, &$channel, $archived, $origin): array {
            $capacity = $this->lockFor(ChatChannelVoter::ARCHIVE, $actor, $channel, $origin);
            if ($channel->isArchived() === $archived) {
                return [$capacity, []];
            }
            $now = $this->clock->now();
            $channel->archive($actor, $capacity === ChatChannelCapacity::Moderator, $archived ? $now : null, $now);
            $this->line($channel, $actor, $capacity, $archived ? 'archived' : 'unarchived', [], $now);
            $changes = [[$archived ? ChatChannelChange::Archived : ChatChannelChange::Unarchived, []]];
            // Audit ZMI-I4 (2.22): a public channel comes back private where the host no longer allows public ones.
            if (!$archived && !$channel->isPrivate() && !$this->owned->allowsPublic($actor, $channel->getScopeKey())) {
                $channel->changeVisibility(ChatChannelVisibility::Private, $now);
                $this->line($channel, $actor, $capacity, 'private', [], $now);
                $changes[] = [ChatChannelChange::VisibilityChanged, ['old' => ChatChannelVisibility::Public->value, 'new' => ChatChannelVisibility::Private->value]];
            }

            return [$capacity, $changes];
        });
        $this->after($channel, $actor, $capacity, $origin, $changes, []);

        return $channel;
    }

    /**
     * The actor removes their own person rule. Refused with 409 `last_admin` when they are the only admin and other
     * rules remain (a sole remaining person may leave), and with 422 `leave_through_group` while one of their groups
     * would still make them a member (they can close it for themselves instead).
     *
     * @param ChatUserInterface $actor Who leaves
     * @param ChannelRow $channel The channel
     * @param ChatChannelOrigin $origin Where the request came from
     *
     * @throws ChatChannelActionException On any refusal
     */
    public function leave(ChatUserInterface $actor, ChannelRow $channel, ChatChannelOrigin $origin): void
    {
        if (!$this->voter->decide(ChatChannelVoter::SEE, $channel, $actor)) {
            throw ChatChannelActionException::notFound();
        }
        $before = $this->owned->members($channel);
        $rule   = $this->write(function () use ($actor, &$channel): ChatChannelRule {
            $this->lock($channel);
            $rule  = $this->rules->personRule($channel, $actor);
            $group = $this->groupMembership($actor, $channel);
            if ($group instanceof ChatGroupRef) {
                throw new ChatChannelActionException('leave_through_group', 422, ['group' => ['type' => $group->type, 'id' => $group->id]]);
            }
            if (!$rule instanceof ChatChannelRule) {
                throw ChatChannelActionException::forbidden();
            }
            if (!$channel->isImportedDirect()) {
                // 2.47: an imported direct conversation has no admin duty (nobody manages it): anyone may leave.
                $this->assertNotLastAdmin($channel, $rule);
            }
            $this->entityManager->remove($rule);
            $this->line($channel, $actor, ChatChannelCapacity::Member, 'left', [], $this->clock->now());

            return $rule;
        });
        $this->after($channel, $actor, ChatChannelCapacity::Member, $origin, [[ChatChannelChange::Left, $this->ruleDetails($rule)]], $before);
    }

    /**
     * 2.21 (Explore / join): the actor joins a public, unarchived channel of one of their scopes (a person rule with role
     * `member`, the "joined" line, ChatChannelChangedEvent `joined`). Already a member (in person or through a group):
     * nothing is written and the answer is the same. Everything else — private, archived, out of scope, unknown,
     * unreachable — is 404 `not_found`, never 403. The channel row is locked first (then the conversation row), and the
     * join decision is read again under the lock; the `Idempotency-Key` is claimed in the same unit (a retry racing
     * the first attempt waits on the lock, then replays).
     *
     * @param ChatUserInterface $actor Who joins
     * @param ChannelRow $channel The channel
     * @param ChatChannelOrigin $origin Where the request came from
     * @param string|null $idempotencyKey The stored key (idempotencyKey()); null for none
     * @param string|null $requestHash The request's hash; with a key
     *
     * @throws ChatChannelActionException 404 `not_found`; 422 `idempotency_mismatch`
     *
     * @return array{ChannelRow, bool} The channel, and whether nothing was written (already a member, or a replay)
     */
    public function join(ChatUserInterface $actor, ChannelRow $channel, ChatChannelOrigin $origin, ?string $idempotencyKey = null, ?string $requestHash = null): array
    {
        $this->assertNotLocked($actor, $channel, $origin);
        if (!$this->voter->decide(ChatChannelVoter::SEE, $channel, $actor)) {
            throw ChatChannelActionException::notFound();
        }
        if ($idempotencyKey !== null && $this->claimed($actor, $idempotencyKey, (string) $requestHash)) {
            return $this->joinReplayed($actor, $channel);
        }
        if ($this->owned->isMember($actor, $channel)) {
            return [$channel, true];
        }
        if (!$this->voter->decide(ChatChannelVoter::JOIN, $channel, $actor)) {
            throw ChatChannelActionException::notFound();
        }
        $before = $this->owned->members($channel);
        $rule   = $this->write(function () use ($actor, &$channel, $origin, $idempotencyKey, $requestHash): ?ChatChannelRule {
            $this->lock($channel);
            $this->memo->reset();
            $this->assertNotLocked($actor, $channel, $origin);
            $now = $this->clock->now();
            if ($idempotencyKey !== null && !$this->keys->claim($actor, $idempotencyKey, (string) $requestHash, $now)) {
                return null; // The same key committed first: a replay, nothing is written.
            }
            if ($this->owned->isMember($actor, $channel)) {
                return null; // Joined meanwhile (another request, another key): the same answer.
            }
            if (!$this->voter->decide(ChatChannelVoter::JOIN, $channel, $actor)) {
                throw ChatChannelActionException::notFound(); // Archived, made private or left the scope meanwhile.
            }
            $rule = ChatChannelRule::person($channel, $actor, ChatChannelRole::Member, $actor, $now);
            $this->entityManager->persist($rule);
            $this->line($channel, $actor, ChatChannelCapacity::Member, 'joined', [], $now);
            if ($idempotencyKey !== null) {
                $this->entityManager->flush();
                $this->keys->complete($actor, $idempotencyKey, [$channel->getUuid()]);
            }

            return $rule;
        });
        if (!$rule instanceof ChatChannelRule) {
            return $this->joinReplayed($actor, $channel);
        }
        $this->after($channel, $actor, ChatChannelCapacity::Member, $origin, [[ChatChannelChange::Joined, $this->ruleDetails($rule)]], $before);

        return [$channel, false];
    }

    /**
     * 2.47: an imported direct conversation is locked: `404 not_found` for whoever cannot see it (no probing), else
     * `409 imported_direct_locked` (audited with ChatChannelDeniedEvent). Asked before every change and again under the
     * channel lock.
     *
     * @throws ChatChannelActionException
     */
    private function assertNotLocked(ChatUserInterface $actor, ChannelRow $channel, ChatChannelOrigin $origin): void
    {
        if (!$channel->isImportedDirect()) {
            return;
        }
        if (!$this->voter->decide(ChatChannelVoter::SEE, $channel, $actor)) {
            throw ChatChannelActionException::notFound();
        }
        $this->denied(ChatChannelActionException::IMPORTED_DIRECT_LOCKED, $actor, $channel->getUuid(), $channel->getScopeKey(), $origin);

        throw ChatChannelActionException::importedDirectLocked();
    }

    /**
     * 2.47: who is not a member of a private channel (a moderator of its scope) may not add members to it nor make it
     * public (`403 manage_forbidden`, audited): a moderator never reads a private channel they are not a member of.
     *
     * @throws ChatChannelActionException
     */
    private function assertMayOpen(ChatUserInterface $actor, ChannelRow $channel, ChatChannelOrigin $origin): void
    {
        if (!$channel->isPrivate() || $this->owned->isMember($actor, $channel)) {
            return;
        }
        $this->denied('manage_forbidden', $actor, $channel->getUuid(), $channel->getScopeKey(), $origin);

        throw ChatChannelActionException::forbidden();
    }

    /**
     * 2.22: a public channel needs the host's ChatChannelVisibilityPolicyInterface::allowsPublic() (403
     * `visibility_forbidden`, audited with ChatChannelDeniedEvent). Private is always allowed.
     */
    private function assertVisibilityAllowed(ChatUserInterface $actor, string $scope, ?ChatChannelVisibility $visibility, ChatChannelOrigin $origin, ?string $channelUuid = null): void
    {
        if ($visibility !== ChatChannelVisibility::Public || $this->owned->allowsPublic($actor, $scope)) {
            return;
        }
        $this->denied('visibility_forbidden', $actor, $channelUuid, $scope, $origin);

        throw new ChatChannelActionException('visibility_forbidden', 403);
    }

    /**
     * Audit ZMH-I4: a replayed join answers the state now. Still a member: the same answer. No longer a member (left
     * after the first join): `409 not_member` (join again with a new key). A channel out of sight is a 404 before
     * (join() checks SEE first).
     *
     * @return array{ChannelRow, bool}
     */
    private function joinReplayed(ChatUserInterface $actor, ChannelRow $channel): array
    {
        $this->memo->reset();
        if ($this->owned->isMember($actor, $channel)) {
            return [$channel, true];
        }

        throw new ChatChannelActionException('not_member', 409);
    }

    /**
     * Adds people and groups (admins and moderators; not on an archived channel). An existing rule is left as it is and
     * reported unchanged; a person may be added as `admin` directly.
     *
     * @param ChatUserInterface $actor Who adds
     * @param ChannelRow $channel The channel
     * @param array<string, ChatChannelRole> $people Public ids with their role
     * @param list<ChatGroupRef> $groups The groups
     * @param ChatChannelOrigin $origin Where the request came from
     * @param string|null $idempotencyKey The stored key; null for none
     * @param string|null $requestHash The request's hash; with a key
     *
     * @throws ChatChannelActionException On any refusal (nothing is written)
     *
     * @return array{added: list<ChatChannelRule>, unchanged: list<ChatChannelRule>, replayed: bool}
     */
    public function addRules(ChatUserInterface $actor, ChannelRow $channel, array $people, array $groups, ChatChannelOrigin $origin, ?string $idempotencyKey = null, ?string $requestHash = null): array
    {
        $this->assertNotLocked($actor, $channel, $origin);
        $this->assertCan(ChatChannelVoter::MANAGE, $actor, $channel, $origin);
        $this->assertMayOpen($actor, $channel, $origin);
        if (count($people) + count($groups) > $this->maxRulesPerRequest) {
            throw new ChatChannelActionException('too_many_rules', 422, ['max' => $this->maxRulesPerRequest]);
        }
        $replayed = $idempotencyKey !== null && $this->claimed($actor, $idempotencyKey, (string) $requestHash);
        $persons  = $this->people($actor, $people, $channel->getScopeKey());
        $refs     = $this->groups($actor, $groups, $channel->getScopeKey());
        if ($replayed) {
            // Audit ZKF-L6: a replay writes nothing (no rule, no line, no event): the rules there now are reported unchanged.
            return ['added' => [], 'unchanged' => $this->existingRules($channel, $persons, $refs), 'replayed' => true];
        }
        $before                                    = $this->owned->members($channel);
        [$capacity, $added, $unchanged, $replayed] = $this->write(function () use ($actor, &$channel, $persons, $refs, $origin, $idempotencyKey, $requestHash): array {
            $capacity = $this->lockFor(ChatChannelVoter::MANAGE, $actor, $channel, $origin);
            $this->assertMayOpen($actor, $channel, $origin);
            if ($channel->isArchived()) {
                throw new ChatChannelActionException('archived', 409);
            }
            $now = $this->clock->now();
            if ($idempotencyKey !== null && !$this->keys->claim($actor, $idempotencyKey, (string) $requestHash, $now)) {
                // A request with the same key is running or committed: a replay, nothing is written (audit ZKF-L6).
                return [$capacity, [], $this->existingRules($channel, $persons, $refs), true];
            }
            $added     = [];
            $unchanged = [];
            foreach ($persons as [$person, $role]) {
                $existing = $this->rules->personRule($channel, $person);
                if ($existing instanceof ChatChannelRule) {
                    $unchanged[] = $existing;
                } else {
                    $added[] = ChatChannelRule::person($channel, $person, $role, $actor, $now);
                }
            }
            foreach ($refs as $ref) {
                $existing = $this->rules->groupRule($channel, $ref);
                if ($existing instanceof ChatChannelRule) {
                    $unchanged[] = $existing;
                } else {
                    $added[] = ChatChannelRule::group($channel, $ref, $actor, $now);
                }
            }
            foreach ($added as $rule) {
                $this->entityManager->persist($rule);
            }
            if ($added !== []) {
                $this->line($channel, $actor, $capacity, 'added', ['count' => (string) count($added)], $now);
            }

            return [$capacity, $added, $unchanged, false];
        });
        $this->after($channel, $actor, $capacity, $origin, array_map(fn (ChatChannelRule $rule): array => [ChatChannelChange::MemberAdded, $this->ruleDetails($rule)], $added), $before);

        return ['added' => $added, 'unchanged' => $unchanged, 'replayed' => $replayed];
    }

    /**
     * Removes a rule (admins and moderators); removing one's own person rule is a leave. An admin cannot remove the
     * last admin while other rules remain (409 `last_admin`); a moderator can.
     *
     * @param ChatUserInterface $actor Who removes
     * @param ChannelRow $channel The channel
     * @param string $ruleId The rule's public id
     * @param ChatChannelOrigin $origin Where the request came from
     *
     * @throws ChatChannelActionException On any refusal
     */
    public function removeRule(ChatUserInterface $actor, ChannelRow $channel, string $ruleId, ChatChannelOrigin $origin): void
    {
        $own = $this->rules->findOneInChannel($channel, $ruleId);
        if ($own instanceof ChatChannelRule && $own->isPerson() && $own->getUserReference() === ChatUserReferences::reference($actor)) {
            $this->leave($actor, $channel, $origin);

            return;
        }
        $this->assertNotLocked($actor, $channel, $origin);
        $this->assertCan(ChatChannelVoter::MANAGE, $actor, $channel, $origin);
        $before                     = $this->owned->members($channel);
        [$capacity, $rule, $detail] = $this->write(function () use ($actor, &$channel, $ruleId, $origin): array {
            $capacity = $this->lockFor(ChatChannelVoter::MANAGE, $actor, $channel, $origin);
            $rule     = $this->rules->findOneInChannel($channel, $ruleId) ?? throw new ChatChannelActionException('not_found', 404);
            if ($capacity !== ChatChannelCapacity::Moderator) {
                $this->assertNotLastAdmin($channel, $rule);
            }
            $detail = $this->ruleDetails($rule);
            $this->entityManager->remove($rule);
            $this->line($channel, $actor, $capacity, 'removed', ['count' => '1'], $this->clock->now());

            return [$capacity, $rule, $detail];
        });
        unset($rule);
        $this->after($channel, $actor, $capacity, $origin, [[ChatChannelChange::MemberRemoved, $detail]], $before);
    }

    /**
     * Promotes or demotes a person rule (admins and moderators; 422 `not_a_person` for a group rule). An admin cannot
     * demote the last admin while other rules remain (409 `last_admin`); a moderator can.
     *
     * @param ChatUserInterface $actor Who changes it
     * @param ChannelRow $channel The channel
     * @param string $ruleId The rule's public id
     * @param ChatChannelRole $role The new role
     * @param ChatChannelOrigin $origin Where the request came from
     *
     * @throws ChatChannelActionException On any refusal
     */
    public function setRole(ChatUserInterface $actor, ChannelRow $channel, string $ruleId, ChatChannelRole $role, ChatChannelOrigin $origin): ChatChannelRule
    {
        $this->assertNotLocked($actor, $channel, $origin);
        $this->assertCan(ChatChannelVoter::MANAGE, $actor, $channel, $origin);
        [$capacity, $rule, $changed] = $this->write(function () use ($actor, &$channel, $ruleId, $role, $origin): array {
            $capacity = $this->lockFor(ChatChannelVoter::MANAGE, $actor, $channel, $origin);
            $rule     = $this->rules->findOneInChannel($channel, $ruleId) ?? throw new ChatChannelActionException('not_found', 404);
            if (!$rule->isPerson()) {
                throw new ChatChannelActionException('not_a_person', 422);
            }
            if ($rule->getRole() === $role) {
                return [$capacity, $rule, false];
            }
            if ($role === ChatChannelRole::Member && $capacity !== ChatChannelCapacity::Moderator) {
                $this->assertNotLastAdmin($channel, $rule);
            }
            $rule->changeRole($role);
            $this->line($channel, $actor, $capacity, 'role', [], $this->clock->now());

            return [$capacity, $rule, true];
        });
        $this->after($channel, $actor, $capacity, $origin, $changed ? [[ChatChannelChange::RoleChanged, $this->ruleDetails($rule)]] : [], []);

        return $rule;
    }

    /**
     * Inside an import's unit of work: the conversation of a kept key (created when missing, ChatChannelOpeningEvent
     * `import` first).
     *
     * @internal ChatChannelImporter only
     */
    public function importConversation(ChatUserInterface $actor, string $key, string $name, DateTimeImmutable $now): ChatConversation
    {
        return $this->conversations->findChannel($key) ?? $this->openConversation($actor, $key, $name, $now, ChatChannelOpeningEvent::ORIGIN_IMPORT);
    }

    /**
     * Runs one write unit of work on ChatKit's manager (the house recovery on failure).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function write(callable $work): mixed
    {
        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, $work);
    }

    /**
     * After a commit: the request memo and the recipient cache dropped, a `list` hint to everyone the channel reaches
     * (before and after), a `conversation` hint to its readers, then the events.
     *
     * @param list<array{ChatChannelChange, array<string, bool|int|string|null>}> $changes
     * @param list<ChatUserInterface> $before Members before the change (for membership changes)
     */
    public function after(ChannelRow $channel, ?ChatUserInterface $actor, ChatChannelCapacity $capacity, ChatChannelOrigin $origin, array $changes, array $before): void
    {
        if ($changes === []) {
            return;
        }
        $this->memo->reset();
        $this->recipients?->forget($channel->getConversation());
        $reached = [];
        foreach ([...$before, ...$this->owned->members($channel)] as $user) {
            $reached[(string) ChatUserReferences::key($user)] = $user;
        }
        $this->publisher?->publish('list', [], array_values($reached));
        $this->publisher?->publish('conversation', ['conversationUuid' => $channel->getConversation()->getUuid()], array_values($reached));
        foreach ($changes as [$change, $details]) {
            $this->events?->dispatch(new ChatChannelChangedEvent(
                $change,
                $channel->getUuid(),
                $channel->getConversation()->getUuid(),
                $channel->getScopeKey(),
                $actor instanceof ChatUserInterface ? ChatUserReferences::reference($actor) : null,
                $capacity,
                $origin,
                $details,
            ));
        }
    }

    /**
     * The details of a rule in ChatChannelChangedEvent: ids and enum values, the person's reference.
     *
     * @return array<string, bool|int|string|null>
     */
    public function ruleDetails(ChatChannelRule $rule): array
    {
        $group = $rule->getGroup();

        return [
            'ruleId'     => $rule->getUuid(),
            'kind'       => $rule->getKind()->value,
            'role'       => $rule->getRole()->value,
            'subjectRef' => $rule->getUserReference(),
            'groupType'  => $group?->type,
            'groupId'    => $group?->id,
        ];
    }

    /**
     * The normalised name, or 422 `invalid_name` with the reason.
     *
     * @throws ChatChannelActionException
     */
    public function name(string $name): string
    {
        $normalised = ChatChannelName::normalise($name);

        return $normalised['name'] ?? throw new ChatChannelActionException('invalid_name', 422, ['reason' => (string) $normalised['reason']]);
    }

    /**
     * The description: trimmed, control and bidi characters dropped, empty → null; 422 `description_length` over 250.
     *
     * @throws ChatChannelActionException
     */
    public function description(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }
        $description = trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', $description));
        if (mb_strlen($description) > ChannelRow::DESCRIPTION_MAX_LENGTH) {
            throw new ChatChannelActionException('description_length', 422, ['max' => ChannelRow::DESCRIPTION_MAX_LENGTH]);
        }

        return $description === '' ? null : $description;
    }

    /**
     * Whether the actor may act in this capacity now (SEE first: an invisible channel is 404, never 403).
     *
     * @throws ChatChannelActionException 404 or 403
     */
    private function assertCan(string $attribute, ChatUserInterface $actor, ChannelRow $channel, ChatChannelOrigin $origin): void
    {
        if (!$this->voter->decide(ChatChannelVoter::SEE, $channel, $actor)) {
            throw ChatChannelActionException::notFound();
        }
        if (!$this->voter->decide($attribute, $channel, $actor)) {
            $this->denied('manage_forbidden', $actor, $channel->getUuid(), $channel->getScopeKey(), $origin);

            throw ChatChannelActionException::forbidden();
        }
    }

    /**
     * The channel row locked (then the conversation row), and the actor's capacity read again under the lock.
     *
     * @throws ChatChannelActionException 403 when the actor lost the right meanwhile
     */
    private function lockFor(string $attribute, ChatUserInterface $actor, ChannelRow &$channel, ChatChannelOrigin $origin): ChatChannelCapacity
    {
        $this->lock($channel);
        $this->memo->reset();
        // The rights as committed now: a demotion another request committed while this one waited for the lock (this
        // manager and the request's row map may still hold the older rules).
        $this->rowMap?->reset();
        $this->rules->freshRulesOf($channel);
        // 2.47: marked as an imported direct conversation while this request waited (read again under the lock).
        $this->assertNotLocked($actor, $channel, $origin);
        if (!$this->voter->decide($attribute, $channel, $actor)) {
            throw ChatChannelActionException::forbidden();
        }

        return $this->owned->isAdmin($actor, $channel) ? ChatChannelCapacity::Admin : ChatChannelCapacity::Moderator;
    }

    /**
     * Locks the channel row, then its conversation row. `$channel` becomes the managed instance (an earlier failed write
     * of the request may have detached the chat rows: ChatKitWrites::attach()).
     */
    private function lock(ChannelRow &$channel): void
    {
        $channel = ChatKitWrites::attach($this->entityManager, $channel);
        $this->channels->lock($channel);
        if ($channel->isDeleted()) {
            // 2.40 (spec 025): deleted while the request waited for the lock: the channel is gone for everyone.
            throw ChatChannelActionException::notFound();
        }
        $this->conversations->lockActivity($channel->getConversation());
    }

    /**
     * 409 `last_admin` when removing or demoting this rule would leave a channel with other rules without an admin.
     */
    private function assertNotLastAdmin(ChannelRow $channel, ChatChannelRule $rule): void
    {
        if ($rule->isPerson() && $rule->isAdmin() && $this->rules->countAdmins($channel) <= 1 && $this->rules->countRules($channel) > 1) {
            throw new ChatChannelActionException('last_admin', 409);
        }
    }

    /**
     * The rules the channel holds now for the requested people and groups (a replayed add reports them unchanged).
     *
     * @param list<array{ChatUserInterface, ChatChannelRole}> $persons
     * @param list<ChatGroupRef> $refs
     *
     * @return list<ChatChannelRule>
     */
    private function existingRules(ChannelRow $channel, array $persons, array $refs): array
    {
        $rules = [];
        foreach ($persons as [$person]) {
            $rule = $this->rules->personRule($channel, $person);
            if ($rule instanceof ChatChannelRule) {
                $rules[] = $rule;
            }
        }
        foreach ($refs as $ref) {
            $rule = $this->rules->groupRule($channel, $ref);
            if ($rule instanceof ChatChannelRule) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /**
     * The first of the actor's groups the channel names (they would stay a member through it); null when none.
     */
    private function groupMembership(ChatUserInterface $actor, ChannelRow $channel): ?ChatGroupRef
    {
        if (!$this->owned->inScope($actor, $channel->getScopeKey())) {
            return null;
        }
        foreach ($this->owned->groupsOf($actor, $channel->getScopeKey()) as $ref) {
            if ($this->rules->groupRule($channel, $ref) instanceof ChatChannelRule) {
                return $ref;
            }
        }

        return null;
    }

    /**
     * Posts a channel line: the actor is named when they act as admin or member, never as a moderator.
     *
     * @param array<string, string> $params
     */
    private function line(ChannelRow $channel, ChatUserInterface $actor, ChatChannelCapacity $capacity, string $what, array $params, DateTimeImmutable $now): void
    {
        $conversation = $channel->getConversation();
        $stored       = $this->conversations->lockActivity($conversation);
        if (!$stored instanceof DateTimeImmutable || $now > $stored) {
            $conversation->touch($now);
        }
        $named = $capacity !== ChatChannelCapacity::Moderator;
        $key   = 'chat.channel_line.' . $what . ($named ? '' : '_moderator');
        $this->entityManager->persist(ChatMessage::channelLine($conversation, $named ? $actor : null, $key, NowoChatKitBundle::TRANSLATION_DOMAIN, $params, $now));
    }

    /**
     * The conversation row of a new owned key, inside the unit of work: ChatChannelOpeningEvent first (a veto or a
     * listener's exception refuses the create).
     *
     * @throws ChatChannelActionException 403 `create_forbidden` on a veto
     */
    private function openConversation(ChatUserInterface $actor, string $key, string $name, DateTimeImmutable $now, string $origin): ChatConversation
    {
        $opening = new ChatChannelOpeningEvent(new ChannelValue($key, $name), $actor, $origin);
        $this->events?->dispatch($opening);
        if ($opening->isDenied()) {
            throw new ChatChannelActionException('create_forbidden', 403, $opening->reason() === '' ? [] : ['message' => $opening->reason()]);
        }
        $conversation = ChatConversation::channel($key, $now);
        $this->entityManager->persist($conversation);

        return $conversation;
    }

    /**
     * The scope of a new channel: the asked one, else the policy's default, else the only scope (422
     * `scope_required` when several); 403 `create_forbidden` outside the actor's scopes.
     *
     * @throws ChatChannelActionException
     */
    private function scope(ChatUserInterface $actor, ChatChannelDraft $draft, ChatChannelOrigin $origin): string
    {
        $scopes = $this->owned->scopesOf($actor);
        $scope  = $draft->scope ?? $this->owned->policy()->defaultScope($actor, $draft->page, $draft->clientContext) ?? (count($scopes) === 1 ? $scopes[0] : null);
        if ($scope === null) {
            if ($scopes === []) {
                $this->denied('create_forbidden', $actor, null, null, $origin);

                throw new ChatChannelActionException('create_forbidden', 403);
            }

            throw new ChatChannelActionException('scope_required', 422, ['scopes' => $scopes]);
        }
        if (!$this->owned->inScope($actor, $scope)) {
            $this->denied('create_forbidden', $actor, null, $scope, $origin);

            throw new ChatChannelActionException('create_forbidden', 403);
        }

        return $scope;
    }

    /**
     * The people to add: each public id must be a reachable person of the scope; one refusal refuses all (422
     * `unknown_member` with the ids).
     *
     * @param array<string, ChatChannelRole> $people
     *
     * @throws ChatChannelActionException
     *
     * @return list<array{ChatUserInterface, ChatChannelRole}>
     */
    private function people(ChatUserInterface $actor, array $people, string $scope): array
    {
        unset($actor);
        $found   = [];
        $unknown = [];
        foreach ($people as $id => $role) {
            $id     = (string) $id;
            $person = $id === '' ? null : $this->directory->findByPublicId($id);
            if (!$person instanceof ChatUserInterface || $person->getChatPublicId() !== $id || !$this->owned->inScope($person, $scope) || !$this->owned->isReachable($person)) {
                $unknown[] = $id;

                continue;
            }
            $found[] = [$person, $role];
        }
        if ($unknown !== []) {
            sort($unknown);

            throw new ChatChannelActionException('unknown_member', 422, ['members' => $unknown]);
        }

        return $found;
    }

    /**
     * The groups to add: each must pass ChatGroupSourceInterface::canAssign() (422 `member_not_allowed` with the refs;
     * also without a group port).
     *
     * @param list<ChatGroupRef> $groups
     *
     * @throws ChatChannelActionException
     *
     * @return list<ChatGroupRef>
     */
    private function groups(ChatUserInterface $actor, array $groups, string $scope): array
    {
        $source  = $this->owned->groupSource();
        $refused = [];
        $kept    = [];
        foreach ($groups as $group) {
            if (!$source instanceof ChatGroupSourceInterface || !$source->canAssign($actor, $group, $scope)) {
                $refused[] = ['type' => $group->type, 'id' => $group->id];

                continue;
            }
            $kept[$group->key()] = $group;
        }
        if ($refused !== []) {
            throw new ChatChannelActionException('member_not_allowed', 422, ['groups' => $refused]);
        }

        return array_values($kept);
    }

    /**
     * 409 `name_taken` when another channel of the scope holds the name's skeleton (`details.similarTo` and, 2.39,
     * `details.archived` only when the actor can see it); a look-alike (another spelling) also dispatches ChatChannelDeniedEvent.
     *
     * @throws ChatChannelActionException
     */
    private function assertNameFree(ChatUserInterface $actor, string $scope, string $name, ?ChannelRow $except, ChatChannelOrigin $origin): void
    {
        $holder = $this->channels->findNameHolder($scope, ChatChannelName::skeleton($name), $except);
        if (!$holder instanceof ChannelRow) {
            return;
        }
        if ($holder->getName() !== $name) {
            $this->denied('name_taken', $actor, $except?->getUuid(), $scope, $origin);
        }

        // 2.39 (spec 024): `archived` says an archived channel holds the name (with `similarTo`, only when visible).
        throw new ChatChannelActionException('name_taken', 409, $this->voter->decide(ChatChannelVoter::SEE, $holder, $actor) ? ['similarTo' => $holder->getName(), 'archived' => $holder->isArchived()] : []);
    }

    /**
     * What an earlier create with this key made; null when the key is new.
     *
     * @throws ChatChannelActionException 422 `idempotency_mismatch` when the key was used for another request; 404 when
     *                                    the creator can no longer see the channel
     */
    private function replayCreate(ChatUserInterface $actor, string $key, string $hash, bool $lock = false): ?ChannelRow
    {
        $row = $this->keys->findOneFor($actor, $key, $lock);
        if (!$row instanceof ChatIdempotencyKey) {
            return null;
        }
        if ($row->getRequestHash() !== $hash) {
            throw new ChatChannelActionException('idempotency_mismatch', 422);
        }
        $uuid    = $row->getResult()[0] ?? null;
        $channel = is_string($uuid) ? $this->channels->findOneByChannelUuid($uuid) : null;
        if ($channel instanceof ChannelRow) {
            // Audit ZKF-L1: a replay shows the channel only while the creator may still see it (the same 404 otherwise).
            $this->memo->reset();
            if (!$this->voter->decide(ChatChannelVoter::SEE, $channel, $actor)) {
                throw ChatChannelActionException::notFound();
            }
        }

        return $channel;
    }

    /**
     * Whether an earlier request already used this key (same request: a replay; another request: 422).
     *
     * @throws ChatChannelActionException
     */
    private function claimed(ChatUserInterface $actor, string $key, string $hash): bool
    {
        $row = $this->keys->findOneFor($actor, $key);
        if (!$row instanceof ChatIdempotencyKey) {
            return false;
        }
        if ($row->getRequestHash() !== $hash) {
            throw new ChatChannelActionException('idempotency_mismatch', 422);
        }

        return true;
    }

    private function denied(string $error, ChatUserInterface $actor, ?string $channelUuid, ?string $scope, ChatChannelOrigin $origin): void
    {
        $this->events?->dispatch(new ChatChannelDeniedEvent($error, ChatUserReferences::reference($actor), $channelUuid, $scope, $origin));
    }
}
