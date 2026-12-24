<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Search\ChatSearchText;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatMentions;
use Nowo\ChatKitBundle\Service\ChatReferences;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

/**
 * 1.24: read-only snapshot of a message for event listeners and application ports (DDD hosts): scalars and public ids
 * only, no Doctrine entity and no user object. Taken when it is built; it never changes afterwards.
 */
final readonly class ChatMessageView
{
    /**
     * @param int $id Internal id (also the read cursor)
     * @param string $uuid Public uuid
     * @param string $conversationUuid Public uuid of its conversation
     * @param string $conversationKind `direct`, `channel` or `support`
     * @param string|null $channelKey The application channel key of a channel message; null otherwise
     * @param string $kind `text`, `buzz`, `bot`, `pin`, `auto`, `system` or (2.16) `card`
     * @param string|null $authorPublicId The author's public id; null for bot and system lines and once the account is gone
     * @param string $body The stored Markdown (a translation key for bot and system lines; empty once deleted)
     * @param string $bodyHtml The sanitized HTML render (empty for lines and once deleted)
     * @param list<string> $mentionedPublicIds Public ids of the @mention tokens in the body
     * @param string|null $mentionAll `channel` or `here` when the message mentioned a whole channel
     * @param bool $deleted Whether it is a tombstone
     * @param DateTimeImmutable $createdAt Creation time
     * @param DateTimeImmutable|null $editedAt Last edit; null when never edited
     * @param string|null $threadRootUuid 1.36: public uuid of the thread root of a thread reply; null in the main timeline
     * @param int $threadReplyCount 1.36: replies of the thread this message starts
     * @param bool $forwarded 1.36: whether the message is a forward
     * @param string|null $botKey 2.16: the bot of a bot card (kind `card`); null otherwise
     * @param int $cardRevision 2.16: the card revision of a bot card (ChatBotCardsInterface::update()); 0 otherwise
     * @param string|null $origin 2.20 (CK-MCP-ORIGIN): how it was written (ChatMessageOrigin: `mcp`, `api`, …); null: typed by a person
     * @param string|null $editedOrigin 2.20: the origin of the latest edit; null when never edited or edited by a person
     * @param bool $threadBroadcast 2.42 (spec 027, B5): a thread reply also shown in the timeline
     * @param ChatThreadContextView|null $threadContext 2.42 (spec 027, B5): the root's context of a broadcast reply (null otherwise or once deleted)
     */
    public function __construct(
        public int $id,
        public string $uuid,
        public string $conversationUuid,
        public string $conversationKind,
        public ?string $channelKey,
        public string $kind,
        public ?string $authorPublicId,
        public string $body,
        public string $bodyHtml,
        public array $mentionedPublicIds,
        public ?string $mentionAll,
        public bool $deleted,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $editedAt,
        public ?string $threadRootUuid = null,
        public int $threadReplyCount = 0,
        public bool $forwarded = false,
        public ?string $botKey = null,
        public int $cardRevision = 0,
        public ?string $origin = null,
        public ?string $editedOrigin = null,
        public bool $threadBroadcast = false,
        public ?ChatThreadContextView $threadContext = null,
    ) {
    }

    /**
     * Snapshot of a message.
     *
     * @param ChatMessage $message The message
     *
     * @return self The view
     */
    public static function of(ChatMessage $message, ?ChatMarkdownRenderer $markdown = null): self
    {
        $conversation = $message->getConversation();
        $tokens       = $message->isDeleted() || $message->isBot() || $message->isSystem() ? [] : array_keys(ChatMentions::parse($message->getBody()));

        return new self(
            (int) $message->getId(),
            $message->getUuid(),
            $conversation->getUuid(),
            $conversation->getKind()->value,
            $conversation->getChannelKey(),
            $message->getKind(),
            $message->getAuthor()?->getChatPublicId(),
            $message->getBody(),
            // 1.37 (audits VA3-7, VA4-6): never a stored render that shows a #reference title; a new render goes through
            // the application's configured renderer, and without one the text is shown as escaped plain text.
            $markdown instanceof ChatMarkdownRenderer ? $markdown->htmlOf($message) : self::safeHtml($message),
            array_values(array_map(strval(...), $tokens)),
            $message->getMentionAll(),
            $message->isDeleted(),
            $message->getCreatedAt(),
            $message->getEditedAt(),
            $message->getThreadRoot()?->getUuid(),
            $message->getThreadReplyCount(),
            $message->isForwarded(),
            $message->getBot()['key'] ?? null,
            $message->getCardRevision(),
            $message->getOrigin(),
            $message->getEditedOrigin(),
            $message->isThreadBroadcast(),
            ChatThreadContextView::of($message),
        );
    }

    /**
     * The stored render, or (audit VA3-7) the escaped plain text of a body whose stored render may show a `#reference`
     * title — plain text holds no title (`#…`).
     */
    private static function safeHtml(ChatMessage $message): string
    {
        if (!ChatReferences::isUnsafeStored($message->getBody(), $message->getBodyHtml())) {
            return $message->getBodyHtml();
        }

        return '<p>' . htmlspecialchars(ChatMarkdownRenderer::plain($message->getBody(), ChatSearchText::INDEXABLE_LENGTH), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '</p>';
    }
}
