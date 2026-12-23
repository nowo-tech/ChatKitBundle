<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatClientContextPolicyInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Symfony\Component\HttpFoundation\Request;

use function array_unique;
use function array_values;

/**
 * 2.11: whether a client API caller may see a conversation now, in the request's context: the web UI's rule
 * (ChatVoter::VIEW for the token's person), then the host's context policy. Shared by the client API controllers.
 * Stateless (FrankenPHP worker mode).
 *
 * @internal
 */
final readonly class ChatClientVisibility
{
    /**
     * @param ChatVoter $voter The web UI's rules
     * @param ChatAccess $access The peer of a direct conversation
     * @param ChatClientApiGuard $guard The host's context policy
     * @param ChatOwnedChannels|null $ownedChannels 2.19: a ChatKit-owned channel is in the context its scope maps to
     */
    public function __construct(
        private ChatVoter $voter,
        private ChatAccess $access,
        private ChatClientApiGuard $guard,
        private ?ChatOwnedChannels $ownedChannels = null,
    ) {
    }

    /**
     * Whether the caller may see the conversation now, in the request's context.
     *
     * @param ChatClientCall $call The call
     * @param ChatConversation $conversation The conversation
     *
     * @return bool True when visible
     */
    public function isVisible(ChatClientCall $call, ChatConversation $conversation): bool
    {
        // 2.38 (spec 023): the host's client feature policy first (no query): a kind it leaves out is never shown.
        return self::policyAllows($call, $conversation) && $this->visibleWithoutPolicy($call, $conversation);
    }

    /**
     * 2.38 (spec 023): the refusal of a route naming a conversation the caller cannot use: 403 `feature_unavailable`
     * when the caller could see it and only the host's client feature policy leaves it out (its kind, or another
     * person's ticket without `supportInbox`), else the audited 404. Never an oracle: the 403 is only for conversations
     * the caller could read without the policy.
     *
     * @param Request $request The request
     * @param ChatClientCall $call The call
     * @param ChatConversation|null $conversation The conversation found by uuid (null: none)
     * @param string $uuid The uuid of the route
     *
     * @throws ChatApiException Always
     */
    public function refuse(Request $request, ChatClientCall $call, ?ChatConversation $conversation, string $uuid): never
    {
        if ($conversation instanceof ChatConversation && $conversation->getUuid() === $uuid && !self::policyAllows($call, $conversation) && $this->visibleWithoutPolicy($call, $conversation)) {
            $this->guard->featureUnavailable($request, $call);
        }
        $this->guard->notFound($request, $call);
    }

    /**
     * 2.38 (spec 023): whether the host's client feature policy of the call lets it use the conversation: its kind is
     * allowed, and another person's support conversation needs `supportInbox` (the support only mode: the person's own
     * tickets only).
     *
     * @param ChatClientCall $call The call
     * @param ChatConversation $conversation The conversation
     *
     * @return bool True when the policy allows it
     */
    public static function policyAllows(ChatClientCall $call, ChatConversation $conversation): bool
    {
        $features = $call->features;
        if (!$features->restricted()) {
            return true;
        }
        if (!$features->allowsKind($conversation->getKind()->value)) {
            return false;
        }

        return !$conversation->isSupport() || $features->allows('supportInbox') || ChatUserReferences::same($conversation->getSupportOwner(), $call->principal->user);
    }

    /** The web's rule, the 2.37 support scope and the host's context policy (without the feature policy). */
    private function visibleWithoutPolicy(ChatClientCall $call, ChatConversation $conversation): bool
    {
        $user = $call->principal->user;
        if (!$this->voter->decide(ChatVoter::VIEW, $conversation, $user)) {
            return false;
        }
        // 2.37 (Q12, audit ZOZ-M1): with client_api.agent_tickets_need_support, another person's ticket or draft needs
        // `chat:support` (the person's own tickets are theirs). Every route resolving a conversation asks this method.
        if ($conversation->isSupport() && !ChatUserReferences::same($conversation->getSupportOwner(), $user) && !$this->guard->reachesOthersTickets($call->principal)) {
            return false;
        }
        $policy = $this->guard->contexts();
        if (!$policy instanceof ChatClientContextPolicyInterface || $call->contextKey === null) {
            return true;
        }

        return self::inContext($policy, $this->access, $this->ownedChannels, $call->principal, $call->contextKey, $conversation);
    }

    /**
     * 2.37 (Q12): whether the lists of this call include every support conversation, as an agent's lists do on the web:
     * the person is a support agent and the token reaches other people's tickets (ChatClientApiGuard::reachesOthersTickets()).
     * Otherwise the lists are a requester's (their own tickets only).
     *
     * @param ChatClientCall $call The call
     *
     * @return bool True when the call lists as an agent
     */
    public function listsAsAgent(ChatClientCall $call): bool
    {
        // 2.38 (spec 023): with a client feature policy, only while it allows `supportInbox`.
        return $this->guard->reachesOthersTickets($call->principal) && (!$call->features->restricted() || $call->features->allows('supportInbox')) && $this->access->isSupportAgent($call->principal->user);
    }

    /**
     * 2.24: whether a conversation the person may read belongs to a context — the one rule of the client API and of the
     * web lists (ChatWebContextResolverInterface). Reads nothing itself: a ChatKit-owned channel comes from the
     * request's channel row map (prime its key first), the peer of a direct conversation from ChatAccess's request memo
     * (prime it with usersByIds() first).
     *
     * @param ChatClientContextPolicyInterface $policy The host's context policy
     * @param ChatAccess $access The peer of a direct conversation
     * @param ChatOwnedChannels|null $ownedChannels ChatKit-owned channels (null: none)
     * @param ChatClientPrincipal $principal The person
     * @param string $contextKey The context
     * @param ChatConversation $conversation The conversation (the person may read it)
     *
     * @return bool True when the conversation is shown in the context
     */
    public static function inContext(ChatClientContextPolicyInterface $policy, ChatAccess $access, ?ChatOwnedChannels $ownedChannels, ChatClientPrincipal $principal, string $contextKey, ChatConversation $conversation): bool
    {
        // 2.19 (spec 010, amendment B): a ChatKit-owned channel belongs to the context ChatChannelPolicyInterface::contextOf()
        // maps its scope to (scopes and contexts are never assumed equal); the host's context policy is not asked.
        $key = $conversation->isChannel() ? (string) $conversation->getChannelKey() : null;
        if ($key !== null && $ownedChannels?->enabled() === true && $ownedChannels->owns($key)) {
            return $ownedChannels->contextOfKey($key) === $contextKey;
        }

        return $policy->includes($principal, $contextKey, self::referenceOf($access, $conversation, $principal->user));
    }

    /**
     * The conversation as the host's ports see it (the two people of a direct conversation).
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $viewer The viewer (one of the two people of a direct conversation)
     *
     * @return ChatClientConversationRef The reference
     */
    public function reference(ChatConversation $conversation, ChatUserInterface $viewer): ChatClientConversationRef
    {
        return self::referenceOf($this->access, $conversation, $viewer);
    }

    /**
     * {@see self::reference()} with a given ChatAccess.
     *
     * @param ChatAccess $access The peer of a direct conversation
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $viewer The viewer
     *
     * @return ChatClientConversationRef The reference
     */
    public static function referenceOf(ChatAccess $access, ChatConversation $conversation, ChatUserInterface $viewer): ChatClientConversationRef
    {
        $members = [];
        if ($conversation->isDirect()) {
            $peer    = $access->directPeer($conversation, $viewer);
            $members = array_values(array_unique([$viewer->getChatPublicId(), ...($peer instanceof ChatUserInterface ? [$peer->getChatPublicId()] : [])]));
        }

        return new ChatClientConversationRef($conversation->getUuid(), $conversation->getKind()->value, $conversation->getChannelKey(), $members);
    }
}
