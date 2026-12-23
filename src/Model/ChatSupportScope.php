<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.37 (spec 022, Q11): where a support ticket change came from, for the host's listeners of the ticket events
 * (SupportTicketCreatedEvent, SupportTicketAssignedEvent, SupportTicketStatusChangedEvent, SupportTicketReopenedEvent,
 * ChatSupportStatusChangedEvent): `api` is true for a change made through the client API (no web session: never read
 * the organisation open in a browser), `contextKey` the request's context (null: none named). The events carry null for
 * a change made from the web.
 */
final readonly class ChatSupportScope
{
    /**
     * @param bool $api True when the change came through the client API
     * @param string|null $contextKey The client API request's context; null when it named none
     */
    public function __construct(
        public bool $api = false,
        public ?string $contextKey = null,
    ) {
    }
}
