<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatChannelView;
use Nowo\ChatKitBundle\Model\ChatHostLink;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.46: optional host links of the dock's *Channel settings* (Beacon: "Previous histories", for managers only). Any
 * service implementing it is tagged `nowo_chat_kit.channel_settings_links` (autoconfigured; order with the tag's
 * `priority`). Without one the settings answer exactly as before (no `links` key).
 *
 * Deny by default: decide per viewer here and return only the links this person may follow; the host page checks the
 * person again (a link is a convenience, never a grant).
 *
 * Asked on every `GET /chat/api/channels/{uuid}` of the dock (the settings open and after every change in them), for
 * a channel the viewer can see, never memoised by ChatKit. Keep it cheap and stateless (FrankenPHP worker mode: no
 * per-request data in properties). Do not call back into ChatKit's channel writes from here.
 *
 * At most ChatChannelSettingsLinks::MAX_LINKS links are shown over all providers (the rest is dropped). An exception
 * drops every link of this provider for this request (the panel still opens; the provider and exception classes are
 * logged, never the message); an element that is not a ChatHostLink is dropped alone and logged. ChatHostLink refuses
 * an unsafe label, URL or icon in its constructor, so an invalid link thrown while building the list counts as an
 * exception of the provider.
 *
 * Framework-free (REQ-ARCH-001 rules 1 and 3).
 */
interface ChatChannelSettingsLinksInterface
{
    /** Service tag of the providers. */
    public const string TAG = 'nowo_chat_kit.channel_settings_links';

    /**
     * The links of this channel's settings for this viewer, in display order.
     *
     * @param ChatUserInterface $viewer Who opened the settings
     * @param ChatChannelView $channel The channel, as the viewer sees it
     *
     * @return list<ChatHostLink>
     */
    public function linksFor(ChatUserInterface $viewer, ChatChannelView $channel): array;
}
