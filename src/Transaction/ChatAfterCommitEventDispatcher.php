<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Transaction;

use Closure;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Event\ChatImmediateEventInterface;
use Nowo\ChatKitBundle\Event\ChatMessageForwardingEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function in_array;
use function str_starts_with;

/**
 * 2.20 (CK-MCP-ORIGIN, `defer_side_effects_to_commit: true`): the event dispatcher the ChatKit services get. A ChatKit
 * event that reports what happened (`Nowo\ChatKitBundle\Event\*`) goes through {@see ChatAfterCommit}: dispatched now
 * outside a transaction, after the commit of an application's transaction that is still open, never when it rolls back.
 *
 * Dispatched at once, always: the events whose answer ChatKit reads back (a listener may refuse:
 * {@see ChatChannelOpeningEvent}, {@see ChatMessageForwardingEvent}) and any event that is not ChatKit's (SearchKit's
 * visibility events, …). A held event is returned to the caller undispatched; ChatKit reads nothing back from those.
 *
 * Stateless (the held events live in ChatAfterCommit, reset per request).
 *
 * @internal
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class ChatAfterCommitEventDispatcher implements EventDispatcherInterface
{
    /** ChatKit's events. */
    private const string EVENT_PREFIX = 'Nowo\ChatKitBundle\Event\\';

    /** Events a listener answers (ChatKit reads the answer right away): never held. */
    public const array SYNCHRONOUS = [ChatChannelOpeningEvent::class, ChatMessageForwardingEvent::class];

    /**
     * @param EventDispatcherInterface $inner The application's dispatcher
     * @param ChatAfterCommit $afterCommit The held side effects
     */
    public function __construct(
        private EventDispatcherInterface $inner,
        private ChatAfterCommit $afterCommit,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function dispatch(object $event, ?string $eventName = null): object
    {
        if (!str_starts_with($event::class, self::EVENT_PREFIX) || $event instanceof ChatImmediateEventInterface || in_array($event::class, self::SYNCHRONOUS, true)) {
            return $this->inner->dispatch($event, $eventName);
        }
        $this->afterCommit->defer($this->deferred($event, $eventName));

        return $event;
    }

    /**
     * The held dispatch (an arrow function: it keeps the event only until the commit, never a shared-service state).
     *
     * @return Closure(): object
     */
    private function deferred(object $event, ?string $eventName): Closure
    {
        return fn (): object => $this->release($event, $eventName);
    }

    private function release(object $event, ?string $eventName): object
    {
        return $this->inner->dispatch($event, $eventName);
    }
}
