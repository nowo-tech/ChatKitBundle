<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.16 (Beacon spec 275): what a card action did, as the person who ran it is told (ChatCardActionHandlerInterface::
 * handle()). The card itself is rendered again for every reader (ChatCardUpdatesInterface::changed()), so the notice is
 * only a short confirmation ("Assigned to Ana").
 */
final readonly class ChatCardActionResult
{
    /** Longest notice (characters). */
    public const int NOTICE_MAX = 160;

    public string $notice;

    /**
     * @param string $notice Translated plain-text confirmation for the actor; empty for none
     */
    public function __construct(string $notice = '')
    {
        $this->notice = ChatCardText::clip($notice, self::NOTICE_MAX);
    }
}
