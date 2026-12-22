<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatLinkPreview;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * Link previews resolved **per viewer** (optional; default: none). Return a preview only for links the viewer may
 * see — never leak the title of something they cannot open.
 *
 * Asked by the dock (inside the web request, with its session) and, since 2.35 with `client_api.link_previews` on, by
 * the client API's `GET link-previews` in a stateless token request: no web session, no organisation open in a browser,
 * no context argument. A provider that depends on the web session must not be exposed there (leave the switch off).
 * The URLs passed always follow ChatLinkPreviewUrls::accepts(); a provider that throws on the client API answers no
 * previews.
 */
interface ChatLinkPreviewProviderInterface
{
    /**
     * Resolves preview cards for the given URLs as seen by the viewer.
     *
     * @param ChatUserInterface $viewer The user reading the messages
     * @param list<string> $urls http(s) or root-relative URLs found in messages (at most 10 per call)
     *
     * @return array<string, ChatLinkPreview> url => preview; unknown or invisible URLs are left out
     */
    public function previews(ChatUserInterface $viewer, array $urls): array;
}
