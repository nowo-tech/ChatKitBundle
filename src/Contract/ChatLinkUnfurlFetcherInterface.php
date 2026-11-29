<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatLinkUnfurl;
use Nowo\ChatKitBundle\Model\ChatLinkUnfurlRequest;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-007): the host fetches the Open Graph data of an external link. Optional
 * (`unfurls.fetcher`, with `unfurls.enabled`). **ChatKit never fetches a URL itself**: the host runs the request through
 * its outbound URL guard (no private or loopback addresses, size and time caps, no redirects to forbidden hosts).
 *
 * Called from a Messenger handler after the message is committed, outside any transaction or lock, at most once per link
 * of a message (the answer is cached per message). The image, when any, must be a **root-relative** URL served by the
 * host (its image proxy or a signed URL): ChatKit drops any other image URL, so a reader's browser never loads a
 * third-party image. Titles and descriptions are plain text; ChatKit escapes them and cuts them to length.
 *
 * Keep no per-request state (FrankenPHP worker mode).
 */
interface ChatLinkUnfurlFetcherInterface
{
    /**
     * The card of one link, or null for none (an internal page, a fetch the guard refused, no Open Graph data).
     * An exception counts as "none" for this message.
     */
    public function fetch(ChatLinkUnfurlRequest $request): ?ChatLinkUnfurl;
}
