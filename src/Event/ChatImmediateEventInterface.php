<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

/**
 * 2.20: marks an event that is never held for the application's commit (`defer_side_effects_to_commit`): a refusal or a
 * security signal is a fact about an attempt, not about committed data, so it reaches the listeners at once and
 * survives a rollback of the host's transaction. Also the events whose answer ChatKit reads back.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
interface ChatImmediateEventInterface
{
}
