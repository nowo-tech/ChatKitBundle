<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.22 (spec 010, explorable scopes): optional companion of ChatChannelPolicyInterface. Implement it on the same
 * service (`channels.policy`) to narrow where a person may find and join public channels, without touching their
 * membership: a scope can stay in scopesOf() (the channels they are a member of keep working) and be left out here
 * (its public channels are neither listed in *Explore* nor joinable, nor visible to a non-member).
 *
 * Framework-free (REQ-ARCH-001 rules 1 and 3). Asked on every request (memoised for the request only, worker mode).
 * An exception denies: no scope is explorable (the classes are logged, never the message). Detected with `instanceof`
 * on the `channels.policy` service: a decorator or proxy of it must implement and forward this interface.
 */
interface ChatChannelExplorePolicyInterface
{
    /**
     * The scopes whose public channels the person may find, open and join now. ChatKit keeps only the scopes that are
     * also in scopesOf() (anything else is ignored); without this interface every scope of scopesOf() is explorable.
     *
     * @param ChatUserInterface $user The person
     *
     * @return list<string> Scope keys, a subset of scopesOf()
     */
    public function explorableScopesOf(ChatUserInterface $user): array;
}
