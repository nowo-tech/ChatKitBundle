<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * 2.24 (optional, `client_api.web_context_resolver`): the context (tenant) the signed-in person chose in the host's own
 * header, for the web chat (full page and dock). With a key, the web lists show only the conversations of that context:
 * the host sidebar rows (`GET …/api/sidebar`), the conversation list (`GET …/api/conversations`, the page's list too),
 * *Explore channels* (`GET …/api/channels`), ChatChannelsInterface::channelRefsFor() while a request is current, and
 * their unread totals. Each conversation is placed in a context by the same rule as the client API: a ChatKit-owned
 * channel by ChatChannelPolicyInterface::contextOf() of its scope, any other conversation by
 * ChatClientContextPolicyInterface::includes() of `client_api.context_policy` (required with this port).
 *
 * The filter only narrows lists: opening a conversation by URL, joining a channel and every other access check are
 * unchanged. Answer null for "no filter" (the person's "show every context" preference, a page without a context …):
 * the lists are then exactly what they are without this port.
 *
 * Called at most once per person and main request (the answer is kept on the request, never in a service: FrankenPHP
 * worker mode with the kernel reset off). Answer from current data.
 */
interface ChatWebContextResolverInterface
{
    /**
     * The context the person's web lists are narrowed to, or null for no filter.
     *
     * @param ChatUserInterface $user The signed-in chat participant
     * @param Request $request The main request (its session, cookies or route hold the person's choice)
     *
     * @return string|null A context key ({@see ChatClientPrincipal::KEY_PATTERN}, the keys of
     *                     ChatClientContextPolicyInterface::contextsFor()); null: every conversation
     */
    public function contextFor(ChatUserInterface $user, Request $request): ?string;
}
