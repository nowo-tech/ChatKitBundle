<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Attachment;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\Message\ScanChatAttachment;
use Nowo\ChatKitBundle\Contract\ChatAttachmentPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatAttachmentScopeResolverInterface;
use Nowo\ChatKitBundle\Contract\ChatAttachmentsInterface;
use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatAttachment;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatAttachmentState;
use Nowo\ChatKitBundle\Event\ChatAttachmentBlockedEvent;
use Nowo\ChatKitBundle\Event\ChatAttachmentRemovedEvent;
use Nowo\ChatKitBundle\Event\ChatAttachmentUploadedEvent;
use Nowo\ChatKitBundle\Hold\ChatHeldMessages;
use Nowo\ChatKitBundle\Model\ChatAttachmentPut;
use Nowo\ChatKitBundle\Model\ChatAttachmentUrl;
use Nowo\ChatKitBundle\Model\ChatAttachmentView;
use Nowo\ChatKitBundle\Model\ChatComposerScope;
use Nowo\ChatKitBundle\Model\ChatMessageView;
use Nowo\ChatKitBundle\Model\ChatStorageTarget;
use Nowo\ChatKitBundle\Model\ChatStoredFileRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatDraft;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

use function array_filter;
use function array_unique;
use function array_values;
use function clearstatcache;
use function count;
use function filesize;
use function in_array;
use function is_file;
use function is_link;
use function preg_match;
use function str_contains;

/**
 * 2.7 (spec 259 block B): the default ChatAttachmentsInterface (aliased to it). See docs/USAGE.md, "Attachments", and
 * docs/CONCURRENCY.md for every write unit:
 *
 * - **U1 upload**: the name sanitized, the type sniffed and allow-listed, the bytes streamed to the storage (2.12:
 *   {@see ChatAttachmentStorageInterface}; StorageKit by default) **before** any lock; then one short unit (conversation row lock, write access and the person's draft
 *   quota re-checked, savepoint insert under the `Idempotency-Key`). A unit that fails expires the stored file.
 * - **U2 send**: ChatService's send unit with the files attached as its last statement: rows locked `FOR UPDATE` in id
 *   order after the conversation's lock, each one a clean draft of the author in this conversation, or nothing is
 *   written (`attachment_not_ready` / `attachment_invalid`).
 * - **C3 remove**, **C4 block**: compare-and-set under the conversation's lock; objects removed after the commit.
 *
 * Unknown, foreign and forbidden ids are one answer (ChatNotFoundException). Stateless (FrankenPHP worker mode).
 *
 * @phpstan-import-type AttachmentRow from ChatAttachmentRepository
 */
