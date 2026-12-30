<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use DateTimeImmutable;

/**
 * 2.51 (spec 028): what a hold (ChatPurgeHoldInterface) keeps of a message besides its text, for the host's own legal
 * export. Host code only: no access check, no route, no client API, no agent tool. The text of a deleted message is
 * ChatMessagingInterface::heldBody().
 */
interface ChatHeldContentInterface
{
    /**
     * The kept previous texts of an edited message, oldest first (`editedAt`: when each was replaced). The ones
     * `message_menu.edit_history` still shows are not in the list.
     *
     * @param string $messageUuid Public uuid of the message (compared byte for byte)
     *
     * @return list<array{text: string, editedAt: DateTimeImmutable|null}>
     */
    public function previousTexts(string $messageUuid): array;

    /**
     * The kept files of a message, in their order. `storageKey` is the key of the bytes in the attachment storage
     * (StorageKit's file uuid, or the host storage's own key).
     *
     * @param string $messageUuid Public uuid of the message (compared byte for byte)
     *
     * @return list<array{uuid: string, name: string, mediaType: string, sizeBytes: int, sha256: string, storageKey: string}>
     */
    public function files(string $messageUuid): array;
}
