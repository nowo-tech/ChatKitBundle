<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): a mapped person of an imported channel (a person rule; Q-I-6).
 */
final readonly class ChatImportMember
{
    /**
     * @param ChatUserInterface $user The host user the source person maps to
     * @param ChatChannelRole $role `member` (default) or `admin`
     */
    public function __construct(
        public ChatUserInterface $user,
        public ChatChannelRole $role = ChatChannelRole::Member,
    ) {
    }
}
