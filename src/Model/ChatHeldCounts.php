<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

/**
 * 2.51 (spec 028): how much hidden content ChatKit stores of one person (ChatHeldContentInterface). For the host only:
 * whoever receives a personal data export must not learn from ChatKit that a hold exists.
 */
final readonly class ChatHeldCounts
{
    /**
     * @param int $messages Messages with a kept text, previous text or link preview
     * @param int $files Kept files
     */
    public function __construct(
        public int $messages,
        public int $files,
    ) {
    }

    /**
     * Whether nothing hidden is stored.
     */
    public function isEmpty(): bool
    {
        return $this->messages === 0 && $this->files === 0;
    }
}
