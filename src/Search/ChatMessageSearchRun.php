<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Search;

/**
 * 2.31 (client API, CK-CLIENT-SEARCH): one page of ChatMessageSearch::searchWithin() and the message id the next page
 * starts before (null at the end). The id is the page's last hit when the page is full, else the last row the reads
 * reached that the viewer may read (a row of another context of the same person included: the next page must start
 * past it). It is never a count and never names a row the viewer may not read.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class ChatMessageSearchRun
{
    /**
     * @param ChatMessageSearchPage $page The rows (its uuid cursor is search()'s; a client API call uses $nextId)
     * @param int|null $nextId The id the next page starts before, or null at the end
     */
    public function __construct(
        public ChatMessageSearchPage $page,
        public ?int $nextId,
    ) {
    }
}
