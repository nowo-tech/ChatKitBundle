<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;

/**
 * 2.51 (spec 028): a text a hold keeps (ChatPurgeHoldInterface::keepsDeletedBody()): the text of a deleted message, or a
 * previous text of an edited one. It lives apart from the message, whose own row is the usual tombstone with no text, so
 * no reader of messages can show it. Read by the host only (ChatMessagingInterface::heldBody(),
 * ChatHeldContentInterface). The rows go when the hold ends (`nowo:chat:purge`), with the message, or with the erasure
 * of their author.
 */
#[ORM\Entity(repositoryClass: ChatMessageHeldRepository::class)]
#[ORM\Table(name: 'nowo_chat_message_held')]
#[ORM\Index(name: 'idx_nowo_chat_message_held_msg', columns: ['message_id', 'id'])]
#[ORM\Index(name: 'idx_nowo_chat_message_held_by', columns: ['author_key'])]
class ChatMessageHeld
{
    /** The text a deleted message had. */
    public const string BODY = 'body';

    /** A text the message had before an edit, or the card a bot card message had before it was replaced. */
    public const string PREVIOUS = 'previous';

    /** A link preview (unfurl) the message had: a JSON object in `body`. */
    public const string PREVIEW = 'preview';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Records a text a hold keeps.
     *
     * @param ChatMessage $message The message
     * @param string $kind BODY, PREVIOUS or PREVIEW
     * @param string $body The text (Markdown), or the preview (JSON)
     * @param DateTimeImmutable|null $editedAt When it was replaced (PREVIOUS); null for the others
     * @param string|null $authorKey The author's user reference (it outlives the author column); null without one
     * @param DateTimeImmutable $heldAt When it was put here
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: ChatMessage::class)]
        #[ORM\JoinColumn(name: 'message_id', nullable: false, onDelete: 'CASCADE')]
        private ChatMessage $message,
        #[ORM\Column(length: 8)]
        private string $kind,
        #[ORM\Column(type: Types::TEXT)]
        private string $body,
        #[ORM\Column(name: 'edited_at', nullable: true)]
        private ?DateTimeImmutable $editedAt,
        #[ORM\Column(name: 'author_key', length: ChatUserReferences::REFERENCE_LENGTH, nullable: true)]
        private ?string $authorKey,
        #[ORM\Column(name: 'held_at')]
        private DateTimeImmutable $heldAt,
    ) {
    }

    /**
     * Doctrine identifier; null before the row is persisted.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * The message the text belongs to.
     */
    public function getMessage(): ChatMessage
    {
        return $this->message;
    }

    /**
     * BODY, PREVIOUS or PREVIEW.
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * The kept text (Markdown), or the kept preview (JSON).
     */
    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * When a previous text was replaced; null for the text of a deleted message.
     */
    public function getEditedAt(): ?DateTimeImmutable
    {
        return $this->editedAt;
    }

    /**
     * The author's user reference at that moment; null for a message without one.
     */
    public function getAuthorKey(): ?string
    {
        return $this->authorKey;
    }

    /**
     * When the text was put here.
     */
    public function getHeldAt(): DateTimeImmutable
    {
        return $this->heldAt;
    }
}
