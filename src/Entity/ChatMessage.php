<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Doctrine\ChatMessageSortKeyListener;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Search\ChatSearchText;

use function is_string;

use const DATE_ATOM;

/**
 * One chat message. `body` keeps the author's Markdown, `bodyHtml` the sanitised render
 * (ChatMarkdownRenderer); a deleted message keeps its row as a tombstone (body cleared).
 */
#[ORM\Entity(repositoryClass: ChatMessageRepository::class)]
#[ORM\Table(name: 'nowo_chat_message')]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_message_uuid', columns: ['uuid'])]
// 2.49 (MySQL 9.7 SQL-layer foreign keys): the single-column `conversation_id` index comes before the composite ones.
#[ORM\Index(name: 'idx_nowo_chat_message_conv', columns: ['conversation_id'])]
#[ORM\Index(name: 'idx_nowo_chat_message_unread', columns: ['conversation_id', 'thread_root_id', 'id', 'author_id', 'deleted_at', 'history'])]
#[ORM\Index(name: 'idx_nowo_chat_message_timeline', columns: ['conversation_id', 'thread_root_id', 'sort_key', 'id'])]
#[ORM\Index(name: 'idx_nowo_chat_message_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_nowo_chat_message_guest', columns: ['guest_author_id'])]
#[ORM\Index(name: 'idx_nowo_chat_message_broadcast', columns: ['conversation_id', 'thread_broadcast', 'sort_key', 'id'])]
#[ORM\EntityListeners([ChatMessageSortKeyListener::class])]
class ChatMessage
{
    use PublicIdTrait;

    /** Composer limit, enforced again on the server. */
    public const int MAX_LENGTH = 4000;

    /** The author may edit or delete for 15 minutes. */
    public const int EDIT_WINDOW_SECONDS = 900;

    public const string KIND_TEXT = 'text';
    public const string KIND_BUZZ = 'buzz';
    public const string KIND_BOT  = 'bot';

    /** 1.10: "X pinned a message" (a system line; `meta.message` = the pinned message uuid). */
    public const string KIND_PIN = 'pin';

    /** 1.11: an automatic reply of its author (shown with an "Automatic reply" marker; never answered automatically). */
    public const string KIND_AUTO = 'auto';

    /**
     * 1.24: a system line posted by the application (no author; e.g. "Ana renamed the channel"), shown as a centered
     * line. Only the server posts it (ChatServiceInterface::postSystemLine()); no API route creates one.
     */
    public const string KIND_SYSTEM = 'system';

    /**
     * 2.16 (Beacon spec 275): a typed card posted by a bot identity of the host (no author; `meta.bot` holds the
     * identity snapshot, `meta.revision` the card revision). Only the server posts or updates it
     * (ChatBotCardsInterface); no API route creates one and nobody edits it.
     */
    public const string KIND_CARD = 'card';

    /** 1.24: `meta.mentionAll` of a channel message that mentioned the whole channel (`@channel`) or its online members (`@here`). */
    public const string MENTION_CHANNEL = 'channel';

    public const string MENTION_HERE = 'here';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** `text`, `buzz` (a nudge shown as a system line; body empty) or `bot` (support assistant; body is a translation key). */
    #[ORM\Column(length: 16, options: ['default' => 'text'])]
    private string $kind = self::KIND_TEXT;

    #[ORM\Column(name: 'created_at')]
    private DateTimeImmutable $createdAt;

    /**
     * Bot messages: how to render the body (`domain` of the key, `params`, optional `topic` key); pin lines: the
     * pinned `message`; any deleted message: `moderated` (1.15.3) when someone other than the author removed it, so
     * the state survives the deleter's erasure or account deletion (the moderator is never stored here).
     *
     * 1.24: system lines use `domain` and `params` like bot messages; a channel message may carry `mentionAll`.
     *
     * 2.16: a bot card keeps its author identity (`bot`) and its card `revision`.
     *
     * 2.25 (spec 011): an imported row keeps `import` (`source`, `at` = import time; `placeholder` on a placeholder root).
     *
     * @var array{domain?: string|null, params?: array<string, string>, topic?: string|null, message?: string, moderated?: bool, mentionAll?: string, bot?: array{key: string, name: string, avatar: string|null}, revision?: int, actor?: bool, import?: array{source: string, at: string, placeholder?: bool}}|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $meta = null;

    #[ORM\Column(name: 'edited_at', nullable: true)]
    private ?DateTimeImmutable $editedAt = null;

    /**
     * 1.37 (audit VA2-1): what message search matches — the viewer-neutral plain text of `body`
     * ({@see ChatSearchText::indexable()}), written with every change of the text in the same unit of work. Null for a
     * row written before 1.37 and not yet filled by `nowo:chat:search-backfill`: such a row is never found.
     */
    #[ORM\Column(name: 'search_text', type: 'text', nullable: true)]
    private ?string $searchText;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    private ?DateTimeImmutable $deletedAt = null;

