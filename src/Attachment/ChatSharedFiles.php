<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Attachment;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatSharedFilesInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatAttachmentKind;
use Nowo\ChatKitBundle\Model\ChatSharedFilesPage;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;

use function array_slice;
use function base64_decode;
use function base64_encode;
use function count;
use function max;
use function min;
use function preg_match;
use function rtrim;
use function strlen;
use function strtr;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-008): the default {@see ChatSharedFilesInterface} (aliased to it). One query per
 * page; the conversation's access is checked live (unknown, foreign and unreadable conversations are one answer). The
 * cursor is base64url of `v1.<message id>.<position>`: opaque to clients, checked strictly. Stateless.
 */
final readonly class ChatSharedFiles implements ChatSharedFilesInterface
{
    private const string CURSOR = '/^v1\.([1-9]\d{0,18})\.(\d{1,5})\z/';

    /**
     * @param ChatAttachmentRepository $rows The attachment rows
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatVoter $voter Read access
     * @param ChatAccess $access Reachability
     */
    public function __construct(
        private ChatAttachmentRepository $rows,
        private ChatConversationRepository $conversations,
        private ChatVoter $voter,
        private ChatAccess $access,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function sharedFiles(ChatUserInterface $viewer, string $conversationUuid, ?ChatAttachmentKind $kind = null, ?string $cursor = null, int $limit = 30): ChatSharedFilesPage
    {
        $conversation = $this->conversations->findOneByUuid($conversationUuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $conversationUuid || !$this->access->isReachable($viewer) || !$this->voter->decide(ChatVoter::VIEW, $conversation, $viewer)) {
            throw new ChatNotFoundException('conversation', $conversationUuid);
        }
        $after = $cursor === null ? null : self::readCursor($cursor) ?? throw new InvalidArgumentException('invalid_cursor');
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $rows  = $this->rows->sharedPage((int) $conversation->getId(), $kind?->value, $after, $limit + 1);
        $more  = count($rows) > $limit;
        $rows  = array_slice($rows, 0, $limit);
        $items = [];
        $last  = null;
        foreach ($rows as [$row, $messageUuid]) {
            $items[] = ChatAttachmentViews::view($row, $messageUuid);
            $last    = $row;
        }

        return new ChatSharedFilesPage($items, $more && $last !== null ? self::cursor((int) $last['message_id'], $last['position']) : null);
    }

    /** The cursor after a file. */
    public static function cursor(int $messageId, int $position): string
    {
        return rtrim(strtr(base64_encode('v1.' . $messageId . '.' . $position), '+/', '-_'), '=');
    }

    /**
     * A cursor's message id and position; null when it is not one of ours.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function readCursor(string $cursor): ?array
    {
        if ($cursor === '' || strlen($cursor) > 48 || preg_match('/^[A-Za-z0-9_-]+\z/', $cursor) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($decoded === false || preg_match(self::CURSOR, $decoded, $match) !== 1) {
            return null;
        }

        return [(int) $match[1], (int) $match[2]];
    }
}
