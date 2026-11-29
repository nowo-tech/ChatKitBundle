<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Unfurl\Message;

/**
 * 2.12 (spec 008): asks the host for the cards of a sent or edited message's external links (Messenger; handled by
 * ChatLinkUnfurls after the commit). Ids only: the handler reads the message again.
 */
final readonly class UnfurlChatMessageLinks
{
    /**
     * @param int $messageId The message
     */
    public function __construct(public int $messageId)
    {
    }
}
