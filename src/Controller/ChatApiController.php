<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Controller;

use Closure;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentViews;
use Nowo\ChatKitBundle\Card\ChatCards;
use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\ClientApi\ChatWebContext;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatLinkPreviewProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatQuickReply;
use Nowo\ChatKitBundle\Entity\ChatSavedMessage;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\LinkPreview\ChatLinkPreviewUrls;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatContact;
use Nowo\ChatKitBundle\Model\ChatLinkPreview;
use Nowo\ChatKitBundle\Model\ChatReference;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\Port\ChatCurrentUserPort;
use Nowo\ChatKitBundle\Port\ChatRealtimePort;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Realtime\ChatPresence;
use Nowo\ChatKitBundle\Realtime\ChatRecipients;
use Nowo\ChatKitBundle\Realtime\ChatTopics;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageMentionRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatQuickReplyRepository;
use Nowo\ChatKitBundle\Repository\ChatReactionRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatChannelConversations;
use Nowo\ChatKitBundle\Service\ChatChannelDeniedException;
use Nowo\ChatKitBundle\Service\ChatEditHistory;
use Nowo\ChatKitBundle\Service\ChatForwarder;
use Nowo\ChatKitBundle\Service\ChatForwardRefused;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatSupportInbox;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Support\ChatSupportTickets;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

use function array_is_list;
use function array_slice;
use function assert;
use function count;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function max;
use function min;
use function strlen;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;

/**
 * JSON API of the floating chat. Every mutation needs the `nowo_chat` CSRF header token; every conversation
 * and message is resolved by UUID and checked with ChatVoter (unknown or foreign → 404, never 403, so UUIDs
 * cannot be probed). Responses are never cached.
 */
#[Route('/api', name: 'nowo_chat_api_')]
final class ChatApiController extends AbstractController
{
    public const string CSRF_ID           = 'nowo_chat';
    public const string UUID              = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const int MAX_JSON_BODY_BYTES = 32_768;
    private const int LIST_LIMIT          = 50;
    private const int PAGE_SIZE           = 30;
    private const int CONTACTS_LIMIT      = 30;
    /** 2.13: public, the client API's member search answers the same number of people. */
    public const int MEMBERS_LIMIT = 20;

    /** 1.36: rows of the forward picker. */
    private const int FORWARD_TARGETS_LIMIT = 30;

    /** 1.24: longest timed mute (one year); a mute without `minutes` lasts until the user unmutes. */
    public const int MAX_MUTE_MINUTES = 525_600;

    /** 1.24: end of a mute "until I unmute". */
    public const string MUTED_FOREVER = '9999-12-31T23:59:59+00:00';

    /**
     * Builds the API controller from the chat services, repositories, realtime helpers and the rate limiters
     * (send, action, typing, buzz per conversation, buzz per minute, read, reference search).
     *
     * @param ClockInterface $clock Clock for the realtime token expiry
     * @param ChatCurrentUserPort|null $currentUser 1.24: the signed-in user's chat participant; null: the security user when it implements ChatUserInterface
     * @param ChatMessageActions|null $menu 1.35: save for later, mark unread, message info; null offers none
     * @param ChatForwarder|null $forwarder 1.36: forward; null offers none
     * @param ChatThreads|null $threads 1.36: threads; null offers none
     * @param ChatEditHistory|null $history 1.36: edit history; null offers none
     * @param ChatIdempotency|null $idempotency 1.36: `Idempotency-Key` of forwards, thread replies and (optional) sends
     * @param ChatCards|null $cards 2.6: typed cards
     * @param ChatAttachments|null $attachments 2.7 (spec 259): sends with files; null while attachments are off
     * @param ChatAttachmentViews|null $attachmentViews 2.7: the files of presented messages; null while attachments are off
     * @param ChatChannelConversations|null $channelConversations 2.18.1: creates the missing rows of the user's channels before the list
     * @param ChatWebContext|null $webContext 2.24: the host's context narrows the conversation list
     * @param ChatMessageMentionRepository|null $mentions 2.26: unread mentions of the list rows (`mentions`)
     * @param bool $listMentions 2.26: the list answers `mentions` per row (`web_ui.list.filter_control: select` or `web_ui.sidebar.section_counts`)
     */
    public function __construct(
        private readonly ChatServiceInterface $chat,
        private readonly ChatPresenter $presenter,
        private readonly ChatAccess $access,
        private readonly ChatDirectoryInterface $directory,
        private readonly ChatChannelPort $channels,
        private readonly ChatConversationRepository $conversations,
        private readonly ChatMessageRepository $messages,
        private readonly ChatParticipantRepository $participants,
        private readonly ChatReactionRepository $reactions,
        private readonly ChatUserSettingsRepository $settings,
        private readonly ChatNotifier $notifier,
        private readonly ChatPresence $presence,
        private readonly ChatRecipients $recipients,
        private readonly ChatRealtimePort $realtime,
        private readonly ChatSupportInbox $supportInbox,
        private readonly ChatLinkPreviewProviderInterface $linkPreviews,
        private readonly ChatSupportTickets $tickets,
        #[Autowire(service: 'limiter.nowo_chat_send')]
        private readonly RateLimiterFactoryInterface $sendLimiter,
        #[Autowire(service: 'limiter.nowo_chat_action')]
        private readonly RateLimiterFactoryInterface $actionLimiter,
        #[Autowire(service: 'limiter.nowo_chat_typing')]
        private readonly RateLimiterFactoryInterface $typingLimiter,
        #[Autowire(service: 'limiter.nowo_chat_buzz')]
        private readonly RateLimiterFactoryInterface $buzzLimiter,
        #[Autowire(service: 'limiter.nowo_chat_buzz_global')]
        private readonly RateLimiterFactoryInterface $buzzGlobalLimiter,
        #[Autowire(service: 'limiter.nowo_chat_read')]
        private readonly RateLimiterFactoryInterface $readLimiter,
        #[Autowire(service: 'limiter.nowo_chat_reference')]
        private readonly RateLimiterFactoryInterface $referenceLimiter,
        private readonly ChatReferences $references,
        private readonly ClockInterface $clock = new Clock(),
        private readonly ?ChatQuickReplyRepository $quickReplies = null,
        private readonly ?ChatCurrentUserPort $currentUser = null,
        private readonly ?ChatMessageActions $menu = null,
        private readonly ?ChatForwarder $forwarder = null,
        private readonly ?ChatThreads $threads = null,
        private readonly ?ChatEditHistory $history = null,
        private readonly ?ChatIdempotency $idempotency = null,
        private readonly ?ChatCards $cards = null,
        private readonly ?ChatAttachments $attachments = null,
        private readonly ?ChatAttachmentViews $attachmentViews = null,
        private readonly ?ChatChannelConversations $channelConversations = null,
        private readonly ?ChatChannels $ownedChannels = null,
        private readonly ?ChatWebContext $webContext = null,
        private readonly ?ChatMessageMentionRepository $mentions = null,
        #[Autowire(param: 'nowo_chat_kit.web_ui.list_mentions')]
        private readonly bool $listMentions = false,
    ) {
    }

