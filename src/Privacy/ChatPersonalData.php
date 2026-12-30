<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Channel\ChatChannelRowMap;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatUserReferenceDirectoryInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagedRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatIdempotencyKey;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;
use Nowo\ChatKitBundle\Entity\ChatMessageRevision;
use Nowo\ChatKitBundle\Entity\ChatMessageUnfurl;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatQuickReply;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Entity\ChatThreadRead;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Event\ChatGuestErasedEvent;
use Nowo\ChatKitBundle\Event\ChatLinkRemovedEvent;
use Nowo\ChatKitBundle\Event\ChatMentionsErasedEvent;
use Nowo\ChatKitBundle\Hold\ChatHeldShelf;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\ErasedChatUser;
use Nowo\ChatKitBundle\Model\ErasedChatUserReference;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatGuestAuthorRepository;
use Nowo\ChatKitBundle\Repository\ChatReactionRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatMentions;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_chunk;
use function array_column;
use function array_count_values;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function sprintf;
use function str_replace;
use function strtr;
use function usort;

use const DATE_ATOM;

/**
 * Personal data hooks for the application's export / erasure flows (GDPR). Export: the user's own messages
 * and chat settings (other people's messages are not the user's personal data). Erasure: authored messages
 * become tombstones with no author and no text (the thread keeps its shape for the others), reactions, read
 * cursors, settings, mention rows and the user's own support tickets are deleted, @mentions of the user in
 * other people's messages lose the user's name and public id, the pinned-by / deleted-by / assignee / resolved-by
 * pointers to the user are cleared, and support bot lines in other people's tickets lose the user's name. 1.19: the links
 * the user pinned are deleted in every conversation (ChatLinkRemovedEvent, `links` broadcast; their URL and title may be
 * personal, audit FZ-L1); the link index rows of the user's messages go with the text. The export lists the links the
 * user pinned.
 */
