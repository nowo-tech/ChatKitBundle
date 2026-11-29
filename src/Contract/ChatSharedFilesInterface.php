<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Enum\ChatAttachmentKind;
use Nowo\ChatKitBundle\Model\ChatSharedFilesPage;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-008): the files shared in a conversation, as the "Files and links" tab and the
 * client API list them. Registered with `attachments.enabled`. This is ChatKit's own service (autowire it to read the
 * list), not a port for hosts to implement: hosts only turn on `attachments.files_tab`.
 *
 * The same per-reader rules as the timeline: the conversation must be readable now, only clean files of messages that
 * are not deleted are listed (never a draft, never a quarantined, blocked, failed or removed file). Newest message
 * first, files in their message order; paged by an opaque keyset cursor.
 */
interface ChatSharedFilesInterface
{
    /** Files per page at most. */
    public const int MAX_LIMIT = 50;

    /**
     * One page of the shared files.
     *
     * @param ChatAttachmentKind|null $kind Only files of this kind; null for every kind
     * @param string|null $cursor The previous page's `nextCursor`; null for the first page
     * @param int $limit Files per page (1–{@see self::MAX_LIMIT})
     *
     * @throws ChatNotFoundException When the conversation is unknown or not readable
     * @throws InvalidArgumentException `invalid_cursor` for a cursor that is not one of ours
     */
    public function sharedFiles(ChatUserInterface $viewer, string $conversationUuid, ?ChatAttachmentKind $kind = null, ?string $cursor = null, int $limit = 30): ChatSharedFilesPage;
}
