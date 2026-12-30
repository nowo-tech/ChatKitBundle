<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatKitRows;
use Nowo\ChatKitBundle\Doctrine\ChatKitSavepoint;
use Nowo\ChatKitBundle\Doctrine\ChatUserLookAlikeException;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Entity\ChatThreadRead;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;

use function array_chunk;
use function array_flip;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;

/**
 * 2.51 (spec 028): where the expired rows a hold keeps go: a hidden conversation per conversation
 * ({@see ChatConversation::shelf()}), made by the purge on first need and deleted by it once empty.
 *
 * Every reader of the bundle reads by conversation, so once the purge moved them a held conversation answers exactly as
 * one whose expired messages were deleted: no page, cursor, count, search or push can tell, whatever is read next. A
 * message keeps its row id, uuid, author, text, reactions, mentions, links, previous texts and files; what other people
 * hung on it for themselves (saved, followed thread) goes, and forwards of it lose their pointer, as when it is deleted.
 *
 * The caller locked the conversations ({@see self::places()}) and then the messages. Stateless.
 *
 * @internal
 */
final readonly class ChatHeldShelf
{
    /**
     * DQL: the hidden conversations (parameter `shelves`). LIKE ignores case on SQLite, so the prefix is compared too; a
     * column with a folding legacy collation may still match more, which who deletes checks again in PHP
     * (ChatConversationRepository::shelvesAmong()).
     */
    public const string DQL = 'SELECT shelf.id FROM ' . ChatConversation::class . ' shelf WHERE shelf.channelKey LIKE :shelves AND SUBSTRING(shelf.channelKey, 1, 14) = \'' . ChatChannelKey::SHELF . '\'';

    /** The `shelves` parameter: the prefix and the form of a uuid (a channel key `chat-kit.held:ops` of a host is no match). */
    public const string LIKE = ChatChannelKey::SHELF . '________-____-____-____-____________';

    private const int CHUNK = 500;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param ChatPurgeHolds $holds Knows the conversation a snapshot or a hidden conversation belongs to
     * @param ChatConversationRepository $conversations The conversations
     * @param ChatParticipantRepository $participants The people of a hidden conversation (their read times)
     * @param ChatAttachmentCleanup|null $attachments The files; null: attachments off
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatPurgeHolds $holds,
        private ChatConversationRepository $conversations,
        private ChatParticipantRepository $participants,
        private ?ChatAttachmentCleanup $attachments = null,
    ) {
    }

    /**
     * What a unit of work over rows of these conversations locks: them, the conversation each belongs to and its hidden
     * one. Read before the unit, so its first statement is the lock.
     *
     * @param list<int> $conversationIds
     *
     * @return list<int>
     */
    public function places(array $conversationIds): array
    {
        $uuids = array_values(array_unique($this->holds->uuidsOf($conversationIds)));
        $mains = $uuids === [] ? [] : $this->entityManager->createQueryBuilder()->select('c.id')->from(ChatConversation::class, 'c')
            ->where('c.uuid IN (:uuids)')->setParameter('uuids', $uuids)->getQuery()->getSingleColumnResult();

        return array_values(array_unique([...$conversationIds, ...array_map(intval(...), $mains), ...array_values($this->conversations->shelvesOf($uuids))]));
    }

    /**
     * Hides these messages.
     *
     * @param array<int, int> $messages message id => conversation id
     *
     * @return bool Whether a file was deleted (one a deletion would not have kept either)
     */
    public function messages(array $messages, DateTimeImmutable $now): bool
    {
        $files = false;
        foreach ($this->byShelf($messages, $now) as $shelf => $all) {
            foreach (array_chunk($all, self::CHUNK) as $ids) {
                $this->execute(fn (): mixed => $this->entityManager->createQueryBuilder()->update(ChatMessage::class, 'm')->set('m.conversation', ':shelf')
                    ->where('m.id IN (:ids)')->setParameter('shelf', $shelf)->setParameter('ids', $ids)->getQuery()->execute());
                $this->execute(fn (): mixed => $this->entityManager->createQueryBuilder()->update(ChatMessage::class, 'f')->set('f.forwardedFrom', ':none')
                    ->where('IDENTITY(f.forwardedFrom) IN (:ids) AND f.id NOT IN (:ids)')->setParameter('none', null)->setParameter('ids', $ids)->getQuery()->execute());
                foreach ([[ChatThreadRead::class, 'root'], [ChatSavedMessage::class, 'message']] as [$class, $field]) {
                    $this->execute(fn (): mixed => $this->entityManager->createQueryBuilder()->delete($class, 'x')
                        ->where('IDENTITY(x.' . $field . ') IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute());
                }
                $files = $this->attachments?->hold($ids, $now, $shelf) === true || $files;
            }
        }
        if ($messages !== []) {
            ChatKitManagedRows::forgetGone($this->entityManager, [ChatThreadRead::class, ChatSavedMessage::class]);
            ChatKitManagedRows::refreshManaged($this->entityManager, ChatMessage::class, static fn (ChatMessage $message): bool => isset($messages[(int) $message->getId()]) || $message->isForwarded());
        }

        return $files;
    }

    /**
     * Hides these pinned links.
     *
     * @param array<int, int> $links link id => conversation id
     */
    public function links(array $links, DateTimeImmutable $now): void
    {
        foreach ($this->byShelf($links, $now) as $shelf => $ids) {
            $this->execute(fn (): mixed => $this->entityManager->createQueryBuilder()->update(ChatConversationLink::class, 'l')->set('l.conversation', ':shelf')
                ->where('l.id IN (:ids)')->setParameter('shelf', $shelf)->setParameter('ids', $ids)->getQuery()->execute());
        }
        ChatKitManagedRows::refreshManaged($this->entityManager, ChatConversationLink::class, static fn (ChatConversationLink $link): bool => isset($links[(int) $link->getId()]));
    }

    /**
     * Hides these read times: they hang on a participant row, so the person gets one in the hidden conversation.
     *
     * @param array<int, int> $marks read mark id => conversation id
     */
    public function readMarks(array $marks, DateTimeImmutable $now): void
    {
        foreach ($this->byShelf($marks, $now) as $shelf => $ids) {
            $place  = $this->entityManager->find(ChatConversation::class, $shelf);
            $people = [];
            foreach ($this->entityManager->createQueryBuilder()->select('r.id', 'IDENTITY(r.participant) AS participant')->from(ChatReadMark::class, 'r')
                ->where('r.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getArrayResult() as $row) {
                $people[(int) $row['participant']][] = (int) $row['id'];
            }
            foreach ($people as $participantId => $own) {
                $participant = $this->entityManager->find(ChatParticipant::class, $participantId);
                if (!$place instanceof ChatConversation || !$participant instanceof ChatParticipant) {
                    continue; // @codeCoverageIgnore
                }
                try {
                    $hidden = $this->participants->claim($place, $participant->getUser(), $now);
                } catch (ChatUserLookAlikeException) { // @codeCoverageIgnore
                    // A folding legacy column gave the row to a look-alike: these read times stay where they are.
                    continue; // @codeCoverageIgnore
                }
                $this->execute(fn (): mixed => $this->entityManager->createQueryBuilder()->update(ChatReadMark::class, 'r')->set('r.participant', ':participant')
                    ->where('r.id IN (:ids)')->setParameter('participant', $hidden)->setParameter('ids', $own)->getQuery()->execute());
            }
        }
        ChatKitManagedRows::refreshManaged($this->entityManager, ChatReadMark::class, static fn (ChatReadMark $mark): bool => isset($marks[(int) $mark->getId()]));
    }

    /**
     * Whether there is any hidden conversation.
     */
    public function any(): bool
    {
        return $this->entityManager->createQuery(self::DQL)->setParameter('shelves', self::LIKE)->setMaxResults(1)->getSingleColumnResult() !== [];
    }

    /**
     * The next hidden conversations with nothing in them any more, by id.
     *
     * @param int $after The last id already read
     * @param list<int>|null $among Only these; null: all
     *
     * @return list<int>
     */
    public function emptyAfter(int $after, ?array $among = null): array
    {
        $qb = $this->entityManager->createQueryBuilder()->select('c.id')->from(ChatConversation::class, 'c')
            ->where('c.id IN (' . self::DQL . ') AND c.id > :after')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . ChatMessage::class . ' m WHERE m.conversation = c)')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . ChatConversationLink::class . ' l WHERE l.conversation = c)')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . ChatReadMark::class . ' r INNER JOIN r.participant p WHERE p.conversation = c)')
            ->setParameter('shelves', self::LIKE)->setParameter('after', $after)->orderBy('c.id', 'ASC')->setMaxResults(self::CHUNK);
        if ($among !== null) {
            $qb->andWhere('c.id IN (:among)')->setParameter('among', $among);
        }

        return array_values(array_map(intval(...), $qb->getQuery()->getSingleColumnResult()));
    }

    /**
     * Deletes these hidden conversations when they are still empty.
     *
     * @param list<int> $shelves
     */
    public function drop(array $shelves): void
    {
        $empty = $shelves === [] ? [] : $this->conversations->shelvesAmong($this->emptyAfter(0, $shelves));
        if ($empty === []) {
            return;
        }
        foreach ([[ChatParticipant::class, 'IDENTITY(x.conversation)'], [ChatConversation::class, 'x.id']] as [$class, $path]) {
            $this->execute(fn (): mixed => $this->entityManager->createQueryBuilder()->delete($class, 'x')->where($path . ' IN (:ids)')->setParameter('ids', $empty)->getQuery()->execute());
        }
        ChatKitManagedRows::forgetGone($this->entityManager, [ChatConversation::class, ChatParticipant::class]);
    }

    /**
     * These rows by the hidden conversation they go to, which is made when it is not there yet (two units never make the
     * same one: both hold the lock of the conversation it belongs to).
     *
     * @param array<int, int> $rows row id => conversation id
     *
     * @return array<int, list<int>> hidden conversation id => row ids
     */
    private function byShelf(array $rows, DateTimeImmutable $now): array
    {
        $uuids = $rows === [] ? [] : $this->holds->uuidsOf(array_values(array_unique($rows)));
        $known = $this->conversations->shelvesOf(array_values(array_unique($uuids)));
        foreach (array_keys($rows === [] ? [] : array_flip($uuids)) as $uuid) {
            if (!isset($known[$uuid])) {
                $shelf = ChatConversation::shelf((string) $uuid, $now);
                $lost  = ChatKitRows::insert($this->entityManager, $shelf);
                if ($lost instanceof UniqueConstraintViolationException) {
                    throw $lost; // @codeCoverageIgnore
                }
                $known[$uuid] = $this->conversations->shelvesOf([(string) $uuid])[$uuid];
            }
        }
        $byShelf = [];
        foreach ($rows as $id => $conversation) {
            $byShelf[$known[$uuids[$conversation]]][] = $id;
        }

        return $byShelf;
    }

    /**
     * @param Closure(): mixed $write
     */
    private function execute(Closure $write): void
    {
        ChatKitSavepoint::write($this->entityManager, $write);
    }
}