final readonly class ChatPersonalData
{
    /** What a mention of an erased user becomes by default (1.18: public). */
    public const string ERASED_MENTION = '@…';

    /** Messages loaded, rewritten and flushed at a time by {@see self::eraseMentions()} (1.18). */
    public const int ERASE_BATCH = 200;

    /**
     * An erased-mention label that could render as a mention, alone or with the text around the token (1.18): empty, a
     * bracket or parenthesis anywhere, a handle character or `-` first (audit FT-I3), an `@` followed by a handle character
     * or `[`, or an `@` last.
     */
    private const string MENTION_LIKE_LABEL = '/^$|[\[\]()]|^[a-zA-Z0-9_-]|@[a-zA-Z0-9_]|@$/';

    /** 1.30: rows loaded at a time by {@see self::export()} (the export stays complete, the entity map stays small). */
    public const int EXPORT_BATCH = 500;

    private TransactionRunnerInterface $transactions;

    /**
     * Builds the personal data hooks from the entity manager and the chat repositories.
     *
     * @param EntityManagerInterface $entityManager Runs the export queries and the bulk erasure
     * @param ChatUserSettingsRepository $settings Loads the user's chat settings for the export
     * @param ChatConversationRepository $conversations Finds the user's own support thread for the erasure
     * @param ClockInterface $clock Clock stamping the erasure tombstones
     * @param ChatNotifier|null $notifier Publishes `message_updated` for the messages whose mentions were rewritten; null publishes nothing
     * @param ChatReactionRepository|null $reactions Reactions sent with those updates; null sends none
     * @param ChatMarkdownRenderer $markdown Re-renders the HTML of the rewritten messages
     * @param EventDispatcherInterface|null $events Receives {@see ChatMentionsErasedEvent} (1.18); null dispatches none
     * @param LoggerInterface|null $logger Logs a failed `message_updated` broadcast after the commit (1.18); null logs nothing
     * @param TransactionRunnerInterface|null $transactions 1.30: runs the erasures; null uses ChatKit's default runner
     * @param ChatAttachmentCleanup|null $attachments 2.7 (spec 259): exports and erases the person's uploads; null: attachments off
     * @param ChatChannelRepository|null $channelRows 2.19 (spec 010): the ChatKit-owned channels the person created or archived
     * @param ChatChannelRuleRepository|null $channelRules 2.19 (spec 010): the person's channel rules and the rules they added
     * @param ChatChannelRowMap|null $channelRowMap 2.23.1: the request's channel rows and rules, emptied by an erasure
     * @param ChatGuestAuthorRepository|null $guests 2.25 (spec 011): imported guest authors (exportGuest() / eraseGuest())
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatUserSettingsRepository $settings,
        private ChatConversationRepository $conversations,
        private ClockInterface $clock = new Clock(),
        private ?ChatNotifier $notifier = null,
        private ?ChatReactionRepository $reactions = null,
        private ChatMarkdownRenderer $markdown = new ChatMarkdownRenderer(),
        private ?EventDispatcherInterface $events = null,
        private ?LoggerInterface $logger = null,
        private ChatUserReferences $refs = new ChatUserReferences(),
        private ?ChatDirectoryInterface $directory = null,
        ?TransactionRunnerInterface $transactions = null,
        private ?ChatAttachmentCleanup $attachments = null,
        private ?ChatChannelRepository $channelRows = null,
        private ?ChatChannelRuleRepository $channelRules = null,
        private ?ChatChannelRowMap $channelRowMap = null,
        private ?ChatGuestAuthorRepository $guests = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * Exports the user's chat settings and their own non-deleted messages, oldest first.
     *
     * 2.51: it never says what a hold keeps hidden, so that you can hand it over as it is. Ask
     * ChatHeldContentInterface::countsForAuthor() for that, for yourself.
     *
     * @param ChatUserInterface $user The user whose data is exported
     *
     * @return array{settings: array<string, mixed>, quick_replies: list<array{title: string, text: string}>, messages: list<array<string, string|null>>, pins: list<array<string, string|null>>, links: list<array<string, string|null>>, saved: list<array<string, string>>, read_marks: list<array<string, string>>, thread_reads: list<array<string, string|null>>, forwards: list<array<string, string|null>>, revisions: list<array<string, string>>, channels?: array{created: list<array{channel_uuid: string, name: string, created_at: string}>, rules: list<array{channel_uuid: string, channel: string, role: string, added_at: string}>, added: list<array{channel_uuid: string, rule_uuid: string, kind: string, added_at: string}>}} Settings, authored messages, the pins the user made and (1.19) the links the user pinned
     */
    public function export(ChatUserInterface $user): array
    {
        // 1.30 (Beacon spec 239): every list is read in pages of EXPORT_BATCH by id and the rows it loaded are released,
        // so a long-time user's export never holds all their messages as entities at once. The export stays complete.
        $messages = $this->exportPages(ChatMessage::class, 'author', $user, static fn (ChatMessage $message): array => [
            'conversation_uuid' => $message->getConversation()->getUuid(),
            'conversation_kind' => $message->getConversation()->getKind()->value,
            'kind'              => $message->getKind(),
            'text'              => $message->getBody(),
            'sent_at'           => $message->getCreatedAt()->format(DATE_ATOM),
            'edited_at'         => $message->getEditedAt()?->format(DATE_ATOM),
            'origin'            => $message->getOrigin(),
            'edited_origin'     => $message->getEditedOrigin(),
            // 2.25 (spec 011): an imported message names its source (only on those rows).
        ] + ($message->getImport() === null ? [] : ['imported' => $message->getImport()['source']])
            // 2.42 (spec 027, B4): a broadcast reply is one entry, marked (other rows keep their shape).
            + ($message->isThreadBroadcast() ? ['thread_broadcast' => 'true'] : []), static fn (ChatMessage $message): bool => !$message->getDeletedAt() instanceof DateTimeImmutable && !$message->getConversation()->isShelf() && ChatUserReferences::same($message->getAuthor(), $user));
        $settings = $this->settings->forUser($user);
        $now      = $this->clock->now();
        // 1.10: messages the user pinned (any author), oldest pin first.
        $pins = $this->exportPages(ChatMessage::class, 'pinnedBy', $user, static fn (ChatMessage $message): array => [
            'conversation_uuid' => $message->getConversation()->getUuid(),
            'message_uuid'      => $message->getUuid(),
            'pinned_at'         => $message->getPinnedAt()?->format(DATE_ATOM),
        ], static fn (ChatMessage $message): bool => $message->getPinnedAt() instanceof DateTimeImmutable && !$message->getConversation()->isShelf() && ChatUserReferences::same($message->getPinnedBy(), $user));
        // Stable sort: pins of the same moment keep their id order.
        usort($pins, static fn (array $a, array $b): int => $a['pinned_at'] <=> $b['pinned_at']);
        $quickReplies = $this->exportPages(ChatQuickReply::class, 'user', $user, static fn (ChatQuickReply $reply): array => ['title' => $reply->getTitle(), 'text' => $reply->getBody()], static fn (ChatQuickReply $reply): bool => ChatUserReferences::same($reply->getUser(), $user), false);
        // 1.19: links the user pinned to a conversation.
        $links = $this->exportPages(ChatConversationLink::class, 'createdBy', $user, static fn (ChatConversationLink $link): array => [
            'conversation_uuid' => $link->getConversation()->getUuid(),
            'url'               => $link->getUrl(),
            'title'             => $link->getTitle(),
            'created_at'        => $link->getCreatedAt()->format(DATE_ATOM),
            'updated_at'        => $link->getUpdatedAt()?->format(DATE_ATOM),
        ], static fn (ChatConversationLink $link): bool => !$link->getConversation()->isShelf() && ChatUserReferences::same($link->getCreatedBy(), $user));

        // 1.35: messages the user saved for later (the message text only while the user may still read it is not the
        // export's business: the uuid and the time are the user's own data).
        $saved = $this->exportPages(ChatSavedMessage::class, 'user', $user, static fn (ChatSavedMessage $row): array => [
            'conversation_uuid' => $row->getMessage()->getConversation()->getUuid(),
            'message_uuid'      => $row->getMessage()->getUuid(),
            'saved_at'          => $row->getSavedAt()->format(DATE_ATOM),
        ], static fn (ChatSavedMessage $row): bool => ChatUserReferences::same($row->getUser(), $user), false);
        // 1.35: when the user's read receipt reached messages (message info), per conversation.
        $participantIds = $this->exactIds(ChatParticipant::class, 'user', $user);
        $readMarks      = [];
        if ($participantIds !== []) {
            /** @var list<ChatReadMark> $marks */
            $marks = $this->entityManager->createQueryBuilder()->select('r', 'p', 'c')->from(ChatReadMark::class, 'r')
                ->innerJoin('r.participant', 'p')->innerJoin('p.conversation', 'c')
                ->where('p.id IN (:ids)')->setParameter('ids', $participantIds)->orderBy('r.id', 'ASC')
                ->getQuery()->getResult();
            foreach ($marks as $mark) {
                if ($mark->getParticipant()->getConversation()->isShelf()) {
                    continue; // 2.51 (spec 028): expired, kept by a hold.
                }
                $readMarks[] = [
                    'conversation_uuid' => $mark->getParticipant()->getConversation()->getUuid(),
                    'up_to_message_id'  => (string) $mark->getUpToMessageId(),
                    'read_at'           => $mark->getReadAt()->format(DATE_ATOM),
                ];
            }
        }

        // 1.36: the threads the user follows or read, the messages the user forwarded, the previous texts of the user's
        // own messages.
        $threadReads = $this->exportPages(ChatThreadRead::class, 'user', $user, static fn (ChatThreadRead $row): array => [
            'conversation_uuid'  => $row->getRoot()->getConversation()->getUuid(),
            'root_message_uuid'  => $row->getRoot()->getUuid(),
            'last_read_reply_id' => $row->getLastReadReplyId() === null ? null : (string) $row->getLastReadReplyId(),
            'following'          => $row->isFollowing() ? 'yes' : 'no',
            'updated_at'         => $row->getUpdatedAt()->format(DATE_ATOM),
        ], static fn (ChatThreadRead $row): bool => ChatUserReferences::same($row->getUser(), $user), false);
        $forwards = $this->exportPages(ChatMessage::class, 'author', $user, static fn (ChatMessage $message): array => [
            'conversation_uuid'        => $message->getConversation()->getUuid(),
            'message_uuid'             => $message->getUuid(),
            'source_message_uuid'      => $message->getForwardedFrom()?->getUuid(),
            'source_conversation_uuid' => $message->getForwardedFromConversation()?->getUuid(),
            'sent_at'                  => $message->getCreatedAt()->format(DATE_ATOM),
        ], static fn (ChatMessage $message): bool => $message->isForwarded() && !$message->isDeleted() && !$message->getConversation()->isShelf() && ChatUserReferences::same($message->getAuthor(), $user));
        $revisions = [];
        foreach (array_chunk($this->exactIds(ChatMessage::class, 'author', $user), self::EXPORT_BATCH) as $chunk) {
            /** @var list<ChatMessageRevision> $rows */
            $rows = $this->entityManager->createQueryBuilder()->select('v', 'm')->from(ChatMessageRevision::class, 'v')
                ->innerJoin('v.message', 'm')->where('m.id IN (:ids) AND m.deletedAt IS NULL')->setParameter('ids', $chunk)->orderBy('v.id', 'ASC')
                ->getQuery()->getResult();
            foreach ($rows as $revision) {
                if ($revision->getMessage()->getConversation()->isShelf()) {
                    continue; // 2.51 (spec 028): expired, kept by a hold.
                }
                $revisions[] = ['message_uuid' => $revision->getMessage()->getUuid(), 'text' => $revision->getBody(), 'edited_at' => $revision->getEditedAt()->format(DATE_ATOM)];
            }
        }

        return [
            'settings' => [
                'sound'                 => $settings->getSound(),
                'sound_mention'         => $settings->getSoundFor('mention'),
                'sound_buzz'            => $settings->getSoundFor('buzz'),
                'sound_support'         => $settings->getSoundFor('support'),
                'volume'                => $settings->getVolume(),
                'sound_background_only' => $settings->isSoundBackgroundOnly(),
                'push'                  => $settings->isPushEnabled(),
                'push_preview'          => $settings->isPushPreview(),
                'buzzes'                => $settings->isBuzzEnabled(),
                'buzz_open_window'      => $settings->isBuzzOpenWindow(),
                'open_on_message'       => $settings->isOpenOnMessage(),
                'send_key'              => $settings->getSendKey(),
                'email_digest'          => $settings->isEmailDigest(),
                'show_online'           => $settings->isPresenceVisible(),
                // 1.35
                'share_read_times'  => $settings->isShareReadTimes(),
                'status'            => $settings->getStatus($now),
                'status_text'       => $settings->getStatusText($now),
                'status_emoji'      => $settings->getStatusEmoji($now),
                'status_expires_at' => $settings->getStatusExpiresAt($now)?->format(DATE_ATOM),
                // 1.11
                'auto_reply' => $settings->autoReplyView(),
                // 2.26: the folded sidebar sections and the Recent / Unread choice (`state_storage: person`).
                'sidebar_state' => $settings->getSidebarState(),
            ],
            'quick_replies' => $quickReplies,
            'messages'      => $messages,
            'pins'          => $pins,
            'links'         => $links,
            // 1.35
            'saved'      => $saved,
            'read_marks' => $readMarks,
            // 1.36
            'thread_reads' => $threadReads,
            'forwards'     => $forwards,
            'revisions'    => $revisions,
        ] + ($this->attachments instanceof ChatAttachmentCleanup ? [
            // 2.7 (spec 259): the person's uploads (the bytes come from StorageKit's export, joined by `storage_uuid`).
            'attachments' => $this->attachments->export($user),
        ] : []) + ($this->channelRules instanceof ChatChannelRuleRepository && $this->channelRows instanceof ChatChannelRepository ? [
            // 2.19 (spec 010): the channels the person created, their rules (channel, role, added at) and the rules they added.
            'channels' => $this->exportChannels($user, $this->channelRows, $this->channelRules),
        ] : []);
    }

    /**
     * 2.19 (spec 010): the person's ChatKit-owned channel data.
     *
     * @return array{created: list<array{channel_uuid: string, name: string, created_at: string}>, rules: list<array{channel_uuid: string, channel: string, role: string, added_at: string}>, added: list<array{channel_uuid: string, rule_uuid: string, kind: string, added_at: string}>}
     */
    private function exportChannels(ChatUserInterface $user, ChatChannelRepository $channels, ChatChannelRuleRepository $rules): array
    {
        $created = [];
        foreach ($channels->findCreatedBy($user) as $channel) {
            if ($channel->getCreatedByReference() === ChatUserReferences::reference($user)) {
                $created[] = ['channel_uuid' => $channel->getUuid(), 'name' => $channel->getName(), 'created_at' => $channel->getCreatedAt()->format(DATE_ATOM)];
            }
        }
        $own = [];
        foreach ($rules->findForUser($user) as $rule) {
            if ($rule->getUserReference() === ChatUserReferences::reference($user)) {
                $own[] = ['channel_uuid' => $rule->getChannel()->getUuid(), 'channel' => $rule->getChannel()->getName(), 'role' => $rule->getRole()->value, 'added_at' => $rule->getCreatedAt()->format(DATE_ATOM)];
            }
        }
        $added = [];
        foreach ($rules->findAddedBy($user) as $rule) {
            if ($rule->getAddedByReference() === ChatUserReferences::reference($user)) {
                $added[] = ['channel_uuid' => $rule->getChannel()->getUuid(), 'rule_uuid' => $rule->getUuid(), 'kind' => $rule->getKind()->value, 'added_at' => $rule->getCreatedAt()->format(DATE_ATOM)];
            }
        }

        return ['created' => $created, 'rules' => $own, 'added' => $added];
    }

    /**
     * 1.30: one export list read in pages of {@see self::EXPORT_BATCH} by id (the user field of `$entity` selects the
     * rows, `$keep` keeps exactly this user's, `$row` turns each into its export entry). The rows a page loaded are
     * released from the entity manager after it; instances the caller already held stay managed.
     *
     * @template E of object
     * @template R of array<string, string|null>
     *
     * @param class-string<E> $entity The bundle entity
     * @param callable(E): R $row Export entry of one row
     * @param callable(E): bool $keep Whether the row is exactly this user's
     * @param bool $withConversation Whether each row's conversation is loaded with it
     *
     * @return list<R> The entries, by id
     */
    private function exportPages(string $entity, string $field, ChatUserInterface $user, callable $row, callable $keep, bool $withConversation = true): array
    {
        $entries    = [];
        $after      = 0;
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $metadata   = $this->entityManager->getClassMetadata($entity);
        do {
            $ids = array_values(array_map(intval(...), $this->entityManager->createQueryBuilder()->select('x.id')->from($entity, 'x')
                ->where($this->refs->field('x', $field) . ' = :user AND x.id > :after')
                ->setParameter('user', $this->refs->value($user))->setParameter('after', $after)
                ->orderBy('x.id', 'ASC')->setMaxResults(self::EXPORT_BATCH)
                ->getQuery()->getSingleColumnResult()));
            if ($ids === []) {
                break;
            }
            $held  = array_filter($ids, static fn (int $id): bool => $unitOfWork->tryGetById($id, $entity) !== false);
            $query = $this->entityManager->createQueryBuilder()->select('x')->from($entity, 'x')
                ->where('x.id IN (:ids)')->setParameter('ids', $ids)->orderBy('x.id', 'ASC');
            if ($withConversation) {
                // The conversation with its row (as before 1.30): one query, no lazy proxy per row.
                $query->addSelect('c')->innerJoin('x.conversation', 'c');
            }
            /** @var list<E> $rows */
            $rows = $query->getQuery()->getResult();
            foreach ($rows as $loaded) {
                if ($keep($loaded)) {
                    $entries[] = $row($loaded);
                }
                if (!in_array((int) $metadata->getIdentifierValues($loaded)['id'], $held, true)) {
                    $this->entityManager->detach($loaded);
                }
            }
            $after = $ids[array_key_last($ids)];
        } while (count($ids) === self::EXPORT_BATCH);

        return $entries;
    }

    /**
     * 2.25 (spec 011): a guest author's data: name, source, source id and the messages they wrote (text, time, channel).
     * Null for an unknown uuid. The messages are read in pages of EXPORT_BATCH.
     *
     * @return array{display_name: string, source: string, external_id: string, erased: bool, messages: list<array{conversation_uuid: string, channel: string|null, text: string, sent_at: string, edited_at: string|null}>}|null
     */
    public function exportGuest(string $guestUuid): ?array
    {
        $guest = $this->guests?->findOneByUuid($guestUuid);
        if (!$guest instanceof ChatGuestAuthor) {
            return null;
        }
        $messages = [];
        $after    = 0;
        do {
            /** @var list<ChatMessage> $page */
            $page = $this->entityManager->createQueryBuilder()->select('m', 'c')->from(ChatMessage::class, 'm')->innerJoin('m.conversation', 'c')
                ->where('m.guestAuthor = :g AND m.id > :after AND m.deletedAt IS NULL')->setParameter('g', $guest)->setParameter('after', $after)
                ->orderBy('m.id', 'ASC')->setMaxResults(self::EXPORT_BATCH)->getQuery()->getResult();
            $channels = $this->channelNames($page);
            foreach ($page as $message) {
                $after = (int) $message->getId();
                if ($message->getConversation()->isShelf()) {
                    $this->entityManager->detach($message);

                    continue; // 2.51 (spec 028): expired, kept by a hold.
                }
                $messages[] = [
                    'conversation_uuid' => $message->getConversation()->getUuid(),
                    'channel'           => $channels[(int) $message->getConversation()->getId()] ?? null,
                    'text'              => $message->getBody(),
                    'sent_at'           => $message->getCreatedAt()->format(DATE_ATOM),
                    'edited_at'         => $message->getEditedAt()?->format(DATE_ATOM),
                ];
                $this->entityManager->detach($message);
            }
        } while (count($page) === self::EXPORT_BATCH);

        return [
            'display_name' => $guest->getDisplayName(),
            'source'       => $guest->getSource(),
            'external_id'  => $guest->isErased() ? '' : $guest->getExternalId(),
            'erased'       => $guest->isErased(),
            'messages'     => $messages,
        ];
    }

    /**
     * 2.25 (spec 011): erases a guest author: their messages become text-less tombstones (shown as "Deleted user"),
     * their link, card and revision rows go, the name is emptied and the source id replaced (the mapping to the source
     * person is gone). The row stays, so threads and counts keep their shape. One unit of work;
     * {@see ChatGuestErasedEvent} after it. False for an unknown uuid; erasing twice changes nothing more.
     */
    public function eraseGuest(string $guestUuid): bool
    {
        $guest = $this->guests?->findOneByUuid($guestUuid);
        if (!$guest instanceof ChatGuestAuthor) {
            return false;
        }
        $qb  = $this->entityManager->createQueryBuilder(...);
        $all = array_values(array_map(intval(...), $qb()->select('m.id')->from(ChatMessage::class, 'm')->where('m.guestAuthor = :g')->setParameter('g', $guest)->getQuery()->getSingleColumnResult()));
        $ids = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($qb, $guest, $all): array {
            $guest = ChatKitWrites::attach($this->entityManager, $guest);
            // Audit ZMP-L5: the import chunk locks the same row, so its messages are all in the list below (or the
            // chunk, once this commits, sees the guest erased and writes nothing for it).
            $this->guests?->lockRows([$guest]);
            $this->entityManager->getRepository(ChatMessage::class)->lockIds($all);
            if ($guest->isErased()) {
                return [];
            }
            $now = $this->clock->now();
            /** @var list<int> $ids */
            $ids = array_map(intval(...), $qb()->select('m.id')->from(ChatMessage::class, 'm')->where('m.guestAuthor = :g AND m.deletedAt IS NULL')
                ->setParameter('g', $guest)->getQuery()->getSingleColumnResult());
            if ($ids !== []) {
                $qb()->update(ChatMessage::class, 'm')
                    ->set('m.body', ':empty')->set('m.bodyHtml', ':empty')->set('m.searchText', ':empty')->set('m.deletedAt', ':now')
                    ->where('m.id IN (:ids)')
                    ->setParameter('empty', '')->setParameter('now', $now)->setParameter('ids', $ids)
                    ->getQuery()->execute();
                foreach ([ChatMessageLink::class, ChatMessageUnfurl::class, ChatMessageRevision::class] as $class) {
                    $qb()->delete($class, 'x')->where('IDENTITY(x.message) IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
                }
            }
            // 2.51 (spec 028): and what a hold kept of any of their messages, the ones deleted before included.
            $this->eraseHeld(array_values(array_map(intval(...), $qb()->select('m.id')->from(ChatMessage::class, 'm')->where('m.guestAuthor = :g')
                ->setParameter('g', $guest)->getQuery()->getSingleColumnResult())), '', $now);
            $guest->erase($now);

            return $ids;
        });
        ChatKitManagedRows::forgetGone($this->entityManager, [ChatMessageLink::class, ChatMessageUnfurl::class, ChatMessageRevision::class, ChatMessageHeld::class]);
        ChatKitManagedRows::refreshManaged($this->entityManager, ChatMessage::class);
        $this->events?->dispatch(new ChatGuestErasedEvent($guestUuid, $this->visible($ids)));

        return true;
    }

    /**
     * 2.51 (spec 028), inside an erasure's unit of work: the texts and the files a hold kept of these messages, but for
     * what somebody else wrote or uploaded (a history restore may have put it there).
     *
     * @param list<int> $messageIds
     * @param string $key The erased person's user reference; '' for a guest
     */
    private function eraseHeld(array $messageIds, string $key, DateTimeImmutable $now): void
    {
        $kept = $this->entityManager->getRepository(ChatMessageHeld::class);
        foreach (array_chunk($messageIds, self::EXPORT_BATCH) as $ids) {
            $own                                   = static fn (array $rows): array => array_column(array_filter($rows, static fn (array $row): bool => $row['author'] === '' || $row['author'] === $key), 'id');
            ['texts' => $texts, 'files' => $files] = $kept->rowsIn($ids);
            $kept->deleteRows($own($texts));
            $this->attachments?->releaseFiles($own($files), $now);
        }
    }

    /**
     * The channel names of a page of messages, by conversation id (one query).
     *
     * @param list<ChatMessage> $messages
     *
     * @return array<int, string>
     */
    private function channelNames(array $messages): array
    {
        $ids = [];
        foreach ($messages as $message) {
            $ids[(int) $message->getConversation()->getId()] = true;
        }
        if ($ids === [] || !$this->channelRows instanceof ChatChannelRepository) {
            return [];
        }
        $names = [];
        foreach ($this->entityManager->createQueryBuilder()->select('IDENTITY(ch.conversation) AS c', 'ch.name')->from(ChatChannel::class, 'ch')
            ->where('ch.conversation IN (:ids)')->setParameter('ids', array_keys($ids))->getQuery()->getArrayResult() as $row) {
            $names[(int) $row['c']] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * Erases the user's chat data: authored messages become author-less, text-less tombstones; reactions,
     * read cursors, settings and the user's own support tickets (with their messages) are deleted. The user's
     * mention rows go too, and every @mention of the user in other people's messages becomes a plain `@…`
     * (no name, no public id; {@see self::eraseMentions()}), so nothing links the erased account to those messages;
     * their HTML is rendered again and open clients get `message_updated`. The pinned-by, deleted-by, assignee and
     * resolved-by pointers to the user become null (an assigned ticket goes back to the queue), and a support bot line in
     * another user's ticket that names the user (`assigned`, `unassigned`, `status_*`, `topic_changed`, `continued`)
     * shows `…` instead. Call it before the host anonymizes the account: the bot lines are matched on the current
     * display name. 1.18: everything runs in one transaction (a failure rolls the whole erasure back) and
     * {@see ChatMentionsErasedEvent} is dispatched after it when a mention was rewritten or skipped. Bulk DQL updates
     * fire no Doctrine events: a host search index must re-index the rewritten messages (the event lists them).
     *
     * @param ChatUserInterface $user The user whose data is erased
     *
     * @return ChatMentionErasure What the mention part rewrote and skipped (1.18)
     */
    public function erase(ChatUserInterface $user): ChatMentionErasure
    {
        $qb = $this->entityManager->createQueryBuilder(...);

        // 1.30 (Beacon spec 239): one unit of work through the transaction runner (a failure rolls the whole erasure back
        // and leaves no transaction open).
        [$places, $messages]      = $this->rowsOf($user);
        [$erasure, $removedLinks] = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($qb, $user, $places, $messages): array {
            // 2.51: one lock order with a purge, a delete and an edit: the conversations, then the messages, each by id.
            $this->conversations->lockIds($places);
            $this->entityManager->getRepository(ChatMessage::class)->lockIds($messages);
            $erasure = $this->scrubMentions($user, self::ERASED_MENTION);
            // 2.7 (spec 259): every file the person uploaded is deleted (sent or not) and forgets them.
            $this->attachments?->forUploader($user, $this->clock->now());
            $this->keepModeratedState($user);
            foreach ([[ChatMessage::class, 'pinnedBy'], [ChatMessage::class, 'deletedBy'], [ChatConversation::class, 'assignee'], [ChatConversation::class, 'resolvedBy']] as [$entity, $field]) {
                $this->byUser($qb()->update($entity, 'x')->set($this->refs->field('x', $field), ':none')->setParameter('none', null), 'x', $entity, $field, $user)
                    ->getQuery()->execute();
            }
            $this->eraseBotNames($user);
            // 1.19 (audit FZ-L1): the links the user pinned go, in every conversation (their URL and title may be personal).
            $removedLinks = $this->removePinnedLinks($user);

            // 2.19 (spec 010): the channel lines the person caused stay, without them ("Deleted user renamed the channel");
            // their channel rules go (whatever the last-admin rule says) and they are forgotten as creator, archiver and adder.
            $lines = $this->exactIds(ChatMessage::class, 'author', $user);
            if ($lines !== []) {
                $qb()->update(ChatMessage::class, 'm')->set($this->refs->field('m', 'author'), ':none')
                    ->where('m.id IN (:ids) AND m.kind = :system')
                    ->setParameter('none', null)->setParameter('system', ChatMessage::KIND_SYSTEM)->setParameter('ids', $lines)
                    ->getQuery()->execute();
            }
            $this->channelRules?->forget($user);
            $this->channelRows?->forget($user);
            $this->channelRowMap?->reset();
            // The messages the user wrote become tombstones, then their mention, link, card and revision rows go.
            $authored = $this->exactIds(ChatMessage::class, 'author', $user);
            if ($authored !== []) {
                // 2.13 (audit ZEU-v-I1): the messages become tombstones FIRST, so their rows are locked before the unfurl
                // rows go: an unfurl worker that inserts a card meanwhile re-reads the message `FOR SHARE` on
                // PostgreSQL, waits for this commit and then sees the tombstone (ChatMessageUnfurlRepository::messageIsLive()).
                $qb()->update(ChatMessage::class, 'm')
                    ->set('m.body', ':empty')->set('m.bodyHtml', ':empty')->set('m.searchText', ':empty')
                    ->set($this->refs->field('m', 'author'), ':none')->set('m.deletedAt', ':now')
                    ->where('m.id IN (:ids)')
                    ->setParameter('empty', '')->setParameter('none', null)->setParameter('now', $this->clock->now())
                    ->setParameter('ids', $authored)
                    ->getQuery()->execute();
                $qb()->delete(ChatMessageMention::class, 'n')->where('IDENTITY(n.message) IN (:ids)')
                    ->setParameter('ids', $authored)->getQuery()->execute();
                // 1.19: their links leave the Links panel (the messages become tombstones).
                $qb()->delete(ChatMessageLink::class, 'k')->where('IDENTITY(k.message) IN (:ids)')
                    ->setParameter('ids', $authored)->getQuery()->execute();
                // 2.12: and their link cards (the URL is the user's text).
                $qb()->delete(ChatMessageUnfurl::class, 'u')->where('IDENTITY(u.message) IN (:ids)')
                    ->setParameter('ids', $authored)->getQuery()->execute();
                // 1.36: their previous texts go, and forwards of them show the neutral "Forwarded".
                $qb()->delete(ChatMessageRevision::class, 'v')->where('IDENTITY(v.message) IN (:ids)')
                    ->setParameter('ids', $authored)->getQuery()->execute();
                $qb()->update(ChatMessage::class, 'f')->set('f.forwardedFrom', ':none')->set('f.forwardedFromConversation', ':none')
                    ->where('IDENTITY(f.forwardedFrom) IN (:ids)')->setParameter('none', null)
                    ->setParameter('ids', $authored)->getQuery()->execute();
            }
            // 2.51 (spec 028): what a hold kept of their messages goes too (the host decides before it calls), the texts of
            // messages whose author column was emptied before included.
            $this->eraseHeld($authored, (string) ChatUserReferences::key($user), $this->clock->now());
            $this->entityManager->getRepository(ChatMessageHeld::class)->deleteOfAuthor((string) ChatUserReferences::key($user));
            // 1.35: the user's read times go before their participant rows (no cascade is relied on).
            $participantIds = $this->exactIds(ChatParticipant::class, 'user', $user);
            if ($participantIds !== []) {
                $qb()->delete(ChatReadMark::class, 'rm')->where('IDENTITY(rm.participant) IN (:ids)')->setParameter('ids', $participantIds)->getQuery()->execute();
            }
            foreach ([[ChatReaction::class, 'r'], [ChatSavedMessage::class, 'sv'], [ChatThreadRead::class, 'tr'], [ChatIdempotencyKey::class, 'ik'], [ChatParticipant::class, 'p'], [ChatUserSettings::class, 's'], [ChatQuickReply::class, 'q']] as [$entity, $alias]) {
                $this->byUser($qb()->delete($entity, $alias), $alias, $entity, 'user', $user)->getQuery()->execute();
            }

            // Every support ticket of the user (and the intake draft), with its messages (1.27: exactly this user's).
            $tickets = array_filter($this->conversations->findBy($this->refs->criteria('supportOwner', $user)), static fn (ChatConversation $support): bool => ChatUserReferences::same($support->getSupportOwner(), $user));
            // 2.51 (spec 028): what a hold kept of them goes too.
            $hidden = $this->conversations->shelvesOf(array_values(array_map(static fn (ChatConversation $support): string => $support->getUuid(), $tickets)));
            foreach ([...($hidden === [] ? [] : $this->conversations->findBy(['id' => array_values($hidden)])), ...$tickets] as $support) {
                // 2.7: the ticket's files (other people's too) go with it.
                $this->attachments?->forConversation((int) $support->getId(), $this->clock->now());
                $messageIds = $qb()->select('m.id')->from(ChatMessage::class, 'm')->where('m.conversation = :c')->setParameter('c', $support)->getQuery()->getSingleColumnResult();
                if ($messageIds !== []) {
                    $qb()->delete(ChatReaction::class, 'r')->where('IDENTITY(r.message) IN (:ids)')->setParameter('ids', $messageIds)->getQuery()->execute();
                    $qb()->delete(ChatMessageLink::class, 'k')->where('IDENTITY(k.message) IN (:ids)')->setParameter('ids', $messageIds)->getQuery()->execute();
                    $qb()->delete(ChatMessageUnfurl::class, 'u')->where('IDENTITY(u.message) IN (:ids)')->setParameter('ids', $messageIds)->getQuery()->execute();
                    // 1.35: other people's saved rows of the ticket's messages.
                    $qb()->delete(ChatSavedMessage::class, 'sv')->where('IDENTITY(sv.message) IN (:ids)')->setParameter('ids', $messageIds)->getQuery()->execute();
                    // 1.36: their previous texts and thread rows; forwards of them elsewhere show the neutral "Forwarded".
                    $qb()->delete(ChatMessageRevision::class, 'v')->where('IDENTITY(v.message) IN (:ids)')->setParameter('ids', $messageIds)->getQuery()->execute();
                    $this->entityManager->getRepository(ChatMessageHeld::class)->deleteFor(array_values(array_map(intval(...), $messageIds)));
                    $qb()->delete(ChatThreadRead::class, 'tr')->where('IDENTITY(tr.root) IN (:ids)')->setParameter('ids', $messageIds)->getQuery()->execute();
                    $qb()->update(ChatMessage::class, 'f')->set('f.forwardedFrom', ':none')->set('f.forwardedFromConversation', ':none')
                        ->where('IDENTITY(f.forwardedFrom) IN (:ids)')->setParameter('none', null)->setParameter('ids', $messageIds)->getQuery()->execute();
                    // Thread replies before their roots (the self-reference).
                    $qb()->delete(ChatMessage::class, 'm')->where('m.conversation = :c AND m.threadRoot IS NOT NULL')->setParameter('c', $support)->getQuery()->execute();
                }
                $ticketParticipants = $qb()->select('p.id')->from(ChatParticipant::class, 'p')->where('p.conversation = :c')->setParameter('c', $support)->getQuery()->getSingleColumnResult();
                if ($ticketParticipants !== []) {
                    $qb()->delete(ChatReadMark::class, 'rm')->where('IDENTITY(rm.participant) IN (:ids)')->setParameter('ids', $ticketParticipants)->getQuery()->execute();
                }
                $qb()->delete(ChatConversationLink::class, 'l')->where('l.conversation = :c')->setParameter('c', $support)->getQuery()->execute();
                $qb()->delete(ChatMessage::class, 'm')->where('m.conversation = :c')->setParameter('c', $support)->getQuery()->execute();
                $qb()->delete(ChatParticipant::class, 'p')->where('p.conversation = :c')->setParameter('c', $support)->getQuery()->execute();
                $qb()->delete(ChatConversation::class, 'c')->where('c.id = :id')->setParameter('id', $support->getId())->getQuery()->execute();
            }

            return [$erasure, $removedLinks];
        });
        // 2.0: the bulk statements bypassed ChatKit's manager: no deleted row stays managed, no updated one stale.
        ChatKitManagedRows::forgetGone($this->entityManager, ChatKitManagedRows::ALL);
        foreach ([ChatMessage::class, ChatConversation::class, ChatMessageRevision::class, ChatMessageHeld::class] as $class) {
            ChatKitManagedRows::refreshManaged($this->entityManager, $class);
        }

        // 2.7: the objects of the deleted files go after the commit (the sweep catches up when this fails).
        $this->attachments?->afterCommit();
        // Audit FT-L2: the event first (host re-index, skipped report), then the best-effort broadcast.
        $this->dispatchErased($erasure);
        $this->publishRewritten($erasure->messageIds);
        $this->dispatchLinksRemoved($removedLinks);

        return $erasure;
    }

    /**
     * 2.51: the rows an erasure changes, read before its unit of work so that the unit's first statements are their locks:
     * the conversations (the person's tickets, those assigned to or resolved by them) and the messages (written, pinned
     * or deleted by them, or that mention them).
     *
     * @return array{list<int>, list<int>}
     */
    private function rowsOf(ChatUserInterface $user): array
    {
        $places = [];
        foreach (['supportOwner', 'assignee', 'resolvedBy'] as $field) {
            $places = [...$places, ...$this->exactIds(ChatConversation::class, $field, $user)];
        }
        $messages = $this->entityManager->createQueryBuilder()->select('IDENTITY(n.message)')->from(ChatMessageMention::class, 'n')
            ->where($this->refs->field('n', 'user') . ' = :user')->setParameter('user', $this->refs->value($user))->getQuery()->getSingleColumnResult();
        foreach (['author', 'pinnedBy', 'deletedBy'] as $field) {
            $messages = [...$messages, ...$this->exactIds(ChatMessage::class, $field, $user)];
        }

        if ($places !== []) {
            // 2.51 (spec 028): with the hidden conversations of the tickets.
            $uuids  = $this->entityManager->createQueryBuilder()->select('c.uuid')->from(ChatConversation::class, 'c')->where('c.id IN (:ids)')->setParameter('ids', $places)->getQuery()->getSingleColumnResult();
            $places = [...$places, ...array_values($this->conversations->shelvesOf(array_values(array_map(strval(...), $uuids))))];
        }

        return [$places, array_values(array_map(intval(...), $messages))];
    }

    /**
     * 1.27 (REQ-SEC-006 item 2): ids of the rows of `$entity` whose user field holds exactly this user. In `id` mode the
     * rows are selected by the stored reference and only those whose reference is equal byte for byte are kept (a
     * legacy folding collation may also return a look-alike's rows); the bulk writes then go by primary key. In
     * `relation` mode the foreign key is exact.
     *
     * @param class-string $entity The bundle entity
     *
     * @return list<int> The row ids
     */
    private function exactIds(string $entity, string $field, ChatUserInterface $user): array
    {
        $qb = $this->entityManager->createQueryBuilder()->from($entity, 'x')->where($this->refs->field('x', $field) . ' = :user')
            ->setParameter('user', $this->refs->value($user));
        if (!$this->refs->isIdMode()) {
            return array_values(array_map(intval(...), $qb->select('x.id')->getQuery()->getSingleColumnResult()));
        }
        $key = ChatUserReferences::key($user);
        $ids = [];
        foreach ($qb->select('x.id AS id', 'x.' . $field . 'Ref AS ref')->getQuery()->getArrayResult() as $row) {
            if ($key !== null && $row['ref'] === $key) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Restricts a bulk DQL write to the rows of exactly this user: the user field in `relation` mode, the exact row ids
     * ({@see self::exactIds()}) in `id` mode.
     *
     * @param class-string $entity The bundle entity
     */
    private function byUser(QueryBuilder $qb, string $alias, string $entity, string $field, ChatUserInterface $user): QueryBuilder
    {
        if (!$this->refs->isIdMode()) {
            return $qb->where($this->refs->field($alias, $field) . ' = :user')->setParameter('user', $user);
        }
        $ids = $this->exactIds($entity, $field, $user);

        return $ids === [] ? $qb->where('1 = 0') : $qb->where($alias . '.id IN (:exact)')->setParameter('exact', $ids);
    }

    /**
     * Deletes the links the user pinned (inside the erasure's transaction) and returns what the events need: the links
     * of conversations that survive the erasure (not the user's own support tickets, deleted with all their links).
     *
     * @return list<ChatLinkRemovedEvent>
     */
    private function removePinnedLinks(ChatUserInterface $user): array
    {
        /** @var list<ChatConversationLink> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('l', 'c')->from(ChatConversationLink::class, 'l')->innerJoin('l.conversation', 'c')
            ->where($this->refs->field('l', 'createdBy') . ' = :user')
            ->setParameter('user', $this->refs->value($user))
            ->orderBy('l.id', 'ASC')
            ->getQuery()->getResult();
        // REQ-SEC-006 item 2: only the links of exactly this user (a folding collation may return a look-alike's).
        $links  = array_values(array_filter($links, static fn (ChatConversationLink $link): bool => ChatUserReferences::same($link->getCreatedBy(), $user)));
        $events = [];
        foreach ($links as $link) {
            $conversation = $link->getConversation();
            if (!$conversation->isShelf() && !ChatUserReferences::same($conversation->getSupportOwner(), $user)) {
                $events[] = new ChatLinkRemovedEvent($conversation, $link->getUuid(), $link->getUrl(), $link->getTitle(), $user);
            }
        }
        if ($links !== []) {
            $this->entityManager->createQueryBuilder()->delete(ChatConversationLink::class, 'l')->where('l.id IN (:ids)')
                ->setParameter('ids', array_map(static fn (ChatConversationLink $link): int => (int) $link->getId(), $links))->getQuery()->execute();
        }
        foreach ($links as $link) {
            $this->entityManager->detach($link);
        }

        return $events;
    }

    /**
     * After the commit: ChatLinkRemovedEvent for each removed pinned link (`by` is the erased user), then one `links`
     * broadcast per conversation.
     *
     * @param list<ChatLinkRemovedEvent> $events
     */
    private function dispatchLinksRemoved(array $events): void
    {
        $conversations = [];
        foreach ($events as $event) {
            $this->events?->dispatch($event);
            $conversations[$event->conversation->getUuid()] = $event->conversation;
        }
        foreach ($conversations as $conversation) {
            $this->notifier?->linksChanged($conversation);
        }
    }

    /**
     * 1.24 (`doctrine.user_reference: id`): erases an account the directory no longer knows, from what the host kept of
     * it — its user id, its chat public id (mention tokens in other people's messages) and its display name (bot and
     * system lines). Same as erase() with an ErasedChatUser; without the public id the mention tokens stay, without the
     * name the lines keep it. Prefer calling erase() before the account is deleted.
     *
     * Server side only (an account-cleanup job, a console command), for accounts your user store no longer has; never
     * wire it to request input. It refuses (audit KC-L5) an id the directory still knows — a living account is erased
     * with erase() and its user — and (KC-L6) the default `relation` mode, where erase() takes the user entity.
     *
     * @param int|string $userId The account's user id, or (1.27) its string reference (the stored reference)
     * @param string $publicId The account's former chat public id
     * @param string $displayName The account's former display name; '' skips the lines
     *
     * @throws LogicException In `relation` mode, without a directory, or when the directory still returns the user
     *
     * @return ChatMentionErasure What the mention part rewrote and skipped
     */
    public function eraseFormerAccount(int|string $userId, string $publicId, string $displayName = ''): ChatMentionErasure
    {
        if (!$this->refs->isIdMode()) {
            throw new LogicException('eraseFormerAccount() works with doctrine.user_reference: id only; in relation mode call erase() with the user entity (before deleting it).');
        }
        if (!$this->directory instanceof ChatDirectoryInterface) {
            throw new LogicException('eraseFormerAccount() needs the ChatDirectoryInterface to check that the account is gone.');
        }
        // 1.27: a string reference (ChatUserReferenceInterface) too, refused when it breaks the format rule.
        $account = is_int($userId) ? new ErasedChatUser($userId, $publicId, $displayName) : new ErasedChatUserReference($userId, $publicId, $displayName);
        $key     = (string) ChatUserReferences::key($account);
        $found   = match (true) {
            $this->directory instanceof ChatUserReferenceDirectoryInterface => $this->directory->findByReferences([$key]),
            is_int($userId)                                                 => $this->directory->findByIds([$userId]),
            default                                                         => [],
        };
        foreach ($found as $user) {
            if (ChatUserReferences::key($user) === $key) {
                throw new LogicException(sprintf('User %s still exists: eraseFormerAccount() is for accounts that are gone; call erase() with the user.', $key));
            }
        }

        return $this->erase($account);
    }

    /**
     * Privacy erasure of a user's mentions (1.15.2, public since 1.18, DATA-CHAT-MENTION-ERASE; same design as WikiBundle
     * 1.17 `WikiCommentService::eraseMentions()`): every `@[Name](publicId)` token of the user in a message that is not
     * deleted becomes `$label` in the body, the HTML is rendered again from the cleaned body (a token inside code is
     * literal text in the HTML and is scrubbed too), the message is not marked as edited, and the user's mention rows are
     * deleted (except those of skipped messages, so a second run finds them again). Open clients get `message_updated`
     * for the rewritten messages, and {@see ChatMentionsErasedEvent} is dispatched when a message was rewritten or skipped.
     * {@see self::erase()} runs it with the default label; call it alone to scrub the mentions of an account that was
     * erased before 1.15.2, or from a host eraser that keeps the rest of the chat data.
     *
     * The candidates (messages with a mention row of the user, or whose body contains `](publicId)`) are walked in
     * batches of {@see self::ERASE_BATCH} paged by id, each flushed and then released from the entity manager, all inside
     * one transaction: a failure rolls the whole erasure back, and a run that succeeded leaves nothing to do for a second
     * one. A flush writes every pending change of the entity manager (host changes included); only the messages the
     * lookup loaded itself are released (detached), the instances the caller already held stay managed.
     *
     * A message is skipped (left untouched, reported in {@see ChatMentionErasure::$skippedMessageIds} and in the event)
     * only when its text cannot be scanned (invalid UTF-8 or another regex failure: nothing is ever written from a failed
     * scan). A mention the rewrite would form (text built around the token, `@[x @[Ana](id)](other)`) becomes plain
     * `@name` text instead (audit FT-L1), so the erased public id always goes. The event is dispatched before the
     * `message_updated` broadcast, which runs in chunks and only logs a failure (audit FT-L2).
     *
     * @param ChatUserInterface $user The user whose mentions are erased
     * @param string $label What each mention becomes; it must not be able to render as a mention, alone or with the text
     *                      around it: not empty, valid UTF-8, no `[`, `]`, `(` or `)`, no `@` followed by a handle
     *                      character, no handle character first and no `@` last
     *
     * @throws InvalidArgumentException when the label could render as a mention
     *
     * @return ChatMentionErasure What was rewritten (countable) and what was skipped
     */
    public function eraseMentions(ChatUserInterface $user, string $label = self::ERASED_MENTION): ChatMentionErasure
    {
        $this->assertLabel($label);
        // 1.30: one unit of work through the transaction runner.
        $erasure = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, fn (): ChatMentionErasure => $this->scrubMentions($user, $label));
        // 2.0: the mention rows and previous texts the bulk statements deleted or rewrote.
        ChatKitManagedRows::forgetGone($this->entityManager, [ChatMessageMention::class, ChatMessageRevision::class, ChatMessageHeld::class]);
        ChatKitManagedRows::refreshManaged($this->entityManager, ChatMessageRevision::class);
        ChatKitManagedRows::refreshManaged($this->entityManager, ChatMessageHeld::class);
        $this->dispatchErased($erasure);
        $this->publishRewritten($erasure->messageIds);

        return $erasure;
    }

    /**
     * Refuses an erased-mention label that could render as a mention, alone or joined with the text around the token.
     *
     * @param string $label The label
     *
     * @throws InvalidArgumentException when it could
     */
    private function assertLabel(string $label): void
    {
        if (preg_match('//u', $label) !== 1) {
            throw new InvalidArgumentException('The erased-mention label is not valid UTF-8.');
        }
        if (preg_match(self::MENTION_LIKE_LABEL, $label) === 1) {
            throw new InvalidArgumentException(sprintf('The erased-mention label "%s" could render as a mention: use a label such as "%s" or "«deleted user»".', $label, self::ERASED_MENTION));
        }
    }

    /**
     * The batch walk of {@see self::eraseMentions()} (inside the caller's transaction): rewrites the candidates, deletes
     * the user's mention rows (but those of skipped messages).
     *
     * @param ChatUserInterface $user The user whose mentions are erased
     * @param string $label The checked label
     *
     * @return ChatMentionErasure What was rewritten and skipped
     */
    private function scrubMentions(ChatUserInterface $user, string $label): ChatMentionErasure
    {
        $publicId = $user->getChatPublicId();
        $token    = '~@\[[^\[\]\n]{1,80}\]\(' . preg_quote($publicId, '~') . '\)~u';
        $replace  = str_replace(['\\', '$'], ['\\\\', '\\$'], $label);
        /** @var array<int, bool> $rows id => rewritten (true) or skipped (false) */
        $rows  = [];
        $after = null;
        do {
            [$ids, $messages, $loaded] = $this->mentionBatch($user, $publicId, $after);
            $changed                   = false;
            foreach ($messages as $message) {
                $body = $message->getBody();
                // A regex failure (invalid UTF-8) is null: never write "" over someone's message.
                $scrubbed = preg_replace($token, $replace, $body);
                // Audit FT-L1: a mention the rewrite would form (text built around the token) becomes plain `@name`.
                $scrubbed = $scrubbed === null ? null : $this->flattenNewMentions($body, $scrubbed, $publicId);
                if ($scrubbed === null) {
                    $rows[(int) $message->getId()] ??= false;
                } elseif ($scrubbed !== $body) {
                    $message->redact($scrubbed, $this->markdown->render($scrubbed));
                    $rows[(int) $message->getId()] = true;
                    $changed                       = true;
                }
            }
            if ($changed) {
                $this->entityManager->flush();
            }
            foreach ($loaded as $message) {
                $this->entityManager->detach($message);
            }
            // The id page decides, not the loaded rows (a candidate deleted meanwhile must not end the walk).
            $after = $ids === [] ? null : $ids[array_key_last($ids)];
        } while (count($ids) === self::ERASE_BATCH);

        // 1.36 (audit UB-3): the previous texts of edited messages (edit history) lose the token too, in the same unit.
        $this->scrubRevisions(ChatMessageRevision::class, $publicId, $token, $replace);
        // 2.51 (spec 028): so do the texts a hold keeps.
        $this->scrubRevisions(ChatMessageHeld::class, $publicId, $token, $replace, 'r.kind <> \'' . ChatMessageHeld::PREVIEW . '\'');

        $skipped = array_keys(array_filter($rows, static fn (bool $rewritten): bool => !$rewritten));
        $delete  = $this->entityManager->createQueryBuilder()->delete(ChatMessageMention::class, 'n')
            ->where($this->refs->field('n', 'user') . ' = :user')->setParameter('user', $this->refs->value($user));
        if ($skipped !== []) {
            $delete->andWhere('IDENTITY(n.message) NOT IN (:skipped)')->setParameter('skipped', $skipped);
        }
        $delete->getQuery()->execute();

        // 2.51 (spec 028): what is hidden is rewritten too, but nobody is told of it: a host refreshes its copies by id.
        $visible = array_flip($this->visible(array_keys($rows)));
        $left    = array_values(array_filter($skipped, static fn (int $id): bool => isset($visible[$id])));
        if (count($left) < count($skipped)) {
            $this->logger?->warning('Chat mention erasure: {count} hidden message(s) could not be scanned and still name the person.', ['count' => count($skipped) - count($left)]);
        }

        return new ChatMentionErasure($publicId, array_values(array_filter(array_keys(array_filter($rows)), static fn (int $id): bool => isset($visible[$id]))), $left);
    }

    /**
     * 2.51 (spec 028): these messages but for the hidden ones (expired, kept by a hold), which no event names.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function visible(array $ids): array
    {
        $hidden = [];
        foreach (array_chunk($ids, self::EXPORT_BATCH) as $chunk) {
            foreach ($this->entityManager->createQueryBuilder()->select('m.id')->from(ChatMessage::class, 'm')
                ->where('m.id IN (:ids) AND IDENTITY(m.conversation) IN (' . ChatHeldShelf::DQL . ')')->setParameter('ids', $chunk)->setParameter('shelves', ChatHeldShelf::LIKE)
                ->getQuery()->getSingleColumnResult() as $id) {
                $hidden[(int) $id] = true;
            }
        }

        return array_values(array_filter($ids, static fn (int $id): bool => !isset($hidden[$id])));
    }

    /**
     * 1.36 (audit UB-3): every previous text (`nowo_chat_message_revision`) holding the erased user's mention token gets
     * the same rewrite as the messages, by id pages of {@see self::ERASE_BATCH}. A previous text that cannot be scanned
     * (invalid UTF-8) is deleted rather than kept with the id: it is history, not the message.
     *
     * @param class-string $class ChatMessageRevision or (2.51) ChatMessageHeld
     * @param string $publicId The erased user's public id
     * @param string $token The token pattern of that user
     * @param string $replace The replacement (the label, escaped for preg_replace)
     * @param string $only 2.51: a DQL condition on the rows `r` (a kept link preview is not a text)
     */
    private function scrubRevisions(string $class, string $publicId, string $token, string $replace, string $only = '1 = 1'): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $publicId) !== 1) {
            return;
        }
        $after = 0;
        do {
            /** @var list<array{id: int|string, body: string}> $rows */
            $rows = $this->entityManager->createQueryBuilder()->select('r.id', 'r.body')->from($class, 'r')
                ->where('r.body LIKE :needle ESCAPE \'!\' AND r.id > :after AND ' . $only)
                ->setParameter('needle', '%](' . strtr($publicId, ['!' => '!!', '_' => '!_', '%' => '!%']) . ')%')
                ->setParameter('after', $after)
                ->orderBy('r.id', 'ASC')->setMaxResults(self::ERASE_BATCH)
                ->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $scrubbed = preg_replace($token, $replace, $row['body']);
                $scrubbed = $scrubbed === null ? null : $this->flattenNewMentions($row['body'], $scrubbed, $publicId);
                $qb       = $this->entityManager->createQueryBuilder();
                ($scrubbed === null ? $qb->delete($class, 'r') : $qb->update($class, 'r')->set('r.body', ':body')->setParameter('body', $scrubbed))
                    ->where('r.id = :id')->setParameter('id', (int) $row['id'])->getQuery()->execute();
                $after = (int) $row['id'];
            }
        } while (count($rows) === self::ERASE_BATCH);
    }

    /**
     * One page of candidates of {@see self::scrubMentions()}: messages not deleted with a mention row of the user, or
     * whose body contains `](publicId)` (a superset; the token regex decides), ordered by id, after `$after`.
     *
     * @param ChatUserInterface $user The user whose mentions are erased
     * @param string $publicId The user's public id
     * @param int|null $after Only ids after this one
     *
     * @return array{0: list<int>, 1: list<ChatMessage>, 2: list<ChatMessage>} The page's ids, the messages that still
     *                                                                         exist, and those the lookup loaded itself
     */
    private function mentionBatch(ChatUserInterface $user, string $publicId, ?int $after): array
    {
        $mentioned = $this->entityManager->createQueryBuilder()->select('IDENTITY(n.message)')
            ->from(ChatMessageMention::class, 'n')->where($this->refs->field('n', 'user') . ' = :user')->getDQL();
        $query = $this->entityManager->createQueryBuilder()->select('m.id')->from(ChatMessage::class, 'm')
            ->where('m.deletedAt IS NULL')
            ->setParameter('user', $this->refs->value($user))
            ->orderBy('m.id', 'ASC')
            ->setMaxResults(self::ERASE_BATCH);
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $publicId) === 1) {
            $query->andWhere('(m.id IN (' . $mentioned . ') OR m.body LIKE :needle ESCAPE \'!\')')
                ->setParameter('needle', '%](' . strtr($publicId, ['!' => '!!', '_' => '!_', '%' => '!%']) . ')%');
        } else {
            $query->andWhere('m.id IN (' . $mentioned . ')');
        }
        if ($after !== null) {
            $query->andWhere('m.id > :after')->setParameter('after', $after);
        }
        $ids = array_values(array_map(intval(...), $query->getQuery()->getSingleColumnResult()));
        if ($ids === []) {
            return [[], [], []];
        }
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $managed    = [];
        foreach ($ids as $id) {
            if ($unitOfWork->tryGetById($id, ChatMessage::class) !== false) {
                $managed[$id] = true;
            }
        }
        /** @var list<ChatMessage> $messages */
        $messages = $this->entityManager->createQueryBuilder()->select('m')->from(ChatMessage::class, 'm')
            ->where('m.id IN (:ids)')->setParameter('ids', $ids)->orderBy('m.id', 'ASC')
            ->getQuery()->getResult();
        $loaded = array_values(array_filter($messages, static fn (ChatMessage $message): bool => !isset($managed[(int) $message->getId()])));

        return [$ids, $messages, $loaded];
    }

    /**
     * Audit FT-L1: text built around the erased token (`@[x @[Ana](id)](other)`) forms a mention once the token is
     * replaced (`@[x @…](other)`). Every mention the original did not hold, and any mention of the erased user, becomes
     * its plain `@name` text (what `ChatMentions::resolve()` does for a non-member), until the body holds no such
     * mention; each pass removes brackets, so it ends. The erased public id never survives a rewrite.
     *
     * @param string $before The original body
     * @param string $after The scrubbed body
     * @param string $publicId The erased user's public id
     *
     * @return string|null The safe body; null when a regex failed (never written)
     */
    private function flattenNewMentions(string $before, string $after, string $publicId): ?string
    {
        preg_match_all(ChatMentions::TOKEN, $before, $matches);
        $old = array_count_values($matches[0]);
        do {
            $left    = $old;
            $changed = false;
            $after   = preg_replace_callback(ChatMentions::TOKEN, static function (array $token) use (&$left, &$changed, $publicId): string {
                if ($token[2] !== $publicId && ($left[$token[0]] ?? 0) > 0) {
                    --$left[$token[0]];

                    return $token[0];
                }
                $changed = true;

                return '@' . $token[1];
            }, $after);
        } while ($changed && $after !== null);

        return $after;
    }

    /**
     * Dispatches {@see ChatMentionsErasedEvent} when a message was rewritten or skipped.
     *
     * @param ChatMentionErasure $erasure What was rewritten and skipped
     */
    private function dispatchErased(ChatMentionErasure $erasure): void
    {
        if ($erasure->messageIds !== [] || $erasure->skippedMessageIds !== []) {
            $this->events?->dispatch(new ChatMentionsErasedEvent($erasure->publicId, $erasure->messageIds, $erasure->skippedMessageIds));
        }
    }

    /**
     * Messages of other people the user removed (as a moderator) keep their moderated state once the deleted-by
     * pointer is nulled: `meta.moderated = true` (DP-L4). It also covers removals made before 1.15.3, when the flag
     * was not stored yet. Nothing about the moderator is kept.
     *
     * @param ChatUserInterface $user The user whose data is erased
     */
    private function keepModeratedState(ChatUserInterface $user): void
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('m.id', 'm.meta')->from(ChatMessage::class, 'm')
            ->where($this->refs->field('m', 'deletedBy') . ' = :user')
            ->setParameter('user', $this->refs->value($user));
        $key = ChatUserReferences::key($user);
        if ($this->refs->isIdMode()) {
            // REQ-SEC-006 item 2: compared in PHP, byte for byte (a folding collation may match a look-alike).
            $qb->addSelect('m.deletedByRef AS deletedBy', 'm.authorRef AS author');
        } else {
            $qb->andWhere($this->refs->field('m', 'author') . ' IS NULL OR ' . $this->refs->field('m', 'author') . ' <> :user');
        }
        /** @var iterable<array{id: int, meta: array<string, mixed>|null, deletedBy?: string|null, author?: string|null}> $rows */
        $rows = $qb->getQuery()->toIterable([], AbstractQuery::HYDRATE_ARRAY);
        foreach ($rows as $row) {
            if (array_key_exists('deletedBy', $row) && ($row['deletedBy'] !== $key || ($row['author'] ?? null) === $key)) {
                continue;
            }
            $meta = $row['meta'] ?? [];
            if (($meta['moderated'] ?? false) === true) {
                continue;
            }
            $meta['moderated'] = true;
            $this->entityManager->createQueryBuilder()->update(ChatMessage::class, 'm')
                ->set('m.meta', ':meta')->where('m.id = :id')
                ->setParameter('meta', $meta, Types::JSON)->setParameter('id', $row['id'])
                ->getQuery()->execute();
        }
    }

    /**
     * Support bot lines copy display names into their translation parameters (`assigned`: `name`; `unassigned`,
     * `status_*`, `topic_changed`, `continued`: `by`), and so do the application's system lines (1.24, e.g. `actor`).
     * Every parameter equal to the user's display name becomes `…` (a namesake is over-scrubbed, which is harmless).
     *
     * @param ChatUserInterface $user The user whose data is erased
     */
    private function eraseBotNames(ChatUserInterface $user): void
    {
        $name = $user->getChatDisplayName();
        if ($name === '') {
            return;
        }
        /** @var iterable<array{id: int, meta: array<string, mixed>|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('m.id', 'm.meta')->from(ChatMessage::class, 'm')
            // 1.24 (audit KC-M1): system lines keep their parameters the same way as bot lines.
            ->where('m.kind IN (:kinds)')->setParameter('kinds', [ChatMessage::KIND_BOT, ChatMessage::KIND_SYSTEM])
            ->getQuery()->toIterable([], AbstractQuery::HYDRATE_ARRAY);
        foreach ($rows as $row) {
            $meta   = $row['meta'] ?? [];
            $params = $meta['params'] ?? null;
            if (!is_array($params) || !in_array($name, $params, true)) {
                continue;
            }
            $meta['params'] = array_map(static fn (mixed $value): mixed => $value === $name ? '…' : $value, $params);
            $this->entityManager->createQueryBuilder()->update(ChatMessage::class, 'm')
                ->set('m.meta', ':meta')->where('m.id = :id')
                ->setParameter('meta', $meta, Types::JSON)->setParameter('id', $row['id'])
                ->getQuery()->execute();
        }
    }

    /**
     * Sends `message_updated` for the rewritten messages that still exist, so open clients drop the old HTML. Runs after
     * the commit: in chunks of {@see self::ERASE_BATCH} (audit FT-L2), and a failure is logged, never thrown (the
     * erasure is committed; clients catch up on their next load).
     *
     * @param list<int> $ids Ids of the rewritten messages
     */
    private function publishRewritten(array $ids): void
    {
        if ($ids === [] || !$this->notifier instanceof ChatNotifier) {
            return;
        }
        foreach (array_chunk($ids, self::ERASE_BATCH) as $chunk) {
            try {
                /** @var list<ChatMessage> $messages */
                $messages = $this->entityManager->createQueryBuilder()
                    ->select('m')->from(ChatMessage::class, 'm')->where('m.id IN (:ids)')->setParameter('ids', $chunk)
                    ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
                $reactions = $this->reactions?->summaryFor($chunk) ?? [];
                foreach ($messages as $message) {
                    $this->notifier->messageUpdated($message, $reactions[(int) $message->getId()] ?? []);
                }
            } catch (Throwable $exception) {
                $this->logger?->error('Chat mention erasure: message_updated could not be published for {count} message(s).', ['count' => count($chunk), 'exception' => $exception]);
            }
        }
    }
}
