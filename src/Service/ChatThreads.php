<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatThreadRead;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatThreadReadRepository;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;

use function array_keys;
use function array_slice;
use function count;
use function min;

use const DATE_ATOM;

/**
 * 1.36 (Beacon, D-20261118-02): one-level threads (`message_menu.threads`). A reply is a ChatMessage of the same
 * conversation with a thread root; it stays out of the main timeline and its unread badge, its root counts it, and its
 * followers (the root's author, the repliers, the people a reply names with @mention; @channel and @here notify without following) get its Web Push and a "new replies" badge.
 * Access (VIEW, ChatVoter::THREAD) is the caller's job. Stateless.
 */
final readonly class ChatThreads
{
    /** Replies per page of a thread. */
    public const int PAGE = 30;

    private TransactionRunnerInterface $transactions;

    /**
     * @param TransactionRunnerInterface|null $transactions ChatKit's runner; null uses the default one
     * @param ChatAttachments|null $attachments 2.14.1: replies with files; null while attachments are off
     */
    public function __construct(
        private ChatService $chat,
        private ChatMessageRepository $messages,
        private ChatThreadReadRepository $reads,
        private ChatIdempotency $idempotency,
        private ChatMenuOptions $options,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock = new Clock(),
        ?TransactionRunnerInterface $transactions = null,
        private ?ChatAttachments $attachments = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * Whether threads are offered.
     */
    public function enabled(): bool
    {
        return $this->options->threadsEnabled();
    }

    /**
     * 2.42 (spec 027): whether a thread reply may also be sent to the timeline (`message_menu.threads.broadcast`).
     */
    public function broadcastEnabled(): bool
    {
        return $this->options->threadBroadcastEnabled();
    }

    /**
     * 2.42 (spec 027, Q-027-2): the conversations whose replies may be broadcast: channels and direct conversations
     * (a support conversation's timeline drives its status, which a reply must not do).
     *
     * @param ChatConversation $conversation The conversation
     */
    public static function broadcastable(ChatConversation $conversation): bool
    {
        return $conversation->isChannel() || $conversation->isDirect();
    }

    /**
     * The root of the thread a message belongs to (itself for a main-timeline message).
     *
     * @param ChatMessage $message The message
     */
    public static function rootOf(ChatMessage $message): ChatMessage
    {
        return $message->getThreadRoot() ?? $message;
    }

    /**
     * A page of the thread, oldest first, with the viewer's read cursor.
     *
     * @param ChatUserInterface $viewer The viewer
     * @param ChatMessage $root The root
     * @param int|null $before Replies older than this id (the older page)
     * @param int|null $after Replies newer than this id (catch-up)
     *
     * @return array{replies: list<ChatMessage>, hasMore: bool, readUpTo: int|null, following: bool}
     */
    public function page(ChatUserInterface $viewer, ChatMessage $root, ?int $before, ?int $after): array
    {
        $page    = $this->messages->findReplies($root, self::PAGE + 1, $before, $after);
        $hasMore = count($page) > self::PAGE;
        if ($hasMore) {
            $page = $after === null ? array_slice($page, 1) : array_slice($page, 0, self::PAGE);
        }
        $row = $this->reads->findOneFor($root, $viewer);

        return ['replies' => $page, 'hasMore' => $hasMore, 'readUpTo' => $row?->getLastReadReplyId(), 'following' => $row?->isFollowing() ?? false];
    }

    /**
     * Posts a reply (the send pipeline: mentions, references, links, Web Push to the followers), under an
     * `Idempotency-Key`: the same key, text and files again answer the first reply without a second one. 2.14.1: files
     * are attached exactly as a send attaches them (ChatAttachments::postWith(): the per-message limit, the host's attach
     * policy, clean drafts of the author in this conversation that no message holds yet); the text may then be empty.
     *
     * @param ChatUserInterface $author The writer (SEND on the conversation)
     * @param ChatMessage $root The root (a main-timeline text message: ChatVoter::THREAD)
     * @param string $body Raw Markdown
     * @param string $key The `Idempotency-Key`
     * @param string|null $cardContext 2.6 (audit ZCI-M1): the client API context of the write (card `canShare()` scope)
     * @param bool $cardApi 2.6 (audit ZCI-M1): written through the client API (card `canShare()` scope)
     * @param list<string> $attachments 2.14.1: draft uuids (unique), in order; refused while attachments are off
     * @param string|null $origin 2.20 (CK-MCP-ORIGIN): how it was written (ChatMessageOrigin); null: typed by a person
     * @param bool $broadcast 2.42 (spec 027): also send the reply to the conversation's timeline (the caller checks ChatVoter::THREAD_BROADCAST)
     * @param (Closure(): void)|null $authorize 2.42 (audit ZPN-8): the caller's rights checks for a new reply (broadcast, files); skipped when the key replays an earlier reply, so a retry answers that reply
     *
     * @throws InvalidArgumentException `empty`, `too_long`, `invalid_link`, `not_threadable`, `idempotency_mismatch`, (2.6) `card_not_allowed`, (2.20) `invalid_origin`, (2.42) `broadcast_not_allowed`
     * @throws ChatAttachmentRefused (2.14.1) `too_many_attachments`, `attachment_not_ready`, `attachment_invalid`, `attachments_not_allowed`
     *
     * @return array{ChatMessage, bool} The reply, and whether an earlier request with the key created it
     */
    public function reply(ChatUserInterface $author, ChatMessage $root, string $body, string $key, ?string $cardContext = null, bool $cardApi = false, array $attachments = [], ?string $origin = null, bool $broadcast = false, ?Closure $authorize = null): array
    {
        ChatMessageOrigin::check($origin);
        $root = self::rootOf($root);
        if (!$root->canStartThread()) {
            throw new InvalidArgumentException('not_threadable');
        }
        // 2.42 (spec 027): never in a support conversation, never while the option is off (the voter says the rest).
        if ($broadcast && (!$this->broadcastEnabled() || !self::broadcastable($root->getConversation()))) {
            throw new InvalidArgumentException('broadcast_not_allowed');
        }
        $files = $this->attachments;
        if ($attachments !== [] && !$files instanceof ChatAttachments) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::INVALID);
        }
        $draft = new ChatDraft($root->getConversation(), $body, $root, null, $cardContext, $cardApi, false, $origin, $broadcast);
        // A reply without files keeps 2.14.0's hash (a key replayed across the upgrade still matches); 2.20: one with an
        // origin adds it, so a replay with another origin is a mismatch.
        $request = $attachments === [] ? ['thread', $root->getUuid(), $body] : ['thread', $root->getUuid(), $body, $attachments];
        // 2.42: a broadcast adds its marker (a plain reply keeps 2.41's hash; another flag under one key is a mismatch).
        if ($broadcast) {
            $request[] = 'broadcast';
        }
        if ($origin !== null) {
            $request[] = 'origin:' . $origin;
        }
        $hash = ChatIdempotency::hash($request);
        // 2.42 (audit ZPN-8): a replay answers the reply it created, whatever the sender may do now.
        if ($authorize instanceof Closure && !$this->idempotency->hasRun($author, $key, $hash)) {
            $authorize();
        }
        [$messages, $replayed] = $this->idempotency->run(
            $author,
            $key,
            $hash,
            fn (Closure $before, Closure $after): array => $attachments === [] || !$files instanceof ChatAttachments
                ? $this->chat->post($author, [$draft], $before, $after)
                : $files->postWith($author, $draft, $attachments, $before, $after),
        );

        return [$messages[0] ?? throw new InvalidArgumentException('not_found'), $replayed];
    }

    /**
     * 2.30: the reader's read cursor of the thread (the newest reply read), null before the first read.
     *
     * @param ChatUserInterface $user The reader
     * @param ChatMessage $root The thread's root
     */
    public function cursor(ChatUserInterface $user, ChatMessage $root): ?int
    {
        return $this->reads->findOneFor($root, $user)?->getLastReadReplyId();
    }

    /**
     * Moves the viewer's read cursor of a thread forward (never back, never past its newest reply) and follows it.
     *
     * @param ChatUserInterface $user The reader
     * @param ChatMessage $root The root
     * @param int $replyId The newest reply read
     *
     * @return bool True when the cursor moved
     */
    public function markRead(ChatUserInterface $user, ChatMessage $root, int $replyId): bool
    {
        $latest = $this->messages->latestReplyIds([(int) $root->getId()])[(int) $root->getId()] ?? null;
        if ($latest === null || $replyId < 1) {
            return false;
        }
        $replyId = min($replyId, $latest);
        $now     = $this->clock->now();

        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($user, $root, $replyId, $now): bool {
            $root = ChatKitWrites::attach($this->entityManager, $root);

            return $this->reads->readUpTo($this->reads->claim($root, $user, $now), $replyId, $now);
        });
    }

    /**
     * The thread summary of the roots of a timeline page for the viewer: reply count, last reply time, the newest
     * repliers and whether new replies wait (followed threads only). One query per kind of data. Threads on.
     *
     * @param ChatUserInterface $viewer The viewer
     * @param list<ChatMessage> $page The page
     *
     * @return array<string, array{count: int, lastReplyAt: string|null, unread: bool, following: bool, repliers: list<ChatUserInterface>}> By root uuid (roots with replies only)
     */
    public function summaries(ChatUserInterface $viewer, array $page): array
    {
        $roots = [];
        foreach ($page as $message) {
            if ($message->getThreadReplyCount() > 0) {
                $roots[(int) $message->getId()] = $message;
            }
        }
        if ($roots === []) {
            return [];
        }
        $ids      = array_keys($roots);
        $rows     = $this->reads->rowsAmong($viewer, $ids);
        $latest   = $this->messages->latestReplyIds($ids);
        $repliers = $this->messages->recentRepliers($ids);
        $out      = [];
        foreach ($roots as $id => $root) {
            $row                   = $rows[$id] ?? null;
            $following             = $row instanceof ChatThreadRead && $row->isFollowing();
            $out[$root->getUuid()] = [
                'count'       => $root->getThreadReplyCount(),
                'lastReplyAt' => $root->getThreadLastReplyAt() instanceof DateTimeImmutable ? $root->getThreadLastReplyAt()->format(DATE_ATOM) : null,
                'unread'      => $following && isset($latest[$id]) && $latest[$id] > (int) $row->getLastReadReplyId(),
                'following'   => $following,
                'repliers'    => $repliers[$id] ?? [],
            ];
        }

        return $out;
    }
}
