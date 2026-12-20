<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.26 (CK-SLACK-SIDEBAR, item 6): optional companion of ChatChannelPolicyInterface. Implement it on the same service
 * (`channels.policy`) to name the scopes of the *Explore channels* **Account** select (shown with
 * `web_ui.explore.filter_bar` when the person may explore more than one scope); without it the select shows the scope
 * keys.
 *
 * Framework-free (REQ-ARCH-001 rules 1 and 3). Asked for the person's explorable scopes only (never another scope),
 * on every request. An exception or a blank answer falls back to the key (the classes are logged, never the message).
 * Detected with `instanceof` on the `channels.policy` service: a decorator or proxy of it must implement and forward
 * this interface.
 */
interface ChatChannelScopeLabelInterface
{
    /**
     * The label of one of the person's explorable scopes, in the person's language (e.g. the organisation's name).
     *
     * @param ChatUserInterface $user The person
     * @param string $scopeKey One of their explorable scopes
     *
     * @return string|null The label; null: the key
     */
    public function scopeLabel(ChatUserInterface $user, string $scopeKey): ?string;
}