    #[ORM\ManyToOne(targetEntity: ChatUserInterface::class)]
    #[ORM\JoinColumn(name: 'deleted_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChatUserInterface $deletedBy = null;

    /** 1.24: `deletedBy` as a reference (`doctrine.user_reference: id` maps this instead of the relation). */
    private ?string $deletedByRef = null;

    /** 1.36: the root of the thread this message replies in; null for a message of the main timeline. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'thread_root_id', nullable: true, onDelete: 'CASCADE')]
    private ?self $threadRoot = null;

    /** 1.36: replies of the thread this message starts (only on a root; atomic updates under the conversation lock). */
    #[ORM\Column(name: 'thread_reply_count', options: ['default' => 0])]
    private int $threadReplyCount = 0;

    /** 1.36: when the newest reply of the thread was sent (only on a root). */
    #[ORM\Column(name: 'thread_last_reply_at', nullable: true)]
    private ?DateTimeImmutable $threadLastReplyAt = null;

    /**
     * 2.42 (spec 027): a thread reply also sent to the conversation's timeline ("Also send to #channel"): one row, shown
     * in its thread and in the timeline. Set when the reply is written (or, through the import only, false to true on an
     * imported reply); never on a top-level message.
     */
    #[ORM\Column(name: 'thread_broadcast', options: ['default' => false])]
    private bool $threadBroadcast = false;

