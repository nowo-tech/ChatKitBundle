<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;

/**
 * 1.36: which of the message menu's data items are offered — forward, threads, edit history — and their limits
 * (`message_menu.forward`, `message_menu.threads`, `message_menu.edit_history`). Configuration only (no state between
 * requests): shared by the voter and the services without a dependency between them. 2.15: the two limits are asked
 * from the runtime settings on every use.
 */
final readonly class ChatMenuOptions
{
    /**
     * @param array{enabled?: bool, max_targets?: int, from_support?: bool} $forward `message_menu.forward`
     * @param array{enabled?: bool, broadcast?: bool} $threads `message_menu.threads`
     * @param array{enabled?: bool, max_revisions?: int} $editHistory `message_menu.edit_history`
     * @param ChatKitConfigProviderInterface|null $runtimeSettings 2.15: `forward.max_targets` and `edit_history.max_revisions` asked on every use; null keeps the arrays
     */
    public function __construct(
        private array $forward = [],
        private array $threads = [],
        private array $editHistory = [],
        private ?ChatKitConfigProviderInterface $runtimeSettings = null,
    ) {
    }

    /**
     * Whether "Forward" is offered.
     */
    public function forwardEnabled(): bool
    {
        return ($this->forward['enabled'] ?? false) === true;
    }

    /**
     * Conversations one forward may go to.
     */
    public function maxForwardTargets(): int
    {
        return $this->runtimeSettings?->current()->limit(ChatKitSettings::FORWARD_MAX_TARGETS) ?? $this->forward['max_targets'] ?? 5;
    }

    /**
     * Whether messages of support conversations may be forwarded out.
     */
    public function forwardFromSupport(): bool
    {
        return ($this->forward['from_support'] ?? false) === true;
    }

    /**
     * Whether threads are offered.
     */
    public function threadsEnabled(): bool
    {
        return ($this->threads['enabled'] ?? false) === true;
    }

    /**
     * 2.42 (spec 027): whether a thread reply may also be sent to the timeline (`message_menu.threads.broadcast`); only
     * while threads are on.
     */
    public function threadBroadcastEnabled(): bool
    {
        return $this->threadsEnabled() && ($this->threads['broadcast'] ?? true) === true;
    }

    /**
     * Whether previous texts of edited messages are kept.
     */
    public function historyEnabled(): bool
    {
        return ($this->editHistory['enabled'] ?? false) === true;
    }

    /**
     * Previous texts kept per message.
     */
    public function maxRevisions(): int
    {
        return $this->runtimeSettings?->current()->limit(ChatKitSettings::EDIT_HISTORY_MAX_REVISIONS) ?? $this->editHistory['max_revisions'] ?? 20;
    }
}
