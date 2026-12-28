<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Push;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\ClientApi\ChatClientVisibility;
use Nowo\ChatKitBundle\Contract\ChatConversationContextInterface;
use Nowo\ChatKitBundle\Contract\ChatDesktopPresenceInterface;
use Nowo\ChatKitBundle\Contract\ChatPushSenderInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatPresence;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

use function hash;
use function in_array;
use function substr;

/**
 * Picks who gets a Web Push for a message, checked at delivery time: participants only (never everyone who
 * could read it), reachable, push enabled, not in "do not disturb", not muted, not yet read, the app not open in any
 * tab, buzzes only to people who accept them. The message text goes in only when the application enables
 * `push_preview` and the recipient keeps their own "message preview" on. The application's ChatPushSenderInterface
 * delivers the payloads.
 *
 * 2.11: `push_payload: ids` sends `{v: 1, kind: "chat.message", id, url, tag}` only; `push_desktop_dedupe` skips people
 * whose desktop client shows chat notifications now (ChatDesktopPresenceInterface, asked with the conversation's context
 * from ChatConversationContextInterface; without one, only a heartbeat without a context counts).
 *
 * Messenger handler (when symfony/messenger is installed); signed (JSON + HMAC) when the application signs its messages.
 */
#[AsMessageHandler(sign: true)]
final readonly class ChatPushDispatcher
{
    /** 2.11: the `v` of an ids-only payload. */
    public const int PAYLOAD_VERSION = 1;

    /** 2.11: the `kind` of an ids-only payload. */
    public const string KIND = 'chat.message';

    /**
     * Builds the dispatcher from the repositories, presence, access checks and the application's push sender.
     *
     * @param string $urlTemplate Notification click URL; `{uuid}` is replaced by the conversation id
     * @param string|null $icon Icon and badge URL of the notification; null omits them
     * @param ClockInterface $clock Clock used for the mute check
     * @param bool $preview Whether the body carries the message text (`push_preview`); otherwise a generic "New message"
     * @param ChatReferences|null $references Shows #references as each recipient may see them
     * @param ChatDesktopPresenceInterface|null $desktop 2.11: whose desktop client shows chat notifications now
     * @param string $payloadMode 2.11: `full` (title, body …) or `ids` (`{v, kind, id, url, tag}`, `push_payload`)
     * @param bool $desktopDedupe 2.11: skip people whose desktop client shows notifications (`push_desktop_dedupe`)
     * @param ChatConversationContextInterface|null $contexts 2.11: the conversation's context for the dedupe; null: none
     * @param ChatOwnedChannels|null $owned 2.48: ChatKit's own channels, whose members are read once per delivery
     * @param ChatKitConfigProviderInterface|null $runtimeSettings 2.14: `push_url` and `push_icon` (2.15: also `push_preview` and `push_payload`) asked on every delivery; null keeps $urlTemplate, $icon, $preview and $payloadMode
     */
    public function __construct(
        private ChatMessageRepository $messages,
        private ChatParticipantRepository $participants,
        private ChatUserSettingsRepository $settings,
        private ChatPresence $presence,
        private ChatAccess $access,
        private ChatMarkdownRenderer $markdown,
        private TranslatorInterface $translator,
        private ChatPushSenderInterface $sender,
        private string $urlTemplate = '/?chat={uuid}',
        private ?string $icon = null,
        private ClockInterface $clock = new Clock(),
        private bool $preview = false,
        private ?ChatReferences $references = null,
        private ?ChatDesktopPresenceInterface $desktop = null,
        private string $payloadMode = 'full',
        private bool $desktopDedupe = false,
        private ?ChatConversationContextInterface $contexts = null,
        private ?ChatKitConfigProviderInterface $runtimeSettings = null,
        private ?ChatOwnedChannels $owned = null,
    ) {
    }

    /**
     * Filters the candidate recipients of the message (reachable, push enabled, app not open, not muted, not
     * read yet, buzzes accepted) and hands the remaining ones to the push sender.
     *
     * @param DeliverChatPushMessage $command The message id and the candidate recipient ids
     */
    public function __invoke(DeliverChatPushMessage $command): void
    {
        $message = $this->messages->find($command->messageId);
        if (!$message instanceof ChatMessage || $message->isDeleted() || $command->recipientIds === []) {
            return;
        }
        $now    = $this->clock->now();
        $wanted = array_map(strval(...), $command->recipientIds);
        // REQ-SEC-006 item 2: only the rows of exactly these users (a folding collation may return look-alikes).
        $participants = array_values(array_filter(
            $this->participants->findForUserIds($message->getConversation(), $wanted),
            static fn (ChatParticipant $participant): bool => in_array((string) ChatUserReferences::key($participant->getUser()), $wanted, true),
        ));
        $users    = array_map(static fn (ChatParticipant $participant): ChatUserInterface => $participant->getUser(), $participants);
        $presence = $this->presence->statusOf($users);
        $settings = $this->settings->forUsers($users);

        $recipients = [];
        // 2.48: who may read it now, resolved once for this delivery (local only: nothing kept between deliveries).
        $readers  = null;
        $resolved = false;
        foreach ($participants as $participant) {
            $user        = $participant->getUser();
            $preferences = $settings[(string) ChatUserReferences::key($user)];
            if (!$this->access->isReachable($user) || !$preferences->isPushEnabled() || $preferences->getStatus($now) === 'dnd' || ($presence[$user->getChatPublicId()]['appOpen'] ?? false)) {
                continue;
            }
            // 2.48: read access again at delivery (a push queued before the conversation was hidden or the person was
            // removed is dropped), after the cheap filters.
            if (!$resolved) {
                $readers  = $this->readers($message);
                $resolved = true;
            }
            if ($readers === false) {
                return; // The channel is gone or hidden: nobody is told.
            }
            if ($readers === null ? !$this->access->canView($message->getConversation(), $user) : !isset($readers[(string) ChatUserReferences::key($user)])) {
                continue;
            }
            if ($this->isSilenced($participant, $message, $now) || ($message->isBuzz() && !$preferences->isBuzzEnabled())) {
                continue;
            }
            // 2.11: the desktop client shows it — a heartbeat of the conversation's context (none: a heartbeat without one).
            if ($this->desktopDedupe && $this->desktop?->canShowNotifications($user, $this->contextOf($message, $user)) === true) {
                continue;
            }
            $recipients[] = $user;
        }
        if ($recipients !== []) {
            // 2.14: the click URL and the icon are read for this delivery (runtime settings); 2.15: `push_preview` and
            // `push_payload` too.
            $links = $this->pushOptions();
            $this->sender->send($recipients, fn (ChatUserInterface $user): array => $this->payload($message, $user, $settings[(string) ChatUserReferences::key($user)]->isPushPreview(), $links));
        }
    }

    /**
     * 2.14 / 2.15: the click URL template, the icon, `push_preview` and `push_payload` for this delivery (runtime
     * settings), or the constructor values without a settings port.
     *
     * @return array{0: string, 1: string|null, 2: bool, 3: string}
     */
    private function pushOptions(): array
    {
        if (!$this->runtimeSettings instanceof ChatKitConfigProviderInterface) {
            return [$this->urlTemplate, $this->icon, $this->preview, $this->payloadMode];
        }

        return $this->runtimeSettings->current()->notificationOptions();
    }

    /** 2.11: the conversation's context for this recipient (the host's port); null when it has none. */
    private function contextOf(ChatMessage $message, ChatUserInterface $recipient): ?string
    {
        return $this->contexts?->contextKeyOf(ChatClientVisibility::referenceOf($this->access, $message->getConversation(), $recipient));
    }

    private function isSilenced(ChatParticipant $participant, ChatMessage $message, DateTimeImmutable $now): bool
    {
        return $participant->isMuted($now) || (int) $participant->getLastReadMessageId() >= (int) $message->getId();
    }

    /**
     * @param array{0: string, 1: string|null, 2: bool, 3: string} $links The click URL template, the icon, `push_preview` and `push_payload`
     *
     * @return array<string, int|string>
     */
    private function payload(ChatMessage $message, ChatUserInterface $recipient, bool $recipientPreview, array $links): array
    {
        [$urlTemplate, $icon, $preview, $payloadMode] = $links;
        $conversation                                 = $message->getConversation();
        if ($payloadMode === 'ids') {
            // 2.11 (`push_payload: ids`): ids only; the receiver fetches the preview. The tag is opaque.
            return [
                'v'    => self::PAYLOAD_VERSION,
                'kind' => self::KIND,
                'id'   => $message->getUuid(),
                'url'  => str_replace('{uuid}', $conversation->getUuid(), $urlTemplate),
                'tag'  => 'c' . substr(hash('sha256', 'nowo-chat:' . $conversation->getUuid()), 0, 32),
            ];
        }
        $locale = $recipient->getChatLocale();
        $author = $message->getAuthor();
        // 2.16: a bot card reads as its bot ("Beacon alerts"), never "Deleted user".
        $authorName = $message->getBot()['name'] ?? $author?->getChatDisplayName() ?? $this->translator->trans('chat.deleted_user', [], 'NowoChatKitBundle', $locale);
        $title      = match (true) {
            $conversation->isChannel()                                                                         => '#' . ($this->access->channel((string) $conversation->getChannelKey())->label ?? '') . ' · ' . $authorName,
            $conversation->isSupport() && !ChatUserReferences::same($author, $conversation->getSupportOwner()) => $this->translator->trans('chat.support_title', [], 'NowoChatKitBundle', $locale),
            default                                                                                            => $authorName,
        };
        $body = match (true) {
            $message->isBuzz() => $this->translator->trans('chat.buzz_received', ['%name%' => $authorName], 'NowoChatKitBundle', $locale),
            // 2.7 (spec 259): a message of files only: the generic line (never a file name).
            $preview && $recipientPreview && $message->getBody() === '' => $this->translator->trans('chat.attachment.preview', [], 'NowoChatKitBundle', $locale),
            // `push_preview`: message text on lock screens only when the application opts in and the recipient keeps it.
            $preview && $recipientPreview => $this->references instanceof ChatReferences
                ? $this->references->plainText($this->markdown, $message->getBody(), $recipient, 140, $locale, $message->getConversation(), botKey: $message->getBotKey())
                : $this->markdown->plainText($message->getBody(), 140),
            default => $this->translator->trans('chat.new_message', [], 'NowoChatKitBundle', $locale),
        };

        return array_filter([
            'event' => 'chat.message',
            'title' => $title,
            'body'  => $body,
            // One notification per conversation, replaced by the next one (no stack of toasts).
            'tag'   => 'chat-' . $conversation->getUuid(),
            'url'   => str_replace('{uuid}', $conversation->getUuid(), $urlTemplate),
            'icon'  => $icon,
            'badge' => $icon,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * 2.48: the readers of a ChatKit-owned channel now, by user key, read once per delivery (its row and its members:
     * a constant number of queries, whatever the number of recipients); false when the channel is gone or hidden (the
     * whole delivery is dropped). Null for any other conversation (direct, support, a host channel): each recipient is
     * checked with ChatAccess::canView().
     *
     * @return array<string, true>|false|null
     */
    private function readers(ChatMessage $message): array|false|null
    {
        $conversation = $message->getConversation();
        $key          = $conversation->isChannel() ? (string) $conversation->getChannelKey() : '';
        if (!$this->owned instanceof ChatOwnedChannels || $key === '' || !$this->owned->owns($key)) {
            return null;
        }
        $row = $this->owned->row($key);
        if (!$row instanceof ChatChannel) {
            return false;
        }
        $readers = [];
        foreach ($this->owned->members($row) as $member) {
            $readers[(string) ChatUserReferences::key($member)] = true;
        }

        return $readers;
    }
}
