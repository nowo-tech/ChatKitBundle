<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Model\ChatHeldCounts;

/**
 * 2.51 (spec 028): what a hold (ChatPurgeHoldInterface) keeps, for the host's own legal export. Host code only: no
 * access check, no route, no client API, no agent tool, and nothing else in ChatKit shows it.
 */
interface ChatHeldContentInterface
{
    /**
     * 2.51 (spec 028): the text of a deleted message that a hold keeps (ChatPurgeHoldInterface)).
     *
     * @param string $messageUuid Public uuid of the message (compared byte for byte)
     *
     * @return string|null The text (Markdown; '' for a message with files only); null when nothing is kept
     */
    public function heldBody(string $messageUuid): ?string;

    /**
     * The expired messages of a conversation that the hold keeps: older than the retention, passed over by
     * `nowo:chat:purge` and since then hidden from everybody, in the order they were stored. A thread comes whole (its
     * replies name their root). Files and previous texts: files() and previousTexts() with the message's uuid.
     *
     * `author` is a user reference, `guest` the uuid of an imported guest author, and `text` is empty for a deleted
     * message (see heldBody()).
     *
     * @param string $conversationUuid Public uuid of the conversation they were written in (of a history snapshot: its channel's)
     * @param int $limit At most this many (1 to 500)
     * @param string|null $after The uuid of the last message of the previous page; null for the first page
     *
     * @return list<array{uuid: string, kind: string, author: string|null, guest: string|null, text: string, sentAt: DateTimeImmutable, editedAt: DateTimeImmutable|null, deletedAt: DateTimeImmutable|null, threadRoot: string|null, reactions: list<array{emoji: string, author: string}>}>
     */
    public function expiredMessages(string $conversationUuid, int $limit = 100, ?string $after = null): array;

    /**
     * The expired pinned links of a held conversation, hidden like its expired messages, in the order they were pinned.
     *
     * @param string $conversationUuid Public uuid of the conversation (compared byte for byte)
     *
     * @return list<array{uuid: string, url: string, title: string|null, author: string|null, createdAt: DateTimeImmutable, updatedAt: DateTimeImmutable|null}> `author`: a user reference
     */
    public function expiredLinks(string $conversationUuid): array;

    /**
     * The kept previous texts of an edited message, oldest first (`editedAt`: when each was replaced). The ones
     * `message_menu.edit_history` still shows are not in the list, unless the message itself is hidden
     * (expiredMessages()). For a bot card message: the card tokens it had before each replacement (`#[…](type:id)`; your
     * card provider knows what the card said).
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
     * into zero, and what a hold that ended kept counts until `nowo:chat:purge` clears it. The expired messages the hold
     * keeps count too: they are in no export. Each message counts once; a file counts for its uploader. A bot card has no author and counts for nobody.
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
