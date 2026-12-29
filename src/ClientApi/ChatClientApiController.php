<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Closure;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentDownloads;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentOptions;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentPreviews;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentRefused;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentTypes;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentViews;
use Nowo\ChatKitBundle\Card\ChatCards;
use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\Contract\ChatClientContextPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatLinkPreviewProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Controller\ChatApiController;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatIdempotencyKey;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageMention;
use Nowo\ChatKitBundle\Entity\ChatQuickReply;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Link\ChatLinkUrls;
use Nowo\ChatKitBundle\LinkPreview\NullLinkPreviewProvider;
use Nowo\ChatKitBundle\Model\ChatAttachmentUrl;
use Nowo\ChatKitBundle\Model\ChatAttachmentView;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientContext;
use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatLinkPreview;
use Nowo\ChatKitBundle\Model\ChatReference;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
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
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatChannelConversations;
use Nowo\ChatKitBundle\Service\ChatEditHistory;
use Nowo\ChatKitBundle\Service\ChatForwarder;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Sidebar\ChatSidebar;
use Nowo\ChatKitBundle\Support\ChatEmojiCatalog;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;
use Nowo\ChatKitBundle\WebUrl\ChatWebUrls;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

use function array_chunk;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_sum;
use function array_values;
use function assert;
use function count;
use function hash;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function max;
use function mb_check_encoding;
use function mb_scrub;
use function mb_strlen;
use function mb_strtolower;
use function mb_substr;
use function min;
use function preg_match;
use function str_contains;
use function strlen;
use function strnatcasecmp;
use function trim;
use function usort;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;
use const UPLOAD_ERR_FORM_SIZE;
use const UPLOAD_ERR_INI_SIZE;