    /**
     * Lists the caller's conversations (newest activity first) with unread counts, last messages and peer
     * presence, plus the total unread count. 1.10: conversations the user closed are left out (`?archived=1` lists only
     * them); a closed one is back as soon as a message arrives, unless muted or a resolved / closed ticket.
     *
     * @param Request $request The request (query `archived`)
     *
     * 2.24: with a ChatWebContextResolverInterface context, only the conversations of that context are listed and
     * counted in `unreadTotal`; `hiddenUnread` counts the conversations with unread messages (not muted) it hides (null
     * without a context).
     *
     * 2.26: each row's `mentions` (unread mentions of the caller) with `web_ui.list.filter_control: select` or
     * `web_ui.sidebar.section_counts` (one query for the whole list).
     *
     * 2.27 (spec 305): with a context, `hiddenUnreadMessages` (the unread messages, not muted, of the hidden
     * conversations in the person's other contexts) and `hiddenUnreadContexts` (`[{key, name, unread}]`, in the host's
     * display order); both absent without a context.
     *
     * @return JsonResponse `{conversations, unreadTotal, hiddenUnread, hiddenUnreadMessages?, hiddenUnreadContexts?}`
     */
    #[Route('/conversations', name: 'conversations', methods: ['GET'])]
    public function conversations(Request $request): JsonResponse
    {
        $user     = $this->reader();
        $archived = $request->query->getBoolean('archived');
        $channels = $this->channels->channelsFor($user);
        // 2.18.1: a channel the user may read is listed before its first message (no participant row needed).
        $this->channelConversations?->ensure($user, $channels);
        $channelKeys = array_map(static fn (ChatChannel $channel): string => $channel->key, $channels);
        // 2.24 (audit ZMM-L1): with a host context, up to ChatWebContext::SCAN_MAX rows are read and filtered first.
        $context = $this->webContext?->keyFor($user);
        // Participant rows outlive access (left channel, demoted agent): list only what the user may read today.
        $list = $this->conversations->findListForUser($user, $channelKeys, $this->access->isSupportAgent($user), $context === null ? self::LIST_LIMIT : ChatWebContext::SCAN_MAX);
        // 2.23.1: the ChatKit-owned channels of the list in one query (most are already read by channelsFor()).
        $this->ownedChannels?->owned()->primeKeys($this->channelKeysOf($list));
        $list = array_values(array_filter(
            $list,
            fn (ChatConversation $conversation): bool => $this->access->canView($conversation, $user),
        ));
        // 2.24: the host's context (ChatWebContextResolverInterface) narrows the list; the hidden ones only count.
        [$list, $hidden]  = $this->inWebContext($user, $context, $list);
        $ids              = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $list);
        $hiddenIds        = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $hidden);
        $unread           = $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), [...$ids, ...$hiddenIds]);
        [$closed, $muted] = $this->participantStates($user, [...$ids, ...$hiddenIds]);
        $hiddenUnread     = $context === null ? null : count(array_filter($hiddenIds, static fn (int $id): bool => ($unread[$id] ?? 0) > 0 && !isset($muted[$id])));
        // 2.27 (spec 305): the unread messages of the hidden rows, per other context of the person (no extra query).
        $elsewhere = $context === null ? [] : $this->unreadElsewhere($user, $context, $hidden, $unread, $muted);
        $unread    = array_diff_key($unread, array_flip($hiddenIds));
        $list      = array_values(array_filter($list, static fn (ChatConversation $conversation): bool => isset($closed[(int) $conversation->getId()]) === $archived));
        $ids       = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $list);
        $latest    = $this->messages->findLatestByConversationIds($ids);
        // 2.26: the unread mentions of every row in one query (the Mentions filter and the section counts).
        $mentions = $this->listMentions && $this->mentions instanceof ChatMessageMentionRepository && $ids !== [] ? $this->mentions->countUnreadByConversation($user, $ids) : null;
        // Peers of direct threads in one query (memoized in ChatAccess, so the per-row SEND vote reuses them) and
        // their presence and status in one cache round trip (the custom text shows even to viewers who hide presence).
        $peerIds = [];
        foreach ($list as $conversation) {
            $peerIds = [...$peerIds, ...$conversation->directUserKeys()];
        }
        $peers    = $this->access->usersByIds(array_values(array_unique($peerIds)));
        $presence = $this->presence->statusOf(array_values($peers));
        // 1.16: the pictures of every row (peers, and requesters for an agent) in one resolver call.
        $isAgent = $this->access->isSupportAgent($user);
        $people  = [];
        foreach ($list as $conversation) {
            $peerId   = $conversation->peerKeyOf($user);
            $people[] = $this->presenter->avatarPerson($conversation, $user, $peerId === null ? null : ($peers[$peerId] ?? null), $isAgent);
        }
        $this->presenter->primeAvatars($people);

        $rows = [];
        foreach ($list as $conversation) {
            $id     = (int) $conversation->getId();
            $peerId = $conversation->peerKeyOf($user);
            $rows[] = ['archived' => $archived] + $this->present($conversation, $user, $peerId === null ? null : ($peers[$peerId] ?? null), $unread[$id] ?? 0, $latest[$id] ?? null, $presence)
                + ['mutedUntil' => isset($muted[$id]) ? $muted[$id]->format(DATE_ATOM) : null]
                + ($this->listMentions ? ['mentions' => $mentions[$id] ?? 0] : []);
        }

        // 1.24: a muted conversation keeps its own unread count but leaves the total badge.
        // 2.24: `hiddenUnread`: conversations with unread messages (not muted) the host's context hides; null without one.
        // 2.27: `hiddenUnreadMessages` / `hiddenUnreadContexts` with a context only (without one the answer is unchanged).
        return $this->json(['conversations' => $rows, 'unreadTotal' => array_sum(array_diff_key($unread, $muted)), 'hiddenUnread' => $hiddenUnread] + $elsewhere);
    }

    /**
     * 2.27 (spec 305, CK-WEB-CONTEXT-ELSEWHERE): the unread messages (not muted) of the conversations the host's web
     * context hides, counted only in the person's other contexts (ChatWebContext::elsewhere(): the contexts the host's
     * policy says the person may use now; a hidden conversation in none of them is not counted). Counts and context
     * labels only: no title, preview or message of a hidden conversation.
     *
     * @param string $context The current context
     * @param list<ChatConversation> $hidden The conversations the context hides (the person may read them)
     * @param array<int, int> $unread Conversation id => unread messages (hidden ones included)
     * @param array<int, DateTimeImmutable> $muted Conversation id => mute end
     *
     * @return array{hiddenUnreadMessages: int, hiddenUnreadContexts: list<array{key: string, name: string, unread: int}>}
     */
    private function unreadElsewhere(ChatUserInterface $user, string $context, array $hidden, array $unread, array $muted): array
    {
        $pending  = array_values(array_filter($hidden, static fn (ChatConversation $conversation): bool => ($unread[(int) $conversation->getId()] ?? 0) > 0 && !isset($muted[(int) $conversation->getId()])));
        $total    = 0;
        $contexts = [];
        foreach ($this->webContext?->elsewhere($user, $context, $pending) ?? [] as $group) {
            $count = 0;
            foreach ($group['conversations'] as $conversation) {
                $count += $unread[(int) $conversation->getId()];
            }
            $total += $count;
            $contexts[] = ['key' => $group['context']->key, 'name' => $group['context']->label, 'unread' => $count];
        }

        return ['hiddenUnreadMessages' => $total, 'hiddenUnreadContexts' => $contexts];
    }

    /**
     * 1.10: closes (archives) the conversation in the caller's list only — nothing is deleted, the others keep it; or
     * reopens it. The caller's other tabs refresh their list.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{archived}`
     */
    #[Route('/conversations/{uuid}/archive', name: 'archive', requirements: ['uuid' => self::UUID], methods: ['POST', 'DELETE'])]
    public function archive(string $uuid, Request $request): JsonResponse
    {
        $user     = $this->writer($request);
        $archived = $request->isMethod('POST');
        $this->chat->archive($user, [$this->find($uuid, ChatVoter::VIEW)], $archived);
        $this->notifier->listChanged($user);

        return $this->json(['archived' => $archived]);
    }

    /**
     * 1.10: the conversation's pinned messages (latest pin first) and whether the caller may pin; same access as
     * reading it (unknown or foreign → 404).
     *
     * @param string $uuid Conversation uuid
     *
     * @return JsonResponse `{pins: list<message>, canPin}`
     */
    #[Route('/conversations/{uuid}/pins', name: 'pins', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function pins(string $uuid): JsonResponse
    {
        $user         = $this->reader();
        $conversation = $this->find($uuid, ChatVoter::VIEW);

        return $this->json($this->pinsOf($conversation, $user));
    }

    /**
     * 1.10: pins a message (`POST`) or unpins it (`DELETE`): both people of a direct conversation, agents in tickets,
     * whom the application allows in channels (403 `pin_forbidden` otherwise); a "pinned a message" line follows and
     * every reader's pinned bar refreshes.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{pins, canPin}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/pin', name: 'pin', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST', 'DELETE'])]
    public function pin(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
        $this->deny(!$message instanceof ChatMessage, 'not_found', Response::HTTP_NOT_FOUND);
        assert($message instanceof ChatMessage);
        $this->deny(!$this->access->canPin($message->getConversation(), $user), 'pin_forbidden', Response::HTTP_FORBIDDEN);
        // 1.16: one resolver call for the pin line (by the user), the message and the pinned bar returned below.
        $this->presenter->primeAvatars([
            $user,
            $message->getAuthor(),
            ...array_map(static fn (ChatMessage $pinned): ?ChatUserInterface => $pinned->getAuthor(), $this->messages->findPinned($message->getConversation())),
        ]);
        try {
            $this->chat->pin($user, $message, $request->isMethod('POST'));
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }

        return $this->json($this->pinsOf($message->getConversation(), $user));
    }

    /**
     * 1.33: the path of a message (the "Copy link" item of its menu): the full-page chat of the conversation with
     * `?message=<uuid>`, which scrolls to it. `POST` with the CSRF header from the page's own origin (403
     * `cross_origin` otherwise); 404 when the conversation or the message is not visible to the caller, or deleted.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{path}` (root-relative: the browser adds its own origin, the `Host` header is never used)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/link', name: 'message_link', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function messageLink(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $this->writer($request);
        $this->sameOrigin($request);
        $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
        $this->deny(!$message instanceof ChatMessage || $message->isDeleted(), 'not_found', Response::HTTP_NOT_FOUND);

        return $this->json(['path' => $this->generateUrl('nowo_chat_page_conversation', ['uuid' => $uuid, 'message' => $messageUuid], UrlGeneratorInterface::ABSOLUTE_PATH)]);
    }

    /**
     * 1.10: "Close all read" — closes every conversation of the caller's list without unread messages. 2.18.1: never a
     * channel nobody has written in yet (listed since 2.18.1), or every new channel would be hidden without a word.
     *
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{archived: count}`
     */
    #[Route('/conversations/archive-read', name: 'archive_read', methods: ['POST'])]
    public function archiveRead(Request $request): JsonResponse
    {
        $user        = $this->writer($request);
        $channelKeys = array_map(static fn (ChatChannel $channel): string => $channel->key, $this->channels->channelsFor($user));
        $context     = $this->webContext?->keyFor($user);
        $list        = array_values(array_filter(
            $this->conversations->findListForUser($user, $channelKeys, $this->access->isSupportAgent($user), $context === null ? self::LIST_LIMIT : ChatWebContext::SCAN_MAX),
            fn (ChatConversation $conversation): bool => $this->access->canView($conversation, $user),
        ));
        // 2.24: only the list the person sees (the host's context, ChatWebContextResolverInterface).
        [$list]   = $this->inWebContext($user, $context, $list);
        $ids      = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $list);
        $unread   = $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), $ids);
        [$closed] = $this->participantStates($user, $ids);
        $latest   = $this->messages->findLatestByConversationIds($ids);
        $read     = array_values(array_filter($list, static fn (ChatConversation $conversation): bool => ($unread[(int) $conversation->getId()] ?? 0) === 0
            && !isset($closed[(int) $conversation->getId()])
            && (!$conversation->isChannel() || isset($latest[(int) $conversation->getId()]))));
        $this->chat->archive($user, $read, true);
        $this->notifier->listChanged($user);

        return $this->json(['archived' => count($read)]);
    }

    /**
     * People the caller may start a direct conversation with (`?q=` search, at most 80 characters).
     *
     * @param Request $request The request (query `q`)
     *
     * @return JsonResponse `{contacts}`
     */
    #[Route('/contacts', name: 'contacts', methods: ['GET'])]
    public function contacts(Request $request): JsonResponse
    {
        $user     = $this->reader();
        $query    = mb_substr(trim((string) $request->query->get('q', '')), 0, 80);
        $contacts = array_values(array_filter(
            $this->directory->contactsFor($user, $query === '' ? null : $query, self::CONTACTS_LIMIT),
            fn (ChatContact $contact): bool => $this->access->canOpenDirect($user, $contact->user),
        ));
        $this->presenter->primeAvatars(array_map(static fn (ChatContact $contact): ChatUserInterface => $contact->user, $contacts));

        return $this->json([
            'contacts' => array_map(fn (ChatContact $contact): array => [
                'uuid'      => $contact->user->getChatPublicId(),
                'name'      => $contact->user->getChatDisplayName(),
                'email'     => $contact->user->getChatEmail(),
                'initials'  => $contact->user->getChatInitials(),
                'avatarUrl' => $this->presenter->avatarUrl($contact->user),
                'source'    => $contact->source,
                'via'       => $contact->via,
            ], $contacts),
        ]);
    }

    /**
     * Opens (or creates) the direct conversation with the user of the posted `userUuid`; 404 when not allowed.
     *
     * @param Request $request JSON body `{userUuid}`
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/direct', name: 'open_direct', methods: ['POST'])]
    public function openDirect(Request $request): JsonResponse
    {
        $user  = $this->writer($request);
        $other = $this->userByPublicId((string) ($this->payload($request)['userUuid'] ?? ''));
        if (!$other instanceof ChatUserInterface || !$this->access->canOpenDirect($user, $other)) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }

        return $this->json(['conversation' => $this->present($this->chat->openDirect($user, $other), $user)]);
    }

    /**
     * Opens (or creates) the conversation of the posted `channelKey`; 404 when the channel is unknown or not usable, 403
     * `channel_denied` (with the listener's `message`) when ChatChannelOpeningEvent refuses to create it (1.21).
     *
     * @param Request $request JSON body `{channelKey}`
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/channel', name: 'open_channel', methods: ['POST'])]
    public function openChannel(Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $key     = $this->payload($request)['channelKey'] ?? '';
        $key     = is_string($key) ? $key : '';
        $channel = $this->access->channel($key);
        if (!$channel instanceof ChatChannel || !$this->access->canUseChannel($user, $key)) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }

        try {
            $conversation = $this->chat->openChannel($user, $channel);
        } catch (ChatChannelDeniedException $denied) {
            throw new ChatApiException($denied->getMessage(), Response::HTTP_FORBIDDEN, $denied, $denied->reason);
        }

        return $this->json(['conversation' => $this->present($conversation, $user)]);
    }

    /**
     * Opens support for the caller: the active ticket, or the intake draft (its summary carries `intake`: pick a topic
     * or "continue the last ticket or open a new one?"). Records the optional `context` (`url`, `label`).
     *
     * @param Request $request JSON body `{context?}`
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/support', name: 'open_support', methods: ['POST'])]
    public function openSupport(Request $request): JsonResponse
    {
        $user = $this->writer($request);

        $context = $this->payload($request)['context'] ?? null;

        return $this->json(['conversation' => $this->present($this->tickets->open($user, is_array($context) ? $context : null), $user)]);
    }

    /**
     * The caller's tickets, newest activity first; an agent may pass `?owner=<public id>` for a requester's tickets.
     *
     * @param Request $request The request (query `owner`)
     *
     * @return JsonResponse `{tickets}`
     */
    #[Route('/support/tickets', name: 'support_tickets', methods: ['GET'])]
    public function supportTickets(Request $request): JsonResponse
    {
        $user  = $this->reader();
        $owner = $user;
        $asked = (string) $request->query->get('owner', '');
        if ($asked !== '' && $asked !== $user->getChatPublicId()) {
            $this->deny(!$this->access->isSupportAgent($user), 'not_found', Response::HTTP_NOT_FOUND);
            $owner = $this->userByPublicId($asked);
            // 2.37 (audit ZOZ-I2): an unknown public id answers an empty list, as a person without tickets (no existence oracle).
            if (!$owner instanceof ChatUserInterface) {
                return $this->json(['tickets' => []]);
            }
        }

        return $this->json(['tickets' => $this->tickets->tickets($owner)]);
    }

    /**
     * Chooses the topic: the requester's draft becomes a ticket (number, automatic replies); an agent changes the
     * topic of a ticket. Unknown topic → 422 `topic`.
     *
     * @param string $uuid Draft or ticket uuid
     * @param Request $request JSON body `{topic}`
     *
     * @return JsonResponse `{conversation, messages}` (the bot lines posted)
     */
    #[Route('/support/{uuid}/topic', name: 'support_topic', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function supportTopic(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->writer($request);
        $conversation = $this->findSupport($uuid);
        $this->deny(
            $conversation->isSupportDraft() ? !$this->owns($conversation, $user) : !$this->access->isSupportAgent($user),
            'not_found',
            Response::HTTP_NOT_FOUND,
        );
        try {
            $posted = $this->tickets->chooseTopic($user, $conversation, (string) ($this->payload($request)['topic'] ?? ''));
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }
        // 1.16: the summary's picture and the posted messages' authors in one resolver call.
        $this->presenter->primeAvatars([
            $this->presenter->avatarPerson($conversation, $user, null, $this->access->isSupportAgent($user)),
            ...array_map(static fn (ChatMessage $message): ?ChatUserInterface => $message->getAuthor(), $posted),
        ]);
        // 1.29: their authors' badges in one provider call.
        $this->presenter->primeAuthorBadges($posted);

        return $this->json([
            'conversation' => $this->present($conversation, $user),
            'messages'     => array_map(fn (ChatMessage $message): array => $this->presenter->message($message, $user), $posted),
        ]);
    }

    /**
     * The requester continues an earlier ticket (`uuid`); the messages of their draft (`draft`, optional) move into it
     * and it goes back to open. Read-only ticket → 422 `read_only`.
     *
     * @param string $uuid Ticket uuid
     * @param Request $request JSON body `{draft?}`
     *
     * @return JsonResponse `{conversation}` (the ticket)
     */
    #[Route('/support/{uuid}/resume', name: 'support_resume', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function supportResume(string $uuid, Request $request): JsonResponse
    {
        $user   = $this->writer($request);
        $ticket = $this->findSupport($uuid);
        $this->deny(!$ticket->isTicket() || !$this->owns($ticket, $user), 'not_found', Response::HTTP_NOT_FOUND);
        $draft = $this->conversationByUuid((string) ($this->payload($request)['draft'] ?? ''));
        try {
            $this->tickets->resume($user, $ticket, $draft instanceof ChatConversation && $this->owns($draft, $user) ? $draft : null);
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }

        return $this->json(['conversation' => $this->present($ticket, $user)]);
    }

    /**
     * Changes a ticket's status: agents any status, the requester only a reopen (`open`). Unknown or forbidden status
     * → 422 `status`; read-only ticket (requester) → 422 `read_only`.
     *
     * @param string $uuid Ticket uuid
     * @param Request $request JSON body `{status}`
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/support/{uuid}/status', name: 'support_status', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function supportStatus(string $uuid, Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $ticket  = $this->findSupport($uuid);
        $isAgent = $this->access->isSupportAgent($user);
        $this->deny(!$ticket->isTicket() || !$isAgent && !$this->owns($ticket, $user), 'not_found', Response::HTTP_NOT_FOUND);
        $status = SupportStatus::tryFrom((string) ($this->payload($request)['status'] ?? ''));
        $this->deny(!$status instanceof SupportStatus, 'status', Response::HTTP_UNPROCESSABLE_ENTITY);
        assert($status instanceof SupportStatus);
        try {
            $this->tickets->changeStatus($user, $ticket, $status, $isAgent);
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }

        return $this->json(['conversation' => $this->present($ticket, $user)]);
    }

    /**
     * An agent assigns a ticket (`assignee`: an agent's public id, or null to unassign). Not an agent, not reachable, not
     * a string or empty → 422 `assignee`.
     *
     * @param string $uuid Ticket uuid
     * @param Request $request JSON body `{assignee}`
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/support/{uuid}/assign', name: 'support_assign', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function supportAssign(string $uuid, Request $request): JsonResponse
    {
        $user   = $this->writer($request);
        $ticket = $this->findSupport($uuid);
        $this->deny(!$ticket->isTicket() || !$this->access->isSupportAgent($user), 'not_found', Response::HTTP_NOT_FOUND);
        // 2.37 (audit ZOZ-L3): only null (or no field) unassigns; a non-string or empty assignee is refused, as an unknown,
        // look-alike or unreachable one (ChatSupportTickets::assign() checks reachable and the role).
        $given    = $this->payload($request)['assignee'] ?? null;
        $assignee = null;
        if ($given !== null) {
            $assignee = is_string($given) ? $this->userByPublicId($given) : null;
            $this->deny(!$assignee instanceof ChatUserInterface, 'assignee', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $this->tickets->assign($user, $ticket, $assignee);
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }

        return $this->json(['conversation' => $this->present($ticket, $user)]);
    }

    /**
     * Previews of the given links for the caller (`?url[]=…`, at most 10; invisible ones are left out).
     *
     * @param Request $request The request (query `url[]`)
     *
     * @return JsonResponse `{previews}` keyed by URL
     */
    #[Route('/link-previews', name: 'link_previews', methods: ['GET'])]
    public function linkPreviews(Request $request): JsonResponse
    {
        $user  = $this->reader();
        $urls  = [];
        $given = $request->query->all()['url'] ?? [];
        foreach (is_array($given) ? $given : [] as $url) {
            // 2.35: the shared rule (also no `/\host`, no control characters, valid UTF-8).
            if (is_string($url) && ChatLinkPreviewUrls::accepts($url)) {
                $urls[$url] = $url;
            }
        }
        $urls     = array_slice(array_values($urls), 0, ChatLinkPreviewUrls::MAX_PER_REQUEST);
        $previews = $urls === [] ? [] : $this->linkPreviews->previews($user, $urls);

        return $this->json(['previews' => array_map(static fn (ChatLinkPreview $preview): array => $preview->toArray(), array_intersect_key($previews, array_flip($urls)))]);
    }

    /**
     * Support agents' inbox (`?status=open|waiting|resolved|closed|mine|unassigned|all&topic=&q=`) with the open
     * count and the open + waiting count per topic; 404 for everyone else.
     *
     * @param Request $request The request (query `status`, `topic`, `q`)
     *
     * @return JsonResponse `{threads, open, topics}`
     */
    #[Route('/support/inbox', name: 'support_inbox', methods: ['GET'])]
    public function supportInbox(Request $request): JsonResponse
    {
        $user = $this->reader();
        $this->deny(!$this->access->isSupportAgent($user), 'not_found', Response::HTTP_NOT_FOUND);
        $query = mb_substr(trim((string) $request->query->get('q', '')), 0, 80);
        $topic = mb_substr(trim((string) $request->query->get('topic', '')), 0, ChatConversation::TOPIC_MAX_LENGTH);

        return $this->json([
            'threads' => $this->supportInbox->list($user, (string) $request->query->get('status', 'open'), $query === '' ? null : $query, 50, $topic === '' ? null : $topic),
            'open'    => $this->supportInbox->countOpen(),
            'topics'  => $this->supportInbox->countByTopic(),
        ]);
    }

    /**
     * One conversation summary as the caller sees it (404 when not visible).
     *
     * 2.27 (spec 305): with a host web context the summary carries `outsideContext`: `{key, name}` of the person's
     * other context it belongs to, or null (inside the current context, or in none of the person's contexts).
     *
     * @param string $uuid Conversation uuid
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/conversations/{uuid}', name: 'conversation', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function conversation(string $uuid): JsonResponse
    {
        $user         = $this->reader();
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $id           = (int) $conversation->getId();

        $mutedUntil = ($this->participants->findForUser($user, [$id])[$id] ?? null)?->getMutedUntil();
        // 2.27 (spec 305): with a host web context, `outsideContext` names the person's other context it belongs to
        // (null inside the current one); access is already checked above and never changes.
        $context = $this->webContext?->keyFor($user);
        $outside = $context === null ? [] : ['outsideContext' => $this->webContext?->outsideContext($user, $context, $conversation)];

        return $this->json(['conversation' => $this->present(
            $conversation,
            $user,
            $this->access->directPeer($conversation, $user),
            $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), [$id])[$id] ?? 0,
            $this->messages->findLatest($conversation),
        ) + ['mutedUntil' => $mutedUntil instanceof DateTimeImmutable && $mutedUntil > $this->clock->now() ? $mutedUntil->format(DATE_ATOM) : null] + $outside]);
    }

    /**
     * 1.24: mutes the conversation for the caller (`POST`, JSON `{minutes}`: 1 to 525600; without it, until they
     * unmute) or unmutes it (`DELETE`). Only the caller's own row changes; same access as reading the conversation
     * (unknown or foreign → 404); CSRF header and the action budget as every write. The caller's other tabs refresh.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (CSRF header, JSON body `{minutes?}`)
     *
     * @return JsonResponse `{mutedUntil}` (ISO 8601, or null when not muted)
     */
    #[Route('/conversations/{uuid}/mute', name: 'mute', requirements: ['uuid' => self::UUID], methods: ['POST', 'DELETE'])]
    public function mute(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->writer($request);
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $until        = null;
        if ($request->isMethod('POST')) {
            $minutes = $this->payload($request)['minutes'] ?? null;
            $this->deny($minutes !== null && (!is_int($minutes) || $minutes < 1 || $minutes > self::MAX_MUTE_MINUTES), 'invalid_mute', Response::HTTP_UNPROCESSABLE_ENTITY);
            $until = is_int($minutes) ? $this->clock->now()->add(new DateInterval('PT' . $minutes . 'M')) : new DateTimeImmutable(self::MUTED_FOREVER);
        }
        $this->chat->mute($user, $conversation, $until);
        $this->notifier->listChanged($user);

        return $this->json(['mutedUntil' => $until?->format(DATE_ATOM)]);
    }

    /**
     * A page of messages (`?before=` older page, `?after=` catch-up) with reactions, the caller's read cursor
     * and the other readers' cursors.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (query `before`, `after`)
     *
     * @return JsonResponse `{messages, hasMore, readUpTo, readers}`
     */
    #[Route('/conversations/{uuid}/messages', name: 'messages', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function messages(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->reader();
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $before       = $request->query->getInt('before') ?: null;
        $after        = $request->query->getInt('after') ?: null;
        $page         = $this->messages->findPage($conversation, self::PAGE_SIZE + 1, $before, $after);
        $hasMore      = count($page) > self::PAGE_SIZE;
        if ($hasMore) {
            // Older pages drop their oldest extra row; catch-up pages their newest.
            $page = $after === null ? array_slice($page, 1) : array_slice($page, 0, self::PAGE_SIZE);
        }
        $reactions = $this->reactions->summaryFor(array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $page));
        // The page's #references for this reader in one resolve() per type (no N+1).
        $this->references->prime($user, $page);
        // 1.16: the page's authors in one resolver call.
        $this->presenter->primeAvatars(array_map(static fn (ChatMessage $message): ?ChatUserInterface => $message->getAuthor(), $page));
        // 1.29: and their badges in one provider call.
        $this->presenter->primeAuthorBadges($page);
        // 2.7: the page's files in one query.
        $files = $this->files($page);

        return $this->json([
            'messages' => array_map(fn (ChatMessage $message): array => $this->presenter->message($message, $user, $reactions[(int) $message->getId()] ?? [], null, false, $this->filesOf($files, $message)), $page),
            'hasMore'  => $hasMore,
            // 2.25 (audit ZMP-L7): never below the import's read floor.
            'readUpTo' => $conversation->readUpTo($this->participants->findOneFor($conversation, $user)?->getLastReadMessageId()),
            // Other people's read receipts (✓✓ / "Seen by N"; 1.35: never moved back by "Mark unread from here").
            'readers' => array_map(static fn (ChatParticipant $participant): array => [
                'userUuid'  => $participant->getUser()->getChatPublicId(),
                'name'      => $participant->getUser()->getChatDisplayName(),
                'messageId' => $participant->getReceiptMessageId(),
            ], $this->currentReaders($conversation, $user)),
        ] + ($this->menu?->saveEnabled() === true ? ['saved' => $this->menu->savedUuids($user, $page)] : [])
            // 1.36: the viewer's view of the threads on the page (unread replies of followed ones, the newest repliers).
            + ($this->threads?->enabled() === true ? ['threads' => $this->threadSummaries($user, $page)] : []));
    }

    /**
     * Members of the conversation the caller may @mention (`?q=` filters by name, at most 80 characters): the people
     * who may read it now, without the caller, sorted by name, at most 20. Same access as reading the conversation
     * (unknown or foreign → 404).
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (query `q`)
     *
     * @return JsonResponse `{members: list<{uuid, name, initials, status, statusText, statusEmoji}>}`
     */
    #[Route('/conversations/{uuid}/members', name: 'members', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function members(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->reader();
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $query        = mb_strtolower(mb_substr(trim((string) $request->query->get('q', '')), 0, 80));
        $members      = array_values(array_filter(
            $this->recipients->of($conversation),
            static fn (ChatUserInterface $member): bool => !ChatUserReferences::same($member, $user)
                && ($query === '' || str_contains(mb_strtolower($member->getChatDisplayName()), $query)),
        ));
        usort($members, static fn (ChatUserInterface $a, ChatUserInterface $b): int => strnatcasecmp($a->getChatDisplayName(), $b->getChatDisplayName()));
        $members  = array_slice($members, 0, self::MEMBERS_LIMIT);
        $statuses = $this->presence->statusOf($members);
        $shows    = $this->showsPresence($user);
        $this->presenter->primeAvatars($members);

        return $this->json([
            'members' => array_map(function (ChatUserInterface $member) use ($statuses, $shows): array {
                $status = ChatPresence::forViewer($statuses[$member->getChatPublicId()] ?? null, $shows);

                return [
                    'uuid'        => $member->getChatPublicId(),
                    'name'        => $member->getChatDisplayName(),
                    'initials'    => $member->getChatInitials(),
                    'avatarUrl'   => $this->presenter->avatarUrl($member),
                    'status'      => $status['status'],
                    'statusText'  => $status['text'],
                    'statusEmoji' => $status['emoji'],
                ];
            }, $members),
        ]);
    }

    /**
     * #references the caller may insert (rate limited: an enumeration surface). Without `type`: the commands offered in
     * this conversation (`/task` only for someone who may open a task in its scope). With `type` (a key, or `*` for
     * every offered type) and `q` (at most 80 characters): the matching items every person of the conversation's
     * audience may open — the caller, and the other person of a direct conversation; a project channel keeps its
     * project's items (the providers' job). An empty result says nothing about what exists. Same access as reading the
     * conversation (unknown or foreign → 404).
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (query `type`, `q`)
     *
     * @return JsonResponse `{types: list<{key, label, icon}>, references: list<{type, id, title, url, subtitle, badge, tone}>}`
     */
    #[Route('/conversations/{uuid}/references', name: 'references', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function references(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->reader();
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $this->deny(!$this->referenceLimiter->create('nowo_chat_reference_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        $scope = $this->references->scopeFor($conversation, $user);
        $type  = (string) $request->query->get('type', '');
        $query = mb_substr(trim((string) $request->query->get('q', '')), 0, 80);

        return $this->json([
            'types'      => $type === '' ? $this->references->types($scope) : [],
            'references' => $type === '' ? [] : array_map(static fn (ChatReference $reference): array => $reference->toArray(), $this->references->search($scope, $type, $query)),
        ]);
    }

    /**
     * 2.6 (spec 259): what the host adds to this conversation for the caller — the card types (composer chips and the
     * `nowo-chat:insert-card` check), the composer actions (only to someone who may write here) and the message menu
     * slots. Same access as reading the conversation (unknown or foreign → 404); 404 without any card or slot provider;
     * rate limited like the reference search (429).
     *
     * @param string $uuid Conversation uuid
     *
     * @return JsonResponse `{cardTypes: list<{key, label, icon, secret}>, composerActions: list<{key, label, icon, slash, dialogUrl}>, menuSlots: list<{key, label, icon, target, cardTypes, ownOnly, dialogUrl}>}`
     */
    #[Route('/conversations/{uuid}/slots', name: 'slots', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function slots(string $uuid): JsonResponse
    {
        $user         = $this->reader();
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $cards        = $this->cards;
        $this->deny(!$cards instanceof ChatCards || !$cards->hasSlots(), 'not_found', Response::HTTP_NOT_FOUND);
        // Audit ZCI-I3: every provider is asked per request, so it is rate limited at the reference search's rate; audit
        // ZCI-v-I1: in its own bucket, so typing in the #reference picker never makes the slots load fail (429).
        $this->deny(!$this->referenceLimiter->create('nowo_chat_slots_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        assert($cards instanceof ChatCards);
        $scope = ChatCards::composerScope($user, $conversation, $this->isGranted(ChatVoter::SEND, $conversation));

        return $this->json([
            'cardTypes'       => $cards->types(),
            'composerActions' => $cards->composerActions($scope, $this->references->typeKeys()),
            'menuSlots'       => $cards->menuSlots($scope),
        ]);
    }

    /**
     * 2.6 (spec 259): one typed card as the caller sees it in this conversation (the composer chip after the host
     * dialog inserted it). Rate limited like the reference search (an enumeration surface); a card the caller may not
     * see, an unknown type or a malformed id all answer 404.
     *
     * @param string $uuid Conversation uuid
     * @param string $type Card type
     * @param string $id Card id
     *
     * @return JsonResponse `{card: {type, id, title, url, subtitle, badge, tone, card: {state, facts, actions}}, typeLabel, icon, secret}`
     */
    #[Route('/conversations/{uuid}/cards/{type}/{id}', name: 'card', requirements: ['uuid' => self::UUID, 'type' => '[a-z][a-z0-9_-]{0,31}', 'id' => '[A-Za-z0-9_-]{1,64}'], methods: ['GET'])]
    public function card(string $uuid, string $type, string $id): JsonResponse
    {
        $user         = $this->reader();
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $this->deny(!$this->referenceLimiter->create('nowo_chat_reference_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        $view = $this->cards?->typeView($type);
        $card = $view === null ? null : ($this->references->cardsFor($user, '#[' . ChatReferences::NEUTRAL_TITLE . '](' . $type . ':' . $id . ')', $conversation, null, false)[$type . ':' . $id] ?? null);
        $this->deny(!$card instanceof ChatReference || $view === null, 'not_found', Response::HTTP_NOT_FOUND);
        assert($card instanceof ChatReference && $view !== null);

        return $this->json(['card' => $card->toArray(), 'typeLabel' => $view['label'], 'icon' => $view['icon'], 'secret' => $view['secret']]);
    }

    /**
     * One message as the caller sees it (its #reference cards resolved for the caller): the dock fetches it after a
     * viewer-neutral realtime payload. Same access as reading the conversation (unknown or foreign → 404).
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     *
     * @return JsonResponse `{message}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}', name: 'message', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['GET'])]
    public function message(string $uuid, string $messageUuid): JsonResponse
    {
        $user    = $this->reader();
        $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
        $this->deny(!$message instanceof ChatMessage, 'not_found', Response::HTTP_NOT_FOUND);
        assert($message instanceof ChatMessage);

        return $this->json(['message' => $this->presenter->message($message, $user, $this->reactionsOf($message), null, false, $this->filesOf($this->files([$message]), $message))]);
    }

    /**
     * Sends a message (rate limited); 403 `read_only` when the caller may not write, 422 for an empty or too long body.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request JSON body `{body}`
     *
     * @return JsonResponse `{message}` with status 201
     */
    #[Route('/conversations/{uuid}/messages', name: 'send', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function send(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->writer($request);
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $this->deny(!$this->isGranted(ChatVoter::SEND, $conversation), 'read_only', Response::HTTP_FORBIDDEN);
        $this->deny(!$this->sendLimiter->create('nowo_chat_send_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        $payload = $this->payload($request);
        $body    = (string) ($payload['body'] ?? '');
        try {
            // 2.6 (spec 259): an optional `cards: [{type, id}]` (as the client API), appended as card tokens.
            $body = $this->references->withCards($body, $payload['cards'] ?? null);
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }
        // 2.7 (spec 259): an optional `attachments: [uuid…]` (clean drafts of the caller in this conversation).
        $files = $this->attachmentUuids($payload['attachments'] ?? null);
        $this->deny($files === null || ($files !== [] && !$this->attachments instanceof ChatAttachments), ChatAttachmentRefused::INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        assert($files !== null);
        $attachments = $this->attachments;
        // 1.36 (Q-B15): an optional `Idempotency-Key` makes a resent message one message (ChatKit's own service only).
        $key = $request->headers->get(ChatIdempotency::HEADER);
        try {
            if ($key !== null && $this->chat instanceof ChatService && $this->idempotency instanceof ChatIdempotency) {
                // 2.5 (audit ZCG-I5): `client:` is the client API's namespace of stored keys (2.6, ZCG-v-I1: in any letter case).
                $this->deny(!ChatIdempotency::isValidKey($key) || ChatIdempotency::isClientKey($key), 'idempotency_key_invalid', Response::HTTP_BAD_REQUEST);
                $chat                  = $this->chat;
                [$messages, $replayed] = $this->idempotency->run(
                    $user,
                    $key,
                    ChatIdempotency::hash($files === [] ? ['send', $conversation->getUuid(), $body] : ['send', $conversation->getUuid(), $body, $files]),
                    static fn (Closure $before, Closure $after): array => [$files === [] || !$attachments instanceof ChatAttachments
                        ? $chat->sendWith($user, $conversation, $body, $before, $after)
                        : $attachments->sendWith($user, $conversation, $body, $files, $before, $after)],
                );
                $this->deny($messages === [], 'not_found', Response::HTTP_NOT_FOUND);

                return $this->json(['message' => $this->presenter->message($messages[0], $user, $this->reactionsOf($messages[0]), null, false, $this->filesOf($this->files([$messages[0]]), $messages[0]))] + ($replayed ? ['replayed' => true] : []), $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
            }
            $message = $files === [] || !$attachments instanceof ChatAttachments ? $this->chat->send($user, $conversation, $body) : $attachments->sendWith($user, $conversation, $body, $files);
        } catch (ChatAttachmentRefused $refused) {
            throw new ChatApiException($refused->error, $refused->status, $refused);
        } catch (InvalidArgumentException $exception) {
            // 2.40 (spec 025): `not_found` is a channel deleted while the message waited for its lock.
            throw new ChatApiException($exception->getMessage(), $exception instanceof ChatNotFoundException ? Response::HTTP_NOT_FOUND : Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }

        return $this->json(['message' => $this->presenter->message($message, $user, [], null, false, $this->filesOf($this->files([$message]), $message))], Response::HTTP_CREATED);
    }

    /**
     * Edits one of the caller's messages within the edit window; 422 for an empty or too long body.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request JSON body `{body}`
     *
     * @return JsonResponse `{message}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}', name: 'edit', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['PATCH'])]
    public function edit(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);
        // 2.45 (C6): imported history is never edited, by anyone (before the author rule).
        $this->refuseHistory($uuid, $messageUuid, 'history_immutable');
        $message = $this->findMessage($uuid, $messageUuid, ChatVoter::EDIT);
        try {
            $this->chat->edit($message, (string) ($this->payload($request)['body'] ?? ''));
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }

        return $this->json(['message' => $this->presenter->message($message, $user, $this->reactionsOf($message))]);
    }

    /**
     * Deletes the caller's own message within the edit window (nobody deletes someone else's message).
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{message}` (the tombstone)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}', name: 'delete', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['DELETE'])]
    public function delete(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $message = $this->findMessage($uuid, $messageUuid, ChatVoter::DELETE);
        $this->chat->delete($user, $message);

        return $this->json(['message' => $this->presenter->message($message, $user)]);
    }

    /**
     * Toggles the caller's reaction with the posted emoji; 422 when the emoji is not offered.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request JSON body `{emoji}`
     *
     * @return JsonResponse `{reactions}` after the change
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/reactions', name: 'react', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function react(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $message = $this->findMessage($uuid, $messageUuid, ChatVoter::REACT);
        try {
            $reactions = $this->chat->toggleReaction($user, $message, (string) ($this->payload($request)['emoji'] ?? ''));
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }

        return $this->json(['reactions' => $reactions]);
    }

    /**
     * 1.35: "Mark unread from here" — moves the caller's read marker to just before the message (the unread badge comes
     * back); the receipts other people see do not move. 404 when the item is off, the message is not visible, or it is
     * the caller's own.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{readUpTo}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/unread', name: 'unread', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function unread(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $menu = $this->menu();
        $this->deny(!$menu->markUnreadEnabled(), 'not_found', Response::HTTP_NOT_FOUND);

        // 2.45 (C7): history is never unread (before the menu rule, which refuses every imported row).
        $this->refuseHistory($uuid, $messageUuid, 'history_not_markable');

        return $this->json(['readUpTo' => $menu->markUnreadFrom($user, $this->findMessage($uuid, $messageUuid, ChatVoter::MARK_UNREAD))]);
    }

    /**
     * 1.35: "Save for later" (`PUT`, SAVE voter: 404 for a line or a tombstone) and "Remove from saved" (`DELETE`); both
     * idempotent. 404 when the item is off or the message is not visible; 422 `too_many_saved` (`max_per_user`).
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{saved}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/save', name: 'save', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['PUT', 'DELETE'])]
    public function save(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $menu = $this->menu();
        $this->deny(!$menu->saveEnabled(), 'not_found', Response::HTTP_NOT_FOUND);
        $save = $request->isMethod('PUT');
        if ($save) {
            // Audit TK I1: the SAVE voter attribute decides (a host voter on it is honoured, as on the DDD path).
            $message = $this->findMessage($uuid, $messageUuid, ChatVoter::SAVE);
        } else {
            // Unsaving needs only the conversation: a message deleted since can still leave the list.
            $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
            $this->deny(!$message instanceof ChatMessage, 'not_found', Response::HTTP_NOT_FOUND);
            assert($message instanceof ChatMessage);
        }
        try {
            return $this->json(['saved' => $menu->markSaved($user, $message, $save)]);
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }
    }

    /**
     * 1.35: the caller's Saved list, newest save first (`?before=<next>` for the next page): only messages the caller may
     * still read, never deleted ones. 404 when the item is off.
     *
     * @param Request $request The request (query `before`)
     *
     * @return JsonResponse `{items: list<{savedAt, conversation: {uuid, kind, title}, message}>, next}`
     */
    #[Route('/saved', name: 'saved', methods: ['GET'])]
    public function saved(Request $request): JsonResponse
    {
        $user = $this->reader();
        $menu = $this->menu();
        $this->deny(!$menu->saveEnabled(), 'not_found', Response::HTTP_NOT_FOUND);
        $page     = $menu->savedPage($user, $request->query->getInt('before') ?: null);
        $messages = array_map(static fn (ChatSavedMessage $row): ChatMessage => $row->getMessage(), $page['rows']);
        $this->references->prime($user, $messages);
        $this->presenter->primeAvatars(array_map(static fn (ChatMessage $message): ?ChatUserInterface => $message->getAuthor(), $messages));
        $this->presenter->primeAuthorBadges($messages);
        $titles = [];

        return $this->json([
            'items' => array_map(function (ChatSavedMessage $row) use ($user, &$titles): array {
                $message      = $row->getMessage();
                $conversation = $message->getConversation();
                $key          = $conversation->getUuid();
                $titles[$key] ??= $this->presenter->conversation($conversation, $user, $this->access->directPeer($conversation, $user), $conversation->isChannel() ? $this->access->channel((string) $conversation->getChannelKey()) : null, false, 0, null, $this->access->isSupportAgent($user))['title'];

                return [
                    'savedAt'      => $row->getSavedAt()->format(DATE_ATOM),
                    'conversation' => ['uuid' => $key, 'kind' => $conversation->getKind()->value, 'title' => $titles[$key]],
                    'message'      => $this->presenter->message($message, $user, $this->reactionsOf($message)),
                ];
            }, $page['rows']),
            'next' => $page['next'],
        ]);
    }

    /**
     * 1.35: message info — who read the message (and when: reciprocal, with read times on), people up to
     * `per_person_max_members` participants and counts above. Own messages only (moderators: every message) unless
     * `own_messages_only` is off; 404 otherwise or when the item is off.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     *
     * @return JsonResponse `{mode, memberCount, readCount, readTimes, readers, editedAt}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/info', name: 'info', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['GET'])]
    public function info(string $uuid, string $messageUuid): JsonResponse
    {
        $user = $this->reader();
        $menu = $this->menu();

        $message = $this->findMessage($uuid, $messageUuid, ChatVoter::INFO);

        // 1.36: when it was edited (edit history), for every reader of the info.
        return $this->json($menu->info($user, $message) + ($this->history?->enabled() === true ? ['edits' => $this->history->edits($message)] : []));
    }

    /**
     * 1.36: the conversations the caller may forward to (`?q=` filters by name, at most 80 characters): their
     * conversations where they may write (tickets for agents only) and, with a query, people for a new direct
     * conversation. 404 when forward is off.
     *
     * @param Request $request The request (query `q`)
     *
     * @return JsonResponse `{targets: list<{conversationUuid|null, contactUuid|null, kind, title, initials, avatarUrl}>}`
     */
    #[Route('/forward-targets', name: 'forward_targets', methods: ['GET'])]
    public function forwardTargets(Request $request): JsonResponse
    {
        $user      = $this->reader();
        $forwarder = $this->forwarder;
        $this->deny($forwarder?->enabled() !== true, 'not_found', Response::HTTP_NOT_FOUND);
        assert($forwarder instanceof ChatForwarder);
        $query       = mb_strtolower(mb_substr(trim((string) $request->query->get('q', '')), 0, 80));
        $channelKeys = array_map(static fn (ChatChannel $channel): string => $channel->key, $this->channels->channelsFor($user));
        $targets     = [];
        $direct      = [];
        foreach ($this->conversations->findListForUser($user, $channelKeys, $this->access->isSupportAgent($user), self::LIST_LIMIT) as $conversation) {
            if (!$forwarder->mayForwardInto($user, $conversation)) {
                continue;
            }
            $peer = $this->access->directPeer($conversation, $user);
            $row  = $this->presenter->conversation($conversation, $user, $peer, $conversation->isChannel() ? $this->access->channel((string) $conversation->getChannelKey()) : null, true, 0, null, $this->access->isSupportAgent($user));
            if ($query !== '' && !str_contains(mb_strtolower($row['title']), $query)) {
                continue;
            }
            if ($peer instanceof ChatUserInterface) {
                $direct[$peer->getChatPublicId()] = true;
            }
            $targets[] = ['conversationUuid' => $conversation->getUuid(), 'contactUuid' => null, 'kind' => $conversation->getKind()->value, 'title' => $row['title'], 'initials' => $row['initials'], 'avatarUrl' => $row['avatarUrl']];
        }
        if ($query !== '') {
            foreach ($this->directory->contactsFor($user, $query, self::CONTACTS_LIMIT) as $contact) {
                $other = $contact->user;
                if (isset($direct[$other->getChatPublicId()]) || ChatUserReferences::same($other, $user) || !$forwarder->mayForwardTo($user, $other)) {
                    continue;
                }
                $targets[] = ['conversationUuid' => null, 'contactUuid' => $other->getChatPublicId(), 'kind' => 'direct', 'title' => $other->getChatDisplayName(), 'initials' => $other->getChatInitials(), 'avatarUrl' => $this->presenter->avatarUrl($other)];
            }
        }

        return $this->json(['targets' => array_slice($targets, 0, self::FORWARD_TARGETS_LIMIT)]);
    }

    /**
     * 1.36: forwards the message (`{targets: [{conversationUuid} | {contactUuid}], comment?}`) with a required
     * `Idempotency-Key` (400 `idempotency_key_required`): all or nothing — 403 `forward_forbidden` with the `target`
     * index (and the veto's `reason`) when a target is refused. A replay of the key answers the first forward (200).
     * Each target counts against the send budget. 404 when forward is off or the message may not be forwarded.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request JSON body `{targets, comment}`
     *
     * @return JsonResponse `{messages: list<{conversationUuid, message}>}` with status 201
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/forward', name: 'forward', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function forwardMessage(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user      = $this->writer($request);
        $forwarder = $this->forwarder;
        $this->deny($forwarder?->enabled() !== true, 'not_found', Response::HTTP_NOT_FOUND);
        assert($forwarder instanceof ChatForwarder);
        $source  = $this->findMessage($uuid, $messageUuid, ChatVoter::FORWARD);
        $key     = $this->idempotencyKey($request);
        $payload = $this->payload($request);
        $targets = $payload['targets'] ?? null;
        $this->deny(!is_array($targets) || !array_is_list($targets), 'invalid_targets', Response::HTTP_UNPROCESSABLE_ENTITY);
        assert(is_array($targets) && array_is_list($targets));
        try {
            $accepted = $this->sendLimiter->create('nowo_chat_send_' . $user->getChatPublicId())->consume(max(1, min(count($targets), 20)))->isAccepted();
        } catch (InvalidArgumentException) {
            // Audit ZOV-L1: more targets than the whole send budget (`send_per_minute`): spent, not a server error.
            $accepted = false;
        }
        $this->deny(!$accepted, 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        $comment = $payload['comment'] ?? null;
        try {
            [$copies, $replayed] = $forwarder->forward($user, $source, $targets, is_string($comment) ? $comment : null, $key);
        } catch (ChatForwardRefused $refused) {
            throw new ChatApiException('forward_forbidden', Response::HTTP_FORBIDDEN, $refused, '', ['target' => $refused->target] + ($refused->reason === '' ? [] : ['reason' => $refused->reason]));
        } catch (InvalidArgumentException $exception) {
            throw new ChatApiException($exception->getMessage(), $exception->getMessage() === 'not_found' ? Response::HTTP_NOT_FOUND : Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }

        return $this->json([
            'messages' => array_map(fn (ChatMessage $copy): array => ['conversationUuid' => $copy->getConversation()->getUuid(), 'message' => $this->presenter->message($copy, $user)], $copies),
        ] + ($replayed ? ['replayed' => true] : []), $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * 1.36: a page of the message's thread (`?before=` older replies, `?after=` catch-up) with the root, the caller's
     * read cursor and whether the caller follows it. The thread of a reply is its root's. 404 when threads are off.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid (the root or one of its replies)
     * @param Request $request The request (query `before`, `after`)
     *
     * @return JsonResponse `{root, replies, hasMore, replyCount, readUpTo, following}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/thread', name: 'thread', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['GET'])]
    public function thread(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user    = $this->reader();
        $threads = $this->threadsOn();
        $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
        $this->deny(!$message instanceof ChatMessage, 'not_found', Response::HTTP_NOT_FOUND);
        assert($message instanceof ChatMessage);
        $root      = ChatThreads::rootOf($message);
        $page      = $threads->page($user, $root, $request->query->getInt('before') ?: null, $request->query->getInt('after') ?: null);
        $replies   = $page['replies'];
        $reactions = $this->reactions->summaryFor(array_map(static fn (ChatMessage $reply): int => (int) $reply->getId(), [$root, ...$replies]));
        $this->references->prime($user, [$root, ...$replies]);
        $this->presenter->primeAvatars(array_map(static fn (ChatMessage $reply): ?ChatUserInterface => $reply->getAuthor(), [$root, ...$replies]));
        $this->presenter->primeAuthorBadges([$root, ...$replies]);
        // 2.15 (audit ZFP-I2): the replies' files too, with the root's rules (clean files only, one query for the page).
        $files = $this->files([$root, ...$replies]);

        return $this->json([
            'root'       => $this->presenter->message($root, $user, $reactions[(int) $root->getId()] ?? [], null, false, $this->filesOf($files, $root)),
            'replies'    => array_map(fn (ChatMessage $reply): array => $this->presenter->message($reply, $user, $reactions[(int) $reply->getId()] ?? [], null, false, $this->filesOf($files, $reply)), $replies),
            'hasMore'    => $page['hasMore'],
            'replyCount' => $root->getThreadReplyCount(),
            'readUpTo'   => $page['readUpTo'],
            'following'  => $page['following'],
            // 2.42 (spec 027): whether the caller may also send a reply to the conversation (a hint; the send decides).
            'canBroadcast' => $this->isGranted(ChatVoter::THREAD_BROADCAST, $root),
        ] + ($this->menu?->saveEnabled() === true ? ['saved' => $this->menu->savedUuids($user, [$root, ...$replies])] : []));
    }

    /**
     * 1.36: replies in the message's thread (`{body}`) with a required `Idempotency-Key` (400
     * `idempotency_key_required`); a reply to a reply goes to its root. The send pipeline (mentions, references, links,
     * the send budget); Web Push to the thread's followers. 404 when threads are off or the message takes no thread.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request JSON body `{body, attachments?, broadcast?}` (2.42: files as on send; `broadcast` also sends it to the conversation)
     *
     * @return JsonResponse `{message, root}` with status 201 (200 for a replay)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/thread', name: 'thread_reply', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function threadReply(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $threads = $this->threadsOn();
        $root    = $this->findMessage($uuid, $messageUuid, ChatVoter::THREAD);
        $key     = $this->idempotencyKey($request);
        $payload = $this->payload($request);
        // 2.42 (spec 027): `broadcast` (a boolean) also sends the reply to the conversation; `attachments` as on send.
        $broadcast = $payload['broadcast'] ?? false;
        $this->deny(!is_bool($broadcast), 'invalid_broadcast', Response::HTTP_UNPROCESSABLE_ENTITY);
        assert(is_bool($broadcast));
        $files = $this->attachmentUuids($payload['attachments'] ?? null);
        $this->deny($files === null || ($files !== [] && !$this->attachments instanceof ChatAttachments), ChatAttachmentRefused::INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        assert($files !== null);
        $this->deny(!$this->sendLimiter->create('nowo_chat_send_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        // 2.42 (audit ZPN-2, ZPN-8): files need posting rights (a reply-only member of a host channel writes text only,
        // even with drafts uploaded before); both checks are skipped for a replay of the key.
        $authorize = function () use ($root, $files, $broadcast): void {
            $this->deny($files !== [] && !$this->isGranted(ChatVoter::SEND, $root->getConversation()), ChatAttachmentRefused::READ_ONLY, Response::HTTP_FORBIDDEN);
            $this->deny($broadcast && !$this->isGranted(ChatVoter::THREAD_BROADCAST, $root), 'broadcast_not_allowed', Response::HTTP_UNPROCESSABLE_ENTITY);
        };
        try {
            [$reply, $replayed] = $threads->reply($user, $root, (string) ($payload['body'] ?? ''), $key, attachments: $files, broadcast: $broadcast, authorize: $authorize);
        } catch (ChatAttachmentRefused $refused) {
            throw new ChatApiException($refused->error, $refused->status, $refused);
        } catch (InvalidArgumentException $exception) {
            // 2.40 (spec 025): `not_found` is a channel deleted while the reply waited for its lock.
            throw new ChatApiException($exception->getMessage(), $exception instanceof ChatNotFoundException ? Response::HTTP_NOT_FOUND : Response::HTTP_UNPROCESSABLE_ENTITY, $exception);
        }
        $root  = ChatThreads::rootOf($reply);
        $shown = $this->files([$reply]);

        return $this->json([
            'message' => $this->presenter->message($reply, $user, $this->reactionsOf($reply), null, false, $this->filesOf($shown, $reply)),
            'root'    => $this->presenter->message($root, $user, $this->reactionsOf($root)),
        ] + ($replayed ? ['replayed' => true] : []), $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * 1.36: moves the caller's read cursor of the message's thread to the posted `messageId` (never back, never past its
     * newest reply). 404 when threads are off.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid The root (or a reply) uuid
     * @param Request $request JSON body `{messageId}`
     *
     * @return JsonResponse `{ok: true}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/thread/read', name: 'thread_read', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function threadRead(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $threads = $this->threadsOn();
        $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
        $this->deny(!$message instanceof ChatMessage, 'not_found', Response::HTTP_NOT_FOUND);
        assert($message instanceof ChatMessage);
        $threads->markRead($user, ChatThreads::rootOf($message), (int) ($this->payload($request)['messageId'] ?? 0));

        return $this->json(['ok' => true]);
    }

    /**
     * 1.36: the previous texts of an edited message, newest first, rendered for the caller: its author, moderators and
     * whom ChatHistoryPolicyInterface allows; 403 `history_forbidden` for other readers. 404 when edit history is off.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     *
     * @return JsonResponse `{revisions: list<{editedAt, text, html}>}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/revisions', name: 'revisions', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['GET'])]
    public function revisions(string $uuid, string $messageUuid): JsonResponse
    {
        $user    = $this->reader();
        $history = $this->history;
        $this->deny($history?->enabled() !== true, 'not_found', Response::HTTP_NOT_FOUND);
        assert($history instanceof ChatEditHistory);
        $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
        $this->deny(!$message instanceof ChatMessage || $message->isDeleted(), 'not_found', Response::HTTP_NOT_FOUND);
        assert($message instanceof ChatMessage);
        $this->deny(!$this->isGranted(ChatVoter::HISTORY, $message), 'history_forbidden', Response::HTTP_FORBIDDEN);

        return $this->json(['revisions' => $history->revisions($user, $message)]);
    }

    /**
     * Moves the caller's read cursor to the posted `messageId`, capped at the conversation's newest message.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request JSON body `{messageId}`
     *
     * @return JsonResponse `{ok: true}`
     */
    #[Route('/conversations/{uuid}/read', name: 'read', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function read(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->writer($request);
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $latest       = $this->messages->findLatest($conversation);
        $requested    = (int) ($this->payload($request)['messageId'] ?? 0);
        // Never beyond the newest message of this conversation (ids are global).
        $upTo = $latest instanceof ChatMessage ? min($requested, (int) $latest->getId()) : 0;
        if ($upTo > 0) {
            $this->chat->markRead($user, $conversation, $upTo);
        }

        return $this->json(['ok' => true]);
    }

    /**
     * Hub URL and a short-lived subscriber token for the caller's own topic only.
     *
     * @param Request $request The request (to build the browser hub URL)
     *
     * @return JsonResponse `{enabled, hubUrl, token, topic, expiresAt}`
     */
    #[Route('/realtime', name: 'realtime', methods: ['GET'])]
    public function realtime(Request $request): JsonResponse
    {
        $user  = $this->reader();
        $topic = ChatTopics::forUser($user->getChatPublicId());
        // Short-lived (it may travel in the hub URL and end up in access logs); the client refreshes it.
        $expiresAt = $this->clock->now()->modify('+15 minutes');
        $enabled   = $this->realtime->isEnabled();
        $token     = $enabled ? $this->realtime->subscriberToken([$topic], $expiresAt) : null;
        $hubUrl    = $enabled ? $this->realtime->browserHubUrl($request) : null;

        return $this->json([
            'enabled'   => $token !== null && $hubUrl !== null,
            'hubUrl'    => $hubUrl,
            'token'     => $token,
            'topic'     => $topic,
            'expiresAt' => $expiresAt->format(DATE_ATOM),
        ]);
    }

    /**
     * 1.26: the session's current CSRF token for the chat's writes. The dock asks for it once when the server refused
     * the page's token (the session lost it: a new sign-in, or a parallel request that saved an older copy of an
     * unlocked session) and retries; `userUuid` lets the page see that someone else signed in meanwhile (it must
     * reload). Read from the current request's session on every call, never kept: nothing survives the request in a
     * long-running worker. Same-origin JSON (a cross-site page cannot read it: never enable credentialed CORS on the
     * chat prefix), `nosniff`, never cached.
     *
     * @return JsonResponse `{csrf, userUuid}`
     */
    #[Route('/csrf', name: 'csrf', methods: ['GET'])]
    public function csrf(): JsonResponse
    {
        $user    = $this->reader();
        $manager = $this->container->get('security.csrf.token_manager');
        assert($manager instanceof CsrfTokenManagerInterface);

        return new JsonResponse(['csrf' => $manager->getToken(self::CSRF_ID)->getValue(), 'userUuid' => $user->getChatPublicId()], Response::HTTP_OK, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Tab heartbeat; answers who of the caller's direct contacts is online (reciprocal opt-out), what status each
     * shows, and the caller's own status (a status that expired went back to available).
     *
     * @param Request $request JSON body `{visible, idle}` (`idle`: no input in any tab for the auto-away delay)
     *
     * @return JsonResponse `{online, statuses, me}` public ids of online peers, `{status, text, emoji}` by public id, own status
     */
    #[Route('/presence', name: 'presence', methods: ['POST'])]
    public function presence(Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $payload = $this->payload($request);
        $this->presence->heartbeat($user, true === ($payload['visible'] ?? false), true === ($payload['idle'] ?? false));
        $shows    = $this->showsPresence($user);
        $online   = [];
        $statuses = [];
        foreach ($this->presence->statusOf($this->directPeers($user)) as $publicId => $status) {
            if ($shows && $status['online']) {
                $online[] = $publicId;
            }
            $statuses[$publicId] = ChatPresence::forViewer($status, $shows);
        }

        return $this->json(['online' => $online, 'statuses' => (object) $statuses, 'me' => $this->settings->forUser($user)->statusView($this->clock->now())]);
    }

    /**
     * Sets the caller's chat status from the dock or the chat page: available, busy, away, dnd (no sounds, buzz or
     * push) or invisible (offline to everyone), an optional custom text (at most 80 characters) and emoji, and when it
     * clears itself. Direct contacts get the change live (an invisible user is offline to them, without text).
     *
     * @param Request $request JSON body `{status, text?, emoji?, clearAfter?}` (`clearAfter`: never, 30m, 1h, 2h, 4h, today, week)
     *
     * @return JsonResponse `{status: {status, text, emoji, expiresAt}}`
     */
    #[Route('/status', name: 'status', methods: ['POST'])]
    public function status(Request $request): JsonResponse
    {
        $user        = $this->writer($request);
        $payload     = $this->payload($request);
        $now         = $this->clock->now();
        $preferences = $this->settings->forUser($user);
        $text        = $payload['text'] ?? null;
        $emoji       = $payload['emoji'] ?? null;
        $after       = $payload['clearAfter'] ?? 'never';
        try {
            if (!is_string($payload['status'] ?? null) || !is_string($after) || ($text !== null && !is_string($text)) || ($emoji !== null && !is_string($emoji))) {
                throw new InvalidArgumentException('invalid_status');
            }
            // @igor-ignore - the caller's own settings row (a Doctrine entity), not a shared worker service.
            $preferences->setStatus($payload['status'], $text, $emoji, ChatUserSettings::statusExpiry($after, $now));
        } catch (InvalidArgumentException) {
            throw new ChatApiException('invalid_status', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->settings->save($preferences);
        $own     = $preferences->statusView($now);
        $visible = ChatPresence::forViewer($this->presence->statusOf([$user])[$user->getChatPublicId()] ?? null, true);
        $this->notifier->statusChanged($user, $visible, $own, $this->directPeers($user));

        return $this->json(['status' => $own]);
    }

    /**
     * 1.11: the caller's automatic reply — on / off, the Markdown text (at most 500 characters), when it applies
     * (`status`: while away, busy or in do not disturb; `range`: between `from` and `until`, ISO 8601) and whether it
     * also answers @mentions in channels.
     *
     * @param Request $request JSON body `{enabled, text, when, from?, until?, mentions}`
     *
     * @return JsonResponse `{autoReply}`
     */
    #[Route('/auto-reply', name: 'auto_reply', methods: ['POST'])]
    public function autoReply(Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $payload = $this->payload($request);
        $mine    = $this->settings->forUser($user);
        $date    = static function (mixed $value): ?DateTimeImmutable {
            if (!is_string($value) || $value === '') {
                return null;
            }
            $parsed = date_create_immutable($value);

            return $parsed === false ? null : $parsed;
        };
        $text = $payload['text'] ?? null;
        $when = $payload['when'] ?? 'status';
        try {
            if (($text !== null && !is_string($text)) || !is_string($when)) {
                throw new InvalidArgumentException('invalid_auto_reply');
            }
            // 2.16 (audit ZJK-1): an automatic reply holds no typed card (it would be posted under the person's name in
            // any conversation, without asking canShare() there; bot-only types never). Checked again when it is posted.
            if ($text !== null && $this->references->cardTokens($text) !== []) {
                throw new ChatApiException(ChatReferences::CARD_NOT_ALLOWED, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            // @igor-ignore - the caller's own settings row (a Doctrine entity), not a shared worker service.
            $mine->setAutoReply(true === ($payload['enabled'] ?? false), $text, $when, $date($payload['from'] ?? null), $date($payload['until'] ?? null), true === ($payload['mentions'] ?? false));
        } catch (InvalidArgumentException) {
            throw new ChatApiException('invalid_auto_reply', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->settings->save($mine);

        return $this->json(['autoReply' => $mine->autoReplyView()]);
    }

    /**
     * 1.11: the caller's quick replies (snippets), by title.
     *
     * @return JsonResponse `{quickReplies: list<{id, title, body}>}`
     */
    #[Route('/quick-replies', name: 'quick_replies', methods: ['GET'])]
    public function quickReplies(): JsonResponse
    {
        $user = $this->reader();

        return $this->json(['quickReplies' => array_map(static fn (ChatQuickReply $reply): array => $reply->toArray(), $this->quickReplies?->forUser($user) ?? [])]);
    }

    /**
     * 1.11: saves a new quick reply (at most 50 per person; title ≤ 80, text ≤ 2000 characters).
     *
     * @param Request $request JSON body `{title, body}`
     *
     * @return JsonResponse `{quickReply}` with status 201
     */
    #[Route('/quick-replies', name: 'quick_reply_create', methods: ['POST'])]
    public function createQuickReply(Request $request): JsonResponse
    {
        $user = $this->writer($request);
        $this->deny(count($this->quickReplies?->forUser($user) ?? []) >= ChatQuickReply::MAX_PER_USER, 'too_many_quick_replies', Response::HTTP_UNPROCESSABLE_ENTITY);
        $payload = $this->payload($request);
        try {
            $reply = new ChatQuickReply($user, $this->text($payload, 'title'), $this->text($payload, 'body'), $this->clock->now());
        } catch (InvalidArgumentException) {
            throw new ChatApiException('invalid_quick_reply', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->quickReplies?->save($reply);

        return $this->json(['quickReply' => $reply->toArray()], Response::HTTP_CREATED);
    }

    /**
     * 1.11: changes (`PATCH {title, body}`) or deletes (`DELETE`) one of the caller's quick replies (others' → 404).
     *
     * @param int $id Quick reply id
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{quickReply}` or `{deleted: true}`
     */
    #[Route('/quick-replies/{id}', name: 'quick_reply', requirements: ['id' => '\d+'], methods: ['PATCH', 'DELETE'])]
    public function quickReply(int $id, Request $request): JsonResponse
    {
        $user  = $this->writer($request);
        $reply = $this->quickReplies?->findOwned($user, $id);
        $this->deny(!$reply instanceof ChatQuickReply, 'not_found', Response::HTTP_NOT_FOUND);
        assert($reply instanceof ChatQuickReply);
        if ($request->isMethod('DELETE')) {
            $this->quickReplies?->remove($reply);

            return $this->json(['deleted' => true]);
        }
        $payload = $this->payload($request);
        try {
            $reply->change($this->text($payload, 'title'), $this->text($payload, 'body'));
        } catch (InvalidArgumentException) {
            throw new ChatApiException('invalid_quick_reply', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->quickReplies?->save($reply);

        return $this->json(['quickReply' => $reply->toArray()]);
    }

    /**
     * Changes one chat preference of the caller (sounds, volume, buzz, opening the dock, send key, push preview,
     * presence, e-mail digest); the caller's other tabs apply it live.
     *
     * @param Request $request JSON body `{key, value}` (key: ChatUserSettings::PREFERENCE_KEYS)
     *
     * @return JsonResponse `{prefs}` every preference after the change
     */
    #[Route('/settings', name: 'settings', methods: ['POST'])]
    public function settings(Request $request): JsonResponse
    {
        $user    = $this->writer($request);
        $payload = $this->payload($request);
        $mine    = $this->settings->forUser($user);
        try {
            $mine->applyPreference(is_string($payload['key'] ?? null) ? $payload['key'] : '', $payload['value'] ?? null);
        } catch (InvalidArgumentException) {
            throw new ChatApiException('invalid_setting', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->settings->save($mine);
        // 1.35: stopping to share read times deletes the stored ones in the same flush (ChatReadTimesOptOutListener).
        $preferences = $mine->preferences();
        $this->notifier->preferencesChanged($user, $preferences);

        return $this->json(['prefs' => $preferences]);
    }

    /**
     * "Is typing" — ephemeral, never stored.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{ok: true}`, also when the ping is dropped by the rate limiter
     */
    #[Route('/conversations/{uuid}/typing', name: 'typing', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function typing(string $uuid, Request $request): JsonResponse
    {
        $user = $this->chatUser();
        $this->checkCsrf($request);
        // Limiter before the voter: over the limit the ping is dropped without touching the database.
        if (!$this->typingLimiter->create('nowo_chat_typing_' . $user->getChatPublicId())->consume()->isAccepted()) {
            return $this->json(['ok' => true]);
        }
        $conversation = $this->find($uuid, ChatVoter::SEND);
        $this->notifier->typing($conversation, $user);

        return $this->json(['ok' => true]);
    }

    /**
     * Buzz: direct conversations only, one per conversation and sender per interval, capped per minute.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{message}` (the buzz) with status 201
     */
    #[Route('/conversations/{uuid}/buzz', name: 'buzz', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function buzz(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->writer($request);
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $this->deny(!$this->isGranted(ChatVoter::SEND, $conversation), 'read_only', Response::HTTP_FORBIDDEN);
        // A buzz is a person-to-person nudge: never a channel- or support-wide alarm.
        $this->deny(!$conversation->isDirect(), 'buzz_direct_only', Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->deny(
            !$this->buzzGlobalLimiter->create('nowo_chat_buzz_global_' . $user->getChatPublicId())->consume()->isAccepted()
            || !$this->buzzLimiter->create('nowo_chat_buzz_' . $user->getChatPublicId() . '_' . $conversation->getUuid())->consume()->isAccepted(),
            'buzz_too_soon',
            Response::HTTP_TOO_MANY_REQUESTS,
        );

        return $this->json(['message' => $this->presenter->message($this->chat->buzz($user, $conversation), $user)], Response::HTTP_CREATED);
    }

    /**
     * A support agent marks a support thread resolved (the owner's next message reopens it).
     *
     * @param string $uuid Support thread uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/conversations/{uuid}/resolve', name: 'resolve', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function resolve(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->writer($request);
        $conversation = $this->find($uuid, ChatVoter::RESOLVE);
        // 2.37 (audit ZOZ-L2): a ticket's button is a status change on its locked row (line, ticket events), only from
        // open or waiting, the status the button is offered for; other support threads: ChatService, locked the same way.
        if ($conversation->isTicket()) {
            $this->tickets->changeStatus($user, $conversation, SupportStatus::Resolved, true, onlyFrom: [SupportStatus::Open, SupportStatus::Waiting]);
        } else {
            $this->chat->resolveSupport($user, $conversation);
        }

        return $this->json(['conversation' => $this->present($conversation, $user)]);
    }

    /**
     * A support agent reopens a resolved support thread.
     *
     * @param string $uuid Support thread uuid
     * @param Request $request The request (CSRF header)
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/conversations/{uuid}/reopen', name: 'reopen', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function reopen(string $uuid, Request $request): JsonResponse
    {
        $user         = $this->writer($request);
        $conversation = $this->find($uuid, ChatVoter::RESOLVE);
        // 2.37 (audit ZOZ-L2): as resolve(), only from resolved.
        if ($conversation->isTicket()) {
            $this->tickets->changeStatus($user, $conversation, SupportStatus::Open, true, onlyFrom: [SupportStatus::Resolved]);
        } else {
            $this->chat->reopenSupport($user, $conversation);
        }

        return $this->json(['conversation' => $this->present($conversation, $user)]);
    }

    /**
     * Chat data is private and changes constantly: never cached by the browser, a proxy or a service worker.
     *
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $context
     */
    protected function json(mixed $data, int $status = 200, array $headers = [], array $context = []): JsonResponse
    {
        $response = new JsonResponse($data, $status, $headers);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @param array<string, array{online: bool, appOpen: bool, status: string, text: string|null, emoji: string|null}>|null $presence precomputed by the list endpoint
     *
     * @return array<string, mixed>
     */
    private function present(ChatConversation $conversation, ChatUserInterface $user, ?ChatUserInterface $peer = null, int $unread = 0, ?ChatMessage $last = null, ?array $presence = null): array
    {
        $peer ??= $this->access->directPeer($conversation, $user);
        $status = null;
        if ($peer instanceof ChatUserInterface) {
            $presence ??= $this->presence->statusOf([$peer]);
            $status = ChatPresence::forViewer($presence[$peer->getChatPublicId()] ?? null, $this->showsPresence($user));
        }

        $summary = $this->presenter->conversation(
            $conversation,
            $user,
            $peer,
            $conversation->isChannel() ? $this->access->channel((string) $conversation->getChannelKey()) : null,
            $this->isGranted(ChatVoter::SEND, $conversation),
            $unread,
            $last,
            $this->access->isSupportAgent($user),
            $status !== null && $status['status'] !== 'offline',
            $status,
        );
        $summary['canPin'] = $this->access->canPin($conversation, $user);
        // 2.19 (spec 010, Beacon condition 1): `{uuid, visibility, archived, myRole}` of a ChatKit-owned channel, else null.
        $summary['channel'] = $conversation->isChannel() ? $this->ownedChannels?->blockFor($conversation, $user) : null;
        if ($conversation->isSupportDraft() && $this->owns($conversation, $user)) {
            // The requester's draft: the topic question (or "continue or new?") and their earlier tickets.
            $summary['intake'] = $this->tickets->intake($user);
        }

        return $summary;
    }

    /**
     * 2.23.1: the channel keys of the channel conversations of a list.
     *
     * @param list<ChatConversation> $conversations The conversations
     *
     * @return list<string>
     */
    private function channelKeysOf(array $conversations): array
    {
        $keys = [];
        foreach ($conversations as $conversation) {
            if ($conversation->isChannel()) {
                $keys[] = (string) $conversation->getChannelKey();
            }
        }

        return $keys;
    }

    /** Whether the user is the requester of the support conversation. */
    private function owns(ChatConversation $conversation, ChatUserInterface $user): bool
    {
        return $conversation->isSupport() && ChatUserReferences::same($conversation->getSupportOwner(), $user);
    }

    /** A support conversation the caller may view (anything else → 404). */
    private function findSupport(string $uuid): ChatConversation
    {
        $conversation = $this->find($uuid, ChatVoter::VIEW);
        $this->deny(!$conversation->isSupport(), 'not_found', Response::HTTP_NOT_FOUND);

        return $conversation;
    }

    /**
     * @return array{pins: list<array<string, mixed>>, canPin: bool}
     */
    private function pinsOf(ChatConversation $conversation, ChatUserInterface $user): array
    {
        $pinned = $this->messages->findPinned($conversation);
        $this->presenter->primeAvatars(array_map(static fn (ChatMessage $message): ?ChatUserInterface => $message->getAuthor(), $pinned));
        $this->presenter->primeAuthorBadges($pinned);

        $files = $this->files($pinned);

        return [
            'pins'   => array_map(fn (ChatMessage $message): array => $this->presenter->message($message, $user, [], null, false, $this->filesOf($files, $message)), $pinned),
            'canPin' => $this->access->canPin($conversation, $user),
        ];
    }

    /**
     * 2.24: the first LIST_LIMIT conversations in the host's web context (ChatWebContextResolverInterface) and the ones
     * it hides (audit ZMM-L1: the caller read up to ChatWebContext::SCAN_MAX rows with a context); without a context
     * every conversation is shown.
     *
     * @param string|null $context ChatWebContext::keyFor()
     * @param list<ChatConversation> $list Conversations the user may read, newest activity first
     *
     * @return array{list<ChatConversation>, list<ChatConversation>} shown, hidden
     */
    private function inWebContext(ChatUserInterface $user, ?string $context, array $list): array
    {
        if ($context === null || !$this->webContext instanceof ChatWebContext) {
            return [$list, []];
        }
        [$shown, $hidden] = $this->webContext->split($user, $context, $list);

        return [array_slice($shown, 0, self::LIST_LIMIT), $hidden];
    }

    /**
     * Conversations of the list the user closed and that stay closed now, and (1.24) those muted now, in one query.
     *
     * @param list<int> $ids Conversation ids
     *
     * @return array{array<int, true>, array<int, DateTimeImmutable>} conversation id => closed, conversation id => mute end
     */
    private function participantStates(ChatUserInterface $user, array $ids): array
    {
        $now    = $this->clock->now();
        $closed = [];
        $muted  = [];
        foreach ($this->participants->findForUser($user, $ids) as $id => $participant) {
            if ($participant->isArchived($now)) {
                $closed[$id] = true;
            }
            $mutedUntil = $participant->getMutedUntil();
            if ($mutedUntil instanceof DateTimeImmutable && $participant->isMuted($now)) {
                $muted[$id] = $mutedUntil;
            }
        }

        return [$closed, $muted];
    }

    /**
     * People with a direct conversation with the user, still reachable.
     *
     * @return list<ChatUserInterface>
     */
    private function directPeers(ChatUserInterface $user): array
    {
        $peerIds = $this->conversations->findDirectPeerIds($user);

        return array_values(array_filter($peerIds === [] ? [] : $this->access->usersByIds($peerIds), $this->access->isReachable(...)));
    }

    /** Reciprocal: hiding your own presence also hides everyone else's. */
    private function showsPresence(ChatUserInterface $user): bool
    {
        return $this->settings->forUser($user)->isPresenceVisible();
    }

    /**
     * Read cursors of people who can still see the conversation (former members and unreachable accounts are
     * left out).
     *
     * @return list<ChatParticipant>
     */
    private function currentReaders(ChatConversation $conversation, ChatUserInterface $user): array
    {
        $allowed = [];
        foreach ($this->recipients->of($conversation) as $recipient) {
            $allowed[(string) ChatUserReferences::key($recipient)] = true;
        }

        return array_values(array_filter(
            $this->participants->findReaders($conversation, $user),
            static fn (ChatParticipant $participant): bool => isset($allowed[(string) ChatUserReferences::key($participant->getUser())]),
        ));
    }

    /**
     * @return array<string, list<string>>
     */
    private function reactionsOf(ChatMessage $message): array
    {
        return $this->reactions->summaryFor([(int) $message->getId()])[(int) $message->getId()] ?? [];
    }

    private function chatUser(): ChatUserInterface
    {
        $user = $this->getUser();
        $user = $this->currentUser instanceof ChatCurrentUserPort ? $this->currentUser->resolve($user) : $user;
        $this->deny(!$user instanceof ChatUserInterface || !$this->access->isReachable($user), 'unauthorized', Response::HTTP_UNAUTHORIZED);
        assert($user instanceof ChatUserInterface);

        return $user;
    }

    /** Signed-in user within the read budget. */
    private function reader(): ChatUserInterface
    {
        $user = $this->chatUser();
        $this->deny(!$this->readLimiter->create('nowo_chat_read_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);

        return $user;
    }

    /** Signed-in user with a valid CSRF header, within the action budget. */
    private function writer(Request $request): ChatUserInterface
    {
        $user = $this->chatUser();
        $this->checkCsrf($request);
        $this->deny(!$this->actionLimiter->create('nowo_chat_action_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);

        return $user;
    }

    private function checkCsrf(Request $request): void
    {
        $this->deny(!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-TOKEN', '')), 'invalid_csrf', Response::HTTP_FORBIDDEN);
    }

    /**
     * 1.33: a request sent by another site is refused (403 `cross_origin`). The browser's `Sec-Fetch-Site` decides when
     * it is sent (`same-origin` only); `Origin` is compared with this host only without it (audit SQ-L2: behind a proxy
     * that terminates TLS without `trusted_proxies`, the scheme seen here differs from the browser's). A client sending
     * neither header (no browser) still needs the CSRF header.
     */
    private function sameOrigin(Request $request): void
    {
        $site   = $request->headers->get('Sec-Fetch-Site');
        $origin = $request->headers->get('Origin');
        $this->deny(
            $site !== null ? $site !== 'same-origin' : $origin !== null && $origin !== $request->getSchemeAndHttpHost(),
            'cross_origin',
            Response::HTTP_FORBIDDEN,
        );
    }

    /**
     * The conversation whose uuid is exactly `$uuid` (house rule LQ: looked up in SQL, re-checked byte for byte in PHP, so
     * a folding collation never hands back a look-alike); null when unknown or answered with a look-alike.
     */
    private function conversationByUuid(string $uuid): ?ChatConversation
    {
        $conversation = $uuid === '' ? null : $this->conversations->findOneByUuid($uuid);

        return $conversation instanceof ChatConversation && $conversation->getUuid() === $uuid ? $conversation : null;
    }

    /**
     * The user whose public id is exactly `$publicId` (house rule LQ: the directory's answer is kept only when its public
     * id is the one asked for, byte for byte, so a directory that folds case, accents or padding never hands back a
     * look-alike); null when empty, unknown or answered with a look-alike — one answer for all of them.
     */
    private function userByPublicId(string $publicId): ?ChatUserInterface
    {
        $user = $publicId === '' ? null : $this->directory->findByPublicId($publicId);

        return $user instanceof ChatUserInterface && $user->getChatPublicId() === $publicId ? $user : null;
    }

    /** Unknown, foreign or forbidden → 404 (never 403, so UUIDs cannot be probed). */
    private function find(string $uuid, string $attribute): ChatConversation
    {
        $conversation = $this->conversationByUuid($uuid);
        if (!$conversation instanceof ChatConversation || !$this->isGranted($attribute, $conversation)) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }

        return $conversation;
    }

    private function findMessage(string $uuid, string $messageUuid, string $attribute): ChatMessage
    {
        $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
        if (!$message instanceof ChatMessage || !$this->isGranted($attribute, $message)) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }

        return $message;
    }

    /**
     * 2.45 (C6, C7): 409 with `$code` for a history row of a conversation the caller may read (anything else goes on to
     * the action's own rule).
     */
    private function refuseHistory(string $uuid, string $messageUuid, string $code): void
    {
        $message = $this->messages->findOneInConversation($this->find($uuid, ChatVoter::VIEW), $messageUuid);
        $this->deny($message instanceof ChatMessage && $message->isHistory(), $code, Response::HTTP_CONFLICT);
    }

    /** 1.36: threads (404 when they are off). */
    private function threadsOn(): ChatThreads
    {
        $threads = $this->threads;
        $this->deny($threads?->enabled() !== true, 'not_found', Response::HTTP_NOT_FOUND);
        assert($threads instanceof ChatThreads);

        return $threads;
    }

    /** 1.36: the required `Idempotency-Key` (400 when missing or malformed). */
    private function idempotencyKey(Request $request): string
    {
        $key = $request->headers->get(ChatIdempotency::HEADER);
        $this->deny($key === null || !$this->idempotency instanceof ChatIdempotency, 'idempotency_key_required', Response::HTTP_BAD_REQUEST);
        $this->deny(!ChatIdempotency::isValidKey($key) || ChatIdempotency::isClientKey((string) $key), 'idempotency_key_invalid', Response::HTTP_BAD_REQUEST);

        return (string) $key;
    }

    /**
     * 1.36: the viewer's thread summaries of a page, with the newest repliers' pictures.
     *
     * @param list<ChatMessage> $page
     *
     * @return array<string, array{count: int, lastReplyAt: string|null, unread: bool, following: bool, repliers: list<array{uuid: string, name: string, initials: string, avatarUrl: string|null}>}>
     */
    private function threadSummaries(ChatUserInterface $user, array $page): array
    {
        $summaries = $this->threads?->summaries($user, $page) ?? [];
        $people    = [];
        foreach ($summaries as $summary) {
            $people = [...$people, ...$summary['repliers']];
        }
        $this->presenter->primeAvatars($people);

        return array_map(fn (array $summary): array => ['repliers' => array_map(fn (ChatUserInterface $person): array => [
            'uuid'      => $person->getChatPublicId(),
            'name'      => $person->getChatDisplayName(),
            'initials'  => $person->getChatInitials(),
            'avatarUrl' => $this->presenter->avatarUrl($person),
        ], $summary['repliers'])] + $summary, $summaries);
    }

    /** 1.35: the message menu's actions (404 when the application built the controller without them). */
    private function menu(): ChatMessageActions
    {
        $this->deny(!$this->menu instanceof ChatMessageActions, 'not_found', Response::HTTP_NOT_FOUND);
        assert($this->menu instanceof ChatMessageActions);

        return $this->menu;
    }

    /**
     * 2.7: the files of these messages in one query; null while attachments are off (no `attachments` key).
     *
     * @param list<ChatMessage> $messages
     *
     * @return array<int, list<array<string, mixed>>>|null
     */
    private function files(array $messages): ?array
    {
        return $this->attachmentViews?->stubs($messages);
    }

    /**
     * @param array<int, list<array<string, mixed>>>|null $files
     *
     * @return list<array<string, mixed>>|null
     */
    private function filesOf(?array $files, ChatMessage $message): ?array
    {
        return $files === null ? null : $files[(int) $message->getId()] ?? [];
    }

    /**
     * 2.7: the `attachments` field of a send: a list of at most 20 uuids; [] when absent; null when malformed.
     *
     * @return list<string>|null
     */
    private function attachmentUuids(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > 20) {
            return null;
        }
        $uuids = [];
        foreach ($value as $uuid) {
            if (!is_string($uuid) || preg_match('/^' . self::UUID . '\z/', $uuid) !== 1) {
                return null;
            }
            $uuids[$uuid] = $uuid;
        }

        return array_values($uuids);
    }

    private function deny(bool $condition, string $error, int $status): void
    {
        if ($condition) {
            throw new ChatApiException($error, $status);
        }
    }

    /**
     * A string field of the JSON body ('' when missing or not a string).
     *
     * @param array<string, mixed> $payload
     */
    private function text(array $payload, string $key): string
    {
        $value = $payload[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * JSON body, bounded (oversized or malformed bodies count as empty).
     *
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        if ((int) $request->headers->get('Content-Length', '0') > self::MAX_JSON_BODY_BYTES) {
            return [];
        }
        $content = $request->getContent();
        if (strlen($content) > self::MAX_JSON_BODY_BYTES) {
            return [];
        }
        try {
            $decoded = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
