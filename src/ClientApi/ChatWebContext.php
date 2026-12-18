<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatClientContextPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatWebContextResolverInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;
use UnexpectedValueException;

use function array_key_exists;
use function array_unique;
use function array_values;
use function is_array;
use function preg_match;

/**
 * 2.24: the web lists narrowed to the context the person chose in the host's header (ChatWebContextResolverInterface,
 * `client_api.web_context_resolver`). On only with both the resolver and `client_api.context_policy`; every list asks
 * keyFor() and, with a key, split() — the client API's rule (ChatClientVisibility::inContext()), with the conversations'
 * channel rows and direct peers primed in one query each, so the filter adds no query per conversation.
 *
 * Stateless (FrankenPHP worker mode, kernel reset off): the resolver's answer is kept on the main request's attributes,
 * per person, and dies with the request; reset() (`kernel.reset` and ChatRequestBoundaryListener) drops it earlier.
 *
 * @internal
 */
final readonly class ChatWebContext implements ResetInterface
{
    /**
     * The token id of the principal the context policy sees for a web request (ChatClientPrincipal needs one): web
     * requests have no token. Scopes: `chat:read`; never bound to a context.
     */
    public const string TOKEN_ID = 'web';

    /**
     * Conversations a list reads at most while a context narrows it (the list keeps its own limit after the filter), so
     * a quiet context is not left with a short list by busier ones. One read whatever the number: the query count stays
     * constant.
     */
    public const int SCAN_MAX = 500;

    /** Request attribute holding the resolver's answers: public id => key|null. */
    private const string MEMO = '_nowo_chat_web_context';

    /**
     * @param ChatAccess $access Direct peers (request memo)
     * @param RequestStack|null $requests The main request; null: no filter
     * @param ChatWebContextResolverInterface|null $resolver The host's choice of context (`client_api.web_context_resolver`)
     * @param ChatClientContextPolicyInterface|null $policy The host's context policy (`client_api.context_policy`)
     * @param ChatOwnedChannels|null $owned ChatKit-owned channels (their context comes from their scope)
     */
    public function __construct(
        private ChatAccess $access,
        private ?RequestStack $requests = null,
        private ?ChatWebContextResolverInterface $resolver = null,
        private ?ChatClientContextPolicyInterface $policy = null,
        private ?ChatOwnedChannels $owned = null,
    ) {
    }

    /**
     * Forgets the resolver's answers of the main request (the next keyFor() asks again).
     */
    public function reset(): void
    {
        $this->requests?->getMainRequest()?->attributes->remove(self::MEMO);
    }

    /**
     * The context the person's web lists are narrowed to in the main request; null: no filter (no resolver, no policy,
     * no request, a client API request — Bearer, ChatClientCall::ATTRIBUTE: its own context header applies — or the
     * resolver answered null). While the resolver runs, the person's answer is null, so a resolver that reads the
     * chat (channelRefsFor() …) sees unfiltered lists instead of calling itself again.
     *
     * @param ChatUserInterface $user The signed-in person
     *
     * @throws UnexpectedValueException When the resolver answers a key that does not match ChatClientPrincipal::KEY_PATTERN
     */
    public function keyFor(ChatUserInterface $user): ?string
    {
        $request = $this->requests?->getMainRequest();
        if (!$this->resolver instanceof ChatWebContextResolverInterface || !$this->policy instanceof ChatClientContextPolicyInterface || !$request instanceof Request
            || $request->attributes->has(ChatClientCall::ATTRIBUTE)) {
            return null;
        }
        $memo = $request->attributes->get(self::MEMO);
        $memo = is_array($memo) ? $memo : [];
        $id   = $user->getChatPublicId();
        if (array_key_exists($id, $memo)) {
            /* @var string|null */
            return $memo[$id];
        }
        // Audit ZMM-I1: a placeholder first, so a resolver that reads the chat does not call itself again.
        $memo[$id] = null;
        $request->attributes->set(self::MEMO, $memo);
        $key  = $this->resolver->contextFor($user, $request);
        $memo = $request->attributes->get(self::MEMO);
        $memo = is_array($memo) ? $memo : [];
        if ($key !== null && preg_match(ChatClientPrincipal::KEY_PATTERN, $key) !== 1) {
            throw new UnexpectedValueException('ChatWebContextResolverInterface::contextFor() must answer null or a key matching ' . ChatClientPrincipal::KEY_PATTERN . '.');
        }
        $memo[$id] = $key;
        $request->attributes->set(self::MEMO, $memo);

        return $key;
    }

    /**
     * The conversations in the context and the ones the filter hides, each in the given order. Their ChatKit-owned
     * channels and direct peers are read in one query each first.
     *
     * @param ChatUserInterface $user The person (they may read every conversation given)
     * @param string $contextKey The context (keyFor())
     * @param list<ChatConversation> $conversations The conversations
     *
     * @return array{list<ChatConversation>, list<ChatConversation>} shown, hidden
     */
    public function split(ChatUserInterface $user, string $contextKey, array $conversations): array
    {
        $policy = $this->policy;
        if (!$policy instanceof ChatClientContextPolicyInterface) {
            return [$conversations, []];
        }
        $keys  = [];
        $peers = [];
        foreach ($conversations as $conversation) {
            if ($conversation->isChannel()) {
                $keys[] = (string) $conversation->getChannelKey();
            }
            $peers = [...$peers, ...$conversation->directUserKeys()];
        }
        $this->owned?->primeKeys($keys);
        if ($peers !== []) {
            $this->access->usersByIds(array_values(array_unique($peers)));
        }
        $principal = new ChatClientPrincipal($user, [ChatClientPrincipal::SCOPE_READ], self::TOKEN_ID);
        $shown     = [];
        $hidden    = [];
        foreach ($conversations as $conversation) {
            if (ChatClientVisibility::inContext($policy, $this->access, $this->owned, $principal, $contextKey, $conversation)) {
                $shown[] = $conversation;
            } else {
                $hidden[] = $conversation;
            }
        }

        return [$shown, $hidden];
    }
}
