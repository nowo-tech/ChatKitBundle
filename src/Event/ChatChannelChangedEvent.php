<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

use Nowo\ChatKitBundle\Enum\ChatChannelCapacity;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * 2.19 (spec 010): a ChatKit-owned channel changed (dispatched after the commit, one per change; one per rule for member
 * changes). `actorRef` is the real actor's user reference (null for the system or an import without author), even when
 * a moderator acted (members are never told who). `details` holds ids and enum values only — old / new visibility,
 * rule uuid, rule kind, group type and id, role, the subject person's reference (`subjectRef`, amendment D) — plus the
 * old / new name on a rename (names are not personal data; descriptions are not carried).
 */
final class ChatChannelChangedEvent extends Event
{
    /**
     * @param ChatChannelChange $change What changed
     * @param string $channelUuid The channel
     * @param string $conversationUuid Its conversation
     * @param string $scopeKey Its scope
     * @param string|null $actorRef The actor's user reference; null for the system
     * @param ChatChannelCapacity $actorCapacity In which capacity the actor acted
     * @param ChatChannelOrigin $origin Where the change came from
     * @param array<string, bool|int|string|null> $details Ids and enum values
     */
    public function __construct(
        public readonly ChatChannelChange $change,
        public readonly string $channelUuid,
        public readonly string $conversationUuid,
        public readonly string $scopeKey,
        public readonly ?string $actorRef,
        public readonly ChatChannelCapacity $actorCapacity,
        public readonly ChatChannelOrigin $origin,
        public readonly array $details = [],
    ) {
    }
}
