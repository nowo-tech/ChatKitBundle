<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Model\ChatHeldCounts;

/**
 * 2.51 (spec 028): what a hold (ChatPurgeHoldInterface) keeps of a message besides its text, for the host's own legal
 * export. Host code only: no access check, no route, no client API, no agent tool. The text of a deleted message is
 * ChatMessagingInterface::heldBody().
 */
interface ChatHeldContentInterface
{
    /**
     * The kept previous texts of an edited message, oldest first (`editedAt`: when each was replaced). The ones
     * `message_menu.edit_history` still shows are not in the list. For a bot card message: the card tokens it had before
     * each replacement (`#[…](type:id)`; your card provider knows what the card said).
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

    /**
     * The kept link previews (unfurls) of a message, oldest first: the ones it had when it was deleted, those its author
     * removed and those of a link an edit removed. `image` holds the URL your fetcher gave, not the bytes.
     *
     * @param string $messageUuid Public uuid of the message (compared byte for byte)
     *
     * @return list<array{url: string, title: string, description: string|null, siteName: string|null, image: array{url: string, width: int|null, height: int|null}|null, removedAt: DateTimeImmutable}>
     */
    public function linkPreviews(string $messageUuid): array;

    /**
     * How much hidden content is stored of a person, for the host that answers their personal data request: neither
     * ChatPersonalData::export() nor anything else says it. Counts only. Do not forward them to the person without a
     * decision of yours.
     *
     * They count what is stored now, without asking ChatPurgeHoldInterface: a hold service that fails never turns them
     * into zero, and what a hold that ended kept counts until `nowo:chat:purge` clears it. What the retention passed over
     * is not hidden, so it is in the export and not here. A bot card has no author and counts for nobody.
     *
     * @param string $authorKey The person's user reference (ChatUserReferences::key())
     */
    public function countsForAuthor(string $authorKey): ChatHeldCounts;

    /**
     * countsForAuthor() for an imported guest author (ChatPersonalData::exportGuest()).
     *
     * @param string $guestUuid The guest's public uuid (compared byte for byte)
     *
     * @return ChatHeldCounts|null Null for an unknown guest
     */
    public function countsForGuest(string $guestUuid): ?ChatHeldCounts;
}
