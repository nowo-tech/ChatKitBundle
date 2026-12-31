<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRevisionRepository;

use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_reverse;
use function array_slice;
use function array_values;
use function max;

/**
 * 2.51 (spec 028): puts aside what a hold keeps of a message that a person deletes or edits, inside the caller's unit of
 * work (the conversation's row locked, the message read again under it). The message itself changes as without a hold.
 * Rows are only inserted: no row of the kept texts is read or locked before (MySQL gap locks). Stateless.
 *
 * @internal
 */
final readonly class ChatHeldMessages
{
    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param ChatPurgeHolds $holds Asks the host
     * @param ChatMessageRevisionRepository $revisions The previous texts of `message_menu.edit_history`
     * @param ChatMessageHeldRepository $kept The texts kept already
     * @param ChatAttachmentRepository $files The attachment rows
     * @param ChatHeldPreviews $previews Puts the link previews aside
     * @param ChatUserReferences $refs The user columns of the message table
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatPurgeHolds $holds,
        private ChatMessageRevisionRepository $revisions,
        private ChatMessageHeldRepository $kept,
        private ChatAttachmentRepository $files,
        private ChatHeldPreviews $previews,
        private ChatUserReferences $refs = new ChatUserReferences(),
    ) {
    }

    /**
     * Before the message becomes a tombstone and its previous texts are deleted: keeps them when the host asks to.
     *
     * @return bool Whether they are kept (its files must then be put aside too, never deleted)
     */
    public function beforeDelete(ChatMessage $message, DateTimeImmutable $now): bool
    {
        if (!$this->keeps($message)) {
            return false;
        }
        foreach (array_reverse($this->revisions->forMessage($message)) as $revision) {
            $this->keep($message, ChatMessageHeld::PREVIOUS, $revision->getBody(), $revision->getEditedAt(), $now);
        }
        $this->previews->keep((int) $message->getId(), $message, $message->getAuthorReference(), $now);
        $this->keep($message, ChatMessageHeld::BODY, $message->getBody(), null, $now);

        return true;
    }

    /**
     * Before the message's text is replaced: keeps the text it has (no edit history), or the previous texts the edit
     * history is about to drop.
     *
     * @param int|null $maxRevisions `message_menu.max_revisions`; null: `message_menu.edit_history` is off
     */
    public function beforeEdit(ChatMessage $message, ?int $maxRevisions, DateTimeImmutable $now): void
    {
        if (!$this->keeps($message)) {
            return;
        }
        if ($maxRevisions === null) {
            $this->keep($message, ChatMessageHeld::PREVIOUS, $message->getBody(), $now, $now);

            return;
        }
        // The ones ChatMessageRevisionRepository::record() deletes to stay within the limit.
        foreach (array_reverse(array_slice($this->revisions->forMessage($message), max(0, $maxRevisions - 1))) as $revision) {
            $this->keep($message, ChatMessageHeld::PREVIOUS, $revision->getBody(), $revision->getEditedAt(), $now);
        }
    }

    /**
     * Before the card of a bot card message is replaced: keeps the card it has, once (a card that goes back and forth
     * between two states adds no rows). A bot card has no author, so the host is asked with ''.
     */
    public function beforeCard(ChatMessage $message, DateTimeImmutable $now): void
    {
        if ($this->keeps($message) && !$this->kept->hasPrevious((int) $message->getId(), $message->getBody())) {
            $this->keep($message, ChatMessageHeld::PREVIOUS, $message->getBody(), $now, $now);
        }
    }

    /**
     * Whether the host keeps what a person removes of this message (a failed question keeps it).
     */
    public function keeps(ChatMessage $message): bool
    {
        return $this->holds->active() && $this->holds->keepsDeleted((int) $message->getConversation()->getId(), (string) $message->getAuthorReference()) !== false;
    }

    /**
     * Before the restore of a history snapshot drops the rows whose message was imported again: what is kept of them goes
     * to the row that stays, and under a hold so do their files, their link previews, their previous texts and a text that differs.
     * Each with the author the dropped row had: the row that stays may have another one. Without a hold service a dropped
     * row with something kept counts as held.
     *
     * @param array<int, int> $pairs dropped message id => the message that stays
     * @param int $conversationId The conversation of the messages that stay
     */
    public function beforeDrop(array $pairs, int $conversationId, DateTimeImmutable $now): void
    {
        $traced = $this->kept->among(array_keys($pairs));
        foreach ($traced as $dropped) {
            $this->kept->move($dropped, $pairs[$dropped]);
            $this->files->moveHeld($dropped, $pairs[$dropped], $conversationId, [ChatAttachmentState::Held->value]);
        }
        if (!$this->holds->active()) {
            $pairs = array_intersect_key($pairs, array_flip($traced));
        }
        if ($pairs === []) {
            return;
        }
        /** @var array<int, array{body: string, author: string}> $rows */
        $rows = [];
        foreach ($this->entityManager->createQueryBuilder()->select('m.id', 'm.body', $this->refs->identity('m', 'author') . ' AS author')->from(ChatMessage::class, 'm')
            ->where('m.id IN (:ids)')->setParameter('ids', [...array_keys($pairs), ...array_values($pairs)])->getQuery()->getArrayResult() as $row) {
            $rows[(int) $row['id']] = ['body' => (string) $row['body'], 'author' => (string) $row['author']];
        }
        $answers = [];
        foreach ($pairs as $dropped => $stays) {
            $source = $rows[$dropped] ?? null;
            if ($source === null || !($answers[$source['author']] ??= !$this->holds->active() || $this->holds->keepsDeleted($conversationId, $source['author']) !== false)) {
                continue;
            }
            $message = $this->entityManager->find(ChatMessage::class, $stays);
            if (!$message instanceof ChatMessage) {
                continue; // @codeCoverageIgnore
            }
            $old = $this->entityManager->getReference(ChatMessage::class, $dropped);
            foreach ($old instanceof ChatMessage ? array_reverse($this->revisions->forMessage($old)) : [] as $revision) {
                $this->keep($message, ChatMessageHeld::PREVIOUS, $revision->getBody(), $revision->getEditedAt(), $now, $source['author']);
            }
            if ($source['body'] !== '' && $source['body'] !== ($rows[$stays]['body'] ?? '')) {
                $this->keep($message, ChatMessageHeld::PREVIOUS, $source['body'], null, $now, $source['author']);
            }
            $this->previews->keep($dropped, $message, $source['author'], $now);
            $this->files->moveHeld($dropped, $stays, $conversationId, [ChatAttachmentState::Held->value, ChatAttachmentState::Clean->value]);
        }
        $this->entityManager->flush(); // @phpstan-ignore frankenphp.worker.noFlushWithoutClosedManagerRecovery (inside the caller's ChatKitWrites::runRecovering)
    }

    private function keep(ChatMessage $message, string $kind, string $body, ?DateTimeImmutable $editedAt, DateTimeImmutable $now, ?string $author = null): void
    {
        $author ??= $message->getAuthorReference();
        $this->entityManager->persist(new ChatMessageHeld($message, $kind, $body, $editedAt, $author === '' ? null : $author, $now));
    }
}
