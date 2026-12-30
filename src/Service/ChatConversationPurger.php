<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;
use Nowo\ChatKitBundle\Entity\ChatMessageRevision;
use Nowo\ChatKitBundle\Entity\ChatMessageUnfurl;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Entity\ChatThreadRead;
use Nowo\ChatKitBundle\Event\ChatConversationDeletedEvent;
use Nowo\ChatKitBundle\Hold\ChatPurgeHolds;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_chunk;
use function array_map;
use function array_values;

/**
 * 2.0: deletes a whole conversation through ChatKit's own (private) entity manager, for
 * ChatMessagingInterface::deleteConversation() and purgeChannel(). A system call: no user, no access check.
 *
 * One unit of work on ChatKit's runner: the conversation row is locked first (`SELECT … FOR UPDATE`), then every row
 * that hangs on it goes, children before parents (no database cascade is relied on): the mention, reaction, saved,
 * link-index, previous-text and thread-read rows of its messages, the read times and the participant rows, the pinned
 * links, the messages (thread replies before their roots) and the conversation. Forwards of its messages in other
 * conversations keep their neutral "Forwarded" marker (the pointers become null). 2.7: the conversation's
 * attachments are marked deleted in the same unit and their StorageKit objects removed after the commit.
 *
 * 2.47: never the conversation of a ChatKit-owned channel (a `nowo_chat_channel` row holds it): the answer is false and
 * nothing is deleted. Such a channel goes through its trash (ChatChannelsInterface::deleteChannel() and the purge) or,
 * for an imported direct conversation, ChatImportedDirectChannelsInterface::discard(), which remove the channel row,
 * its members and its import mappings with it.
 *
 * 2.51 (spec 028): nor a conversation the host holds (ChatPurgeHoldInterface: the conversation itself, one of its authors,
 * or something kept of its deleted or edited messages): false, one log line, nothing deleted.
 *
 * Idempotent under concurrency (REQ-RUNTIME-003): a second call for the same conversation waits on the row lock and
 * then finds it gone (false), never an error. Stateless (FrankenPHP worker mode).
 *
 * @internal Call it through ChatMessagingInterface
 */