    /** 1.36: the message this one forwards (null when it is not a forward, or the source is gone). */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'forwarded_from_message_id', nullable: true, onDelete: 'SET NULL')]
    private ?self $forwardedFrom = null;

    /** 1.36: the conversation the forwarded message came from (null when it is not a forward, or it is gone). */
    #[ORM\ManyToOne(targetEntity: ChatConversation::class)]
    #[ORM\JoinColumn(name: 'forwarded_from_conversation_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChatConversation $forwardedFromConversation = null;

    /** 1.36: the message is a forward (its markers survive a purge of the source as a neutral "Forwarded"). */
    #[ORM\Column(name: 'forwarded', options: ['default' => false])]
    private bool $forwarded = false;

    /** 1.10: pinned to the top of its conversation since then (shared by every participant); null = not pinned. */
    #[ORM\Column(name: 'pinned_at', nullable: true)]
    private ?DateTimeImmutable $pinnedAt = null;

    #[ORM\ManyToOne(targetEntity: ChatUserInterface::class)]
    #[ORM\JoinColumn(name: 'pinned_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChatUserInterface $pinnedBy = null;

    /** 1.24: `pinnedBy` as a reference (`doctrine.user_reference: id` maps this instead of the relation). */
    private ?string $pinnedByRef = null;

    /** 1.24: `author` as a reference (`doctrine.user_reference: id` maps this instead of the relation). */
    private ?string $authorRef;

    /**
     * 2.20 (CK-MCP-ORIGIN): how the message was written when a person did not type it ({@see ChatMessageOrigin}: `mcp`,
     * `api`, `import`, …); null = typed by a person. Set once, when the message is written; an edit never changes it.
     */
    #[ORM\Column(name: 'origin', length: 32, nullable: true)]
    private ?string $origin = null;

    /**
     * 2.25 (spec 011): the guest author of an imported message (a source person without an account); null otherwise.
     * A message has an author, a guest author, or neither — never both.
     */
    #[ORM\ManyToOne(targetEntity: ChatGuestAuthor::class)]
    #[ORM\JoinColumn(name: 'guest_author_id', nullable: true, onDelete: 'SET NULL')]
    private ?ChatGuestAuthor $guestAuthor = null;

    /** 2.20 (CK-MCP-ORIGIN): the origin of the latest edit (null: never edited, or a person made the latest edit). */
    #[ORM\Column(name: 'edited_origin', length: 32, nullable: true)]
    private ?string $editedOrigin = null;

    /**
     * 2.45 (D1): the timeline position, in microseconds since the epoch. Every timeline and thread read orders by
     * `(sort_key, id)` (the id breaks ties). A native row gets `max(created_at, conversation.last_sort_key + 1)` under the
     * conversation's row lock (ChatMessageSortKeyListener), so natives keep exactly their id order; an imported row gets
     * its original time (never in the future). 0 = a row written before 2.45 and not yet filled by
     * `nowo:chat:sort-key-backfill` (such rows sort first, in id order, which is the order they had).
     */
    #[ORM\Column(name: 'sort_key', type: 'bigint', options: ['default' => 0])]
    private int|string $sortKey = 0;

    /**
     * 2.45 (D4): a row written by a `merge` or `replace` import (history among the native messages): outside read
     * accounting (never unread, never "new", never the newest of the list preview, never in `?after=` catch-up) and its
     * imported text is never edited (`history_immutable`).
     */
    #[ORM\Column(name: 'history', options: ['default' => false])]
    private bool $history = false;

    /**
     * Creates a text message, stamped with a new public uuid.
     *
     * @param ChatConversation $conversation The conversation it belongs to
     * @param ChatUserInterface|null $author The writer; null once the account is deleted
     * @param string $body The author's Markdown
     * @param string $bodyHtml The sanitized HTML render
     * @param DateTimeImmutable|null $createdAt Creation time; null for now
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: ChatConversation::class)]
        #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
        private ChatConversation $conversation,
        /** Null once the author's account is deleted ("Deleted user"). */
        #[ORM\ManyToOne(targetEntity: ChatUserInterface::class)]
        #[ORM\JoinColumn(name: 'author_id', nullable: true, onDelete: 'SET NULL')]
        private ?ChatUserInterface $author,
        #[ORM\Column(type: 'text')]
        private string $body,
        #[ORM\Column(name: 'body_html', type: 'text')]
        private string $bodyHtml,
        ?DateTimeImmutable $createdAt = null,
    ) {
        $this->initUuid();
        $this->searchText = ChatSearchText::indexable($body);
        $this->createdAt  = $createdAt ?? new DateTimeImmutable();
        $this->authorRef  = ChatUserReferences::reference($author);
    }

    /**
     * Creates a buzz (a nudge shown as a system line, with an empty body).
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $author The user who buzzes
     * @param DateTimeImmutable|null $createdAt Creation time; null for now
     *
     * @return self The new, unpersisted message
     */
    public static function buzz(ChatConversation $conversation, ChatUserInterface $author, ?DateTimeImmutable $createdAt = null): self
    {
        $message       = new self($conversation, $author, '', '', $createdAt);
        $message->kind = self::KIND_BUZZ;

        return $message;
    }

    /**
     * Creates the "X pinned a message" line (1.10), translated for each reader by the client.
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $author Who pinned
     * @param self $pinned The pinned message
     * @param DateTimeImmutable|null $createdAt Creation time; null for now
     *
     * @return self The new, unpersisted message
     */
    public static function pinLine(ChatConversation $conversation, ChatUserInterface $author, self $pinned, ?DateTimeImmutable $createdAt = null): self
    {
        $message       = new self($conversation, $author, '', '', $createdAt);
        $message->kind = self::KIND_PIN;
        $message->meta = ['message' => $pinned->getUuid()];

        return $message;
    }

    /**
     * Creates an automatic reply of the user (1.11).
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $author Whose automatic reply it is
     * @param string $body The Markdown text
     * @param string $bodyHtml Its sanitized render
     * @param DateTimeImmutable|null $createdAt Creation time; null for now
     *
     * @return self The new, unpersisted message
     */
    public static function autoReply(ChatConversation $conversation, ChatUserInterface $author, string $body, string $bodyHtml, ?DateTimeImmutable $createdAt = null): self
    {
        $message       = new self($conversation, $author, $body, $bodyHtml, $createdAt);
        $message->kind = self::KIND_AUTO;

        return $message;
    }

    /**
     * 2.25 (spec 011): an imported text message, with its original author (a user or a guest, never both), time and
     * `meta.import`.
     *
     * @param ChatConversation $conversation The channel's conversation
     * @param ChatUserInterface|null $author The mapped user; null for a guest
     * @param ChatGuestAuthor|null $guest The guest author; null for a user
     * @param string $body The Markdown (already through the import pipeline)
     * @param string $bodyHtml Its sanitised render
     * @param DateTimeImmutable $createdAt The original time
     * @param string $source The source system (`other_chat`)
     * @param DateTimeImmutable $importedAt The import time
     *
     * @throws InvalidArgumentException `author_conflict` with both an author and a guest
     *
     * @return self The new, unpersisted message
     */
    public static function imported(ChatConversation $conversation, ?ChatUserInterface $author, ?ChatGuestAuthor $guest, string $body, string $bodyHtml, DateTimeImmutable $createdAt, string $source, DateTimeImmutable $importedAt): self
    {
        if ($author instanceof ChatUserInterface && $guest instanceof ChatGuestAuthor) {
            throw new InvalidArgumentException('author_conflict');
        }
        $message              = new self($conversation, $author, $body, $bodyHtml, $createdAt);
        $message->guestAuthor = $guest;
        $message->meta        = ['import' => ['source' => $source, 'at' => $importedAt->format(DATE_ATOM)]];

        return $message;
    }

    /**
     * 2.25 (spec 011, Q-I-7): a placeholder root for replies whose parent is not imported (yet): no text and no author
     * (audit ZMP-L6: never the replier's), flagged `meta.import.placeholder` until the parent fills it
     * ({@see self::fillImported()}).
     *
     * @param ChatConversation $conversation The channel's conversation
     * @param DateTimeImmutable $createdAt One second before the reply
     * @param string $source The source system
     * @param DateTimeImmutable $importedAt The import time
     *
     * @return self The new, unpersisted message
     */
    public static function importPlaceholder(ChatConversation $conversation, DateTimeImmutable $createdAt, string $source, DateTimeImmutable $importedAt): self
    {
        $message       = self::imported($conversation, null, null, '', '', $createdAt, $source, $importedAt);
        $message->meta = ['import' => ['source' => $source, 'at' => $importedAt->format(DATE_ATOM), 'placeholder' => true]];

        return $message;
    }

    /**
     * 2.25 (spec 011): the line "Imported from <source> on <date>" posted at seal (no author; rendered per reader).
     *
     * @param ChatConversation $conversation The channel's conversation
     * @param string $body Translation key
     * @param string $domain Translation domain
     * @param string $source The source system
     * @param DateTimeImmutable $importedAt The import time (also the line's time)
     *
     * @return self The new, unpersisted message
     */
    public static function importLine(ChatConversation $conversation, string $body, string $domain, string $source, DateTimeImmutable $importedAt): self
    {
        $message       = self::system($conversation, $body, $domain, ['source' => $source, 'date' => $importedAt->format('Y-m-d')], $importedAt);
        $message->meta = [...$message->meta ?? [], 'import' => ['source' => $source, 'at' => $importedAt->format(DATE_ATOM)]];

        return $message;
    }

    /**
     * 2.25 (spec 011): fills a placeholder root in place with the parent that arrived (its id, thread and replies stay).
     *
     * @param ChatUserInterface|null $author The mapped author
     * @param ChatGuestAuthor|null $guest The guest author
     * @param string $body The Markdown
     * @param string $bodyHtml Its sanitised render
     * @param DateTimeImmutable $createdAt The original time
     * @param DateTimeImmutable|null $editedAt The original edit time
     *
     * @throws InvalidArgumentException `author_conflict` with both an author and a guest
     */
    public function fillImported(?ChatUserInterface $author, ?ChatGuestAuthor $guest, string $body, string $bodyHtml, DateTimeImmutable $createdAt, ?DateTimeImmutable $editedAt): void
    {
        if ($author instanceof ChatUserInterface && $guest instanceof ChatGuestAuthor) {
            throw new InvalidArgumentException('author_conflict');
        }
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->author = $author;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->authorRef = ChatUserReferences::reference($author);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->guestAuthor = $guest;
        $this->redact($body, $bodyHtml);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->createdAt = $createdAt;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->editedAt = $editedAt;
        $import         = $this->meta['import'] ?? null;
        if ($import !== null) {
            unset($import['placeholder']);
            // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
            $this->meta = [...$this->meta ?? [], 'import' => $import];
        }
    }

    /**
     * 2.25 (spec 011): sets the original edit time of an imported message (the "edited" mark; no revision row).
     *
     * @param DateTimeImmutable|null $editedAt The original edit time; null when never edited
     */
    public function importedEdit(?DateTimeImmutable $editedAt): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->editedAt = $editedAt;
    }

    /**
     * 2.25 (spec 011): whether the row was written by an import (messages, placeholders and the import line).
     */
    public function isImported(): bool
    {
        return isset($this->meta['import']);
    }

    /**
     * 2.25 (spec 011): whether this is a placeholder root still waiting for its parent.
     */
    public function isImportPlaceholder(): bool
    {
        return ($this->meta['import']['placeholder'] ?? false) === true;
    }

    /**
     * 2.25 (spec 011): the import mark (`source`, `at`); null for a native row.
     *
     * @return array{source: string, at: string}|null
     */
    public function getImport(): ?array
    {
        $import = $this->meta['import'] ?? null;

        return $import === null ? null : ['source' => $import['source'], 'at' => $import['at']];
    }

    /**
     * 2.25 (spec 011): the guest author of an imported message; null otherwise.
     */
    public function getGuestAuthor(): ?ChatGuestAuthor
    {
        return $this->guestAuthor;
    }

    /**
     * Whether this is an automatic reply.
     *
     * @return bool True for an automatic reply
     */
    public function isAuto(): bool
    {
        return $this->kind === self::KIND_AUTO;
    }

    /**
     * Whether this is a "pinned a message" line.
     *
     * @return bool True for a pin line
     */
    public function isPinLine(): bool
    {
        return $this->kind === self::KIND_PIN;
    }

    /**
     * Whether people may pin it: a text message, not deleted (lines, bot messages and tombstones are not).
     *
     * @return bool True when it can be pinned
     */
    public function isPinnable(): bool
    {
        return $this->kind === self::KIND_TEXT && !$this->isDeleted() && !$this->isImportPlaceholder();
    }

    /**
     * 1.36: the root of the thread this message replies in.
     *
     * @return self|null The root; null for a message of the main timeline
     */
    public function getThreadRoot(): ?self
    {
        return $this->threadRoot;
    }

    /**
     * 1.36: makes this (new) message a reply of a thread (one level: a reply to a reply attaches to its root).
     *
     * @param self $root The root (a main-timeline text message of the same conversation)
     */
    public function replyIn(self $root, bool $broadcast = false): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->threadRoot = $root->threadRoot ?? $root;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->threadBroadcast = $broadcast;
    }

    /**
     * 2.42 (spec 027): whether this thread reply is also shown in the conversation's timeline (never true on a
     * top-level message).
     */
    public function isThreadBroadcast(): bool
    {
        return $this->threadBroadcast && $this->threadRoot instanceof self;
    }

    /**
     * 2.42 (spec 027, B2): an import re-run marks an already-imported reply as broadcast (false to true only). The
     * importer calls it under the row's lock, after reading it again.
     *
     * @return bool Whether the flag changed
     */
    public function markImportedBroadcast(): bool
    {
        if ($this->threadBroadcast || !$this->threadRoot instanceof self || $this->isDeleted() || !$this->isImported()) {
            return false;
        }
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->threadBroadcast = true;

        return true;
    }

    /**
     * 1.36: whether a thread can start on (or continue under) this message: a shown text message of the main timeline.
     */
    public function canStartThread(): bool
    {
        // 2.16: a bot card starts a thread too (its follow-ups, and the people who answer it).
        return ($this->kind === self::KIND_TEXT || $this->kind === self::KIND_CARD) && !$this->isDeleted() && !$this->threadRoot instanceof self;
    }

    /**
     * 1.36: replies of the thread this message starts.
     */
    public function getThreadReplyCount(): int
    {
        return $this->threadReplyCount;
    }

    /**
     * 1.36: when the newest reply of the thread this message starts was sent.
     */
    public function getThreadLastReplyAt(): ?DateTimeImmutable
    {
        return $this->threadLastReplyAt;
    }

    /**
     * 1.36: marks the message as a forward of another one.
     *
     * @param self $source The forwarded message
     */
    public function forwardOf(self $source): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->forwarded = true;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->forwardedFrom = $source;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->forwardedFromConversation = $source->getConversation();
    }

    /**
     * 1.36: whether the message is a forward.
     */
    public function isForwarded(): bool
    {
        return $this->forwarded;
    }

    /**
     * 1.36: the forwarded message (null when it is not a forward, or the source is gone).
     */
    public function getForwardedFrom(): ?self
    {
        return $this->forwardedFrom;
    }

    /**
     * 1.36: the conversation of the forwarded message (null when it is not a forward, or it is gone).
     */
    public function getForwardedFromConversation(): ?ChatConversation
    {
        return $this->forwardedFromConversation;
    }

    /**
     * Pins the message (or unpins it with a null time).
     *
     * @param ChatUserInterface|null $by Who pinned it; null to unpin
     * @param DateTimeImmutable|null $at When; null to unpin
     */
    public function pin(?ChatUserInterface $by, ?DateTimeImmutable $at): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->pinnedBy = $at instanceof DateTimeImmutable ? $by : null;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->pinnedByRef = ChatUserReferences::reference($this->pinnedBy);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->pinnedAt = $at;
    }

    /**
     * When the message was pinned.
     *
     * @return DateTimeImmutable|null The time; null when not pinned
     */
    public function getPinnedAt(): ?DateTimeImmutable
    {
        return $this->pinnedAt;
    }

    /**
     * Who pinned the message.
     *
     * @return ChatUserInterface|null The user; null when not pinned or the account is gone
     */
    public function getPinnedBy(): ?ChatUserInterface
    {
        return $this->pinnedBy;
    }

    /**
     * 1.24: the stored reference of `pinnedBy` (its id as a string) — what `doctrine.user_reference: id` keeps instead of a
     * relation, readable without loading the user; null when there is none.
     *
     * @return string|null The reference
     */
    public function getPinnedByReference(): ?string
    {
        return $this->pinnedByRef ?? ChatUserReferences::reference($this->pinnedBy);
    }

    /**
     * Uuid of the message a pin line is about.
     *
     * @return string|null The uuid; null for other kinds
     */
    public function getPinnedMessageUuid(): ?string
    {
        $uuid = $this->meta['message'] ?? null;

        return $this->isPinLine() && is_string($uuid) ? $uuid : null;
    }

    /**
     * Creates a support assistant message (no author): `$body` is a translation key in `$domain` rendered for each
     * reader, or plain text when `$domain` is null. A `%topic%` parameter is rendered as the topic label of `$topic`.
     *
     * @param ChatConversation $conversation The support conversation
     * @param string $body Translation key (or plain text when `$domain` is null)
     * @param string|null $domain Translation domain of the key; null for plain text
     * @param array<string, string> $params Translation parameters (`%name%` => value)
     * @param string|null $topic Topic key shown as `%topic%`; null for none
     * @param DateTimeImmutable|null $createdAt Creation time; null for now
     *
     * @return self The new, unpersisted message
     */
    public static function bot(ChatConversation $conversation, string $body, ?string $domain, array $params = [], ?string $topic = null, ?DateTimeImmutable $createdAt = null): self
    {
        $message       = new self($conversation, null, $body, '', $createdAt);
        $message->kind = self::KIND_BOT;
        $message->meta = ['domain' => $domain, 'params' => $params, 'topic' => $topic];

        return $message;
    }

    /**
     * 1.24: creates a system line (no author): `$body` is a translation key in `$domain` rendered for each reader, or
     * plain text when `$domain` is null; `$params` fill its `%name%` placeholders. Always shown as text (escaped).
     *
     * @param ChatConversation $conversation The conversation
     * @param string $body Translation key (or plain text when `$domain` is null)
     * @param string|null $domain Translation domain of the key; null for plain text
     * @param array<string, string> $params Translation parameters (`%name%` => value)
     * @param DateTimeImmutable|null $createdAt Creation time; null for now
     *
     * @return self The new, unpersisted message
     */
    public static function system(ChatConversation $conversation, string $body, ?string $domain = null, array $params = [], ?DateTimeImmutable $createdAt = null): self
    {
        $message       = new self($conversation, null, $body, '', $createdAt);
        $message->kind = self::KIND_SYSTEM;
        $message->meta = ['domain' => $domain, 'params' => $params];

        return $message;
    }

    /**
     * 2.19 (spec 010): a system line about a ChatKit-owned channel, caused by `$actor` (its author, shown as `%actor%`
     * and as "Deleted user" once erased; null for a moderator, who is never named, or the system). `$body` is a key of
     * `$domain`. Nobody edits, deletes or reacts to it (ChatVoter refuses on system lines).
     *
     * @param ChatConversation $conversation The channel's conversation
     * @param ChatUserInterface|null $actor Who caused it; null when nobody is named
     * @param string $body Translation key
     * @param string $domain Translation domain
     * @param array<string, string> $params Other parameters (`name` => value, without the `%`)
     * @param DateTimeImmutable|null $createdAt Creation time; null for now
     *
     * @return self The new, unpersisted message
     */
    public static function channelLine(ChatConversation $conversation, ?ChatUserInterface $actor, string $body, string $domain, array $params = [], ?DateTimeImmutable $createdAt = null): self
    {
        $message       = new self($conversation, $actor, $body, '', $createdAt);
        $message->kind = self::KIND_SYSTEM;
        $message->meta = ['domain' => $domain, 'params' => $params, 'actor' => $actor instanceof ChatUserInterface];

        return $message;
    }

    /**
     * 2.16 (Beacon spec 275): creates a bot card message (no author): `$body` holds the card tokens, `$bot` the author
     * identity snapshot. Revision 1.
     *
     * @param ChatConversation $conversation The conversation
     * @param string $body The card tokens (`#[…](type:id)`)
     * @param string $bodyHtml Its render
     * @param ChatBotIdentity $bot The bot identity
     * @param DateTimeImmutable|null $createdAt Creation time; null for now
     *
     * @return self The new, unpersisted message
     */
    public static function botCard(ChatConversation $conversation, string $body, string $bodyHtml, ChatBotIdentity $bot, ?DateTimeImmutable $createdAt = null): self
    {
        $message       = new self($conversation, null, $body, $bodyHtml, $createdAt);
        $message->kind = self::KIND_CARD;
        $message->meta = ['bot' => $bot->toArray(), 'revision' => 1];

        return $message;
    }

    /**
     * 2.16: whether this is a bot card message.
     */
    public function isBotCard(): bool
    {
        return $this->kind === self::KIND_CARD;
    }

    /**
     * 2.16: the bot identity snapshot of a bot card message.
     *
     * @return array{key: string, name: string, avatar: string|null}|null Null for any other message
     */
    public function getBot(): ?array
    {
        return $this->kind === self::KIND_CARD ? $this->meta['bot'] ?? null : null;
    }

    /**
     * 2.16 (audit ZJK-1): the key of the bot that posted this card message; null for any other message (a person, an
     * automatic reply, a system line).
     */
    public function getBotKey(): ?string
    {
        $key = $this->getBot()['key'] ?? null;

        return is_string($key) ? $key : null;
    }

    /**
     * 2.16: the card revision of a bot card message (1 when posted, +1 per update); 0 for any other message.
     */
    public function getCardRevision(): int
    {
        return $this->kind === self::KIND_CARD ? (int) ($this->meta['revision'] ?? 1) : 0;
    }

    /**
     * 2.16: replaces the cards of a bot card message (not an edit: no edit time, no previous text) and moves its revision
     * forward.
     *
     * @param string $body The new card tokens
     * @param string $bodyHtml Its render
     *
     * @return int The new revision
     */
    public function replaceCard(string $body, string $bodyHtml): int
    {
        $revision = $this->getCardRevision() + 1;
        $this->redact($body, $bodyHtml);
        $meta             = $this->meta ?? [];
        $meta['revision'] = $revision;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->meta = $meta;

        return $revision;
    }

    /**
     * 1.24: whether this is a system line.
     *
     * @return bool True for a system line
     */
    public function isSystem(): bool
    {
        return $this->kind === self::KIND_SYSTEM;
    }

    /**
     * 1.24: records that the message mentions the whole channel (`channel`), its online members (`here`), or neither.
     *
     * @param string|null $mentionAll MENTION_CHANNEL, MENTION_HERE or null
     */
    public function mentionAll(?string $mentionAll): void
    {
        $meta = $this->meta ?? [];
        unset($meta['mentionAll']);
        if ($mentionAll !== null) {
            $meta['mentionAll'] = $mentionAll;
        }
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->meta = $meta === [] ? null : $meta;
    }

    /**
     * 1.24: the group mention of a channel message.
     *
     * @return string|null `channel`, `here`, or null
     */
    public function getMentionAll(): ?string
    {
        $all = $this->meta['mentionAll'] ?? null;

        return is_string($all) ? $all : null;
    }

    /**
     * Whether the message comes from the support assistant.
     *
     * @return bool True for a bot message
     */
    public function isBot(): bool
    {
        return $this->kind === self::KIND_BOT;
    }

    /**
     * Stored data: bot rendering data (`domain`, `params`, `topic`), a pin line's `message`, a deleted message's
     * `moderated` flag.
     *
     * @return array{domain?: string|null, params?: array<string, string>, topic?: string|null, message?: string, moderated?: bool, mentionAll?: string}|null The data; null when none
     */
    public function getMeta(): ?array
    {
        return $this->meta;
    }

    /**
     * Doctrine identifier (also the cursor for paging and read receipts).
     *
     * @return int|null The id; null before the message is persisted
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Kind of the message.
     *
     * @return string `text`, `buzz`, `bot`, `pin`, `auto`, `system` (1.24) or `card` (2.16)
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * Whether the message is a buzz.
     *
     * @return bool True for a buzz
     */
    public function isBuzz(): bool
    {
        return $this->kind === self::KIND_BUZZ;
    }

    /**
     * The conversation the message belongs to.
     *
     * @return ChatConversation The conversation
     */
    public function getConversation(): ChatConversation
    {
        return $this->conversation;
    }

    /**
     * The writer.
     *
     * @return ChatUserInterface|null The author, or null once the account is deleted
     */
    public function getAuthor(): ?ChatUserInterface
    {
        return $this->author;
    }

    /**
     * 1.24: the stored reference of `author` (its id as a string) — what `doctrine.user_reference: id` keeps instead of a
     * relation, readable without loading the user; null when there is none.
     *
     * @return string|null The reference
     */
    public function getAuthorReference(): ?string
    {
        return $this->authorRef ?? ChatUserReferences::reference($this->author);
    }

    /**
     * Whether the given (persisted) user wrote the message.
     *
     * @param ChatUserInterface $user The user to check
     *
     * @return bool True when the user is the author
     */
    public function isAuthoredBy(ChatUserInterface $user): bool
    {
        return ChatUserReferences::same($this->author, $user);
    }

    /**
     * 1.37: the text message search matches (null: not filled yet by the backfill).
     *
     * @return string|null The search text
     */
    public function getSearchText(): ?string
    {
        return $this->searchText;
    }

    /**
     * The author's Markdown (empty for a buzz or a deleted message).
     *
     * @return string The raw text
     */
    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * The sanitized HTML render of the body.
     *
     * @return string The HTML
     */
    public function getBodyHtml(): string
    {
        return $this->bodyHtml;
    }

    /**
     * Creation time.
     *
     * @return DateTimeImmutable When the message was sent
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Time of the last edit.
     *
     * @return DateTimeImmutable|null The edit time, or null when never edited
     */
    public function getEditedAt(): ?DateTimeImmutable
    {
        return $this->editedAt;
    }

    /**
     * 2.20 (CK-MCP-ORIGIN): records how the new message was written; only before it is stored (an origin is kept for
     * good).
     *
     * @param string|null $origin The origin ({@see ChatMessageOrigin}); null: typed by a person
     *
     * @throws InvalidArgumentException `invalid_origin`
     * @throws LogicException When the message is already stored
     */
    public function originate(?string $origin): void
    {
        if ($this->id !== null) {
            throw new LogicException('The origin of a stored message never changes.');
        }
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->origin = ChatMessageOrigin::check($origin);
    }

    /**
     * 2.20 (CK-MCP-ORIGIN): how the message was written (`mcp`, `api`, …); null when a person typed it. A label for
     * readers, never a credential.
     *
     * @return string|null The origin
     */
    public function getOrigin(): ?string
    {
        return ChatMessageOrigin::isValid($this->origin) ? $this->origin : null;
    }

    /**
     * 2.20 (CK-MCP-ORIGIN): the origin of the latest edit; null when never edited or a person made the latest edit.
     *
     * @return string|null The origin
     */
    public function getEditedOrigin(): ?string
    {
        return ChatMessageOrigin::isValid($this->editedOrigin) ? $this->editedOrigin : null;
    }

    /**
     * Whether the message was edited.
     *
     * @return bool True when edited at least once
     */
    public function isEdited(): bool
    {
        return $this->editedAt instanceof DateTimeImmutable;
    }

    /**
     * Replaces the text and its render and stamps the edit time.
     *
     * @param string $body New Markdown
     * @param string $bodyHtml New sanitized HTML
     * @param DateTimeImmutable|null $at Edit time; null for now
     * @param string|null $origin 2.20: the origin of this edit ({@see ChatMessageOrigin}); null: a person edited it
     *
     * @throws InvalidArgumentException `invalid_origin`
     */
    public function edit(string $body, string $bodyHtml, ?DateTimeImmutable $at = null, ?string $origin = null): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->editedOrigin = ChatMessageOrigin::check($origin);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->body = $body;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->searchText = ChatSearchText::indexable($body);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->bodyHtml = $bodyHtml;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->editedAt = $at ?? new DateTimeImmutable();
    }

    /**
     * Replaces the text and its render without stamping an edit (1.18: privacy erasure of mentions; the message is not
     * shown as edited, since its author changed nothing).
     *
     * @param string $body New Markdown
     * @param string $bodyHtml New sanitized HTML
     */
    public function redact(string $body, string $bodyHtml): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->body = $body;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->searchText = ChatSearchText::indexable($body);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->bodyHtml = $bodyHtml;
    }

    /**
     * Whether the author may still edit or delete it (EDIT_WINDOW_SECONDS after creation).
     *
     * @param DateTimeImmutable $now Current time
     *
     * @return bool True inside the window
     */
    public function isWithinEditWindow(DateTimeImmutable $now): bool
    {
        return $now->getTimestamp() - $this->createdAt->getTimestamp() <= self::EDIT_WINDOW_SECONDS;
    }

    /**
     * Deletion time.
     *
     * @return DateTimeImmutable|null The deletion time, or null when not deleted
     */
    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    /**
     * Whether the message is a tombstone.
     *
     * @return bool True when deleted
     */
    public function isDeleted(): bool
    {
        return $this->deletedAt instanceof DateTimeImmutable;
    }

    /**
     * Who deleted the message.
     *
     * @return ChatUserInterface|null The deleter, or null when not deleted or the account is gone
     */
    public function getDeletedBy(): ?ChatUserInterface
    {
        return $this->deletedBy;
    }

    /**
     * 1.24: the stored reference of `deletedBy` (its id as a string) — what `doctrine.user_reference: id` keeps instead of a
     * relation, readable without loading the user; null when there is none.
     *
     * @return string|null The reference
     */
    public function getDeletedByReference(): ?string
    {
        return $this->deletedByRef ?? ChatUserReferences::reference($this->deletedBy);
    }

    /**
     * Tombstone: the text is gone, the row stays so the thread keeps its shape.
     *
     * @param ChatUserInterface $by The user who deletes it
     * @param DateTimeImmutable|null $at Deletion time; null for now
     */
    public function delete(ChatUserInterface $by, ?DateTimeImmutable $at = null): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->body = '';
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->searchText = '';
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->bodyHtml = '';
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->deletedBy = $by;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->deletedByRef = ChatUserReferences::reference($by);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->deletedAt = $at ?? new DateTimeImmutable();
        if (!$this->isAuthoredBy($by)) {
            // 1.15.3: a moderated removal stays one when the deleted-by pointer is later nulled (erasure, account deletion).
            // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
            $this->meta = [...$this->meta ?? [], 'moderated' => true];
        }
    }

    /**
     * True when a moderator (not the author) removed it ("Removed by a moderator"). It stays true after the
     * moderator's deleted-by pointer is nulled (erasure, account deletion): `meta.moderated` keeps the state.
     *
     * @return bool True for a moderated deletion
     */
    public function isModerated(): bool
    {
        if (!$this->isDeleted()) {
            return false;
        }

        return ($this->meta['moderated'] ?? false) === true
            || ($this->deletedBy instanceof ChatUserInterface && !$this->isAuthoredBy($this->deletedBy));
    }

    /**
     * 2.45 (D1): the timeline position (microseconds since the epoch; 0 = not filled yet).
     */
    public function getSortKey(): int
    {
        return (int) $this->sortKey;
    }

    /**
     * 2.45: sets the timeline position once (ChatSortKeys); a placeholder filled in place takes its parent's time again.
     *
     * @param int $sortKey Microseconds since the epoch (at least 1)
     */
    public function placeAt(int $sortKey): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->sortKey = $sortKey;
    }

    /**
     * 2.45 (D4): whether a `merge` or `replace` import wrote this row.
     */
    public function isHistory(): bool
    {
        return $this->history;
    }

    /**
     * 2.45 (D4): marks a row a `merge` or `replace` import writes (before it is stored).
     */
    public function markHistory(): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->history = true;
    }
}
