<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatReferences;

use function preg_match;

/**
 * 2.42 (spec 027): the "replied to a thread" context of a broadcast reply (a thread reply also shown in the timeline):
 * its root, the root's author as a public id, a short viewer-neutral excerpt of the root and whether the root is gone.
 * Built from the root of the same conversation, for whoever is presented the reply; never put into a push, a digest, an
 * e-mail or a forward (B3). Scalars only; it never changes after it is built.
 */
final readonly class ChatThreadContextView
{
    /** Longest excerpt, in characters (Q-027-6). */
    public const int EXCERPT_LENGTH = 80;

    /**
     * @param string $rootUuid The root's public uuid
     * @param string|null $authorPublicId The root author's public id; null when deleted, gone, a guest, a bot or a placeholder
     * @param string|null $excerpt The root's plain text, cut; null when the root is deleted, a placeholder, a bot card or holds typed references
     * @param bool $deleted The root is a tombstone
     * @param bool $placeholder The root is an import placeholder still waiting for its parent
     */
    public function __construct(
        public string $rootUuid,
        public ?string $authorPublicId,
        public ?string $excerpt,
        public bool $deleted,
        public bool $placeholder = false,
    ) {
    }

    /**
     * The context of a broadcast reply; null for any other message.
     *
     * @param ChatMessage $message The message
     */
    public static function of(ChatMessage $message): ?self
    {
        $root = $message->getThreadRoot();
        if (!$root instanceof ChatMessage || !$message->isThreadBroadcast() || $message->isDeleted()) {
            return null;
        }
        $deleted     = $root->isDeleted();
        $placeholder = $root->isImportPlaceholder();

        return new self(
            $root->getUuid(),
            // Audit ZPN-7: a bot card root names no person (as the presenter's `publicId: null`).
            $deleted || $placeholder || $root->isBotCard() ? null : $root->getAuthor()?->getChatPublicId(),
            self::excerptOf($root),
            $deleted,
            $placeholder,
        );
    }

    /**
     * The viewer-neutral excerpt of a root: its plain text (mentions as `@Name`, links as their text, no Markdown) cut at
     * EXCERPT_LENGTH; null when it is deleted, a placeholder, a bot card or holds a typed `#reference` or card (whose
     * title may be another reader's secret).
     *
     * @param ChatMessage $root The root
     */
    public static function excerptOf(ChatMessage $root): ?string
    {
        if ($root->isDeleted() || $root->isImportPlaceholder() || $root->isBotCard() || $root->getKind() !== ChatMessage::KIND_TEXT
            || preg_match(ChatReferences::TOKEN, $root->getBody()) === 1) {
            return null;
        }
        $text = ChatMarkdownRenderer::plain($root->getBody(), self::EXCERPT_LENGTH);

        return $text === '' ? null : $text;
    }

    /**
     * @return array{rootUuid: string, authorPublicId: string|null, excerpt: string|null, deleted: bool, placeholder: bool}
     */
    public function toArray(): array
    {
        return ['rootUuid' => $this->rootUuid, 'authorPublicId' => $this->authorPublicId, 'excerpt' => $this->excerpt, 'deleted' => $this->deleted, 'placeholder' => $this->placeholder];
    }
}
