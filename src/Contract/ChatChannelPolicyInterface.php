<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatChannelDecision;
use Nowo\ChatKitBundle\Model\ChatRequestContext;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.19 (spec 010): the host's rules for ChatKit-owned channels (required when `channels.enabled`; the build fails
 * without it). Framework-free (REQ-ARCH-001 rules 1 and 3). Asked on every request and never memoised across requests:
 * a person who leaves a scope loses its channels on their next request.
 */
interface ChatChannelPolicyInterface
{
    /**
     * Scopes the user is active in now (deny by default: an empty list means no ChatKit-owned channel at all). Checked
     * on every request for reading, writing, recipients, counts and members, not only when someone is added.
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<string> Scope keys (ChatChannelKey format), e.g. `instance`, `org:42`
     */
    public function scopesOf(ChatUserInterface $user): array;

    /**
     * The scope a new channel goes to from this page or client context; null asks the person to pick one of scopesOf().
     *
     * @param ChatUserInterface $user The person
     * @param ChatRequestContext|null $page The web page the request comes from; null on the client API, MCP and console
     * @param string|null $clientContext The client API's context (e.g. `org:<uuid>`); null on the web
     *
     * @return string|null A scope of scopesOf(), or null
     */
    public function defaultScope(ChatUserInterface $user, ?ChatRequestContext $page, ?string $clientContext): ?string;

    /**
     * The client API context a scope belongs to (Beacon: scope `org:<int>` → context `org:<uuid>`, `instance` →
     * `personal`). Scopes and contexts are never assumed equal; null means the scope belongs to no context (its channels
     * are listed only without a context filter).
     *
     * @param string $scopeKey A scope key
     *
     * @return string|null The client context key, or null
     */
    public function contextOf(string $scopeKey): ?string;

    /**
     * "Create chat channels": may the user create one more channel in the scope now (plan limits included)?
     *
     * @param ChatUserInterface $user The person
     * @param string $scopeKey A scope of scopesOf()
     *
     * @return ChatChannelDecision Allowed, or refused with `forbidden` / `limit_reached`
     */
    public function canCreate(ChatUserInterface $user, string $scopeKey): ChatChannelDecision;

    /**
     * Whether the user moderates every channel of the scope without being a member (manage, archive, members; never
     * read a private channel). A moderator is never named to the members.
     *
     * @param ChatUserInterface $user The person
     * @param string $scopeKey The channel's scope
     */
    public function isModerator(ChatUserInterface $user, string $scopeKey): bool;

    /**
     * The people picker of a channel's members (amendment B): the host decides where people come from (a moderator may
     * pick any active member of the scope, a manager only their contacts …). Return only enabled, non-anonymised
     * accounts of the scope. ChatKit leaves out people who already have a person rule and re-checks every add.
     *
     * @param ChatUserInterface $actor Who picks
     * @param string $scopeKey The channel's scope
     * @param string|null $query What the actor typed; null or empty for the first page
     * @param int $limit At most this many people
     *
     * @return list<ChatUserInterface> The candidates
     */
    public function peopleFor(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit): array;
}
