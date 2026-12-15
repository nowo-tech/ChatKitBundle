<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatWebUrlTarget;

/**
 * 2.18 (Beacon Desktop, "Open in the browser"): the absolute web URL of a conversation, a message or a thread panel,
 * returned by the client API v1 as `webUrl`. The web pages belong to the application, so it builds the URL (Beacon: its
 * Messages page for that conversation, plus a message or thread anchor). The application aliases this interface; the
 * default (NullChatWebUrlResolver) answers null, so `webUrl` stays null.
 *
 * - The bundle asks only for items the reader may open in the request's context (a conversation it may see, a message
 *   or thread of it); the page behind the URL must still check access when it is opened.
 * - Only an absolute `https:` or `http:` URL with a host is kept; anything else, or an exception (logged by class name
 *   only), gives null.
 * - Called once per item of a response: build the URL from the target (a router call), never with a query. Keep no
 *   per-request state (FrankenPHP worker mode).
 */
interface ChatWebUrlResolverInterface
{
    /**
     * The absolute URL of the target in the application's web UI.
     *
     * @param ChatWebUrlTarget $target The conversation, message or thread, and the reader
     *
     * @return string|null The URL; null for none
     */
    public function urlFor(ChatWebUrlTarget $target): ?string;
}