final readonly class ChatConversationPurger
{
    /** Message ids per bulk statement (keeps the `IN` lists bounded). */
    public const int CHUNK = 500;

    private TransactionRunnerInterface $transactions;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param ChatConversationRepository $conversations Finds and locks the conversation
     * @param TransactionRunnerInterface|null $transactions ChatKit's runner; null builds the default one
     * @param EventDispatcherInterface|null $events Receives ChatConversationDeletedEvent; null dispatches none
     * @param ChatAttachmentCleanup|null $attachments 2.7 (spec 259): the conversation's files go too; null: attachments off
     * @param ChatPurgeHolds|null $holds 2.51 (spec 028): a conversation the host holds is never deleted; null: nothing is held
     * @param LoggerInterface|null $logger 2.51: says which conversation a hold kept (ids only)
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatConversationRepository $conversations,
        ?TransactionRunnerInterface $transactions = null,
        private ?EventDispatcherInterface $events = null,
        private ?ChatAttachmentCleanup $attachments = null,
        private ?ChatPurgeHolds $holds = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * Deletes the conversation whose public uuid is exactly `$uuid` (compared byte for byte after the SQL lookup).
     *
     * @param string $uuid Public uuid of the conversation
     *
     * @return bool True when this call deleted it; false when no conversation has exactly this uuid (or another call deleted it first)
     */
    public function purgeConversation(string $uuid): bool
    {
        $conversation = $this->conversations->findOneByUuid($uuid);

        return $this->purge($conversation instanceof ChatConversation && $conversation->getUuid() === $uuid ? $conversation : null);
    }

    /**
     * Deletes the conversation of the application channel whose key is exactly `$channelKey` (house rule LQ: SQL lookup,
     * then a byte-for-byte re-check; a look-alike key or an invalid one finds nothing).
     *
     * @param string $channelKey The application channel key
     *
     * @return bool True when this call deleted it; false when no channel conversation has exactly this key
     */
    public function purgeChannel(string $channelKey): bool
    {
        return $this->purge($this->conversations->findChannel($channelKey));
    }

    /**
     * 2.51 (spec 028): deletes the conversation of an import that was discarded (its channel row is gone already). What it
     * holds was never visible to anybody, so the host's hold service is not asked.
     *
     * @param string $uuid Public uuid of the conversation
     */
    public function purgeDiscarded(string $uuid): bool
    {
        $conversation = $this->conversations->findOneByUuid($uuid);

        return $this->purge($conversation instanceof ChatConversation && $conversation->getUuid() === $uuid ? $conversation : null, false);
    }

    private function purge(?ChatConversation $conversation, bool $ask = true): bool
    {
        $id = $conversation?->getId();
        if (!$conversation instanceof ChatConversation || $id === null) {
            return false;
        }
        $uuid = $conversation->getUuid();
        $kind = $conversation->getKind()->value;
        $key  = $conversation->getChannelKey();

        // 2.51 (spec 028): asked under the row lock, about everybody who wrote in it until then.
        $holds = $ask && $this->holds?->active() === true ? $this->holds : null;
        $held  = false;

        /** @var list<int>|null $messageIds */
        $messageIds = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($conversation, $id, $holds, &$held): ?array {
            return $this->deleteRows($conversation, $id, static function () use ($holds, $id, &$held): bool {
                return $held = $holds?->keepsWhole($id, $holds->authorsOf($id)) === true;
            });
        });
        if ($held) {
            $this->logger?->info('ChatKit: a conversation was kept by a hold; nothing was deleted.', ['conversation' => $uuid]);
        }
        if ($messageIds === null) {
            return false;
        }
        $this->attachments?->afterCommit();
        // After the commit: the bulk deletes bypassed ChatKit's manager, so every managed instance of a deleted row is
        // detached (a later find() answers null, in this request and in the next one of a worker), and managed rows
        // elsewhere that pointed at them (forwards) drop the pointer the database dropped. Nothing else is detached.
        ChatKitManagedRows::forgetGone($this->entityManager, ChatKitManagedRows::CONVERSATION_ROWS);
        $this->events?->dispatch(new ChatConversationDeletedEvent($id, $uuid, $kind, $key, $messageIds));

        return true;
    }

    /**
     * 2.47: whether a ChatKit-owned channel row holds the conversation.
     */
    private function heldByChannel(int $conversationId): bool
    {
        $metadata = $this->entityManager->getClassMetadata(ChatChannel::class);

        return $this->entityManager->getConnection()->createQueryBuilder()
            ->select('1')->from($metadata->getTableName())
            ->where($metadata->getSingleAssociationJoinColumnName('conversation') . ' = :c')
            ->setParameter('c', $conversationId, ParameterType::INTEGER)
            ->setMaxResults(1)
            ->executeQuery()->fetchOne() !== false;
    }

    /**
     * @param Closure(): bool $kept Whether a hold keeps it, asked under the row lock
     *
     * @return list<int>|null The deleted message ids; null when the row was gone once locked, (2.47) when a channel row
     *                        holds it, or (2.51) when a hold keeps it
     */
    private function deleteRows(ChatConversation $conversation, int $id, Closure $kept): ?array
    {
        // The row lock first: a concurrent purge (or a writer of the conversation) queues here, and finds it gone after.
        if (!$this->conversations->lockActivity($conversation) instanceof DateTimeImmutable) {
            return null;
        }
        if ($this->heldByChannel($id)) {
            // 2.47: a ChatKit-owned channel's conversation (read under the lock): refused, nothing deleted.
            return null;
        }
        if ($kept()) {
            return null;
        }
        // 2.51 (spec 028): what a hold that ended kept of it goes first.
        $hidden     = $this->conversations->shelfOf($conversation);
        $messageIds = [...($hidden === null ? [] : $this->deletePlace($hidden)), ...$this->deletePlace($id)];
        // 2.25 (spec 011): the source ids of its imported messages go with it.
        $this->entityManager->createQueryBuilder()->delete(ChatImportRef::class, 'ir')->where('ir.kind = :kind AND ir.containerId = :c')
            ->setParameter('kind', ChatImportRef::MESSAGE)->setParameter('c', $id)->getQuery()->execute();

        return $messageIds;
    }

    /**
     * One conversation row with everything that hangs on it.
     *
     * @return list<int> The ids of its messages
     */
    private function deletePlace(int $id): array
    {
        // 2.7 (spec 259): its files (drafts included) are deleted in this unit; their objects go after the commit.
        $this->attachments?->forConversation($id, new DateTimeImmutable());
        $qb         = $this->entityManager->createQueryBuilder(...);
        $messageIds = array_values(array_map(intval(...), $qb()->select('m.id')->from(ChatMessage::class, 'm')
            ->where('IDENTITY(m.conversation) = :c')->setParameter('c', $id)->getQuery()->getSingleColumnResult()));

        $this->entityManager->getRepository(ChatMessage::class)->lockIds($messageIds);
        $this->entityManager->getRepository(ChatMessageHeld::class)->deleteFor($messageIds);
        foreach (array_chunk($messageIds, self::CHUNK) as $ids) {
            foreach ([[ChatMessageMention::class, 'message'], [ChatReaction::class, 'message'], [ChatSavedMessage::class, 'message'], [ChatMessageLink::class, 'message'], [ChatMessageUnfurl::class, 'message'], [ChatMessageRevision::class, 'message'], [ChatThreadRead::class, 'root']] as [$entity, $field]) {
                $qb()->delete($entity, 'x')->where('IDENTITY(x.' . $field . ') IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
            }
            // Forwards of these messages (here or in other conversations) keep their neutral "Forwarded" marker.
            $qb()->update(ChatMessage::class, 'f')->set('f.forwardedFrom', ':none')->set('f.forwardedFromConversation', ':none')
                ->where('IDENTITY(f.forwardedFrom) IN (:ids)')->setParameter('none', null)->setParameter('ids', $ids)->getQuery()->execute();
        }
        $qb()->update(ChatMessage::class, 'f')->set('f.forwardedFromConversation', ':none')
            ->where('IDENTITY(f.forwardedFromConversation) = :c')->setParameter('none', null)->setParameter('c', $id)->getQuery()->execute();

        $participantIds = $qb()->select('p.id')->from(ChatParticipant::class, 'p')->where('IDENTITY(p.conversation) = :c')->setParameter('c', $id)->getQuery()->getSingleColumnResult();
        foreach (array_chunk($participantIds, self::CHUNK) as $ids) {
            $qb()->delete(ChatReadMark::class, 'rm')->where('IDENTITY(rm.participant) IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
        }
        $qb()->delete(ChatParticipant::class, 'p')->where('IDENTITY(p.conversation) = :c')->setParameter('c', $id)->getQuery()->execute();
        $qb()->delete(ChatConversationLink::class, 'l')->where('IDENTITY(l.conversation) = :c')->setParameter('c', $id)->getQuery()->execute();
        // Thread replies before their roots (the self-reference), then the rest, then the conversation.
        $qb()->delete(ChatMessage::class, 'm')->where('IDENTITY(m.conversation) = :c AND m.threadRoot IS NOT NULL')->setParameter('c', $id)->getQuery()->execute();
        $qb()->delete(ChatMessage::class, 'm')->where('IDENTITY(m.conversation) = :c')->setParameter('c', $id)->getQuery()->execute();
        $qb()->delete(ChatConversation::class, 'c')->where('c.id = :c')->setParameter('c', $id)->getQuery()->execute();

        return $messageIds;
    }
}
