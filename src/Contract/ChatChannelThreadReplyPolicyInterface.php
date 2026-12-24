<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * Optional (2.42, spec 027 B1), implemented by the application's channel source next to
 * ChatChannelWritePolicyInterface: a "reply-only" channel, where a member who may not post (canWrite() refuses) may still
 * answer in the threads of its messages — e.g. a system alert channel whose alerts people discuss in threads. Asked only
 * when canWrite() refuses for a channel that is not ChatChannel::$readOnly. Granting it allows text thread replies (and,
 * as everywhere, deleting one's own within the edit window); never a broadcast to the channel ("Also send to #channel"),
 * never a top-level message. In 2.42 files, reactions and edits still need canWrite() (they stay off for such a member).
 * ChatKit-owned channels never ask it.
 */
interface ChatChannelThreadReplyPolicyInterface
{
    /**
     * Whether the user, who can use the channel but may not write in it, may reply in its threads.
     *
     * @param ChatUserInterface $user The member
     * @param ChatChannel $channel The channel
     *
     * @return bool True when the member may reply in threads
     */
    public function canReplyInThread(ChatUserInterface $user, ChatChannel $channel): bool;
}
