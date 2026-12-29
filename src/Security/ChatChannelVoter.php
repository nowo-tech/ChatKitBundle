<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Security;

use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Model\ChatChannelScope;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatCurrentUserPort;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

use function in_array;

/**
 * 2.19 (spec 010): the permissions of ChatKit-owned channels. Deny by default, re-read on every request (no answer is
 * kept between requests). Controllers, the client API and the MCP facade ask it; they never decide inline.
 *
 * | Attribute | Granted to |
 * |-----------|------------|
 * | CREATE (subject ChatChannelScope) | channels on, scope ∈ scopesOf(user), ChatChannelPolicyInterface::canCreate() allowed |
 * | SEE | a member; for a public channel anyone with its scope in explorableScopesOf() (2.22; scopesOf() without the explore port); the scope's moderator |
 * | JOIN | public, not archived, scope in explorableScopesOf() (2.22), not a member yet, reachable (2.21) |
 * | LEAVE | a person rule names the user |
 * | MANAGE, ARCHIVE | an admin who is still a member in scope; the scope's moderator |
 * | DELETE (2.40) | the same as MANAGE, on a channel that is not undeletable (ChatOwnedChannels::isUndeletable()) nor being imported; a private channel only as one of its members |
 * | RESTORE (2.40) | on a channel in the trash: the same as DELETE's people (its rules stay while it is in the trash) |
 *
 * 2.40 (spec 025): a channel in the trash grants nothing but RESTORE.
 *
 * 2.47: an imported direct conversation (ChatChannel::isImportedDirect()) grants SEE and LEAVE to its members only and
 * nothing else to anyone (no moderator sees it, nobody joins, manages, archives, deletes or restores it).
 *
 * @extends Voter<string, ChatChannel|ChatChannelScope>
 */
final class ChatChannelVoter extends Voter
{
    public const string CREATE  = 'nowo_chat.channel.create';
    public const string SEE     = 'nowo_chat.channel.see';
    public const string JOIN    = 'nowo_chat.channel.join';
    public const string LEAVE   = 'nowo_chat.channel.leave';
    public const string MANAGE  = 'nowo_chat.channel.manage';
    public const string ARCHIVE = 'nowo_chat.channel.archive';
    public const string DELETE  = 'nowo_chat.channel.delete';
    public const string RESTORE = 'nowo_chat.channel.restore';

    private const array CHANNEL_ATTRIBUTES = [self::SEE, self::JOIN, self::LEAVE, self::MANAGE, self::ARCHIVE, self::DELETE, self::RESTORE];

    /**
     * @param ChatOwnedChannels $channels ChatKit's channels, the host policy and groups
     * @param ChatCurrentUserPort|null $currentUser Maps the token's user to the chat participant
     */
    public function __construct(
        private readonly ChatOwnedChannels $channels,
        private readonly ?ChatCurrentUserPort $currentUser = null,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($subject instanceof ChatChannelScope && $attribute === self::CREATE)
            || ($subject instanceof ChatChannel && in_array($attribute, self::CHANNEL_ATTRIBUTES, true));
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        $user = $this->currentUser instanceof ChatCurrentUserPort ? $this->currentUser->resolve($user) : $user;

        return $user instanceof ChatUserInterface && ($subject instanceof ChatChannel || $subject instanceof ChatChannelScope)
            && $this->decide($attribute, $subject, $user);
    }

    /**
     * The decision for a chat participant, without a security token (client API, MCP facade, console).
     *
     * @param string $attribute One of the attributes
     * @param ChatChannel|ChatChannelScope $subject The channel, or the scope for CREATE
     * @param ChatUserInterface $user The participant
     */
    public function decide(string $attribute, ChatChannel|ChatChannelScope $subject, ChatUserInterface $user): bool
    {
        if (!$this->supports($attribute, $subject) || !$this->channels->enabled()) {
            return false;
        }
        if ($subject instanceof ChatChannelScope) {
            return $this->channels->inScope($user, $subject->key) && $this->channels->policy()->canCreate($user, $subject->key)->allowed;
        }
        if (!$this->channels->owns($subject->getKey())) {
            return false;
        }
        // 2.40 (spec 025): a channel in the trash grants nothing but RESTORE; RESTORE needs one.
        if ($subject->isDeleted() !== ($attribute === self::RESTORE)) {
            return false;
        }
        $membership = $this->channels->membershipOf($user, $subject);
        if ($subject->isImportedDirect()) {
            return match ($attribute) {
                self::SEE   => $membership instanceof ChatChannelRule,
                self::LEAVE => $membership instanceof ChatChannelRule && $membership->isPerson(),
                default     => false,
            };
        }
        $manages = static fn (ChatOwnedChannels $channels): bool => ($membership instanceof ChatChannelRule && $membership->isPerson() && $membership->isAdmin()) || $channels->isModerator($user, $subject);
        // 2.40 (spec 025, Q-025-14): delete and restore a private channel only as one of its members (the import target
        // rule); a moderator outside it may still archive or manage it.
        $removes = static fn (ChatOwnedChannels $channels): bool => (!$subject->isPrivate() || $membership instanceof ChatChannelRule) && $manages($channels);

        return match ($attribute) {
            // 2.22: a public channel is visible to a non-member only in an explorable scope (members keep it).
            self::SEE => $membership instanceof ChatChannelRule || (!$subject->isPrivate() && $this->channels->isExplorable($user, $subject->getScopeKey()))
                || $this->channels->isModerator($user, $subject),
            // 2.21: also reachable now (a person the host made unreachable cannot join).
            self::JOIN => !$membership instanceof ChatChannelRule && !$subject->isPrivate() && !$subject->isArchived()
                && $this->channels->isExplorable($user, $subject->getScopeKey()) && $this->channels->isReachable($user),
            self::LEAVE   => $membership instanceof ChatChannelRule && $membership->isPerson(),
            self::DELETE  => !$subject->isImporting() && $removes($this->channels) && !$this->channels->isUndeletable($subject),
            self::RESTORE => $removes($this->channels),
            default       => $manages($this->channels), // MANAGE, ARCHIVE
        };
    }
}
