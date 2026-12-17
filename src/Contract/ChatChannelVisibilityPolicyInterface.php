<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.22 (spec 010, visibility by scope): optional companion of ChatChannelPolicyInterface. Implement it on the same
 * service (`channels.policy`) to decide which channels may be public. Asked when a channel is created public, when a
 * channel is made public, and on import (with no actor). Without this interface every scope allows public channels.
 *
 * A refusal is `403 visibility_forbidden` on create and update; the import makes the channel private instead. Making
 * a channel private is never refused here, and an existing public channel keeps its visibility until someone changes
 * it.
 *
 * Framework-free (REQ-ARCH-001 rules 1 and 3). Asked on every request, never memoised across requests. An exception
 * denies (private only; the classes are logged, never the message). Unarchiving a public channel asks it too: a "no"
 * brings the channel back private. Detected with `instanceof` on the `channels.policy` service: a decorator or proxy
 * of it must implement and forward this interface.
 */
interface ChatChannelVisibilityPolicyInterface
{
    /**
     * Whether a channel of the scope may be public.
     *
     * @param ChatUserInterface|null $actor Who creates or changes the channel; null for `nowo:chat:channels:import`
     * @param string $scopeKey The channel's scope
     */
    public function allowsPublic(?ChatUserInterface $actor, string $scopeKey): bool;
}
