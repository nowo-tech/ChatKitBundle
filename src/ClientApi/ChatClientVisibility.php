<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatClientContextPolicyInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;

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
        return $this->guard->reachesOthersTickets($call->principal) && $this->access->isSupportAgent($call->principal->user);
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