final readonly class ChatAttachments implements ChatAttachmentsInterface
{
    /** The variant every 2.7 URL serves. */
    public const string ORIGINAL = 'original';

    /** StorageKit reference type of an attachment row (`FileReferencesInterface::sync()`). */
    public const string REFERENCE_TYPE = 'chat_attachment';

    /**
     * @param EntityManagerInterface $entityManager ChatKit's private manager
     * @param TransactionRunnerInterface $transactions ChatKit's runner
     * @param ChatAttachmentRepository $rows The attachment rows
     * @param ChatConversationRepository $conversations Conversations by uuid (and their row lock)
     * @param ChatMessageRepository $messages Messages by uuid
     * @param ChatVoter $voter Read and write access, checked live on every call
     * @param ChatAccess $access Reachability
     * @param ChatService $chat The send pipeline
     * @param ChatIdempotency $idempotency `Idempotency-Key` of a send
     * @param ChatAttachmentTypes $types Name sanitizer, sniffer and allow-list
     * @param ChatAttachmentOptions $options Limits
     * @param ChatAttachmentSigner $signer Download URL signatures
     * @param ChatAttachmentCleanup $cleanup Object removal after the commit
     * @param ChatAttachmentStorageInterface $storage 2.12: where the bytes live (StorageKit by default; a failed unit deletes its copy)
     * @param UrlGeneratorInterface $urls The download route
     * @param MessageBusInterface|null $bus Queues the scans; null leaves them to the sweep
     * @param ChatNotifier|null $notifier `message_updated` after a sent file is removed or blocked
     * @param ChatMarkdownRenderer|null $markdown Renders the views of a sent message
     * @param EventDispatcherInterface|null $events Receives the attachment events
     * @param ClockInterface $clock Every time written
     * @param LoggerInterface|null $logger Logs failed reference / scan dispatches (ids only)
     * @param ChatAttachmentPolicyInterface|null $policy FR-010: who may attach where; null: whoever may write
     * @param ChatAttachmentScopeResolverInterface|null $scopes 2.12: the target handed to a host storage's put() (StorageKit asks the resolver through its file context)
     * @param ChatHeldMessages|null $held 2.51 (spec 028): whether a removed file of a sent message is put aside for a hold
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TransactionRunnerInterface $transactions,
        private ChatAttachmentRepository $rows,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatVoter $voter,
        private ChatAccess $access,
        private ChatService $chat,
        private ChatIdempotency $idempotency,
        private ChatAttachmentTypes $types,
        private ChatAttachmentOptions $options,
        private ChatAttachmentSigner $signer,
        private ChatAttachmentCleanup $cleanup,
        private ChatAttachmentStorageInterface $storage,
        private UrlGeneratorInterface $urls,
        private ?MessageBusInterface $bus = null,
        private ?ChatNotifier $notifier = null,
        private ?ChatMarkdownRenderer $markdown = null,
        private ?EventDispatcherInterface $events = null,
        private ClockInterface $clock = new Clock(),
        private ?LoggerInterface $logger = null,
        private ?ChatAttachmentPolicyInterface $policy = null,
        private ?ChatAttachmentScopeResolverInterface $scopes = null,
        private ?ChatHeldMessages $held = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function upload(ChatUserInterface $uploader, string $conversationUuid, string $path, string $name, ?string $idempotencyKey = null, ?string $contextKey = null): ChatAttachmentView
    {
        $conversation = $this->writable($uploader, $conversationUuid);
        $this->assertMayAttach($uploader, $conversation, $contextKey);
        $uploaderKey        = (string) ChatUserReferences::key($uploader);
        [$name, $extension] = ChatAttachmentTypes::sanitizeName($name) ?? throw new ChatAttachmentRefused(ChatAttachmentRefused::INVALID_FILE_NAME);
        if (!$this->isLocalPath($path) || is_link($path) || !is_file($path)) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::INVALID_FILE);
        }
        clearstatcache(true, $path);
        $size = (int) filesize($path);
        if ($size === 0) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::EMPTY_FILE);
        }
        if ($size > $this->options->now()->effectiveMaxBytes()) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::FILE_TOO_LARGE);
        }
        if ($idempotencyKey !== null && (!ChatIdempotency::isValidKey($idempotencyKey))) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::IDEMPOTENCY_MISMATCH);
        }
        $hash = $idempotencyKey === null ? null : ChatIdempotency::hash(['upload', $conversationUuid, $name, $size]);
        if ($idempotencyKey !== null && $hash !== null) {
            $replay = $this->replay($uploaderKey, $idempotencyKey, $hash);
            if ($replay instanceof ChatAttachmentView) {
                return $replay;
            }
        }
        [$mediaType, $kind] = $this->types->classify($path, $extension);
        // A cheap early refusal before any byte travels (re-checked under the lock below).
        if ($this->rows->countDrafts($uploaderKey) >= $this->options->now()->maxPendingPerUser) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::TOO_MANY_PENDING);
        }

        // REQ-RUNTIME-003 rule 9: the transfer runs with no lock and no transaction of ours.
        $attachmentUuid = Uuid::v7()->toRfc4122();
        $stored         = $this->storage->put(new ChatAttachmentPut($attachmentUuid, $conversationUuid, $uploader, $path, $size, $name, $mediaType, $this->target($uploader, $conversation, $contextKey), $contextKey, $conversation->getKind()->value, $conversation->getChannelKey()));
        $file           = new ChatStoredFileRef($stored->key, $attachmentUuid, $conversationUuid);
        $row            = new ChatAttachment($conversation, $uploader, $stored->key, $name, $extension, $mediaType, $kind->value, $stored->size, $stored->sha256, $idempotencyKey, $hash, $this->clock->now(), $attachmentUuid);
        try {
            $lost = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($conversation, $uploader, $uploaderKey, $row): bool {
                $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
                if (!$this->conversations->lockActivity($conversation) instanceof DateTimeImmutable) {
                    throw new ChatNotFoundException('conversation', $conversation->getUuid());
                }
                if (!$this->voter->decide(ChatVoter::SEND, $conversation, $uploader)) {
                    throw new ChatAttachmentRefused(ChatAttachmentRefused::READ_ONLY);
                }
                if ($this->rows->countDrafts($uploaderKey) >= $this->options->now()->maxPendingPerUser) {
                    throw new ChatAttachmentRefused(ChatAttachmentRefused::TOO_MANY_PENDING);
                }

                return $this->rows->insert($row) instanceof UniqueConstraintViolationException;
            });
        } catch (Throwable $failure) {
            $this->discard($file);

            throw $failure;
        }
        if ($lost) {
            // Another request with the same key wrote first: its answer, and this copy goes.
            $this->discard($file);

            return $this->replay($uploaderKey, (string) $idempotencyKey, (string) $hash) ?? throw new ChatAttachmentRefused(ChatAttachmentRefused::IDEMPOTENCY_MISMATCH);
        }
        $written = $this->rows->findRow($row->getUuid()) ?? throw new ChatNotFoundException('attachment', $row->getUuid());
        $this->events?->dispatch(new ChatAttachmentUploadedEvent($written['uuid'], $conversationUuid, $uploader->getChatPublicId(), $mediaType, $stored->size));
        $this->queueScan($written['id']);

        return ChatAttachmentViews::view($written, null);
    }

    /**
     * {@inheritDoc}
     */
    public function drafts(ChatUserInterface $uploader, string $conversationUuid): array
    {
        $this->readable($uploader, $conversationUuid);
        $views = [];
        foreach ($this->rows->drafts((string) ChatUserReferences::key($uploader), $conversationUuid) as $row) {
            $views[] = ChatAttachmentViews::view($row, null);
        }

        return $views;
    }

    /**
     * {@inheritDoc}
     */
    public function attachmentsOf(ChatUserInterface $viewer, string $conversationUuid, string $messageUuid): array
    {
        $message = $this->messages->findOneInConversation($this->readable($viewer, $conversationUuid), $messageUuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid || $message->isDeleted()) {
            throw new ChatNotFoundException('message', $messageUuid);
        }

        return (new ChatAttachmentViews($this->rows))->forMessages([$message])[(int) $message->getId()] ?? [];
    }

    /**
     * {@inheritDoc}
     */
    public function find(ChatUserInterface $viewer, string $attachmentUuid): ChatAttachmentView
    {
        [$row, $message] = $this->visible($viewer, $attachmentUuid);

        return ChatAttachmentViews::view($row, $message?->getUuid());
    }

    /**
     * {@inheritDoc}
     */
    public function downloadUrl(ChatUserInterface $viewer, string $attachmentUuid, ?string $tokenId = null, ?string $contextKey = null): ChatAttachmentUrl
    {
        [$row] = $this->visible($viewer, $attachmentUuid);
        // A draft is downloadable by its uploader only once clean (never an unscanned byte, even to its owner).
        if ($row['state'] !== ChatAttachmentState::Clean->value) {
            throw new ChatNotFoundException('attachment', $attachmentUuid);
        }
        $expires = $this->clock->now()->getTimestamp() + $this->options->now()->urlTtlSeconds;
        $api     = $tokenId !== null;
        $query   = ['e' => (string) $expires, 's' => $this->signer->sign($row['uuid'], self::ORIGINAL, $viewer->getChatPublicId(), $contextKey, $tokenId, $expires)];
        if (!$api && !$this->options->bindSession) {
            $query['v'] = $viewer->getChatPublicId();
        }
        $route = $api ? 'nowo_chat_api_v1_file' : 'nowo_chat_file';

        return new ChatAttachmentUrl($this->urls->generate($route, ['uuid' => $row['uuid'], 'variant' => self::ORIGINAL] + $query), $this->clock->now()->setTimestamp($expires));
    }

    /**
     * {@inheritDoc}
     */
    public function remove(ChatUserInterface $actor, string $attachmentUuid): void
    {
        [$row, $message] = $this->visible($actor, $attachmentUuid);
        if ($message instanceof ChatMessage && !$this->voter->decide(ChatVoter::DELETE, $message, $actor)) {
            throw new ChatNotFoundException('attachment', $attachmentUuid);
        }
        $conversation = $this->conversationOf($row);
        $now          = $this->clock->now();
        $removed      = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($conversation, $row, $message, $now): bool {
            // The same order as a send (conversation first): a remove that races a send serializes behind it.
            if ($conversation instanceof ChatConversation) {
                $this->conversations->lockActivity(ChatKitWrites::attach($this->entityManager, $conversation));
            }
            if ($message instanceof ChatMessage) {
                // 2.51: then the message, then its files (docs/CONCURRENCY.md).
                $this->entityManager->getRepository(ChatMessage::class)->lockIds([(int) $message->getId()]);
            }
            $locked = $this->rows->findRow($row['uuid'], true);
            // A draft that a send attached meanwhile is no longer a draft: only its message's deleter removes it.
            if ($locked === null || $locked['message_id'] !== $row['message_id']) {
                return false;
            }

            if ($message instanceof ChatMessage) {
                // 2.51 (spec 028): under a hold the file goes for everybody, and its row and objects stay.
                $message = ChatKitWrites::attach($this->entityManager, $message);
                if ($this->held?->keeps($message) === true) {
                    return $this->rows->hold([(int) $message->getId()], $locked['id']) > 0 || $this->rows->markDeleted($locked['id'], $now);
                }
            }

            return $this->rows->markDeleted($locked['id'], $now);
        });
        if (!$removed) {
            return;
        }
        $this->cleanup->afterCommit([$row['id']]);
        $this->events?->dispatch(new ChatAttachmentRemovedEvent($row['uuid'], $row['conversation_uuid'], $message?->getUuid(), $actor->getChatPublicId()));
        if ($message instanceof ChatMessage) {
            $this->notifier?->messageUpdated($message);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function send(ChatUserInterface $author, string $conversationUuid, string $body, array $attachmentUuids, ?string $idempotencyKey = null): ChatMessageView
    {
        $conversation = $this->writable($author, $conversationUuid);
        $uuids        = array_values(array_unique($attachmentUuids));
        if ($idempotencyKey === null) {
            return ChatMessageView::of($this->sendWith($author, $conversation, $body, $uuids), $this->markdown);
        }
        if (!ChatIdempotency::isValidKey($idempotencyKey) || ChatIdempotency::isClientKey($idempotencyKey)) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::IDEMPOTENCY_MISMATCH);
        }
        [$messages] = $this->idempotency->run($author, $idempotencyKey, ChatIdempotency::hash(['send', $conversationUuid, $body, $uuids]), fn (Closure $before, Closure $after): array => [$this->sendWith($author, $conversation, $body, $uuids, $before, $after)]);

        return ChatMessageView::of($messages[0] ?? throw new ChatNotFoundException('message', ''), $this->markdown);
    }

    /**
     * U2: ChatService's send with the files attached as the unit's last statement (the bundle's routes use it with
     * their own idempotency wrapper).
     *
     * @param list<string> $uuids Draft uuids (unique), in order
     * @param (Closure(): bool)|null $before First statement of the unit (an idempotency claim)
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit
     * @param string|null $cardContext The client API context (typed cards)
     * @param bool $cardApi Written through the client API
     *
     * @throws ChatAttachmentRefused `too_many_attachments`, `attachment_not_ready`, `attachment_invalid`
     * @throws InvalidArgumentException The send's own refusals (`empty`, `too_long`, …)
     *
     * @internal
     */
    public function sendWith(ChatUserInterface $author, ChatConversation $conversation, string $body, array $uuids, ?Closure $before = null, ?Closure $after = null, ?string $cardContext = null, bool $cardApi = false): ChatMessage
    {
        // Without files: the plain send (an empty text is refused).
        return $this->chat->sendWith($author, $conversation, $body, $before, $this->attaching($author, $conversation, $uuids, $after, $cardContext) ?? $after, $cardContext, $cardApi, $uuids !== []);
    }

    /**
     * 2.14.1: a thread reply with files, attached exactly as sendWith() attaches a send's (the same limit, attach policy,
     * ownership, state and conversation checks, in the same unit of work). ChatThreads::reply() runs it.
     *
     * @param ChatDraft $draft The reply (its thread root set)
     * @param list<string> $uuids Draft uuids (unique), in order
     * @param (Closure(): bool)|null $before First statement of the unit (an idempotency claim)
     * @param (Closure(list<ChatMessage>): void)|null $after Last statement of the unit
     *
     * @throws ChatAttachmentRefused `too_many_attachments`, `attachment_not_ready`, `attachment_invalid`, `attachments_not_allowed`
     * @throws InvalidArgumentException The reply's own refusals (`empty`, `too_long`, `not_threadable`, …)
     *
     * @return list<ChatMessage> The reply
     *
     * @internal
     */
    public function postWith(ChatUserInterface $author, ChatDraft $draft, array $uuids, ?Closure $before = null, ?Closure $after = null): array
    {
        $attach = $this->attaching($author, $draft->conversation, $uuids, $after, $draft->cardContext) ?? $after;

        // 2.42 (spec 027, FR-013): the draft's origin and broadcast flag go through (2.14.1 to 2.41 dropped the origin).
        return $this->chat->post($author, [new ChatDraft($draft->conversation, $draft->body, $draft->threadRoot, $draft->forwardOf, $draft->cardContext, $draft->cardApi, $uuids !== [], $draft->origin, $draft->broadcast)], $before, $attach);
    }

    /**
     * {@inheritDoc}
     */
    public function block(string $attachmentUuid): bool
    {
        $row = $this->rows->findRow($attachmentUuid);
        if ($row === null) {
            return false;
        }
        $conversation = $this->conversationOf($row);
        $blocked      = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($conversation, $row): bool {
            if ($conversation instanceof ChatConversation) {
                $this->conversations->lockActivity(ChatKitWrites::attach($this->entityManager, $conversation));
            }

            return $this->rows->block($row['id']);
        });
        if (!$blocked) {
            return false;
        }
        $this->cleanup->afterCommit([$row['id']]);
        $message = $row['message_id'] === null ? null : $this->messages->find($row['message_id']);
        $this->events?->dispatch(new ChatAttachmentBlockedEvent($row['uuid'], $row['conversation_uuid'], $message?->getUuid(), ChatAttachmentBlockedEvent::BY_HOST));
        if ($message instanceof ChatMessage) {
            $this->notifier?->messageUpdated($message);
        }

        return true;
    }

    /**
     * The row and its message when the viewer may see the file now: a clean file of a message they may read (live
     * membership, not deleted), or one of their own drafts. Anything else is "not found".
     *
     * @throws ChatNotFoundException
     *
     * @return array{0: AttachmentRow, 1: ChatMessage|null}
     */
    public function visible(ChatUserInterface $viewer, string $attachmentUuid): array
    {
        $row = $this->rows->findRow($attachmentUuid);
        if ($row === null || in_array($row['state'], ChatAttachmentState::GONE, true) || !$this->access->isReachable($viewer)) {
            throw new ChatNotFoundException('attachment', $attachmentUuid);
        }
        $conversation = $this->conversationOf($row);
        if (!$conversation instanceof ChatConversation || !$this->voter->decide(ChatVoter::VIEW, $conversation, $viewer)) {
            throw new ChatNotFoundException('attachment', $attachmentUuid);
        }
        if ($row['message_id'] === null) {
            // A draft: its uploader only (exact key), never anyone else whatever its state.
            if ($row['attached_at'] !== null || $row['uploader_id'] === null || $row['uploader_id'] !== ChatUserReferences::key($viewer)) {
                throw new ChatNotFoundException('attachment', $attachmentUuid);
            }

            return [$row, null];
        }
        $message = $this->messages->find($row['message_id']);
        if ($row['state'] !== ChatAttachmentState::Clean->value || !$message instanceof ChatMessage || $message->isDeleted()
            || $message->getConversation()->getId() !== $conversation->getId()) {
            throw new ChatNotFoundException('attachment', $attachmentUuid);
        }

        return [$row, $message];
    }

    /**
     * The `$after` of a write with files (sendWith(), postWith()): the limit and the host's attach policy are checked
     * now, the files are attached (attachAll()) as the unit's last statements, then the caller's `$after` runs. Null
     * when there is no file (the write is a plain one).
     *
     * @param list<string> $uuids Draft uuids (unique), in order
     * @param (Closure(list<ChatMessage>): void)|null $after The caller's last statement
     *
     * @throws ChatAttachmentRefused `too_many_attachments`, `attachments_not_allowed`
     *
     * @return (Closure(list<ChatMessage>): void)|null
     */
    private function attaching(ChatUserInterface $author, ChatConversation $conversation, array $uuids, ?Closure $after, ?string $cardContext): ?Closure
    {
        if (count($uuids) > $this->options->now()->maxPerMessage) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::TOO_MANY_ATTACHMENTS);
        }
        if ($uuids === []) {
            return null;
        }
        // FR-010: asked again on send (a permission withdrawn since the upload refuses the files).
        $this->assertMayAttach($author, $conversation, $cardContext);
        $authorKey = (string) ChatUserReferences::key($author);

        return function (array $messages) use ($uuids, $authorKey, $conversation, $after): void {
            $message = $messages[0] ?? null;
            if ($message instanceof ChatMessage) {
                // The message's id (the attachment rows point at it).
                $this->entityManager->flush();
                $this->attachAll($message, $conversation, $uuids, $authorKey);
            }
            if ($after instanceof Closure) {
                $after(array_values(array_filter($messages, static fn (mixed $row): bool => $row instanceof ChatMessage)));
            }
        };
    }

    /**
     * Inside the send's unit, after the message was written: locks the drafts (id order) and attaches them, or refuses
     * the whole send.
     *
     * @param list<string> $uuids
     */
    private function attachAll(ChatMessage $message, ChatConversation $conversation, array $uuids, string $authorKey): void
    {
        $locked = $this->rows->lockForSend($uuids);
        $now    = $this->clock->now();
        foreach ($uuids as $position => $uuid) {
            $row = $locked[$uuid] ?? null;
            if ($row === null || $row['uploader_id'] !== $authorKey || $row['conversation_id'] !== $conversation->getId()
                || $row['message_id'] !== null || $row['attached_at'] !== null) {
                throw new ChatAttachmentRefused(ChatAttachmentRefused::INVALID);
            }
            if (in_array($row['state'], [ChatAttachmentState::Uploaded->value, ChatAttachmentState::Scanning->value], true)) {
                throw new ChatAttachmentRefused(ChatAttachmentRefused::NOT_READY);
            }
            if ($row['state'] !== ChatAttachmentState::Clean->value || !$this->rows->attach($row['id'], (int) $message->getId(), $position, $now)) {
                throw new ChatAttachmentRefused(ChatAttachmentRefused::INVALID);
            }
        }
    }

    /**
     * FR-010: the host's attach policy, when it has one (deny unless it allows; an exception is a refusal).
     *
     * @throws ChatAttachmentRefused `attachments_not_allowed`
     */
    private function assertMayAttach(ChatUserInterface $user, ChatConversation $conversation, ?string $contextKey): void
    {
        if (!$this->policy instanceof ChatAttachmentPolicyInterface) {
            return;
        }
        try {
            $allowed = $this->policy->mayAttach(new ChatComposerScope($user->getChatPublicId(), $conversation->getUuid(), $conversation->getKind()->value, $conversation->getChannelKey(), $contextKey));
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: the attachment policy failed; the files are refused.', ['policy' => $this->policy::class, 'exception' => $exception::class]);
            $allowed = false;
        }
        if (!$allowed) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::NOT_ALLOWED);
        }
    }

    /** The conversation the person may write in (read-only: `read_only`; unknown or unreadable: not found). */
    private function writable(ChatUserInterface $user, string $uuid): ChatConversation
    {
        $conversation = $this->readable($user, $uuid);
        if (!$this->voter->decide(ChatVoter::SEND, $conversation, $user)) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::READ_ONLY);
        }

        return $conversation;
    }

    /** The conversation whose uuid is exactly `$uuid`, when the person may read it now. */
    private function readable(ChatUserInterface $user, string $uuid): ChatConversation
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$this->access->isReachable($user) || !$this->voter->decide(ChatVoter::VIEW, $conversation, $user)) {
            throw new ChatNotFoundException('conversation', $uuid);
        }

        return $conversation;
    }

    /**
     * @param AttachmentRow $row
     */
    private function conversationOf(array $row): ?ChatConversation
    {
        $conversation = $row['conversation_id'] === null ? null : $this->conversations->find($row['conversation_id']);

        return $conversation instanceof ChatConversation && $conversation->getUuid() === $row['conversation_uuid'] ? $conversation : null;
    }

    /** The answer of an earlier upload with the key, or null when the key is new. */
    private function replay(string $uploaderKey, string $key, string $hash): ?ChatAttachmentView
    {
        $row = $this->rows->findByKey($uploaderKey, $key);
        if ($row === null) {
            return null;
        }
        if ($row['request_hash'] !== $hash) {
            throw new ChatAttachmentRefused(ChatAttachmentRefused::IDEMPOTENCY_MISMATCH);
        }

        return ChatAttachmentViews::view($row, null);
    }

    /**
     * 2.12: the target a host storage stores the conversation's files under (the scope resolver's answer; empty without
     * one). With StorageKit the resolver is asked by its file context instead and `$scopes` is not wired.
     */
    private function target(ChatUserInterface $uploader, ChatConversation $conversation, ?string $contextKey): ChatStorageTarget
    {
        return $this->scopes?->targetFor(new ChatComposerScope($uploader->getChatPublicId(), $conversation->getUuid(), $conversation->getKind()->value, $conversation->getChannelKey(), $contextKey)) ?? new ChatStorageTarget();
    }

    /**
     * A stored copy whose row was not written (never throws): StorageKit expires it for its purge (no bucket call); a host
     * storage deletes it.
     */
    private function discard(ChatStoredFileRef $file): void
    {
        if ($this->storage instanceof StorageKitChatAttachmentStorage) {
            $this->storage->expire($file);

            return;
        }
        try {
            $this->storage->delete($file);
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: a stored attachment copy could not be deleted from the host storage.', ['attachment' => $file->attachmentUuid, 'exception' => $exception::class]);
        }
    }

    /**
     * Whether `$path` can name a local file: not empty, no NUL byte, no stream wrapper (`php://`, `phar://`, `data:`…).
     */
    private function isLocalPath(string $path): bool
    {
        return $path !== '' && !str_contains($path, "\0") && !str_contains($path, '://') && preg_match('/^data:/i', $path) !== 1;
    }

    private function queueScan(int $id): void
    {
        try {
            $this->bus?->dispatch(new ScanChatAttachment($id));
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: an attachment scan could not be queued; nowo:chat:attachments:sweep queues it.', ['exception' => $exception::class]);
        }
    }
}