/**
 * 2.4 (client API v1, Beacon Desktop BD-2): the versioned, stateless client API of the chat for native clients, at
 * `<client_api.prefix>/chat/v1` (D-20261110-04; the full path is the container parameter
 * `nowo_chat_kit.client_api.v1_path_prefix`). Bearer only: no session, no cookie, no CSRF (the token is not an ambient
 * credential). Read-only in v1, plus the reader's own read marks (scope `chat:read`, Q-BD-8). Every request goes through
 * ChatClientApiGuard (budgets, token, scope, context); every conversation and message goes through the same access rules
 * as the web UI (ChatVoter::decide() for the token's person, ChatAccess), then through the host's context policy.
 * Unknown, foreign or out-of-context uuids answer 404, never 403. Message bodies are structured tokens, never HTML
 * (Q-BD-16), with #references and link previews resolved for the reader (R2). Responses are never cached. Stateless: the
 * principal and the context live in the request attributes only (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientApiController
{
    /** The API version of this controller. */
    public const int VERSION = 1;

    public const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** Conversations per page by default, and at most. */
    public const int CONVERSATIONS_PAGE     = 50;
    public const int CONVERSATIONS_PAGE_MAX = 100;

    /** Messages per page by default, and at most. */
    public const int MESSAGES_PAGE     = 30;
    public const int MESSAGES_PAGE_MAX = 100;

    /** Values of `mentionAll`. */
    public const array MENTION_ALL = ['channel', 'here'];

    /** 2.31: longest `q` of the conversation list (characters). */
    public const int LIST_SEARCH_MAX = 100;

    /** Conversations the first page reads to count `unreadTotal` (the most recent ones). */
    public const int UNREAD_SCAN = 200;

    /** 2.33: conversations the forward picker reads without a context (the dock's list limit). */
    public const int FORWARD_SCAN = 50;

    /** 2.34: conversations "Close all read" reads without a context (the dock's list limit). */
    public const int CLOSE_READ_SCAN = 50;

    /** Link previews per message (as the dock) and per response; the provider takes 10 URLs per call. */
    public const int PREVIEWS_PER_MESSAGE = 3;
    public const int PREVIEWS_MAX         = 30;

    /** 2.13: mentions per page by default, and at most. */
    public const int MENTIONS_PAGE     = 30;
    public const int MENTIONS_PAGE_MAX = 100;

    /** 2.13: the only field of a mute body (`POST conversations/{uuid}/mute`). */
    public const array MUTE_FIELDS = ['minutes'];

    /** Lifetime of a realtime subscriber token, as the web UI's. */
    public const string REALTIME_TTL = '+15 minutes';

    private const int MAX_JSON_BODY_BYTES = 4096;

    /**
     * 2.5: largest JSON body of a write: a text of ChatMessage::MAX_LENGTH characters fits even fully `\uXXXX`-escaped
     * (12 bytes per non-BMP character: 48 000), with room for the key and braces (audit ZCG-I3).
     */
    private const int MAX_WRITE_BODY_BYTES = 49_152;

    /** 2.5: the fields a write body may hold (`text`); 2.6 adds typed card references (see docs/API.md, "Writes"). */
    public const array WRITE_FIELDS = ['text'];

    /** 2.5: the write codes of the service, as the client API answers them (422). */
    private const array WRITE_ERRORS = [
        'empty'                => 'empty_text',
        'too_long'             => 'text_too_long',
        'invalid_link'         => 'invalid_link',
        'reaction'             => 'invalid_reaction',
        'not_threadable'       => 'not_threadable',
        'idempotency_mismatch' => 'idempotency_mismatch',
        // 2.42 (spec 027): rights or the option changed after `canBroadcast` was read.
        'broadcast_not_allowed' => 'broadcast_not_allowed',
        // 2.6 (spec 259)
        ChatReferences::CARD_NOT_ALLOWED => ChatReferences::CARD_NOT_ALLOWED,
        ChatReferences::INVALID_CARDS    => ChatReferences::INVALID_CARDS,
    ];

    /** 2.7 (spec 259): the write field of a send that lists the files (`me.features.attachments`). */
    public const string ATTACHMENTS_FIELD = 'attachments';

    /** 2.6: the extra write field of a send or a thread reply while card providers exist (`me.features.cards`). */
    public const string CARDS_FIELD = 'cards';

    /**
     * @param string $realtimeEvents `full` or `ids` (the profile's `realtime_events`): what hub events carry
     * @param ChatThreads|null $threads Thread reads (`message_menu.threads`); null or off: the thread route answers 404
     * @param ChatIdempotency|null $idempotency 2.5: the `Idempotency-Key` of the writes; null: no write route
     * @param list<string> $acceptedReactions 2.5: every emoji the server accepts as a reaction (`me.reactions.accepted`)
     * @param list<string> $quickReactions 2.5: the configured `reactions` (`me.reactions.quick`)
     * @param ChatReferences|null $references 2.6: typed cards of a page rendered in one batch, the `cards` write field
     * @param ChatCards|null $cards 2.6 (spec 259): typed cards and composer actions
     * @param ChatAttachments|null $attachments 2.7 (spec 259): attachments; null while they are off
     * @param ChatAttachmentViews|null $attachmentViews 2.7: the files of presented messages
     * @param ChatAttachmentDownloads|null $downloads 2.7: the signed downloads
     * @param ChatAttachmentOptions|null $attachmentOptions 2.7: the limits (`me.limits.attachments`)
     * @param ChatAttachmentTypes|null $attachmentTypes 2.7: the allowed kinds and extensions
     * @param RateLimiterFactoryInterface|null $uploadLimiter 2.7: uploads per person and minute (shared with the dock)
     * @param RateLimiterFactoryInterface|null $bytesLimiter 2.7: uploaded KiB per person and hour (shared with the dock)
     * @param ChatAttachmentPreviews|null $previews 2.12: `urls.preview` and `preview` of the files (one batch per page)
     * @param ChatLinkUnfurls|null $unfurls 2.12: link cards (`features.unfurls`)
     * @param RateLimiterFactoryInterface|null $referenceLimiter 2.13: #reference searches per person (shared with the web UI)
     * @param ChatMessageMentionRepository|null $mentions 2.13: the mentions feed (`features.mentions`)
     * @param ChatNotifier|null $notifier 2.13: the caller's other tabs and devices refresh their list after a mute
     * @param bool|null $linksTab 2.14: `me.features.links` (the links route's own rule); null: the same rule from
     *                            $links and `files_tab` (without $links: `files_tab` only)
     * @param ChatLinks|null $links 2.14: `links.enabled`, for the fallback of `me.features.links` when $linksTab is null
     * @param ChatWebUrls|null $webUrls 2.18: `webUrl` of conversations, messages and threads (null without it)
     * @param ChatChannelConversations|null $channelConversations 2.18.1: creates the missing rows of the user's channels before the list
     * @param ChatChannels|null $ownedChannels 2.19: ChatKit-owned channels (`me.features.channelManagement`, the `channel` block)
     * @param ChatSidebar|null $sidebar 2.26: `me.preferences.sidebar` with `web_ui.sidebar.state_storage: person`
     * @param ChatClientPeople|null $people 2.28: `me.features.contacts` / `openDirect` (false without it)
     * @param ChatMessageActions|null $menu 2.30: mark unread from a message (`message_menu.mark_unread`); null: 404
     * @param ChatClientCards|null $clientCards 2.30: card actions (`me.features.cardActions`); null: none, and no card
     *                                          lists a `post` / `select` action
     * @param ChatMessageSearch|null $search 2.31: `me.features.search` (`GET search/messages` answers while search is on)
     * @param ChatEditHistory|null $history 2.32: `me.features.editHistory` (`message_menu.edit_history`)
     * @param ChatForwarder|null $forwarder 2.33: `me.features.forward` (`message_menu.forward`); null: no forward
     * @param ChatQuickReplyRepository|null $quickReplies 2.34: `me.features.quickReplies`; null: no quick replies
     * @param int $typingPerMinute 2.34: `me.limits.typingPerMinute` (`limits.typing_per_minute`)
     * @param bool $hostEntries 2.35: `client_api.host_entries` (`me.features.hostEntries` with a card, action or slot provider)
     * @param bool $linkPreviewsEnabled 2.35: `client_api.link_previews` (`me.features.linkPreviews` with a provider)
     * @param bool $support 2.36: `client_api.support` (`me.features.support`)
     * @param bool $supportAgents 2.37: `client_api.support_agents` (`me.features.supportInbox`)
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatAccess $access,
        private ChatVoter $voter,
        private ChatChannelPort $channels,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatParticipantRepository $participants,
        private ChatReactionRepository $reactions,
        private ChatUserSettingsRepository $settings,
        private ChatPresenter $presenter,
        private ChatPresence $presence,
        private ChatRecipients $recipients,
        private ChatServiceInterface $chat,
        private ChatRealtimePort $realtime,
        private ChatLinkPreviewProviderInterface $linkPreviews,
        private ChatMessageTokens $tokens,
        private string $realtimeEvents = 'full',
        private ClockInterface $clock = new Clock(),
        private ?ChatThreads $threads = null,
        private ?ChatIdempotency $idempotency = null,
        private array $acceptedReactions = [],
        private array $quickReactions = [],
        private ?ChatReferences $references = null,
        private ?ChatCards $cards = null,
        private ?ChatAttachments $attachments = null,
        private ?ChatAttachmentViews $attachmentViews = null,
        private ?ChatAttachmentDownloads $downloads = null,
        private ?ChatAttachmentOptions $attachmentOptions = null,
        private ?ChatAttachmentTypes $attachmentTypes = null,
        #[Autowire(service: 'limiter.nowo_chat_attachment_upload')]
        private ?RateLimiterFactoryInterface $uploadLimiter = null,
        #[Autowire(service: 'limiter.nowo_chat_attachment_bytes')]
        private ?RateLimiterFactoryInterface $bytesLimiter = null,
        private ?ChatAttachmentPreviews $previews = null,
        private ?ChatLinkUnfurls $unfurls = null,
        #[Autowire(service: 'limiter.nowo_chat_reference')]
        private ?RateLimiterFactoryInterface $referenceLimiter = null,
        private ?ChatMessageMentionRepository $mentions = null,
        private ?ChatNotifier $notifier = null,
        private ?bool $linksTab = null,
        private ?ChatLinks $links = null,
        private ?ChatWebUrls $webUrls = null,
        private ?ChatChannelConversations $channelConversations = null,
        private ?ChatChannels $ownedChannels = null,
        private ?ChatSidebar $sidebar = null,
        private ?ChatClientPeople $people = null,
        private ?ChatMessageActions $menu = null,
        private ?ChatClientCards $clientCards = null,
        private ?ChatMessageSearch $search = null,
        private ?ChatEditHistory $history = null,
        private ?ChatForwarder $forwarder = null,
        private ?ChatQuickReplyRepository $quickReplies = null,
        private int $typingPerMinute = 30,
        private bool $hostEntries = false,
        private bool $linkPreviewsEnabled = false,
        private bool $support = false,
        private bool $supportAgents = false,
        private bool $skinTones = false,
    ) {
    }

    /**
     * The caller: who they are, the scopes of the token, the context of the request and the contexts they may use, and
     * what the server offers (`features`, `limits`).
     *
     * @param Request $request The request
     *
     * @return JsonResponse `{apiVersion, user, scopes, context, contexts, features, limits, preferences?}` (2.26: `preferences.sidebar` with person storage)
     */
    #[Route('/me', name: 'me', methods: ['GET'])]
    public function me(Request $request): JsonResponse
    {
        $call     = $this->guard->authenticate($request);
        $user     = $call->principal->user;
        $policy   = $this->guard->contexts();
        $contexts = $policy instanceof ChatClientContextPolicyInterface ? $policy->contextsFor($call->principal) : [];
        $this->presenter->primeAvatars([$user]);

        $writes   = $this->writable();
        $threads  = $this->threads instanceof ChatThreads && $this->threads->enabled();
        $contacts = $this->people?->offered($call->contextKey) === true;

        return $this->json([
            'apiVersion' => self::VERSION,
            'user'       => [
                'uuid'      => $user->getChatPublicId(),
                'name'      => $user->getChatDisplayName(),
                'initials'  => $user->getChatInitials(),
                'avatarUrl' => $this->presenter->avatarUrl($user),
            ],
            'scopes'   => $call->principal->scopes,
            'context'  => $call->contextKey,
            'contexts' => array_map(static fn (ChatClientContext $context): array => $context->toArray(), $contexts),
            // 2.38 (spec 023): the conversation kinds the host's client feature policy allows here (lists hold no other).
            'conversationKinds' => $call->features->kinds(),
            // 2.38 (spec 023): each feature is also narrowed by the host's client feature policy (allowedFeatures()).
            'features' => $this->allowedFeatures($call, [
                'realtime'       => $this->realtime->isEnabled(),
                'realtimeEvents' => $this->realtimeEvents,
                // 2.5: the write routes this server offers to a token holding chat:write (false: they answer 404).
                'send'        => $writes,
                'threadReply' => $writes && $threads,
                'reactions'   => $writes,
                'editOwn'     => $writes,
                'deleteOwn'   => $writes,
                // 2.31: GET search/messages (the web's message search in the request's context; `search.enabled`).
                'search' => $this->search?->enabled() === true,
                // 2.31: GET conversations?q= narrows the list as the dock's search box does (title or subtitle).
                'conversationSearch' => true,
                // 2.7 (spec 259): uploads (chat:write), files in messages and signed downloads.
                'attachments' => $this->attachments instanceof ChatAttachments,
                // 2.15.2: a thread reply's `attachments` are accepted (attachments on and `threadReply` true; 2.14.0 ignored them).
                'threadAttachments' => $writes && $threads && $this->attachments instanceof ChatAttachments,
                // 2.42 (spec 027): a thread reply's `broadcast: true` (also sent to the conversation; message_menu.threads.broadcast).
                'threadBroadcast' => $writes && $threads && $this->threads?->broadcastEnabled() === true,
                // 2.6 (spec 259): typed card references in a write body. false: a body holds `text` only.
                'cards' => $this->cardsEnabled(),
                // 2.4.1: whether `POST logout` revokes the token on the server (else the client only forgets it).
                'serverLogout' => $this->guard->revokes(),
                // 2.11: GET notifications/preview/{messageUuid} and POST presence/desktop.
                'notificationPreviews' => true,
                'desktopPresence'      => true,
                // 2.12 (spec 008): `urls.preview` on files, GET conversations/{uuid}/files and /links, link cards.
                'previews' => $this->previews instanceof ChatAttachmentPreviews,
                'filesTab' => $this->attachments instanceof ChatAttachments && $this->attachmentOptions?->filesTab === true,
                'unfurls'  => $this->unfurls instanceof ChatLinkUnfurls,
                // 2.15: DELETE conversations/{uuid}/messages/{messageUuid}/unfurls is offered (unfurls and writes on;
                // the route answers from the same values: 403 feature_disabled to a member while writes are off).
                // Audit ZFV-I3: false for a token without chat:write (it could not call the route).
                'unfurlRemove' => ChatClientFilesController::unfurlRemoveOffered($this->unfurls, $this->guard) && $call->principal->hasScope(ChatClientPrincipal::SCOPE_WRITE),
                // 2.14: GET conversations/{uuid}/links answers (links.enabled and files_tab, attachments on or off).
                'links' => $this->linksTab ?? ($this->links?->isEnabled() !== false && $this->attachmentOptions?->filesTab !== false),
                // 2.13: POST|DELETE conversations/{uuid}/mute (chat:write), GET conversations/{uuid}/members and
                // /references, GET mentions.
                'mute' => $this->guard->writes(),
                // 2.18: POST|DELETE conversations/{uuid}/close (chat:write) and GET conversations?closed=1.
                'close'   => $this->guard->writes(),
                'members' => true,
                // Audit ZEY-I1: true only while the host has at least one reference provider.
                'references' => $this->references?->isEnabled() === true,
                'mentions'   => $this->mentions instanceof ChatMessageMentionRepository,
                // 2.19 (spec 010): the `channels` routes (owned channels on and client writes on) and whether the
                // caller may create a channel in the request's context.
                'channelManagement' => $this->channelManagement(),
                'channelCreate'     => $this->channelManagement() && $this->canCreateChannel($call),
                // 2.21: GET channels (Explore) and POST channels/{key}/join — offered with the other channel routes.
                'channelExplore' => $this->channelManagement(),
                // 2.28: GET contacts and POST direct in this request's context (without one: `client_api.contacts`; in one: only
                // with the host's ChatContextDirectoryInterface; openDirect also needs the writes on and chat:write).
                'contacts'   => $contacts,
                'openDirect' => $contacts && $writes && $call->principal->hasScope(ChatClientPrincipal::SCOPE_WRITE),
                // 2.30: card actions (the switch, a handler, writes and chat:write), mark unread and thread read markers.
                'cardActions' => $this->cardActions($call),
                'markUnread'  => $this->menu?->markUnreadEnabled() === true,
                'threadRead'  => $threads,
                // 2.32 (message tools): message info (`message_menu.message_info`), edit history
                // (`message_menu.edit_history`), the Saved list and save / unsave (`message_menu.save`; the write with
                // `client_api.writes` and chat:write), the pins of a conversation and pin / unpin (writes and chat:write;
                // who may pin where: `canPin` of GET pins), a message's link and the resolution of a link.
                'messageInfo'  => $this->menu?->infoEnabled() === true,
                'editHistory'  => $this->history?->enabled() === true,
                'saved'        => $this->menu?->saveEnabled() === true,
                'save'         => $this->menu?->saveEnabled() === true && $this->offersMessageWrites($call),
                'pins'         => true,
                'pin'          => $this->offersMessageWrites($call),
                'messageLinks' => true,
                // 2.33: GET forward-targets and POST …/forward (`message_menu.forward`, writes on and chat:write).
                'forward' => $this->offersForward($call),
                // 2.34 (the person): GET person always; the person's writes, close-read, typing and buzz with the writes
                // on and chat:write; quick replies while ChatKit's repository is there; the sidebar state with person storage.
                'person'          => true,
                'status'          => $this->offersMessageWrites($call),
                'autoReply'       => $this->offersMessageWrites($call),
                'settings'        => $this->offersMessageWrites($call),
                'quickReplies'    => $this->quickReplies instanceof ChatQuickReplyRepository,
                'quickReplyWrite' => $this->quickReplies instanceof ChatQuickReplyRepository && $this->offersMessageWrites($call),
                'sidebarState'    => $this->sidebar?->storesStateForPerson() === true && $this->offersMessageWrites($call),
                'closeRead'       => $this->offersMessageWrites($call),
                'typing'          => $this->offersMessageWrites($call),
                'buzz'            => $this->offersMessageWrites($call),
                // 2.35 (links and composer): the pinned links (`links.enabled`) and their writes (writes on and
                // chat:write; who may change them where: `canManage` of GET …/pinned-links), the host's link previews
                // (`client_api.link_previews`, off by default, and a ChatLinkPreviewProviderInterface alias) and the host's composer actions and menu entries
                // (`client_api.host_entries`, off by default, and a card, composer action or menu slot provider).
                'pinnedLinks'     => $this->links?->isEnabled() === true,
                'pinnedLinkWrite' => $this->links?->isEnabled() === true && $this->offersMessageWrites($call),
                'linkPreviews'    => $this->linkPreviewsEnabled && !$this->linkPreviews instanceof NullLinkPreviewProvider,
                'hostEntries'     => $this->hostEntries && $this->cards?->hasSlots() === true,
                // 2.36 (own support tickets): the topics and the person's tickets (`client_api.support`, off by default) and
                // the person's support writes (open, topic, resume, reopen: writes on and chat:write).
                'support'      => $this->support,
                'supportWrite' => $this->support && $this->offersMessageWrites($call),
                // 2.37 (the agents' inbox, spec 022): both switches (`client_api.support_agents`, off by default), the
                // token's `chat:support`, and the person is a support agent now; the agent's changes also need the writes
                // on and chat:write.
                'supportInbox'      => $this->offersSupportInbox($call),
                'supportInboxWrite' => $this->offersSupportInbox($call) && $this->offersMessageWrites($call),
                // 2.38 (spec 023): POST conversations/{uuid}/read and GET …/thread, so a policy can name them.
                'readMarks' => true,
                'threads'   => $threads,
            ]),
            'limits' => [
                'conversationsPageMax' => self::CONVERSATIONS_PAGE_MAX,
                'messagesPageMax'      => self::MESSAGES_PAGE_MAX,
                // 2.5: the longest text (characters), the edit/delete window of one's own messages and the longest key.
                'textMaxLength'           => ChatMessage::MAX_LENGTH,
                'editWindowSeconds'       => ChatMessage::EDIT_WINDOW_SECONDS,
                'idempotencyKeyMaxLength' => ChatIdempotencyKey::MAX_KEY_LENGTH,
                // 2.13: the longest timed mute, the people a member search answers and the mentions page.
                'muteMaxMinutes'  => ChatApiController::MAX_MUTE_MINUTES,
                'membersMax'      => ChatApiController::MEMBERS_LIMIT,
                'mentionsPageMax' => self::MENTIONS_PAGE_MAX,
                // 2.28: the most people GET contacts answers.
                'contactsMax' => ChatClientPeople::CONTACTS_MAX,
                // 2.34 (the person): the dock's lengths and counts, and the person's typing budget (shared with the dock).
                'statusTextMaxLength'      => ChatUserSettings::STATUS_TEXT_MAX,
                'statusEmojiMaxLength'     => ChatUserSettings::STATUS_EMOJI_MAX,
                'autoReplyMaxLength'       => ChatUserSettings::AUTO_REPLY_MAX,
                'quickRepliesMax'          => ChatQuickReply::MAX_PER_USER,
                'quickReplyTitleMaxLength' => ChatQuickReply::TITLE_MAX,
                'quickReplyBodyMaxLength'  => ChatQuickReply::BODY_MAX,
                'sidebarStateMaxKeys'      => ChatUserSettings::SIDEBAR_STATE_MAX_KEYS,
                'typingPerMinute'          => $this->typingPerMinute,
                // 2.35 (links and composer): the dock's pinned link lengths and the link preview batch.
                'linkUrlMaxLength'        => ChatLinkUrls::URL_MAX_LENGTH,
                'linkTitleMaxLength'      => ChatLinkUrls::TITLE_MAX_LENGTH,
                'linkPreviewsMax'         => ChatClientLinksController::PREVIEWS_MAX,
                'linkPreviewUrlMaxLength' => ChatClientLinksController::PREVIEW_URL_MAX_LENGTH,
                // 2.36 (own support tickets): the dock's ticket list, the page context the ticket keeps, the topic key.
                'supportTicketsMax'            => ChatClientSupportController::TICKETS_MAX,
                'supportContextUrlMaxLength'   => ChatClientSupportController::CONTEXT_URL_MAX_LENGTH,
                'supportContextLabelMaxLength' => ChatClientSupportController::CONTEXT_LABEL_MAX_LENGTH,
                'supportTopicKeyMaxLength'     => ChatClientSupportController::TOPIC_KEY_MAX_LENGTH,
                // 2.37 (the agents' inbox): the web's inbox page and search, the agent list, the assignee's public id.
                'supportInboxPageMax'         => ChatClientSupportAgentController::PAGE_MAX,
                'supportInboxSearchMaxLength' => ChatClientSupportAgentController::SEARCH_MAX_LENGTH,
                'supportAgentsMax'            => ChatClientSupportAgentController::AGENTS_MAX,
                'supportAssigneeMaxLength'    => ChatClientSupportAgentController::ASSIGNEE_MAX_LENGTH,
            ] + ($this->links instanceof ChatLinks && $this->links->isEnabled() ? [
                // 2.35: the most pinned links of one conversation (`links.max_pinned`, runtime settings).
                'pinnedLinksMax' => $this->links->maxPinned(),
            ] : []) + ($this->offersForward($call) && $this->forwarder instanceof ChatForwarder ? [
                // 2.33: the most targets of one forward (`message_menu.forward.max_targets`, runtime settings).
                'forwardMaxTargets' => $this->forwarder->maxTargets(),
            ] : []) + ($this->attachmentOptions instanceof ChatAttachmentOptions && $this->attachments instanceof ChatAttachments ? ['attachments' => [
                'maxBytes'      => $this->attachmentOptions->now()->effectiveMaxBytes(),
                'maxPerMessage' => $this->attachmentOptions->now()->maxPerMessage,
                'kinds'         => $this->attachmentTypes?->kinds() ?? [],
                'extensions'    => $this->attachmentTypes?->extensions() ?? [],
            ]] : []),
            // 2.5: the reactions a client may set: the quick row and every accepted emoji.
            'reactions' => ['quick' => $this->quickReactions, 'accepted' => $this->acceptedReactions, 'skinTones' => $this->skinTones, 'toneable' => $this->skinTones ? array_values(array_filter($this->acceptedReactions, ChatEmojiCatalog::isModifierBase(...))) : []],
        ] + ($this->sidebar?->storesStateForPerson() === true ? [
            // 2.26 (CK-SLACK-SIDEBAR): the person's folded sidebar sections and Recent / Unread choice (state_storage: person).
            'preferences' => ['sidebar' => $this->settings->forUser($user)->getSidebarState()],
        ] : []));
    }

    /**
     * The caller's conversations in the request's context, newest activity first (`?archived=1`: the ones they closed),
     * a page at a time: follow `nextCursor` until it is null (a page may hold fewer rows than `limit`, or none, when
     * the scanned rows were not visible). The first page (no cursor) also answers `unreadTotal`, muted conversations
     * excluded, counted over the {@see self::UNREAD_SCAN} most recent conversations; later pages answer null.
     *
     * 2.31: `q` keeps only the rows whose title or subtitle holds the text (case-insensitive), the dock's search box rule;
     * the pages, the cursor and `unreadTotal` are those of the list without it.
     *
     * @param Request $request The request (query `archived`, `cursor`, `limit`, `q`)
     *
     * @return JsonResponse `{conversations, nextCursor, unreadTotal, unreadTotalCapped}`
     */
    #[Route('/conversations', name: 'conversations', methods: ['GET'])]
    public function conversations(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        $user = $call->principal->user;
        // 2.18: `closed=1` is the client name of `archived=1` (the caller's closed conversations).
        $archived = $request->query->getBoolean('archived') || $request->query->getBoolean('closed');
        $limit    = $this->limit($request, self::CONVERSATIONS_PAGE, self::CONVERSATIONS_PAGE_MAX);
        $search   = $this->listSearch($request);
        if ($search !== null) {
            // 2.38 (spec 023): the list's search box is a feature of its own (`conversationSearch`).
            $this->guard->requireFeature($request, $call, 'conversationSearch');
        }
        $cursor   = $request->query->get('cursor');
        $position = null;
        if ($cursor !== null) {
            $position = ChatClientCursor::read((string) $cursor);
            $this->deny($position === null, 'invalid_cursor', Response::HTTP_BAD_REQUEST);
        }
        $isAgent  = $this->listsAsAgent($call);
        $channels = $this->channels->channelsFor($user);
        if ($position === null) {
            // 2.18.1: a channel the caller may read is listed before its first message (no participant row needed); only
            // on the first page, so a row created now never lands above a later page's cursor. Audit ZKC-I5 (documented in
            // SECURITY.md): rows may be created for channels outside the token's context; they hold no message and no
            // participant, and the context filter below still hides them from this call.
            $this->channelConversations?->ensure($user, $channels);
        }
        $channelKeys = array_map(static fn (ChatChannel $channel): string => $channel->key, $channels);
        // 2.28: an empty direct conversation is in nobody's list until its first message, on the server (the other person
        // is not told that somebody opened it); left out in SQL, so pages, cursors and the scan stay exact.
        // Audit ZBWv-I2: the first page reads one row more than it counts, so `unreadTotalCapped` is true only when more exist.
        $scan   = $this->conversations->findListForUser($user, $channelKeys, $isAgent, $position === null ? self::UNREAD_SCAN + 1 : $limit + 1, $position[0] ?? null, $position[1] ?? null, false);
        $capped = $position === null ? count($scan) > self::UNREAD_SCAN : null;
        if ($capped === true) {
            $scan = array_slice($scan, 0, self::UNREAD_SCAN);
        }
        $page       = array_slice($scan, 0, $limit);
        $nextCursor = count($scan) > $limit ? ChatClientCursor::after($page[count($page) - 1]) : null;
        // 2.23.1: the ChatKit-owned channels of the list in one query (most are already read by channelsFor()).
        $this->ownedChannels?->owned()->primeKeys(array_map(static fn (ChatConversation $conversation): string => (string) $conversation->getChannelKey(), array_filter($scan, static fn (ChatConversation $conversation): bool => $conversation->isChannel())));

        $visible          = $this->visible($call, $position === null ? $scan : $page);
        $ids              = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $visible);
        $unread           = $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), $ids);
        [$closed, $muted] = $this->participantStates($user, $ids);
        $pageIds          = array_flip(array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $page));
        $rows             = array_values(array_filter(
            $visible,
            static fn (ChatConversation $conversation): bool => isset($pageIds[(int) $conversation->getId()]) && isset($closed[(int) $conversation->getId()]) === $archived,
        ));

        $listed = $this->presentList($call, $rows, $unread, $muted, $archived);
        if ($search !== null) {
            // 2.31: the dock's search box: the title or the subtitle the person sees holds the text.
            $listed = array_values(array_filter($listed, static fn (array $row): bool => str_contains(mb_strtolower((string) $row['title']), $search) || str_contains(mb_strtolower((string) $row['subtitle']), $search)));
        }

        return $this->json([
            'conversations' => $listed,
            'nextCursor'    => $nextCursor,
            // A muted conversation keeps its own unread count but leaves the total (as the web UI).
            'unreadTotal' => $position === null ? array_sum(array_diff_key($unread, $muted)) : null,
            // The total was counted over the UNREAD_SCAN most recent conversations and more exist ("200+").
            'unreadTotalCapped' => $capped,
        ]);
    }

    /**
     * One conversation as the caller sees it, with its member count and what the caller may do (404 when not visible
     * or not in the request's context).
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request
     *
     * @return JsonResponse `{conversation}`
     */
    #[Route('/conversations/{uuid}', name: 'conversation', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function conversation(string $uuid, Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);

        return $this->json(['conversation' => $this->conversationView($request, $call, $uuid)]);
    }

    /**
     * The `conversation` object of `GET conversations/{uuid}` for an authenticated call (2.21: also the answer of
     * `POST channels/{key}/join`). The audited 404 when the caller cannot see it in the request's context.
     *
     * @param Request $request The request
     * @param ChatClientCall $call The authenticated call
     * @param string $uuid Conversation uuid
     *
     * @return array<string, mixed>
     *
     * @internal
     */
    public function conversationView(Request $request, ChatClientCall $call, string $uuid): array
    {
        $user             = $call->principal->user;
        $conversation     = $this->find($request, $call, $uuid);
        $id               = (int) $conversation->getId();
        [$closed, $muted] = $this->participantStates($user, [$id]);
        $unread           = $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), [$id]);
        $row              = $this->presentList($call, [$conversation], $unread, $muted, isset($closed[$id]))[0];

        return $row + [
            'membersCount' => count($this->recipients->of($conversation)),
            // What the caller may do here (2.5: the write routes, when the server offers them, follow the same rule).
            'permissions' => ['send' => $row['canSend']],
            // 2.6 (spec 259): the host's composer actions (Desktop builds its own flow; the dialog URL is web only).
            'composerActions' => $this->composerActions($user, $conversation, $row['canSend'] === true, $call->contextKey),
        ];
    }

    /**
     * A page of messages, oldest first: the newest page, `?before=<id>` (older) or `?after=<id>` (catch-up, e.g. after
     * a realtime hint), `limit` 1–100 (default 30). Bodies are tokens; #references and link previews are resolved for
     * the reader.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (query `before`, `after`, `limit`)
     *
     * @return JsonResponse `{messages, hasMore, readUpTo}`
     */
    #[Route('/conversations/{uuid}/messages', name: 'messages', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function messages(string $uuid, Request $request): JsonResponse
    {
        $call         = $this->guard->authenticate($request);
        $user         = $call->principal->user;
        $conversation = $this->find($request, $call, $uuid);
        $limit        = $this->limit($request, self::MESSAGES_PAGE, self::MESSAGES_PAGE_MAX);
        $before       = $this->messageId($request, 'before');
        $after        = $this->messageId($request, 'after');
        $this->deny($before !== null && $after !== null, 'invalid_cursor', Response::HTTP_BAD_REQUEST);
        $page    = $this->messages->findPage($conversation, $limit + 1, $before, $after);
        $hasMore = count($page) > $limit;
        if ($hasMore) {
            // Older pages drop their oldest extra row; catch-up pages their newest (as the web UI).
            $page = $after === null ? array_slice($page, 1) : array_slice($page, 0, $limit);
        }

        return $this->json([
            'messages' => $this->presentMessages($call, $page, $this->cardActions($call)),
            'hasMore'  => $hasMore,
            // 2.25 (audit ZMP-L7): never below the import's read floor.
            'readUpTo' => $conversation->readUpTo($this->participants->findOneFor($conversation, $user)?->getLastReadMessageId()),
        ]);
    }

    /**
     * One message as the caller sees it (the client fetches it after a realtime hint). 404 when not visible.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request The request
     *
     * @return JsonResponse `{message}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}', name: 'message', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['GET'])]
    public function message(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request);
        $message = $this->messages->findOneInConversation($this->find($request, $call, $uuid), $messageUuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid) {
            $this->guard->notFound($request, $call);
        }

        return $this->json(['message' => $this->presentMessages($call, [$message], $this->cardActions($call))[0]]);
    }

    /**
     * Moves the caller's read cursor to `messageId` (JSON body), capped at the conversation's newest message and never
     * moved back (the cursor row is locked: two devices never lose an update). Scope `chat:read` (Q-BD-8: it changes the
     * reader's own state only); counts against the person's action budget, shared with the web UI.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request JSON body `{messageId}`
     *
     * @return JsonResponse `{ok, readUpTo}`
     */
    #[Route('/conversations/{uuid}/read', name: 'read', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function read(string $uuid, Request $request): JsonResponse
    {
        $call         = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, ChatClientApiGuard::BUDGET_ACTION);
        $user         = $call->principal->user;
        $conversation = $this->find($request, $call, $uuid);
        $requested    = $this->payload($request)['messageId'] ?? null;
        $this->deny(!is_int($requested) || $requested < 1, 'invalid_message_id', Response::HTTP_UNPROCESSABLE_ENTITY);
        $latest = $this->messages->findLatest($conversation);
        // Never beyond the newest message of this conversation (ids are global).
        $upTo = $latest instanceof ChatMessage ? min($requested, (int) $latest->getId()) : 0;
        if ($upTo > 0) {
            $this->chat->markRead($user, $conversation, $upTo);
        }

        return $this->json(['ok' => true, 'readUpTo' => $conversation->readUpTo($this->participants->findOneFor($conversation, $user)?->getLastReadMessageId())]);
    }

    /**
     * 2.30: "Mark unread from here", as the web UI's `POST conversations/{uuid}/messages/{messageUuid}/unread`: moves the
     * caller's read cursor to just before the message (ChatMessageActions::markUnreadFrom(): the participant row locked,
     * so two devices never lose an update; the receipts other people see do not move). ChatVoter::MARK_UNREAD for the
     * token's person decides (the menu item on, not the caller's own message, not an imported one, a conversation they
     * may read); anything else, and a conversation outside the request's context, is the audited 404. Scope `chat:read`
     * and the person's action budget, as `POST conversations/{uuid}/read` (Q-BD-8: the reader's own state).
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid The first message to show as unread
     * @param Request $request The request (no body)
     *
     * @return JsonResponse `{ok, readUpTo}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/unread', name: 'unread', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function unread(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call         = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, ChatClientApiGuard::BUDGET_ACTION);
        $user         = $call->principal->user;
        $menu         = $this->menu;
        $conversation = $this->find($request, $call, $uuid);
        $message      = $this->findMessage($request, $call, $conversation, $messageUuid);
        // 2.45 (C7): history is never unread (before the menu rule, which refuses every imported row).
        $this->deny($menu instanceof ChatMessageActions && $message->isHistory(), 'history_not_markable', Response::HTTP_CONFLICT);
        if (!$menu instanceof ChatMessageActions || !$this->voter->decide(ChatVoter::MARK_UNREAD, $message, $user)) {
            $this->guard->notFound($request, $call);
        }

        return $this->json(['ok' => true, 'readUpTo' => $conversation->readUpTo($menu->markUnreadFrom($user, $message))]);
    }

    /**
     * 2.30: moves the caller's read cursor of the message's thread (a reply's uuid names its root's thread) to `messageId`
     * (JSON body), as the web UI's `POST …/thread/read`: ChatThreads::markRead(), never back and never past the newest
     * reply, in one guarded statement (two devices keep the newest). Same access as reading the thread: the conversation
     * the caller may see in the request's context and the message in it; 404 while threads are off. Scope `chat:read`
     * and the person's action budget, as `POST conversations/{uuid}/read`.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid The root's (or a reply's) uuid
     * @param Request $request JSON body `{messageId}` (the newest reply read)
     *
     * @return JsonResponse `{ok, readUpTo}` (the thread cursor after the call; null before any read)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/thread/read', name: 'thread_read', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function threadRead(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, ChatClientApiGuard::BUDGET_ACTION);
        $threads = $this->threads;
        if (!$threads instanceof ChatThreads || !$threads->enabled()) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }
        $user      = $call->principal->user;
        $message   = $this->findMessage($request, $call, $this->find($request, $call, $uuid), $messageUuid);
        $requested = $this->payload($request)['messageId'] ?? null;
        $this->deny(!is_int($requested) || $requested < 1, 'invalid_message_id', Response::HTTP_UNPROCESSABLE_ENTITY);
        $root = ChatThreads::rootOf($message);
        $threads->markRead($user, $root, $requested);

        return $this->json(['ok' => true, 'readUpTo' => $threads->cursor($user, $root)]);
    }

    /**
     * A thread (owner 2026-11-25: threads in the first desktop version): its root and a page of replies, oldest first
     * (`?before=<id>` older, `?after=<id>` catch-up; 30 per page), with the reply count and the caller's thread read
     * cursor. A reply's uuid opens its root's thread. Same access as the conversation; 404 while threads are off
     * (`message_menu.threads.enabled`). Read-only: replying comes with the write routes.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid The root's (or a reply's) uuid
     * @param Request $request The request (query `before`, `after`)
     *
     * @return JsonResponse `{root, replies, hasMore, replyCount, readUpTo, following}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/thread', name: 'thread', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['GET'])]
    public function thread(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request);
        $threads = $this->threads;
        if (!$threads instanceof ChatThreads || !$threads->enabled()) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }
        $message = $this->messages->findOneInConversation($this->find($request, $call, $uuid), $messageUuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid) {
            $this->guard->notFound($request, $call);
        }
        $before = $this->messageId($request, 'before');
        $after  = $this->messageId($request, 'after');
        $this->deny($before !== null && $after !== null, 'invalid_cursor', Response::HTTP_BAD_REQUEST);
        $user = $call->principal->user;
        $root = ChatThreads::rootOf($message);
        $page = $threads->page($user, $root, $before, $after);
        // Audit ZCI-v-L1: typed cards of the thread rendered with the request's context, as in the timeline.
        $rows = $this->presentMessages($call, [$root, ...$page['replies']], $this->cardActions($call));

        return $this->json([
            'root'       => $rows[0],
            'replies'    => array_slice($rows, 1),
            'hasMore'    => $page['hasMore'],
            'replyCount' => $root->getThreadReplyCount(),
            'readUpTo'   => $page['readUpTo'],
            'following'  => $page['following'],
            // 2.42 (spec 027): whether the caller may also send a reply to the conversation (a hint; the send decides).
            'canBroadcast' => $call->features->allows('threadBroadcast') && $this->voter->decide(ChatVoter::THREAD_BROADCAST, $root, $user),
            // 2.18: the thread panel in the web UI (the reader may open the conversation; null without a resolver).
            'webUrl' => $this->webUrls?->thread($user, $root, $call->contextKey),
        ]);
    }

    /**
     * 2.13: mutes the conversation for the caller (`POST`, JSON `{minutes}`: 1 to `limits.muteMaxMinutes`; without it,
     * or with an empty body, until they unmute) or unmutes it (`DELETE`), exactly as the web UI's
     * `POST|DELETE conversations/{uuid}/mute`: only the caller's own participant row changes, in one transaction under
     * the conversation's lock (REQ-RUNTIME-003; a lock conflict answers 409 `CONFLICT_001` + Retry-After, nothing
     * written). Same access as reading the conversation in the request's context (anything else 404). Needs `chat:write`
     * and `client_api.writes` (404 otherwise); idempotent by itself, so no `Idempotency-Key`. The caller's other tabs and
     * devices refresh their list; ChatClientApiWriteEvent `mute` / `unmute` is dispatched after the commit.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request JSON body `{minutes?}` (POST)
     *
     * @return JsonResponse `{ok, mutedUntil}` (ISO 8601, or null when not muted)
     */
    #[Route('/conversations/{uuid}/mute', name: 'mute', requirements: ['uuid' => self::UUID], methods: ['POST', 'DELETE'])]
    public function mute(string $uuid, Request $request): JsonResponse
    {
        // The guard answers 404 for a `chat:write` route while `client_api.writes` is off.
        $call         = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $user         = $call->principal->user;
        $conversation = $this->find($request, $call, $uuid);
        $until        = null;
        if ($request->getMethod() === Request::METHOD_POST) {
            $data = $request->getContent() === '' ? [] : $this->payload($request);
            $this->deny(array_diff_key($data, array_flip(self::MUTE_FIELDS)) !== [], 'unsupported_field', Response::HTTP_UNPROCESSABLE_ENTITY);
            $minutes = $data['minutes'] ?? null;
            $this->deny($minutes !== null && (!is_int($minutes) || $minutes < 1 || $minutes > ChatApiController::MAX_MUTE_MINUTES), 'invalid_mute', Response::HTTP_UNPROCESSABLE_ENTITY);
            $until = is_int($minutes) ? $this->clock->now()->add(new DateInterval('PT' . $minutes . 'M')) : new DateTimeImmutable(ChatApiController::MUTED_FOREVER);
        }
        $chat = $this->chat;
        $this->writing(static fn (): mixed => $chat->mute($user, $conversation, $until));
        $this->notifier?->listChanged($user);
        $this->guard->written($request, $call, $until instanceof DateTimeImmutable ? ChatClientApiWriteEvent::MUTE : ChatClientApiWriteEvent::UNMUTE, $conversation->getUuid(), null, false);

        return $this->json(['ok' => true, 'mutedUntil' => $until?->format(DATE_ATOM)]);
    }

    /**
     * 2.18 (Beacon Desktop): closes the conversation in the caller's own list (`POST`) or reopens it (`DELETE`), exactly
     * as the web UI's `POST|DELETE conversations/{uuid}/archive`: ChatService::archive() for the caller only (nothing is
     * deleted, the others keep it), under the conversation's lock. Same access as reading the conversation in the
     * request's context (anything else 404). Needs `chat:write` and `client_api.writes` (404 otherwise); idempotent by
     * itself, so no `Idempotency-Key`. The caller's other tabs and devices refresh their list; ChatClientApiWriteEvent
     * `close` / `reopen` is dispatched after the commit. Closed conversations are listed with `GET conversations?closed=1`
     * (alias of `archived=1`).
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (no body)
     *
     * @return JsonResponse `{ok, closed}`
     */
    #[Route('/conversations/{uuid}/close', name: 'close', requirements: ['uuid' => self::UUID], methods: ['POST', 'DELETE'])]
    public function close(string $uuid, Request $request): JsonResponse
    {
        $call         = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $user         = $call->principal->user;
        $conversation = $this->find($request, $call, $uuid);
        $closed       = $request->getMethod() === Request::METHOD_POST;
        $chat         = $this->chat;
        $this->writing(static function () use ($chat, $user, $conversation, $closed): bool {
            $chat->archive($user, [$conversation], $closed);

            return $closed;
        });
        $this->notifier?->listChanged($user);
        $this->guard->written($request, $call, $closed ? ChatClientApiWriteEvent::CLOSE : ChatClientApiWriteEvent::REOPEN, $conversation->getUuid(), null, false);

        return $this->json(['ok' => true, 'closed' => $closed]);
    }

    /**
     * 2.13: the members of the conversation the caller may @mention, as the web UI's `GET conversations/{uuid}/members`:
     * the people who may read it now, without the caller, filtered by name (`?q=`, at most 80 characters, case
     * insensitive), sorted by name, at most `limits.membersMax`. Presence follows the caller's own presence setting.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (query `q`)
     *
     * @return JsonResponse `{ok, members: list<{uuid, name, initials, avatarUrl, status, statusText, statusEmoji}>}`
     */
    #[Route('/conversations/{uuid}/members', name: 'members', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function members(string $uuid, Request $request): JsonResponse
    {
        $call         = $this->guard->authenticate($request);
        $user         = $call->principal->user;
        $conversation = $this->find($request, $call, $uuid);
        $query        = mb_strtolower(mb_substr(trim((string) $request->query->get('q', '')), 0, 80));
        $members      = array_values(array_filter(
            $this->recipients->of($conversation),
            static fn (ChatUserInterface $member): bool => !ChatUserReferences::same($member, $user)
                && ($query === '' || str_contains(mb_strtolower($member->getChatDisplayName()), $query)),
        ));
        usort($members, static fn (ChatUserInterface $a, ChatUserInterface $b): int => strnatcasecmp($a->getChatDisplayName(), $b->getChatDisplayName()));
        $members  = array_slice($members, 0, ChatApiController::MEMBERS_LIMIT);
        $statuses = $this->presence->statusOf($members);
        $shows    = $this->settings->forUser($user)->isPresenceVisible();
        $this->presenter->primeAvatars($members);

        return $this->json(['ok' => true, 'members' => array_map(function (ChatUserInterface $member) use ($statuses, $shows): array {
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
        }, $members)]);
    }

    /**
     * 2.13: the #references the caller may insert, as the web UI's `GET conversations/{uuid}/references` (an enumeration
     * surface: the person's reference budget, shared with the web UI, applies; 429 + Retry-After). Without `type`: the
     * commands offered here. With `type` (a key, or `*`) and `q` (at most 80 characters): the items every person of the
     * conversation's audience may open (the caller, and the other person of a direct conversation). An empty result says
     * nothing about what exists. `url` is null unless it is a safe link. 404 while the host has no reference provider
     * (`me.features.references` false).
     *
     * @param string $uuid Conversation uuid
     * @param Request $request The request (query `type`, `q`)
     *
     * @return JsonResponse `{ok, types: list<{key, label, icon}>, references: list<{type, id, title, url, subtitle, badge, tone}>}`
     */
    #[Route('/conversations/{uuid}/references', name: 'references', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function references(string $uuid, Request $request): JsonResponse
    {
        $call       = $this->guard->authenticate($request);
        $references = $this->references;
        // Audit ZEY-I1: 404 while the host has no reference provider (`me.features.references` is false then).
        if (!$references instanceof ChatReferences || !$references->isEnabled()) {
            $this->guard->notFound($request, $call);
        }
        $user         = $call->principal->user;
        $conversation = $this->find($request, $call, $uuid);
        $limit        = $this->referenceLimiter?->create('nowo_chat_reference_' . $user->getChatPublicId())->consume();
        if ($limit instanceof RateLimit && !$limit->isAccepted()) {
            throw new ChatApiException('rate_limited', Response::HTTP_TOO_MANY_REQUESTS, headers: ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp())]);
        }
        $scope = $references->scopeFor($conversation, $user);
        $type  = (string) $request->query->get('type', '');
        $query = mb_substr(trim((string) $request->query->get('q', '')), 0, 80);

        return $this->json([
            'ok'         => true,
            'types'      => $type === '' ? $references->types($scope) : [],
            'references' => $type === '' ? [] : array_map(static fn (ChatReference $reference): array => [
                'type'     => $reference->type,
                'id'       => $reference->id,
                'title'    => $reference->title,
                'url'      => ChatReferences::isSafeLink($reference->url) ? $reference->url : null,
                'subtitle' => $reference->subtitle,
                'badge'    => $reference->badge,
                'tone'     => $reference->toArray()['tone'],
            ], $references->search($scope, $type, $query)),
        ]);
    }

    /**
     * 2.13: the messages that mention the caller (their @mention and the `@channel` / `@here` group mentions they
     * received), newest first, a page at a time: follow `nextCursor` until it is null (`?unread=1`: unread ones only;
     * `limit` 1–100, default 30). Same visibility and context rules as `conversations`: the conversations the person may
     * read now (ChatVoter::VIEW) that the request's context includes; deleted messages are left out, and thread replies
     * while threads are off. As in the list, a page may hold fewer rows than `limit`, or none, when the rows it scanned
     * were not visible. Each row carries the conversation as the list shows it and the message as the timeline does.
     * Mentions are read when the conversation is read (`POST conversations/{uuid}/read`).
     *
     * @param Request $request The request (query `unread`, `cursor`, `limit`)
     *
     * @return JsonResponse `{ok, mentions: list<{id, unread, createdAt, readAt, conversation, message}>, nextCursor}`
     */
    #[Route('/mentions', name: 'mentions', methods: ['GET'])]
    public function mentions(Request $request): JsonResponse
    {
        $call     = $this->guard->authenticate($request);
        $mentions = $this->mentions;
        if (!$mentions instanceof ChatMessageMentionRepository) { // @codeCoverageIgnore
            // Defensive: the bundle always wires it; a controller built by hand without it serves no feed.
            $this->guard->notFound($request, $call); // @codeCoverageIgnore
        }
        $user     = $call->principal->user;
        $limit    = $this->limit($request, self::MENTIONS_PAGE, self::MENTIONS_PAGE_MAX);
        $cursor   = $request->query->get('cursor');
        $position = null;
        if ($cursor !== null) {
            $position = ChatClientCursor::readMention((string) $cursor);
            $this->deny($position === null, 'invalid_cursor', Response::HTTP_BAD_REQUEST);
        }
        $channelKeys = array_map(static fn (ChatChannel $channel): string => $channel->key, $this->channels->channelsFor($user));
        $scan        = $mentions->findPageForUser($user, $channelKeys, $this->listsAsAgent($call), $limit + 1, $position[0] ?? null, $position[1] ?? null, $request->query->getBoolean('unread'));
        $page        = array_slice($scan, 0, $limit);
        $nextCursor  = count($scan) > $limit ? ChatClientCursor::afterMention($page[count($page) - 1]) : null;
        $threads     = $this->threads instanceof ChatThreads && $this->threads->enabled();
        $visible     = [];
        $kept        = [];
        foreach ($page as $mention) {
            $message      = $mention->getMessage();
            $conversation = $message->getConversation();
            $id           = (int) $conversation->getId();
            if (!$mentions->isExactlyFor($mention, $user, $channelKeys) || $message->isDeleted() || (!$threads && $message->getThreadRoot() instanceof ChatMessage)) {
                continue;
            }
            $visible[$id] ??= $this->isVisible($call, $conversation) ? $conversation : false;
            if ($visible[$id] !== false) {
                $kept[] = $mention;
            }
        }
        $conversations    = array_values(array_filter($visible, static fn (ChatConversation|false $conversation): bool => $conversation !== false));
        $ids              = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $conversations);
        [$closed, $muted] = $this->participantStates($user, $ids);
        $rows             = [];
        foreach ($this->presentList($call, $conversations, $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), $ids), $muted, false) as $i => $row) {
            $id        = $ids[$i];
            $rows[$id] = ['archived' => isset($closed[$id])] + $row;
        }
        $messages = $this->presentMessages($call, array_map(static fn (ChatMessageMention $mention): ChatMessage => $mention->getMessage(), $kept), $this->cardActions($call));

        return $this->json([
            'ok'       => true,
            'mentions' => array_map(static fn (ChatMessageMention $mention, array $message): array => [
                'id'           => (int) $mention->getId(),
                'unread'       => $mention->isUnread(),
                'createdAt'    => $mention->getCreatedAt()->format(DATE_ATOM),
                'readAt'       => $mention->getReadAt()?->format(DATE_ATOM),
                'conversation' => $rows[(int) $mention->getMessage()->getConversation()->getId()],
                'message'      => $message,
            ], $kept, $messages),
            'nextCursor' => $nextCursor,
        ]);
    }

    /**
     * The realtime hub and a short-lived subscriber token for the caller's own private topic only (R1), issued by the
     * host's realtime transport (Beacon: its Mercure hub); the bundle signs nothing itself unless it is the transport.
     * `events` says what hub events carry: `ids` (re-fetch through this API) or `full` (the web UI's payloads; treat
     * them as hints too). `enabled: false`: poll.
     *
     * @param Request $request The request
     *
     * @return JsonResponse `{enabled, hubUrl, token, topic, expiresAt, events}`
     */
    #[Route('/realtime', name: 'realtime', methods: ['GET'])]
    public function realtime(Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request);
        if (!$this->realtimeOffered($call)) {
            // 2.38 (spec 023): with narrowed kinds, `full` hub events would carry the bodies of every kind.
            $this->guard->featureUnavailable($request, $call, 'realtime');
        }
        $topic     = ChatTopics::forUser($call->principal->user->getChatPublicId());
        $expiresAt = $this->clock->now()->modify(self::REALTIME_TTL);
        $enabled   = $this->realtime->isEnabled();
        $token     = $enabled ? $this->realtime->subscriberToken([$topic], $expiresAt) : null;
        $hubUrl    = $enabled ? $this->realtime->browserHubUrl($request) : null;
        $on        = $token !== null && $hubUrl !== null;

        return $this->json([
            'enabled'   => $on,
            'hubUrl'    => $on ? $hubUrl : null,
            'token'     => $on ? $token : null,
            'topic'     => $topic,
            'expiresAt' => $expiresAt->format(DATE_ATOM),
            'events'    => $this->realtimeEvents,
        ]);
    }

    /**
     * 2.4.1: signs the client out: the host revokes the presented token (and only it), then ChatClientLoggedOutEvent is
     * dispatched. Always 204 with no body, also for a token that was already revoked, has expired or is unknown (never an
     * oracle), so a client may retry it freely. Without a configured revoker it still answers 204 and the token stays
     * valid until it expires: `me.features.serverLogout` tells the client so. Per-IP and per-token budgets apply (429).
     *
     * @param Request $request The request (Bearer token; no body)
     *
     * @return Response 204, empty
     */
    #[Route('/logout', name: 'logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $this->guard->logout($request);

        return new Response(null, Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * 2.5: sends a message to the conversation, exactly as the web UI does: the same posting rights (read-only channels,
     * blocked direct messages, closed tickets: 403 `read_only`), the same pipeline (mentions resolved, #references
     * validated, links, support status, unread counters, realtime, Web Push, digest, search index, events). Needs
     * `chat:write` (and `chat:read`), `client_api.writes` and an `Idempotency-Key` (per token and conversation): a
     * retry with the same key and text answers the first message (200, `replayed: true`) without a second one.
     *
     * @param string $uuid Conversation uuid
     * @param Request $request JSON body `{text}`, header `Idempotency-Key`
     *
     * @return JsonResponse `{message, replayed}`: 201 (200 for a replay)
     */
    #[Route('/conversations/{uuid}/messages', name: 'send', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function send(string $uuid, Request $request): JsonResponse
    {
        $call                 = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_SEND);
        [$chat, $idempotency] = $this->writers();
        $key                  = $this->idempotencyKey($request);
        $text                 = $this->text($request, true);
        $files                = $this->attachmentField($request);
        $user                 = $call->principal->user;
        $conversation         = $this->find($request, $call, $uuid);
        $this->bodyFeatures($request, $call, $files, 'attachments', $text);
        $this->deny(!$this->voter->decide(ChatVoter::SEND, $conversation, $user), 'read_only', Response::HTTP_FORBIDDEN);
        $context               = $call->contextKey;
        $attachments           = $this->attachments;
        [$messages, $replayed] = $this->writing(static fn (): array => $idempotency->run(
            $user,
            self::scopedKey($call, $conversation, $key),
            ChatIdempotency::hash($files === [] ? ['client:send', $conversation->getUuid(), $text] : ['client:send', $conversation->getUuid(), $text, $files]),
            // Audit ZCI-M1: the host's canShare() sees the client API flag and the request's context.
            static fn (Closure $before, Closure $after): array => [$files === [] || !$attachments instanceof ChatAttachments
                ? $chat->sendWith($user, $conversation, $text, $before, $after, $context, true)
                : $attachments->sendWith($user, $conversation, $text, $files, $before, $after, $context, true)],
        ));
        $message = $messages[0] ?? $this->guard->notFound($request, $call);
        $this->guard->written($request, $call, ChatClientApiWriteEvent::SEND, $conversation->getUuid(), $message->getUuid(), $replayed);

        return $this->json(['message' => $this->presentMessages($call, [$message], $this->cardActions($call))[0], 'replayed' => $replayed], $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * 2.5: replies in the thread of a message (a reply's uuid replies in its root's thread), with the send pipeline
     * (followers notified, Web Push to them). 404 while threads are off; 403 `read_only` without posting rights; 422
     * `not_threadable` for a message that takes no thread (a line, a bot message, a tombstone). `Idempotency-Key` as send.
     * 2.14.1: `attachments` is attached exactly as on send (2.7 to 2.14.0 accepted the field and dropped the files).
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid The root's (or a reply's) uuid
     * @param Request $request JSON body `{text, cards?, attachments?, broadcast?}` (2.42: `broadcast` also sends the reply to the conversation), header `Idempotency-Key`
     *
     * @return JsonResponse `{message, root, replayed}`: 201 (200 for a replay)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/thread', name: 'thread_reply', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['POST'])]
    public function threadReply(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_SEND);
        $this->writers();
        $threads = $this->threads;
        if (!$threads instanceof ChatThreads || !$threads->enabled()) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }
        $key          = $this->idempotencyKey($request);
        $text         = $this->text($request, true, true);
        $files        = $this->attachmentField($request);
        $user         = $call->principal->user;
        $conversation = $this->find($request, $call, $uuid);
        $this->bodyFeatures($request, $call, $files, 'threadAttachments', $text);
        // 2.42 (spec 027): `broadcast` is a boolean; true needs the feature (403 feature_unavailable).
        $broadcast = $this->payload($request, self::MAX_WRITE_BODY_BYTES)['broadcast'] ?? false;
        $this->deny(!is_bool($broadcast), 'invalid_broadcast', Response::HTTP_UNPROCESSABLE_ENTITY);
        assert(is_bool($broadcast));
        if ($broadcast) {
            $this->guard->requireFeature($request, $call, 'threadBroadcast');
        }
        $message = $this->findMessage($request, $call, $conversation, $messageUuid);
        // Audit ZCG-I4 (defence in depth): the reply goes to its root's conversation, which must be the authorised one.
        if (ChatThreads::rootOf($message)->getConversation()->getId() !== $conversation->getId()) {
            $this->guard->notFound($request, $call);
        }
        // 2.42 (spec 027, B1): a host reply-only channel lets a member who may not post reply in threads.
        $this->deny(!$this->voter->decide(ChatVoter::SEND, $conversation, $user) && !$this->voter->decide(ChatVoter::THREAD, $message, $user), 'read_only', Response::HTTP_FORBIDDEN);
        $this->deny(!$this->voter->decide(ChatVoter::THREAD, $message, $user), 'not_threadable', Response::HTTP_UNPROCESSABLE_ENTITY);
        // 2.42 (audit ZPN-2, ZPN-8): files need posting rights (a reply-only member writes text only, even with drafts
        // uploaded before); both checks are skipped for a replay of the key.
        $voter     = $this->voter;
        $authorize = static function () use ($voter, $conversation, $message, $user, $files, $broadcast): void {
            if ($files !== [] && !$voter->decide(ChatVoter::SEND, $conversation, $user)) {
                throw new ChatApiException('read_only', Response::HTTP_FORBIDDEN);
            }
            if ($broadcast && !$voter->decide(ChatVoter::THREAD_BROADCAST, $message, $user)) {
                throw new ChatApiException('broadcast_not_allowed', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        };
        [$reply, $replayed] = $this->writing(static fn (): array => $threads->reply($user, $message, $text, self::scopedKey($call, $conversation, $key), $call->contextKey, true, $files, broadcast: $broadcast, authorize: $authorize));
        $root               = ChatThreads::rootOf($reply);
        $this->guard->written($request, $call, ChatClientApiWriteEvent::THREAD_REPLY, $conversation->getUuid(), $reply->getUuid(), $replayed);
        $rows = $this->presentMessages($call, [$reply, $root], $this->cardActions($call));

        return $this->json(['message' => $rows[0], 'root' => $rows[1], 'replayed' => $replayed], $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * 2.5: sets (`PUT`) or removes (`DELETE`) the caller's reaction with the emoji of the path (URL-encoded; one of
     * `me.reactions.accepted`, else 422 `invalid_reaction`). Idempotent by itself: setting a reaction one has, or
     * removing one one does not have, changes nothing and publishes nothing; an `Idempotency-Key` is still required.
     * 403 `read_only` without posting rights; 422 `not_reactable` for a line, a buzz or a tombstone.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param string $emoji The emoji
     * @param Request $request Header `Idempotency-Key`, no body
     *
     * @return JsonResponse `{reactions, replayed}` (`reactions`: the message's `{emoji, count, mine}` after the change)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/reactions/{emoji}', name: 'reaction', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID, 'emoji' => '[^/]{1,64}'], methods: ['PUT', 'DELETE'])]
    public function reaction(string $uuid, string $messageUuid, string $emoji, Request $request): JsonResponse
    {
        $call                 = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        [$chat, $idempotency] = $this->writers();
        $key                  = $this->idempotencyKey($request);
        $user                 = $call->principal->user;
        $on                   = $request->getMethod() === Request::METHOD_PUT;
        $conversation         = $this->find($request, $call, $uuid);
        $message              = $this->findMessage($request, $call, $conversation, $messageUuid);
        $this->deny(!$this->voter->decide(ChatVoter::SEND, $conversation, $user), 'read_only', Response::HTTP_FORBIDDEN);
        $this->deny(!$this->voter->decide(ChatVoter::REACT, $message, $user), 'not_reactable', Response::HTTP_UNPROCESSABLE_ENTITY);
        // Audit ZCG-L1: before the request hash (JSON): a non-UTF-8 path segment or an emoji the server does not accept.
        $this->deny(!mb_check_encoding($emoji, 'UTF-8') || !ChatEmojiCatalog::isAccepted($emoji, $this->acceptedReactions, $this->skinTones), 'invalid_reaction', Response::HTTP_UNPROCESSABLE_ENTITY);
        [, $replayed] = $this->writing(static fn (): array => $idempotency->run(
            $user,
            self::scopedKey($call, $conversation, $key),
            ChatIdempotency::hash(['client:reaction', $message->getUuid(), $emoji, $on]),
            static function (Closure $before, Closure $after) use ($chat, $user, $message, $emoji, $on): array {
                $chat->setReaction($user, $message, $emoji, $on, $before, $after);

                return [$message];
            },
        ));
        $this->guard->written($request, $call, $on ? ChatClientApiWriteEvent::REACTION_ADD : ChatClientApiWriteEvent::REACTION_REMOVE, $conversation->getUuid(), $message->getUuid(), $replayed);
        $mid = (int) $message->getId();

        return $this->json(['reactions' => $this->reactionCounts($this->reactions->summaryFor([$mid])[$mid] ?? [], $user), 'replayed' => $replayed]);
    }

    /**
     * 2.5: edits one of the caller's own messages within the edit window, as the web UI (403 `read_only` without
     * posting rights, 403 `edit_forbidden` for someone else's message, a buzz, a tombstone or after the window). The
     * same text again changes nothing. `Idempotency-Key` as send.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request JSON body `{text}`, header `Idempotency-Key`
     *
     * @return JsonResponse `{message, replayed}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}', name: 'edit', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['PATCH'])]
    public function edit(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call                 = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        [$chat, $idempotency] = $this->writers();
        $key                  = $this->idempotencyKey($request);
        $text                 = $this->text($request);
        $user                 = $call->principal->user;
        $conversation         = $this->find($request, $call, $uuid);
        $message              = $this->findMessage($request, $call, $conversation, $messageUuid);
        $this->bodyFeatures($request, $call, [], 'attachments', $text);
        $this->deny(!$this->voter->decide(ChatVoter::SEND, $conversation, $user), 'read_only', Response::HTTP_FORBIDDEN);
        // 2.45 (C6): imported history is never edited, by anyone (before the author rule).
        $this->deny($message->isHistory(), 'history_immutable', Response::HTTP_CONFLICT);
        $this->deny(!$this->voter->decide(ChatVoter::EDIT, $message, $user), 'edit_forbidden', Response::HTTP_FORBIDDEN);
        [, $replayed] = $this->writing(static fn (): array => $idempotency->run(
            $user,
            self::scopedKey($call, $conversation, $key),
            ChatIdempotency::hash(['client:edit', $message->getUuid(), $text]),
            static function (Closure $before, Closure $after) use ($chat, $message, $text): array {
                $chat->editWith($message, $text, $before, $after);

                return [$message];
            },
        ));
        // The key promises this message (its uuid is in the request hash): the one read above, as the write left it.
        $this->guard->written($request, $call, ChatClientApiWriteEvent::EDIT, $conversation->getUuid(), $message->getUuid(), $replayed);

        return $this->json(['message' => $this->presentMessages($call, [$message], $this->cardActions($call))[0], 'replayed' => $replayed]);
    }

    /**
     * 2.5: deletes one of the caller's own messages within the edit window, as the web UI (nobody deletes someone else's
     * message: 403 `delete_forbidden`). Deleting one's own message that is already deleted answers its tombstone again
     * (idempotent). `Idempotency-Key` as send.
     *
     * @param string $uuid Conversation uuid
     * @param string $messageUuid Message uuid
     * @param Request $request Header `Idempotency-Key`, no body
     *
     * @return JsonResponse `{message, replayed}` (the tombstone)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}', name: 'delete', requirements: ['uuid' => self::UUID, 'messageUuid' => self::UUID], methods: ['DELETE'])]
    public function delete(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call                 = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        [$chat, $idempotency] = $this->writers();
        $key                  = $this->idempotencyKey($request);
        $user                 = $call->principal->user;
        $conversation         = $this->find($request, $call, $uuid);
        $message              = $this->findMessage($request, $call, $conversation, $messageUuid);
        $again                = $message->isDeleted() && $message->isAuthoredBy($user);
        $this->deny(!$again && !$this->voter->decide(ChatVoter::DELETE, $message, $user), 'delete_forbidden', Response::HTTP_FORBIDDEN);
        [, $replayed] = $this->writing(static fn (): array => $idempotency->run(
            $user,
            self::scopedKey($call, $conversation, $key),
            ChatIdempotency::hash(['client:delete', $message->getUuid()]),
            static function (Closure $before, Closure $after) use ($chat, $user, $message): array {
                $chat->deleteWith($user, $message, $before, $after);

                return [$message];
            },
        ));
        $this->guard->written($request, $call, ChatClientApiWriteEvent::DELETE, $conversation->getUuid(), $message->getUuid(), $replayed);

        return $this->json(['message' => $this->presentMessages($call, [$message], $this->cardActions($call))[0], 'replayed' => $replayed]);
    }

    /**
     * 2.7 (spec 259): uploads one file (multipart `file`) as a draft of the caller in the conversation; it is scanned
     * before it can be sent (`state` goes `uploaded` → `clean`, or `blocked` / `failed`; poll `GET attachments/{uuid}`
     * or listen to the `attachment` realtime event). Needs `chat:write`, `client_api.writes` and an `Idempotency-Key`.
     *
     * @return JsonResponse `{attachment}`: 201
     */
    #[Route('/conversations/{uuid}/attachments', name: 'attachment_upload', requirements: ['uuid' => self::UUID], methods: ['POST'])]
    public function uploadAttachment(string $uuid, Request $request): JsonResponse
    {
        $call        = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $attachments = $this->attachmentsOn();
        $this->writers();
        $key          = $this->idempotencyKey($request);
        $user         = $call->principal->user;
        $conversation = $this->find($request, $call, $uuid);
        $this->deny($request->headers->has('Content-Encoding'), ChatAttachmentRefused::CONTENT_ENCODING, Response::HTTP_BAD_REQUEST);
        $file = $request->files->get('file');
        if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new ChatApiException(ChatAttachmentRefused::FILE_TOO_LARGE, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $this->deny(!$file instanceof UploadedFile || !$file->isValid(), ChatAttachmentRefused::INVALID_FILE, Response::HTTP_BAD_REQUEST);
        assert($file instanceof UploadedFile);
        $person = $user->getChatPublicId();
        $this->deny($this->uploadLimiter?->create('nowo_chat_upload_' . $person)->consume()->isAccepted() === false, 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        $this->deny($this->bytesLimiter?->create('nowo_chat_upload_bytes_' . $person)->consume(max(1, intdiv((int) $file->getSize() + 1023, 1024)))->isAccepted() === false, 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        try {
            $view = $attachments->upload($user, $conversation->getUuid(), $file->getPathname(), $file->getClientOriginalName(), self::scopedKey($call, $conversation, $key), $call->contextKey);
        } catch (ChatAttachmentRefused $refused) {
            throw new ChatApiException($refused->error, $refused->status, $refused);
        } catch (ChatNotFoundException) {
            $this->guard->notFound($request, $call);
        }

        return $this->json(['attachment' => $view->toArray()], Response::HTTP_CREATED);
    }

    /**
     * 2.7: the caller's drafts in the conversation (any state but removed).
     *
     * @return JsonResponse `{attachments}`
     */
    #[Route('/conversations/{uuid}/attachments/drafts', name: 'attachment_drafts', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function attachmentDrafts(string $uuid, Request $request): JsonResponse
    {
        $call         = $this->guard->authenticate($request);
        $attachments  = $this->attachmentsOn();
        $conversation = $this->find($request, $call, $uuid);
        try {
            $drafts = $attachments->drafts($call->principal->user, $conversation->getUuid());
        } catch (ChatNotFoundException) { // @codeCoverageIgnore
            // Defensive: the context policy shows the conversation but the person may no longer read it.
            $this->guard->notFound($request, $call); // @codeCoverageIgnore
        }

        return $this->json(['attachments' => array_map(static fn (ChatAttachmentView $view): array => $view->toArray(), $drafts)]);
    }

    /**
     * 2.7: one file as the caller may see it, with fresh signed URLs when clean (the client asks again when they expire).
     *
     * @return JsonResponse `{attachment}`
     */
    #[Route('/attachments/{uuid}', name: 'attachment', requirements: ['uuid' => self::UUID], methods: ['GET'])]
    public function attachment(string $uuid, Request $request): JsonResponse
    {
        $call        = $this->guard->authenticate($request);
        $attachments = $this->attachmentsOn();
        $user        = $call->principal->user;
        try {
            $view = $attachments->find($user, $uuid);
        } catch (ChatNotFoundException) {
            $this->guard->notFound($request, $call);
        }
        $this->find($request, $call, $view->conversationUuid);
        $row = $view->state->value === 'clean' ? $this->signedFiles($user, [$view->toArray()], $call->principal->tokenId, $call->contextKey)[0] ?? null : null;

        return $this->json(['attachment' => $row ?? $view->toArray()]);
    }

    /**
     * 2.7: removes a draft, or a file of a message the caller may delete. Idempotent: 204.
     */
    #[Route('/attachments/{uuid}', name: 'attachment_remove', requirements: ['uuid' => self::UUID], methods: ['DELETE'])]
    public function removeAttachment(string $uuid, Request $request): Response
    {
        $call        = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_ACTION);
        $attachments = $this->attachmentsOn();
        $user        = $call->principal->user;
        try {
            $view = $attachments->find($user, $uuid);
            $this->find($request, $call, $view->conversationUuid);
            // @igor-ignore - a write of the attachment rows (database), not a change of the service's state.
            $attachments->remove($user, $uuid);
        } catch (ChatNotFoundException) {
            $this->guard->notFound($request, $call);
        }

        return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * 2.7: the download of a file: the URL is signed for this person, token and context (5 minutes) and the request
     * carries the Bearer token too; access is checked again. 302 to a 60-second bucket URL, or the stream (206 for a
     * range). Every refusal is an empty 404.
     */
    #[Route('/files/{uuid}/{variant}', name: 'file', requirements: ['uuid' => self::UUID, 'variant' => '[a-z]{1,16}'], methods: ['GET', 'HEAD'])]
    public function file(string $uuid, string $variant, Request $request): Response
    {
        $call      = $this->guard->authenticate($request);
        $downloads = $this->downloads;
        if (!$downloads instanceof ChatAttachmentDownloads || !$this->attachments instanceof ChatAttachments) {
            return ChatAttachmentDownloads::notFound();
        }
        try {
            $view = $this->attachments->find($call->principal->user, $uuid);
        } catch (ChatNotFoundException) {
            return ChatAttachmentDownloads::notFound();
        }
        $conversation = $this->conversations->findOneByUuid($view->conversationUuid);
        if (!$conversation instanceof ChatConversation || !$this->isVisible($call, $conversation)) {
            return ChatAttachmentDownloads::notFound();
        }

        return $downloads->respond($request, $uuid, $variant, $call->principal->user, $call->principal->tokenId, $call->contextKey);
    }

    /**
     * 2.38 (spec 023): the files and the typed cards of a send, a thread reply or an edit need their features
     * (`attachments` or `threadAttachments`, `cards`): 403 `feature_unavailable` otherwise, before anything is written.
     * A typed card is the `cards` field or an inline card token (`#[label](type:id)`) in the text.
     *
     * @param list<string> $files The `attachments` field
     */
    private function bodyFeatures(Request $request, ChatClientCall $call, array $files, string $filesFeature, string $text): void
    {
        if ($files !== []) {
            $this->guard->requireFeature($request, $call, $filesFeature);
        }
        if (array_key_exists(self::CARDS_FIELD, $this->payload($request, self::MAX_WRITE_BODY_BYTES))
            || ($this->references instanceof ChatReferences && $this->references->cardTokens($text) !== [])) {
            $this->guard->requireFeature($request, $call, 'cards');
        }
    }

    /** 2.7: the attachments (404 while they are off). */
    private function attachmentsOn(): ChatAttachments
    {
        return $this->attachments ?? throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
    }

    /**
     * 2.7: the `attachments` field of a send (2.14.1: and of a thread reply): at most 20 uuids ([] when absent); 422 `attachment_invalid` otherwise.
     *
     * @return list<string>
     */
    private function attachmentField(Request $request): array
    {
        $value = $this->payload($request, self::MAX_WRITE_BODY_BYTES)[self::ATTACHMENTS_FIELD] ?? null;
        if ($value === null) {
            return [];
        }
        $this->deny(!is_array($value) || !array_is_list($value) || count($value) > 20, ChatAttachmentRefused::INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        $uuids = [];
        foreach ($value as $uuid) {
            $this->deny(!is_string($uuid) || preg_match('/^' . self::UUID . '\z/', $uuid) !== 1, ChatAttachmentRefused::INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
            $uuids[$uuid] = $uuid;
        }

        return array_values($uuids);
    }

    /**
     * 2.7: file stubs with their URLs signed for this token and context (`urls.original`, `expiresAt`; 2.12: `urls.preview`
     * and `preview` when the file has a preview).
     *
     * @param list<array<string, mixed>> $files
     *
     * @return list<array<string, mixed>>
     */
    private function signedFiles(ChatUserInterface $user, array $files, ?string $tokenId, ?string $contextKey): array
    {
        $signed   = [];
        $previews = $this->previews?->forViewer($user, array_map(static fn (array $file): string => (string) $file['uuid'], $files), $tokenId ?? '', $contextKey) ?? [];
        foreach ($files as $file) {
            try {
                $url = $this->attachments?->downloadUrl($user, (string) $file['uuid'], $tokenId ?? '', $contextKey);
            } catch (ChatNotFoundException) { // @codeCoverageIgnore
                // Defensive: the stubs are clean files of a message the caller reads (a block racing this request).
                continue; // @codeCoverageIgnore
            }
            if ($url instanceof ChatAttachmentUrl) {
                // 2.12: `urls.preview` and `preview` when the file has one (signed for the same token and context).
                $signed[] = $file + ChatClientFilesController::urls(['url' => $url->url, 'expiresAt' => $url->expiresAt->format(DATE_ATOM)], $previews[(string) $file['uuid']] ?? null);
            }
        }

        return $signed;
    }

    /** 2.19: whether the client API offers the owned channel routes. */
    private function channelManagement(): bool
    {
        return $this->ownedChannels?->enabled() === true && $this->guard->writes();
    }

    /** 2.19: whether the caller may create a channel in a scope of the request's context (after channelManagement()). */
    private function canCreateChannel(ChatClientCall $call): bool
    {
        foreach ($this->ownedChannels?->scopes($call->principal->user, null, $call->contextKey)['scopes'] ?? [] as $scope) {
            if ($scope['canCreate'] && ($call->contextKey === null || $this->ownedChannels->contextOf($scope['key']) === $call->contextKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 2.5: the services of the writes; 404 while `client_api.writes` is off or the host replaced ChatKit's chat service
     * (its writes cannot join an Idempotency-Key's unit of work).
     *
     * @return array{ChatService, ChatIdempotency}
     */
    private function writers(): array
    {
        $chat        = $this->chat;
        $idempotency = $this->idempotency;
        if (!$this->writable() || !$chat instanceof ChatService || !$idempotency instanceof ChatIdempotency) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }

        return [$chat, $idempotency];
    }

    /**
     * 2.28: whether this server offers the write routes (ChatClientDirectController follows the same rule).
     *
     * @return bool True when offered
     *
     * @internal
     */
    public function offersWrites(): bool
    {
        return $this->writable();
    }

    /**
     * 2.32: whether the call may use the message tools' writes (save, pin): the write routes offered and a token holding
     * `chat:write`.
     *
     * @param ChatClientCall $call The call
     *
     * @return bool True when offered
     *
     * @internal
     */
    public function offersMessageWrites(ChatClientCall $call): bool
    {
        return $this->writable() && $call->principal->hasScope(ChatClientPrincipal::SCOPE_WRITE);
    }

    /**
     * 2.37 (spec 022): whether the caller may use the agents' inbox now: `client_api.support` and
     * `client_api.support_agents` on, the token holds `chat:support`, and the person is a support agent (the web's check).
     *
     * @param ChatClientCall $call The call
     *
     * @return bool True when offered
     *
     * @internal
     */
    public function offersSupportInbox(ChatClientCall $call): bool
    {
        return $this->support && $this->supportAgents && $call->principal->hasScope(ChatClientPrincipal::SCOPE_SUPPORT) && $this->access->isSupportAgent($call->principal->user);
    }

    /**
     * 2.37 (spec 022): the `conversation` objects of `GET conversations` for conversations the caller may see in the
     * request's context, in the given order (unread counts, mute and closed states, the last message).
     *
     * @param ChatClientCall $call The call
     * @param list<ChatConversation> $conversations Conversations the caller may see in the request's context
     *
     * @return list<array<string, mixed>> The rows, in the given order
     *
     * @internal
     */
    public function presentConversationsFor(ChatClientCall $call, array $conversations): array
    {
        if ($conversations === []) {
            return [];
        }
        $user             = $call->principal->user;
        $ids              = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $conversations);
        [$closed, $muted] = $this->participantStates($user, $ids);
        $unread           = $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), $ids);
        // One presentation of the whole list (one query for the last messages, one avatar and presence batch); `archived`
        // is the caller's own state of each row.
        $rows = $this->presentList($call, array_values($conversations), $unread, $muted, false);
        foreach ($rows as $index => $row) {
            $rows[$index]['archived'] = isset($closed[$ids[$index]]);
        }

        return $rows;
    }

    /**
     * 2.32: messages as every client API answer presents them to the caller (bodies as tokens with the API scope and the
     * request's context, files signed for the token, card actions only when the token may run them).
     *
     * @param ChatClientCall $call The call
     * @param list<ChatMessage> $messages Messages the caller may read in the request's context
     *
     * @return list<array<string, mixed>> The message rows
     *
     * @internal
     */
    public function presentMessagesFor(ChatClientCall $call, array $messages): array
    {
        return $messages === [] ? [] : $this->presentMessages($call, $messages, $this->cardActions($call));
    }

    /**
     * 2.32: `{uuid, kind, title}` of conversations the caller may read, the title as the caller's list shows it.
     *
     * @param ChatClientCall $call The call
     * @param ChatConversation $conversation The conversation
     *
     * @return array{uuid: string, kind: string, title: string}
     *
     * @internal
     */
    public function conversationRef(ChatClientCall $call, ChatConversation $conversation): array
    {
        return ['uuid' => $conversation->getUuid(), 'kind' => $conversation->getKind()->value, 'title' => (string) $this->viewOf($call, $conversation)['title']];
    }

    /**
     * The presenter's row of a conversation for the caller (title, initials, picture), with the request's context.
     *
     * @return array<string, mixed>
     */
    private function viewOf(ChatClientCall $call, ChatConversation $conversation): array
    {
        $user = $call->principal->user;

        return $this->presenter->conversation(
            $conversation,
            $user,
            $conversation->isDirect() ? $this->access->directPeer($conversation, $user) : null,
            $conversation->isChannel() ? $this->access->channel((string) $conversation->getChannelKey()) : null,
            false,
            0,
            null,
            $this->listsAsAgent($call),
            false,
            null,
            $call->contextKey,
            true,
        );
    }

    /**
     * 2.33: whether the call may forward (`me.features.forward`): `message_menu.forward` on, the write routes offered and
     * a token holding `chat:write`.
     *
     * @param ChatClientCall $call The call
     *
     * @return bool True when offered
     *
     * @internal
     */
    public function offersForward(ChatClientCall $call): bool
    {
        return $this->forwarder?->enabled() === true && $this->offersMessageWrites($call);
    }

    /**
     * 2.33: the caller's most recent conversations visible in the request's context (the dock's forward picker reads 50;
     * 500 are scanned while a context narrows them), newest activity first. Empty direct conversations are left out, as
     * in the list.
     *
     * @param ChatClientCall $call The call
     *
     * @return list<ChatConversation> The conversations
     *
     * @internal
     */
    public function recentVisible(ChatClientCall $call): array
    {
        $user        = $call->principal->user;
        $channelKeys = array_map(static fn (ChatChannel $channel): string => $channel->key, $this->channels->channelsFor($user));
        $narrowed    = $call->contextKey !== null && $this->guard->contexts() instanceof ChatClientContextPolicyInterface;
        $scan        = $this->conversations->findListForUser($user, $channelKeys, $this->listsAsAgent($call), $narrowed ? ChatWebContext::SCAN_MAX : self::FORWARD_SCAN, null, null, false);
        $this->ownedChannels?->owned()->primeKeys(array_map(static fn (ChatConversation $conversation): string => (string) $conversation->getChannelKey(), array_values(array_filter($scan, static fn (ChatConversation $conversation): bool => $conversation->isChannel()))));

        return $this->visible($call, $scan);
    }

    /**
     * 2.34: the conversations "Close all read" closes now, the dock's rule in the request's context: the caller's most
     * recent conversations ({@see self::CLOSE_READ_SCAN}; 500 scanned when a context narrows them) visible in the
     * request's context, without unread messages, not closed yet, and not a channel nobody has written in yet.
     *
     * @param ChatClientCall $call The call
     *
     * @return list<ChatConversation> The conversations
     *
     * @internal
     */
    public function closeReadCandidates(ChatClientCall $call): array
    {
        $user        = $call->principal->user;
        $channelKeys = array_map(static fn (ChatChannel $channel): string => $channel->key, $this->channels->channelsFor($user));
        $narrowed    = $call->contextKey !== null && $this->guard->contexts() instanceof ChatClientContextPolicyInterface;
        $scan        = $this->conversations->findListForUser($user, $channelKeys, $this->listsAsAgent($call), $narrowed ? ChatWebContext::SCAN_MAX : self::CLOSE_READ_SCAN);
        $this->ownedChannels?->owned()->primeKeys(array_map(static fn (ChatConversation $conversation): string => (string) $conversation->getChannelKey(), array_values(array_filter($scan, static fn (ChatConversation $conversation): bool => $conversation->isChannel()))));
        $list = $this->visible($call, $scan);
        $ids  = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $list);
        if ($ids === []) {
            return [];
        }
        $unread = $this->messages->countUnreadByConversation((string) ChatUserReferences::key($user), $ids);
        $latest = $this->messages->findLatestByConversationIds($ids);
        $now    = $this->clock->now();
        $closed = [];
        foreach ($this->participants->findForUser($user, $ids) as $id => $participant) {
            if ($participant->isArchived($now)) {
                $closed[$id] = true;
            }
        }

        return array_values(array_filter($list, static fn (ChatConversation $conversation): bool => ($unread[(int) $conversation->getId()] ?? 0) === 0
            && !isset($closed[(int) $conversation->getId()])
            && (!$conversation->isChannel() || isset($latest[(int) $conversation->getId()]))));
    }

    /**
     * 2.33: a row of the forward picker for a conversation the caller may read: `{conversationUuid, contactUuid: null,
     * kind, title, initials, avatarUrl}`, the title and picture as the caller's list shows them.
     *
     * @param ChatClientCall $call The call
     * @param ChatConversation $conversation The conversation
     *
     * @return array{conversationUuid: string, contactUuid: null, kind: string, title: string, initials: string, avatarUrl: string|null}
     *
     * @internal
     */
    public function forwardTarget(ChatClientCall $call, ChatConversation $conversation): array
    {
        $view = $this->viewOf($call, $conversation);

        return [
            'conversationUuid' => $conversation->getUuid(),
            'contactUuid'      => null,
            'kind'             => $conversation->getKind()->value,
            'title'            => (string) $view['title'],
            'initials'         => (string) ($view['initials'] ?? ''),
            'avatarUrl'        => is_string($view['avatarUrl'] ?? null) ? $view['avatarUrl'] : null,
        ];
    }

    /** 2.5: whether this server offers the write routes. */
    private function writable(): bool
    {
        return $this->guard->writes() && $this->chat instanceof ChatService && $this->idempotency instanceof ChatIdempotency;
    }

    /**
     * 2.5: runs a write, answering the service's refusals as 422 with the client API's codes.
     *
     * @template T
     *
     * @param Closure(): T $write
     *
     * @return T
     */
    private function writing(Closure $write): mixed
    {
        try {
            return $write();
        } catch (ChatAttachmentRefused $refused) {
            // 2.7: the attachment codes as they are (dock and API share them).
            throw new ChatApiException($refused->error, $refused->status, $refused);
        } catch (InvalidArgumentException $refused) {
            $code = $refused->getMessage();
            if ($code === 'not_found') {
                throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND, $refused);
            }

            throw new ChatApiException(self::WRITE_ERRORS[$code] ?? 'invalid_request', Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
        }
    }

    /**
     * 2.5: the required `Idempotency-Key` header: 1–80 characters of `[A-Za-z0-9_.:-]` (a UUID fits); 400 otherwise.
     */
    private function idempotencyKey(Request $request): string
    {
        $key = $request->headers->get(ChatIdempotency::HEADER);
        $this->deny($key === null, 'idempotency_key_required', Response::HTTP_BAD_REQUEST);
        $this->deny(!ChatIdempotency::isValidKey($key), 'idempotency_key_invalid', Response::HTTP_BAD_REQUEST);

        return (string) $key;
    }

    /**
     * 2.5: the stored key: the client's key scoped to the token and the conversation (a key reused by another device
     * of the person, or in another conversation, is another key). A hash, so it fits the column whatever the token id.
     */
    private static function scopedKey(ChatClientCall $call, ChatConversation $conversation, string $key): string
    {
        // Neither part can hold a line break (token ids and keys are restricted, uuids fixed): the join is unambiguous.
        return ChatIdempotency::CLIENT_PREFIX . hash('sha256', $call->principal->tokenId . "\n" . $conversation->getUuid() . "\n" . $key);
    }

    /**
     * 2.5: the `text` of a write body (JSON object, at most 48 KB). Any other field is refused (422
     * `unsupported_field`), so a client written for a later version (2.6 card references) never has part of its message
     * silently dropped; `text` must be a string (422 `invalid_text`). Emptiness and length are the service's (422
     * `empty_text`, `text_too_long`). 2.42: a thread reply (`$threadReply`) also takes `broadcast` (read by threadReply()).
     */
    private function text(Request $request, bool $withCards = false, bool $threadReply = false): string
    {
        $data   = $this->payload($request, self::MAX_WRITE_BODY_BYTES);
        $fields = $withCards && $this->cardsEnabled() ? [...self::WRITE_FIELDS, self::CARDS_FIELD] : self::WRITE_FIELDS;
        // 2.7: `attachments` on a send (2.14.1: and a thread reply) while attachments are on (read by attachmentField()).
        $fields = $withCards && $this->attachments instanceof ChatAttachments ? [...$fields, self::ATTACHMENTS_FIELD] : $fields;
        $fields = $threadReply ? [...$fields, 'broadcast'] : $fields;
        $extra  = array_keys(array_diff_key($data, array_flip($fields)));
        $this->deny($extra !== [], 'unsupported_field', Response::HTTP_UNPROCESSABLE_ENTITY);
        $text = $data['text'] ?? null;
        if (!is_string($text)) {
            throw new ChatApiException('invalid_text', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!array_key_exists(self::CARDS_FIELD, $data) || !$this->references instanceof ChatReferences) {
            return $text;
        }
        // 2.6 (spec 259): `cards: [{type, id}]` become card tokens after the text; canShare() is asked on send.
        try {
            return $this->references->withCards($text, $data[self::CARDS_FIELD]);
        } catch (InvalidArgumentException $refused) {
            throw new ChatApiException($refused->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
        }
    }

    /** 2.30: whether the call may run card actions (`me.features.cardActions`; 2.38: and the feature policy allows them). */
    private function cardActions(ChatClientCall $call): bool
    {
        return $this->clientCards?->offered($call) === true && $call->features->allows('cardActions');
    }

    /**
     * 2.38 (spec 023): `me.features` narrowed by the host's client feature policy: a feature it does not allow is false
     * (`realtimeEvents` and `serverLogout` describe the server, they stay). With the kinds narrowed and `realtime_events:
     * full`, `realtime` is false (the person's hub topic would carry every kind).
     *
     * @param array<string, bool|string> $features
     *
     * @return array<string, bool|string>
     */
    private function allowedFeatures(ChatClientCall $call, array $features): array
    {
        $policy = $call->features;
        if (!$policy->restricted()) {
            return $features;
        }
        foreach ($features as $name => $on) {
            if (in_array($name, ChatClientFeatures::FEATURES, true)) {
                $features[$name] = $on === true && $policy->allows($name);
            }
        }
        $features['realtime'] = $features['realtime'] === true && $this->realtimeOffered($call);

        return $features;
    }

    /** 2.38 (spec 023): realtime under a restricted policy (narrowed kinds or any feature denied) needs `realtime_events: ids` (the hub topic is the person's, an agent's carries every ticket). */
    private function realtimeOffered(ChatClientCall $call): bool
    {
        return !$call->features->restricted() || $this->realtimeEvents === 'ids';
    }

    /** 2.6: whether typed cards are offered (`me.features.cards`, the `cards` write field). */
    private function cardsEnabled(): bool
    {
        return $this->cards?->isEnabled() === true && $this->references instanceof ChatReferences;
    }

    /**
     * 2.6 (spec 259): the host's composer actions for the caller in the conversation (none without write rights or
     * writes off): key, label, icon and slash alias. The dialog URL is a web page and is not listed.
     *
     * @return list<array{key: string, label: string, icon: string, slash: string|null}>
     */
    private function composerActions(ChatUserInterface $user, ChatConversation $conversation, bool $canSend, ?string $contextKey): array
    {
        if (!$this->cards instanceof ChatCards || !$this->writable()) {
            return [];
        }
        $actions = $this->cards->composerActions(ChatCards::composerScope($user, $conversation, $canSend, $contextKey, true), $this->references?->typeKeys() ?? []);

        return array_map(static fn (array $action): array => ['key' => $action['key'], 'label' => $action['label'], 'icon' => $action['icon'], 'slash' => $action['slash']], $actions);
    }

    /** 2.5: the message of exactly this uuid in the (already visible) conversation; anything else 404 (audited). */
    private function findMessage(Request $request, ChatClientCall $call, ChatConversation $conversation, string $messageUuid): ChatMessage
    {
        $message = $this->messages->findOneInConversation($conversation, $messageUuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid) {
            $this->guard->notFound($request, $call);
        }

        return $message;
    }

    /**
     * Reactions as the reader sees them: counts and whether they reacted, never who.
     *
     * @param array<string, list<string>> $reactions emoji => public ids
     *
     * @return list<array{emoji: string, count: int, mine: bool}>
     */
    private function reactionCounts(array $reactions, ChatUserInterface $user): array
    {
        $counts = [];
        foreach ($reactions as $emoji => $people) {
            $counts[] = ['emoji' => (string) $emoji, 'count' => count($people), 'mine' => in_array($user->getChatPublicId(), $people, true)];
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * The conversations the caller may read now and that belong to the request's context, in order.
     *
     * @param list<ChatConversation> $conversations
     *
     * @return list<ChatConversation>
     */
    private function visible(ChatClientCall $call, array $conversations): array
    {
        return array_values(array_filter($conversations, fn (ChatConversation $conversation): bool => $this->isVisible($call, $conversation)));
    }

    private function isVisible(ChatClientCall $call, ChatConversation $conversation): bool
    {
        // 2.11: one rule for every client API controller.
        return $this->visibility()->isVisible($call, $conversation);
    }

    /** 2.11: the visibility rule shared by every client API controller. */
    private function visibility(): ChatClientVisibility
    {
        return new ChatClientVisibility($this->voter, $this->access, $this->guard, $this->ownedChannels?->owned());
    }

    /** 2.37 (Q12): whether the call's lists hold every support conversation (ChatClientVisibility::listsAsAgent()). */
    private function listsAsAgent(ChatClientCall $call): bool
    {
        return $this->visibility()->listsAsAgent($call);
    }

    /** The conversation of exactly this uuid the caller may see in the request's context; anything else 404 (audited). */
    private function find(Request $request, ChatClientCall $call, string $uuid): ChatConversation
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$this->isVisible($call, $conversation)) {
            // 2.38 (spec 023): 403 feature_unavailable when only the host's client feature policy leaves it out.
            $this->visibility()->refuse($request, $call, $conversation, $uuid);
        }

        return $conversation;
    }

    /**
     * Rows of the conversation list (and of the detail).
     *
     * @param list<ChatConversation> $rows
     * @param array<int, int> $unread
     * @param array<int, DateTimeImmutable> $muted
     *
     * @return list<array<string, mixed>>
     */
    private function presentList(ChatClientCall $call, array $rows, array $unread, array $muted, bool $archived): array
    {
        $user    = $call->principal->user;
        $isAgent = $this->listsAsAgent($call);
        $ids     = array_map(static fn (ChatConversation $conversation): int => (int) $conversation->getId(), $rows);
        $latest  = $this->messages->findLatestByConversationIds($ids);
        $peers   = [];
        foreach ($rows as $conversation) {
            $peer = $conversation->isDirect() ? $this->access->directPeer($conversation, $user) : null;
            if ($peer instanceof ChatUserInterface) {
                $peers[(int) $conversation->getId()] = $peer;
            }
        }
        $presence = $this->presence->statusOf(array_values($peers));
        $shows    = $this->settings->forUser($user)->isPresenceVisible();
        $people   = [];
        foreach ($rows as $conversation) {
            $people[] = $this->presenter->avatarPerson($conversation, $user, $peers[(int) $conversation->getId()] ?? null, $isAgent);
        }
        $this->presenter->primeAvatars($people);

        $out = [];
        foreach ($rows as $conversation) {
            $id     = (int) $conversation->getId();
            $peer   = $peers[$id] ?? null;
            $status = $peer instanceof ChatUserInterface ? ChatPresence::forViewer($presence[$peer->getChatPublicId()] ?? null, $shows) : null;
            $view   = $this->presenter->conversation(
                $conversation,
                $user,
                $peer,
                $conversation->isChannel() ? $this->access->channel((string) $conversation->getChannelKey()) : null,
                $this->voter->decide(ChatVoter::SEND, $conversation, $user),
                $unread[$id] ?? 0,
                $latest[$id] ?? null,
                $isAgent,
                $status !== null && $status['status'] !== 'offline',
                $status,
                // Audit ZCI-L3: the preview's typed cards with the API scope and the request's context.
                $call->contextKey,
                true,
            );
            $ticket = is_array($view['ticket']) ? $view['ticket'] : null;
            $last   = $view['lastMessage'];
            if (is_array($last)) {
                // 2.18: why the last message is gone (`mine` already tells "You deleted this message").
                $last['deletedReason'] = $this->deletedReason($last['deleted'] === true, $last['moderated'] === true);
            }
            $out[] = [
                'uuid'  => $view['uuid'],
                'kind'  => $view['kind'],
                'title' => $view['title'],
                // 2.28 (audit ZOA-M1): the other person's e-mail, only once the conversation holds a message: opening an empty
                // one (POST direct) tells no address.
                'subtitle'        => $conversation->isDirect() && $last === null ? '' : $view['subtitle'],
                'initials'        => $view['initials'],
                'avatarUrl'       => $view['avatarUrl'],
                'peerUuid'        => $view['peerUuid'],
                'peerStatus'      => $view['peerStatus'],
                'peerStatusText'  => $view['peerStatusText'],
                'peerStatusEmoji' => $view['peerStatusEmoji'],
                'channelKey'      => $view['channelKey'],
                'ticket'          => $ticket === null ? null : [
                    'number'      => $ticket['number'],
                    'topicLabel'  => $ticket['topicLabel'],
                    'status'      => $ticket['status'],
                    'statusLabel' => $ticket['statusLabel'],
                    'readOnly'    => $ticket['readOnly'],
                ],
                'canSend'       => $view['canSend'],
                'unread'        => $view['unread'],
                'archived'      => $archived,
                'mutedUntil'    => isset($muted[$id]) ? $muted[$id]->format(DATE_ATOM) : null,
                'lastMessageAt' => $view['lastMessageAt'],
                'lastMessageId' => $view['lastMessageId'],
                'lastMessage'   => $last,
                // 2.18: the conversation in the web UI (only visible conversations are listed; null without a resolver).
                'webUrl' => $this->webUrls?->conversation($user, $conversation, $call->contextKey),
                // 2.19 (spec 010): `{uuid, visibility, archived, myRole}` for a ChatKit-owned channel, else null.
                'channel' => $conversation->isChannel() ? $this->ownedChannels?->blockFor($conversation, $user) : null,
            ];
        }

        return $out;
    }

    /**
     * Messages as the reader sees them: tokens, reactions (counts), and their link previews.
     *
     * @param ChatClientCall $call The call: the reader, the request's context (typed cards are rendered in it) and the token
     * @param list<ChatMessage> $page
     * @param bool $cardActions 2.30: whether the call may run card actions (ChatClientCards::offered()); false leaves
     *                          the `post` / `select` actions out of every card
     *
     * @return list<array<string, mixed>>
     */
    private function presentMessages(ChatClientCall $call, array $page, bool $cardActions = false): array
    {
        $user       = $call->principal->user;
        $contextKey = $call->contextKey;
        $tokenId    = $call->principal->tokenId;
        // 2.33 (audit ZOV): a forward names its source only when the source is visible in the request's context.
        $sources = [];
        // 2.7 (spec 259): the page's clean files in one query, each with a URL signed for this token and context.
        $files = $this->attachmentViews?->stubs($page);
        // 2.6: typed cards of the page rendered in one batch per type and conversation, once, with the API scope (audit
        // ZCI-L3: no second render with the web scope).
        $this->references?->prime($user, $page, $contextKey, true);
        $reactions = $this->reactions->summaryFor(array_map(static fn (ChatMessage $message): int => (int) $message->getId(), $page));
        $this->presenter->primeAvatars(array_map(static fn (ChatMessage $message): ?ChatUserInterface => $message->getAuthor(), $page));
        $this->presenter->primeAuthorBadges($page);

        $rows = [];
        $urls = [];
        foreach ($page as $message) {
            $view = $this->presenter->message($message, $user, [], $contextKey, true);
            $body = match (true) {
                $message->isDeleted()                   => null,
                $message->isBot(), $message->isSystem() => ChatMessageTokens::plain($this->presenter->botText($message)),
                default                                 => $this->tokens->of($message->getBody(), $user, $message->getConversation(), $contextKey, $message->getBotKey()),
            };
            if ($body !== null && $this->clientCards instanceof ChatClientCards) {
                /** @var array{format: string, blocks: list<array<string, mixed>>} $body */
                $body = $this->clientCards->withoutHandledActions($body, $cardActions);
            }
            $links = $body === null ? [] : array_slice(ChatMessageTokens::previewUrls($body), 0, self::PREVIEWS_PER_MESSAGE);
            foreach ($links as $url) {
                $urls[$url] = $url;
            }
            $row    = $this->messageRow($message, $view, $body, $reactions[(int) $message->getId()] ?? [], $user, $contextKey);
            $source = $message->getForwardedFromConversation();
            if (isset($row['forwarded']) && $source instanceof ChatConversation) {
                $sources[(int) $source->getId()] ??= $this->isVisible($call, $source);
                if (!$sources[(int) $source->getId()]) {
                    $row['forwarded'] = ['from' => null, 'label' => null];
                }
            }
            if ($files !== null) {
                $row['attachments'] = $this->signedFiles($user, $files[(int) $message->getId()] ?? [], $tokenId, $contextKey);
            }
            $rows[] = [$row, $links];
        }
        $previews = $this->previews($user, array_slice(array_values($urls), 0, self::PREVIEWS_MAX));

        return array_map(static function (array $row) use ($previews): array {
            [$message, $links]   = $row;
            $message['previews'] = array_values(array_filter(array_map(
                static fn (string $url): ?array => isset($previews[$url]) ? ['url' => $url] + $previews[$url]->toArray() : null,
                $links,
            )));

            return $message;
        }, $rows);
    }

    /**
     * @param array<string, mixed> $view ChatPresenter::message()
     * @param array{format: string, blocks: list<array<string, mixed>>}|null $body
     * @param array<string, list<string>> $reactions emoji => public ids
     *
     * @return array<string, mixed>
     */
    private function messageRow(ChatMessage $message, array $view, ?array $body, array $reactions, ChatUserInterface $user, ?string $contextKey): array
    {
        $counts = $this->reactionCounts($reactions, $user);
        $row    = [
            'id'   => $view['id'],
            'uuid' => $view['uuid'],
            // 2.45 (C2): the timeline position (microseconds, a JSON integer) and whether a merge / replace import wrote it.
            'sortKey' => $view['sortKey'],
            'history' => $view['history'],
            'kind'    => $view['kind'],
            'author'  => [
                'uuid'      => $view['authorUuid'],
                'name'      => $view['authorName'],
                'initials'  => $view['authorInitials'],
                'avatarUrl' => $view['authorAvatarUrl'],
                // 2.16: a bot card's author is a bot too (`botKey` names it; never a person).
                'bot'    => $message->isBot() || $message->isBotCard(),
                'badges' => $view['authorBadges'] ?? [],
            ],
            'mine'      => $view['mine'],
            'createdAt' => $view['createdAt'],
            'edited'    => $view['edited'],
            'deleted'   => $view['deleted'],
            'moderated' => $view['moderated'],
            // 2.18: `author` or `moderator` for a deleted message (as the web UI's placeholder), null otherwise.
            'deletedReason' => $this->deletedReason($view['deleted'] === true, $view['moderated'] === true),
            'pinned'        => $view['pinned'],
            'pinnedMessage' => $view['pinnedMessage'],
            'mentionsMe'    => $view['mentionsMe'],
            'reactions'     => $counts,
            'body'          => $body,
            // 2.18: the message in the web UI (only messages the reader may read are presented; null without a resolver).
            'webUrl' => $this->webUrls?->message($user, $message, $contextKey),
        ];
        // `mentionAll` is the enum `channel` | `here` (anything else stored in a row's meta is left out).
        if (in_array($view['mentionAll'] ?? null, self::MENTION_ALL, true)) {
            $row['mentionAll'] = $view['mentionAll'];
        }
        if (isset($view['authorBot'])) {
            $row['author']['botKey'] = $view['authorBot'];
            $row['cardRevision']     = $view['cardRevision'];
        }
        // 2.20 (CK-MCP-ORIGIN): `origin` / `editedOrigin` only on messages written or edited through an agent.
        // 2.42 (spec 027): `threadBroadcast` / `threadContext` only on broadcast replies.
        foreach (['forwarded', 'threadRootUuid', 'threadBroadcast', 'threadContext', 'thread', 'origin', 'editedOrigin'] as $optional) {
            if (array_key_exists($optional, $view)) {
                $row[$optional] = $view[$optional];
            }
        }
        // 2.25 (spec 011, audit ZMP-L6): a thread root whose original message was not imported (empty body, no author);
        // the client shows its own text. Absent on every other message.
        if (($view['importPlaceholder'] ?? false) === true) {
            $row['placeholder'] = true;
        }
        if (isset($row['thread']) && is_array($row['thread'])) {
            // 2.18: the root's thread panel in the web UI, while threads are on.
            $row['thread']['webUrl'] = $this->threads instanceof ChatThreads && $this->threads->enabled() ? $this->webUrls?->thread($user, $message, $contextKey) : null;
        }

        return $row;
    }

    /**
     * 2.18: why a message is gone, as the web UI's placeholder tells it ("Removed by a moderator" or "… deleted …").
     *
     * @return 'author'|'moderator'|null Null for a message that is not deleted
     */
    private function deletedReason(bool $deleted, bool $moderated): ?string
    {
        if (!$deleted) {
            return null;
        }

        return $moderated ? 'moderator' : 'author';
    }

    /**
     * Link previews for the reader (the provider filters what the reader may see), 10 URLs per call.
     *
     * @param list<string> $urls
     *
     * @return array<string, ChatLinkPreview>
     */
    private function previews(ChatUserInterface $user, array $urls): array
    {
        $previews = [];
        foreach (array_chunk($urls, 10) as $chunk) {
            // A provider answering more keys than asked never leaks them.
            foreach (array_intersect_key($this->linkPreviews->previews($user, $chunk), array_flip($chunk)) as $url => $preview) {
                $previews[(string) $url] = $preview;
            }
        }

        return $previews;
    }

    /**
     * Conversations the user closed and that stay closed now, and those muted now, in one query.
     *
     * @param list<int> $ids
     *
     * @return array{array<int, true>, array<int, DateTimeImmutable>}
     */
    private function participantStates(ChatUserInterface $user, array $ids): array
    {
        $now    = $this->clock->now();
        $closed = [];
        $muted  = [];
        foreach ($ids === [] ? [] : $this->participants->findForUser($user, $ids) as $id => $participant) {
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
     * 2.31: the `q` of the conversation list, trimmed and in lower case; null without one. Longer than
     * {@see self::LIST_SEARCH_MAX} characters: 400 `query_too_long`.
     */
    private function listSearch(Request $request): ?string
    {
        $value = $request->query->all()['q'] ?? null;
        $text  = is_string($value) ? trim(mb_scrub($value, 'UTF-8')) : '';
        if ($text === '') {
            return null;
        }
        $this->deny(mb_strlen($text) > self::LIST_SEARCH_MAX, 'query_too_long', Response::HTTP_BAD_REQUEST);

        return mb_strtolower($text);
    }

    private function limit(Request $request, int $default, int $max): int
    {
        $value = $request->query->get('limit');
        if ($value === null) {
            return $default;
        }
        $this->deny(!is_string($value) || preg_match('/^[1-9]\d{0,2}$/D', $value) !== 1 || (int) $value > $max, 'invalid_limit', Response::HTTP_BAD_REQUEST);

        return (int) $value;
    }

    private function messageId(Request $request, string $name): ?int
    {
        $value = $request->query->get($name);
        if ($value === null) {
            return null;
        }
        $this->deny(!is_string($value) || preg_match('/^[1-9]\d{0,17}$/D', $value) !== 1, 'invalid_cursor', Response::HTTP_BAD_REQUEST);

        return (int) $value;
    }

    /**
     * The JSON object of the body (at most 4 KB, 2.5: 48 KB for a write); 400 `invalid_json` otherwise.
     *
     * @return array<string, mixed>
     */
    private function payload(Request $request, int $maxBytes = self::MAX_JSON_BODY_BYTES): array
    {
        $content = $request->getContent();
        $this->deny(strlen($content) > $maxBytes, 'invalid_json', Response::HTTP_BAD_REQUEST);
        try {
            $data = json_decode($content, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST);
        }
        $this->deny(!is_array($data) || ($data !== [] && array_is_list($data)), 'invalid_json', Response::HTTP_BAD_REQUEST);

        /* @var array<string, mixed> $data */
        return $data;
    }

    private function deny(bool $condition, string $error, int $status): void
    {
        if ($condition) {
            throw new ChatApiException($error, $status);
        }
    }
}
