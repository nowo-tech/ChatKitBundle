<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use Nowo\ChatKitBundle\Avatar\ChatAvatars;
use Nowo\ChatKitBundle\Badge\ChatAuthorBadges;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatAuthorBadgeVariant;
use Nowo\ChatKitBundle\Enum\SupportStatus;
use Nowo\ChatKitBundle\Model\ChatAuthorBadge;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatThreadContextView;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Support\ChatSupportPolicy;
use Nowo\ChatKitBundle\Support\ChatSupportTopics;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_map;
use function class_exists;
use function is_string;
use function str_contains;
use function str_replace;
use function ucfirst;

use const DATE_ATOM;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

/**
 * JSON shapes for the dock. Message HTML is the server-sanitised render; every other string is plain text the
 * client inserts with textContent.
 */
final readonly class ChatPresenter
{
    public const string DOMAIN = 'NowoChatKitBundle';

    /**
     * Builds the presenter from the Markdown renderer (previews) and the translator (fallback titles).
     *
     * @param ChatMarkdownRenderer $markdown Builds plain-text previews of the last message
     * @param TranslatorInterface $translator Translates fallback titles in the bundle domain
     * @param ChatSupportTopics $topics Topic labels of support tickets and bot messages
     * @param ChatSupportPolicy $policy Readable ticket numbers and the read-only rule
     * @param ChatReferences|null $references Fills #reference cards for the viewer; null leaves the slots empty
     * @param ChatAvatars|null $avatars 1.16: profile picture URLs of the request; null gives null everywhere
     * @param ChatAuthorBadges|null $authorBadges 1.29: the author badges of the request; null gives none
     */
    public function __construct(
        private ChatMarkdownRenderer $markdown,
        private TranslatorInterface $translator,
        private ChatSupportTopics $topics,
        private ChatSupportPolicy $policy,
        private ?ChatReferences $references = null,
        private ?ChatAvatars $avatars = null,
        private ?ChatAuthorBadges $authorBadges = null,
        private ?ChatAccess $access = null,
    ) {
    }

    /**
     * 1.16: resolves the profile pictures of a response's people in one resolver call. Callers pass only people the
     * viewer may see (after the access filters); the shapes built afterwards read the memo.
     *
     * @param iterable<ChatUserInterface|null> $users The people of the response
     */
    public function primeAvatars(iterable $users): void
    {
        $this->avatars?->prime($users);
    }

    /**
     * 1.29 (Beacon spec 234): resolves the author badges of a response's messages in one provider call (none without
     * an application provider). Callers pass only messages the viewer may read; message() then reads the memo.
     *
     * @param iterable<ChatMessage> $messages The messages of the response
     */
    public function primeAuthorBadges(iterable $messages): void
    {
        $this->authorBadges?->prime($messages);
    }

    /**
     * 1.16: the profile picture URL of a person shown in a response (contacts, members, the dock's `me`).
     *
     * @param ChatUserInterface|null $user The person; null gives null
     *
     * @return string|null The URL, or null for the initials
     */
    public function avatarUrl(?ChatUserInterface $user): ?string
    {
        return $this->avatars?->urlOf($user);
    }

    /**
     * 1.16: whose picture a conversation summary shows: the peer of a direct thread, the requester of a support thread
     * seen by an agent; nobody for a channel or the requester's own support thread.
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $viewer The user the summary is built for
     * @param ChatUserInterface|null $peer The direct peer; null otherwise or when gone
     * @param bool $viewerIsAgent Whether the viewer is a support agent
     *
     * @return ChatUserInterface|null The person, or null for no picture
     */
    public function avatarPerson(ChatConversation $conversation, ChatUserInterface $viewer, ?ChatUserInterface $peer, bool $viewerIsAgent): ?ChatUserInterface
    {
        if ($conversation->isDirect()) {
            return $peer;
        }
        $owner = $conversation->isSupport() ? $conversation->getSupportOwner() : null;

        return $viewerIsAgent && $owner instanceof ChatUserInterface && !ChatUserReferences::same($owner, $viewer) ? $owner : null;
    }

    /**
     * Conversation summary for the dock list and header: title / subtitle / initials by kind, status, unread
     * count and a preview of the last message. Since 1.26.1 `lastMessageId` names that message: open windows compare it
     * with their newest one (`lastMessageAt` has second precision).
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $viewer The user the summary is built for
     * @param ChatUserInterface|null $peer The other person of a direct thread; null otherwise or when gone
     * @param ChatChannel|null $channel The channel of a channel conversation; null otherwise
     * @param bool $canSend Whether the viewer may write
     * @param int $unread Unread messages for the viewer
     * @param ChatMessage|null $last The newest message; null when none is known
     * @param bool $viewerIsAgent Whether the viewer is a support agent (support thread titles)
     * @param bool $peerOnline Whether the direct peer is online
     * @param array{status: string, text: string|null, emoji: string|null}|null $peerStatus What the viewer sees of the direct peer's status (ChatPresence::forViewer()); null = offline, no text
     * @param string|null $cardContext 2.6 (audit ZCI-L3): the client API context (the preview's typed cards)
     * @param bool $cardApi 2.6 (audit ZCI-L3): presented for the client API
     *
     * @return array<string, mixed> The JSON shape
     */
    public function conversation(
        ChatConversation $conversation,
        ChatUserInterface $viewer,
        ?ChatUserInterface $peer,
        ?ChatChannel $channel,
        bool $canSend,
        int $unread = 0,
        ?ChatMessage $last = null,
        bool $viewerIsAgent = false,
        bool $peerOnline = false,
        ?array $peerStatus = null,
        ?string $cardContext = null,
        bool $cardApi = false,
    ): array {
        [$title, $subtitle, $initials] = $this->heading($conversation, $viewer, $peer, $channel, $viewerIsAgent);

        return [
            'uuid'     => $conversation->getUuid(),
            'kind'     => $conversation->getKind()->value,
            'title'    => $title,
            'subtitle' => $subtitle,
            'initials' => $initials,
            // 1.16: the picture of the person the bubble shows (sanitised; null: the initials).
            'avatarUrl'  => $this->avatarUrl($this->avatarPerson($conversation, $viewer, $peer, $viewerIsAgent)),
            'peerUuid'   => $peer?->getChatPublicId(),
            'channelKey' => $conversation->getChannelKey(),
            // 2.19 (spec 010): the ChatKit-owned channel block; the JSON APIs fill it, null for any other conversation.
            'channel'        => null,
            'supportStatus'  => $conversation->getSupportStatus()?->value,
            'supportContext' => $conversation->getSupportContext(),
            'ticket'         => $this->ticket($conversation),
            'canSend'        => $canSend,
            'peerOnline'     => $peerOnline,
            // 1.10: available, busy, away, dnd or offline (invisible people are offline), and the custom status.
            'peerStatus'      => $peerStatus['status'] ?? 'offline',
            'peerStatusText'  => $peerStatus['text'] ?? null,
            'peerStatusEmoji' => $peerStatus['emoji'] ?? null,
            'unread'          => $unread,
            'lastMessageAt'   => ($last?->getCreatedAt() ?? $conversation->getLastMessageAt())->format(DATE_ATOM),
            'lastMessageId'   => $last?->getId(),
            'lastMessage'     => $last instanceof ChatMessage ? [
                'preview' => match (true) {
                    $last->isDeleted(), $last->isBuzz() => '',
                    $last->isBot(), $last->isSystem()   => mb_substr($this->botText($last), 0, 90),
                    // 2.7 (spec 259): a message of files only (its text is empty).
                    $last->getBody() === '' => $this->trans('chat.attachment.preview'),
                    default                 => $this->plainText($last->getBody(), $viewer, 90, $conversation, $cardContext, $cardApi, $last->getBotKey()),
                },
                'buzz'      => $last->isBuzz(),
                'pin'       => $last->isPinLine(),
                'deleted'   => $last->isDeleted(),
                'moderated' => $last->isModerated(),
                'mine'      => $last->isAuthoredBy($viewer),
                // 2.39 (spec 024): no author prefix for a channel or system line.
                'authorName' => $last->isSystem() ? null : $last->getBot()['name'] ?? $last->getAuthor()?->getChatDisplayName(),
                'system'     => $last->isSystem(),
            ] : null,
        ];
    }

    /**
     * 1.38: the title, subtitle and initials of a conversation as the viewer's list shows them (the one rule of
     * conversation() and of the SearchKit conversation group): a direct conversation is the other person (or "Deleted
     * user"), a channel `#label`, a support ticket its owner for an agent and its ticket label for anyone else.
     *
     * @param ChatConversation $conversation The conversation
     * @param ChatUserInterface $viewer The user the heading is built for
     * @param ChatUserInterface|null $peer The other person of a direct thread; null otherwise or when gone
     * @param ChatChannel|null $channel The channel of a channel conversation; null otherwise
     * @param bool $viewerIsAgent Whether the viewer is a support agent (support thread titles)
     *
     * @return array{string, string, string} Title, subtitle and initials
     */
    public function heading(ChatConversation $conversation, ChatUserInterface $viewer, ?ChatUserInterface $peer, ?ChatChannel $channel, bool $viewerIsAgent = false): array
    {
        return match (true) {
            $conversation->isDirect() => [
                $peer?->getChatDisplayName() ?? $this->trans('chat.deleted_user'),
                $peer?->getChatEmail() ?? '',
                $peer?->getChatInitials() ?? '?',
            ],
            // 1.24: the channel's subtitle (topic) and icon, when the application gives them.
            $conversation->isChannel() => ['#' . ($channel->label ?? ''), $this->clip($channel?->subtitle, ChatChannel::SUBTITLE_MAX_LENGTH) ?? $this->trans('chat.channel'), $this->clip($channel?->icon, ChatChannel::ICON_MAX_LENGTH) ?? '#'],
            default                    => $this->supportTitle($conversation, $viewer, $viewerIsAgent),
        };
    }

    /**
     * 1.38: the label of a support ticket, the same for its owner and every agent: `SUP-000123 · Topic`.
     *
     * @param ChatConversation $conversation A support conversation
     *
     * @return string|null The label; null for an intake draft (no ticket number) and other kinds
     */
    public function ticketLabel(ChatConversation $conversation): ?string
    {
        $number = $conversation->isSupport() ? $this->policy->format($conversation->getTicketNumber()) : null;

        return $number === null ? null : $number . ' · ' . $this->topics->label($conversation->getTicketTopic());
    }

    /**
     * Message shape for the dock (sanitized HTML with the viewer's #reference cards, author, flags, reactions and.
     *
     * @mentions).
     *
     * @param ChatMessage $message The message
     * @param ChatUserInterface|null $viewer The reader (sets `mine`); null for viewer-neutral realtime payloads
     * @param array<string, list<string>> $reactions emoji => public ids of the people who reacted
     * @param string|null $cardContext 2.6 (audit ZCI-L3): the client API context (typed cards rendered in it)
     * @param bool $cardApi 2.6 (audit ZCI-L3): presented for the client API
     * @param list<array<string, mixed>>|null $attachments 2.7 (spec 259): the message's clean files (ChatAttachmentView::toArray()); null: no `attachments` key (attachments off)
     *
     * @return array<string, mixed> The JSON shape
     */
    public function message(ChatMessage $message, ?ChatUserInterface $viewer, array $reactions = [], ?string $cardContext = null, bool $cardApi = false, ?array $attachments = null): array
    {
        $author   = $message->getAuthor();
        $system   = $message->isSystem();
        $ids      = $message->isDeleted() || $system ? [] : ChatMentions::parse($message->getBody());
        $mentions = [];
        foreach ($ids as $uuid => $name) {
            $mentions[] = ['uuid' => $uuid, 'name' => $name];
        }

        // 1.24: `@channel` / `@here` (only stored when the application allowed it).
        $all = $message->isDeleted() ? null : $message->getMentionAll();
        $bot = $message->isBot();
        // 2.16 (Beacon spec 275): a bot card's author is the bot identity snapshot, never a person.
        $botCard = $message->getBot();
        // 1.29: the host's badges of the author (plain text, allow-listed variant); none for bot and system lines. 2.16:
        // a bot card always carries the "Bot" badge (and only it), so its name cannot pass for a member's.
        $badges = match (true) {
            $botCard !== null => [new ChatAuthorBadge($this->trans('chat.bot_badge'), ChatAuthorBadgeVariant::Info)],
            $bot || $system   => [],
            default           => $this->authorBadges?->of($message) ?? [],
        };
        // #references: cards the viewer may open, the neutral chip for the rest; empty slots without a viewer.
        $filled = $bot || $system || $message->isDeleted() || !$this->references instanceof ChatReferences
            ? ['html' => $this->markdown->htmlOf($message), 'references' => [], 'pending' => false]
            : $this->references->fill($this->markdown->htmlOf($message), $message->getBody(), $viewer, $message->getConversation(), $cardContext, $cardApi, $message->getBotKey());

        // 2.25 (spec 011): a guest author shows its name with the source, initials and no avatar; an erased one is a
        // deleted user. A placeholder root shows "Original message not imported".
        $guest       = $message->getGuestAuthor();
        $import      = $message->getImport();
        $guestName   = $guest instanceof ChatGuestAuthor && !$guest->isErased() ? $this->guestName($guest->getDisplayName(), $guest->getSource()) : null;
        $placeholder = $message->isImportPlaceholder();

        return [
            'id'   => $message->getId(),
            'uuid' => $message->getUuid(),
            // 2.45 (D8, C2): the timeline position (microseconds, a JSON integer: exact in JS) and the history flag.
            'sortKey'    => $message->getSortKey(),
            'history'    => $message->isHistory(),
            'authorUuid' => $author?->getChatPublicId(),
            // 2.39 (spec 024): a channel or system line has no author name (its text names who did it, if anyone).
            'authorName' => match (true) {
                $bot    => $this->trans('chat.support_bot'),
                $system => null,
                default => $botCard['name'] ?? $author?->getChatDisplayName() ?? $guestName ?? $this->trans($placeholder ? 'chat.import.placeholder_author' : 'chat.deleted_user'),
            },
            'authorInitials'  => $bot ? '★' : ($botCard !== null ? mb_strtoupper(mb_substr($botCard['name'], 0, 1)) : ($author?->getChatInitials() ?? ($guest instanceof ChatGuestAuthor && !$guest->isErased() ? mb_strtoupper(mb_substr($guest->getDisplayName(), 0, 1)) : '?'))),
            'authorAvatarUrl' => $bot ? null : ($botCard !== null ? $botCard['avatar'] : $this->avatarUrl($author)),
            'mine'            => $viewer instanceof ChatUserInterface && $message->isAuthoredBy($viewer),
            'kind'            => $message->getKind(),
            // 1.33: never UiKit's context-menu / card attributes in a message (UiKit 2.54 SECURITY).
            'html' => ChatMarkdownRenderer::stripAttributes(match (true) {
                $bot => $this->botHtml($message),
                // 1.24: a system line is always text (its key translated, its parameters escaped with it).
                $system      => '<p>' . $this->escape($this->botText($message)) . '</p>',
                $placeholder => '<p>' . $this->escape($this->trans('chat.import.placeholder')) . '</p>',
                default      => $filled['html'],
            }),
            'createdAt' => $message->getCreatedAt()->format(DATE_ATOM),
            'edited'    => $message->isEdited(),
            'deleted'   => $message->isDeleted(),
            'moderated' => $message->isModerated(),
            'reactions' => $reactions,
            // Members the message mentions (from its stored tokens, no query) and whether the viewer is one of them.
            'mentions'   => $mentions,
            'mentionsMe' => $viewer instanceof ChatUserInterface && (isset($ids[$viewer->getChatPublicId()]) || ($all !== null && !$message->isAuthoredBy($viewer))),
            // Cards of the references the viewer may open (the editor turns them back into tokens); `refsPending`:
            // a viewer-neutral payload the client fetches again for its user — its #reference slots, or a bot line,
            // translated in the locale of the request that posted it (an agent's), not the reader's.
            'references' => $filled['references'],
            // 1.36: a forward's marker names its source only for a viewer who may read it.
            'refsPending' => $filled['pending'] || (($bot || $system || $message->isForwarded()) && !$viewer instanceof ChatUserInterface),
            // 1.10: pinned to the top of the conversation; a pin line names the message it is about.
            'pinned'        => $message->getPinnedAt() instanceof DateTimeImmutable,
            'pinnedMessage' => $message->getPinnedMessageUuid(),
        ] + ($all === null ? [] : ['mentionAll' => $all])
            // 1.29 (Beacon spec 234): only when the author has badges, so a host without a provider sees 1.28's shape.
            + ($badges === [] ? [] : ['authorBadges' => array_map(static fn (ChatAuthorBadge $badge): array => $badge->toArray(), $badges)])
            // 2.16: only on bot cards (other messages keep 2.15's shape): the bot's key and the card revision.
            + ($botCard === null ? [] : ['authorBot' => $botCard['key'], 'cardRevision' => $message->getCardRevision()])
            // 1.36: only on forwards, thread replies and thread roots, so other messages keep 1.35's shape.
            + ($message->isForwarded() && !$message->isDeleted() ? ['forwarded' => $this->forwardMarker($message, $viewer)] : [])
            // 2.6 (spec 259): only on messages with typed cards (no forward in v1), so other messages keep 2.5's shape.
            + (!$message->isDeleted() && !$bot && !$system && $this->references?->hasCards($message->getBody()) === true ? ['hasCards' => true] : [])
            + ($message->getThreadRoot() instanceof ChatMessage ? ['threadRootUuid' => $message->getThreadRoot()->getUuid()] : [])
            // 2.42 (spec 027): only on broadcast replies (other messages keep 2.41's shape); the context is built for
            // this reader from the root of the same conversation, never once the reply is deleted.
            + ($message->isThreadBroadcast() ? ['threadBroadcast' => true] : [])
            + ($this->threadContext($message) ?? [])
            // 2.7 (spec 259): the files, only while attachments are on (other hosts keep 2.6's shape).
            + ($attachments === null ? [] : ['attachments' => $message->isDeleted() ? [] : $attachments])
            // 2.20 (CK-MCP-ORIGIN): only on messages written or edited through an agent (others keep 2.19's shape); the
            // client shows the "via agent" badge (its label from the host's map, in the reader's locale).
            // 2.25 (spec 011): only on imported rows (other rows keep their shape).
            + ($import === null ? [] : ['imported' => ['source' => $import['source'], 'importedAt' => $import['at']]])
            + ($placeholder ? ['importPlaceholder' => true] : [])
            + ($guest instanceof ChatGuestAuthor ? ['authorGuest' => ['id' => $guest->getUuid(), 'source' => $guest->getSource()]] : [])
            + ($message->getOrigin() === null ? [] : ['origin' => $message->getOrigin()])
            + ($message->getEditedOrigin() === null ? [] : ['editedOrigin' => $message->getEditedOrigin()])
            + ($message->getThreadReplyCount() > 0 ? ['thread' => [
                'count'       => $message->getThreadReplyCount(),
                'lastReplyAt' => $message->getThreadLastReplyAt()?->format(DATE_ATOM),
            ]] : []);
    }

    /**
     * 2.42 (spec 027, C2): the "replied to a thread" context of a broadcast reply: the root, its author's name and public
     * id (null once the root is deleted, a placeholder or its account is gone), the viewer-neutral excerpt and whether
     * the root is gone. Null for every other message and for a deleted broadcast reply.
     *
     * @return array{threadContext: array{rootUuid: string, author: array{name: string, publicId: string|null}|null, excerpt: string|null, deleted: bool, placeholder?: true}}|null
     */
    private function threadContext(ChatMessage $message): ?array
    {
        $view = ChatThreadContextView::of($message);
        $root = $message->getThreadRoot();
        if (!$view instanceof ChatThreadContextView || !$root instanceof ChatMessage) {
            return null;
        }
        $author = null;
        if (!$view->deleted && !$view->placeholder) {
            $user   = $root->getAuthor();
            $guest  = $root->getGuestAuthor();
            $bot    = $root->isBotCard() ? $root->getBot() : null;
            $name   = $bot['name'] ?? $user?->getChatDisplayName() ?? ($guest instanceof ChatGuestAuthor && !$guest->isErased() ? $this->guestName($guest->getDisplayName(), $guest->getSource()) : null);
            $author = $name === null ? null : ['name' => $name, 'publicId' => $bot === null ? $user?->getChatPublicId() : null];
        }

        return ['threadContext' => [
            'rootUuid' => $view->rootUuid,
            'author'   => $author,
            'excerpt'  => $view->excerpt,
            'deleted'  => $view->deleted,
        ] + ($view->placeholder ? ['placeholder' => true] : [])];
    }

    /**
     * 1.36: where a forward came from, for this viewer: the kind of the source conversation and (a channel) its name,
     * only when the viewer may read it now; otherwise nothing (the neutral "Forwarded"). The source's author is never
     * named.
     *
     * @param ChatMessage $message The forward
     * @param ChatUserInterface|null $viewer The viewer; null for a viewer-neutral payload (the client fetches it again)
     *
     * @return array{from: string|null, label: string|null}
     */
    public function forwardMarker(ChatMessage $message, ?ChatUserInterface $viewer): array
    {
        $source = $message->getForwardedFromConversation();
        if (!$source instanceof ChatConversation || !$viewer instanceof ChatUserInterface || !$this->access instanceof ChatAccess || !$this->access->canView($source, $viewer)) {
            return ['from' => null, 'label' => null];
        }

        return ['from' => $source->getKind()->value, 'label' => $source->isChannel() ? $this->access->channel((string) $source->getChannelKey())?->label : null];
    }

    /**
     * Ticket block of a support conversation: readable number, topic, status, assignee, dates and the read-only flag.
     *
     * @param ChatConversation $conversation The conversation
     *
     * @return array<string, mixed>|null The block; null for other kinds (a draft has a null `number`)
     */
    public function ticket(ChatConversation $conversation): ?array
    {
        if (!$conversation->isSupport()) {
            return null;
        }
        $status   = ($conversation->getSupportStatus() ?? SupportStatus::Open)->value;
        $assignee = $conversation->getAssignee();
        $owner    = $conversation->getSupportOwner();

        return [
            'uuid'          => $conversation->getUuid(),
            'number'        => $this->policy->format($conversation->getTicketNumber()),
            'topic'         => $conversation->getTicketTopic(),
            'topicLabel'    => $this->topics->label($conversation->getTicketTopic()),
            'topicEmoji'    => $this->topics->topicEmoji($conversation->getTicketTopic()),
            'status'        => $status,
            'statusLabel'   => $this->trans('chat.support_status_' . $status),
            'statusEmoji'   => $this->topics->statusEmoji($status),
            'requester'     => $owner instanceof ChatUserInterface ? ['uuid' => $owner->getChatPublicId(), 'name' => $owner->getChatDisplayName()] : null,
            'assignee'      => $assignee instanceof ChatUserInterface ? ['uuid' => $assignee->getChatPublicId(), 'name' => $assignee->getChatDisplayName()] : null,
            'createdAt'     => $conversation->getCreatedAt()->format(DATE_ATOM),
            'lastMessageAt' => $conversation->getLastMessageAt()->format(DATE_ATOM),
            'resolvedAt'    => $conversation->getResolvedAt()?->format(DATE_ATOM),
            'readOnly'      => $this->policy->isReadOnly($conversation),
        ];
    }

    /**
     * Text of a bot message for the current locale (its key translated, `%topic%` as the topic label).
     *
     * @param ChatMessage $message A bot message
     *
     * @return string The text
     */
    public function botText(ChatMessage $message): string
    {
        $meta   = $message->getMeta() ?? [];
        $params = [];
        foreach ($meta['params'] ?? [] as $name => $value) {
            $params['%' . $name . '%'] = $value;
        }
        $topic = $meta['topic'] ?? null;
        if (is_string($topic)) {
            $params['%topic%'] = $this->topics->label($topic);
        }
        // 2.19 (spec 010): a channel line names its author (the actor) for each reader; "Deleted user" once erased.
        if (($meta['actor'] ?? false) === true) {
            $params['%actor%'] = $message->getAuthor()?->getChatDisplayName() ?? $this->trans('chat.deleted_user');
        }
        // 2.25 (spec 011, Q-I-17): the import line names the source and the date in the reader's locale.
        if (isset($meta['import']) && $message->isSystem()) {
            $params['%source%'] = $this->sourceLabel($meta['import']['source']);
            $params['%date%']   = $this->date($meta['params']['date'] ?? '');
        }
        $domain = $meta['domain'] ?? null;
        $text   = $this->topics->text($message->getBody(), $domain, $params);

        // 2.19 (amendment D): a system line whose key this application does not translate shows a neutral text, never the key.
        return $message->isSystem() && is_string($domain) && $text === $message->getBody() && str_contains($text, '.') && !str_contains($text, ' ')
            ? $this->trans('chat.system_line_unknown')
            : $text;
    }

    /**
     * HTML of a bot message: its text in a paragraph, after the line's decorative emoji (`aria-hidden`) when any.
     */
    private function botHtml(ChatMessage $message): string
    {
        $topic = $message->getMeta()['topic'] ?? null;
        $emoji = $this->topics->botEmoji($message->getBody(), is_string($topic) ? $topic : null);

        return '<p>' . ($emoji === '' ? '' : '<span class="nowo-chat-deco" aria-hidden="true">' . $this->escape($emoji) . '</span>')
            . $this->escape($this->botText($message)) . '</p>';
    }

    /**
     * 1.24: an application-given channel text for the dock: trimmed, without control characters, line separators,
     * bidirectional marks / overrides / isolates, zero-width spaces and BOMs (the zero-width joiner of emoji sequences
     * stays), at most `$max` characters; null when nothing is left.
     */
    private function clip(?string $text, int $max): ?string
    {
        $text = mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', (string) $text)), 0, $max);

        return $text === '' ? null : $text;
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @return array{string, string, string}
     */
    private function supportTitle(ChatConversation $conversation, ChatUserInterface $viewer, bool $viewerIsAgent): array
    {
        $owner  = $conversation->getSupportOwner();
        $ticket = $this->ticketLabel($conversation);
        if ($viewerIsAgent && $owner instanceof ChatUserInterface && !ChatUserReferences::same($owner, $viewer)) {
            return [$owner->getChatDisplayName(), $ticket ?? $this->trans('chat.support_thread'), $owner->getChatInitials()];
        }

        return $ticket === null
            ? [$this->trans('chat.support_title'), $this->trans('chat.support_hint'), '★']
            : [$ticket, $this->trans('chat.support_title'), '★'];
    }

    /**
     * Plain text of a message for the viewer (#references as the viewer may see them).
     */
    private function plainText(string $body, ChatUserInterface $viewer, int $maxLength, ?ChatConversation $conversation = null, ?string $cardContext = null, bool $cardApi = false, ?string $botKey = null): string
    {
        return $this->references instanceof ChatReferences
            ? $this->references->plainText($this->markdown, $body, $viewer, $maxLength, null, $conversation, $cardContext, $cardApi, $botKey)
            : $this->markdown->plainText($body, $maxLength);
    }

    /**
     * "María (Other chat)": a guest's name with its source.
     */
    private function guestName(string $name, string $source): string
    {
        return $this->translator->trans('chat.import.guest_name', ['%name%' => $name, '%source%' => $this->sourceLabel($source)], self::DOMAIN);
    }

    /**
     * The label of a source slug (`other_chat` → `Other chat`).
     */
    private function sourceLabel(string $source): string
    {
        return ucfirst(str_replace('_', ' ', $source));
    }

    /**
     * A `Y-m-d` date in the reader's locale (medium format); the value itself when it is not a date or intl is missing.
     */
    private function date(string $date): string
    {
        $value     = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        $locale    = $this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : 'en';
        $formatted = $value instanceof DateTimeImmutable && class_exists(IntlDateFormatter::class) ? (new IntlDateFormatter($locale, IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, 'UTC'))->format($value) : false;

        return is_string($formatted) ? $formatted : $date;
    }

    private function trans(string $key): string
    {
        return $this->translator->trans($key, [], self::DOMAIN);
    }
}
