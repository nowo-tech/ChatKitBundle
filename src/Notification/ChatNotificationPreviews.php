<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Notification;

use Nowo\ChatKitBundle\Attachment\ChatAttachmentViews;
use Nowo\ChatKitBundle\ClientApi\ChatClientVisibility;
use Nowo\ChatKitBundle\Contract\ChatAccessInterface;
use Nowo\ChatKitBundle\Contract\ChatNotificationPreviewPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatNotificationPreviewsInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Model\ChatClientConversationRef;
use Nowo\ChatKitBundle\Model\ChatNotificationPreview;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_slice;
use function count;
use function implode;
use function mb_scrub;
use function preg_match_all;
use function rtrim;
use function trim;

/**
 * 2.11: the notification preview of a message for one viewer, checked at call time (ChatNotificationPreviewsInterface).
 *
 * Every refusal (unknown or deleted message, conversation not readable now or outside the request's context, muted for
 * the viewer) answers the same null, and the client API the same 404 (status, body, headers, audit reason). There is no
 * early exit between the cases that exist: the viewer's participant row (the mute) is read in every case. The queries
 * are not identical for an unknown uuid, which skips the conversation checks. Only a preview that is shown reads more:
 * the host's maximum, the viewer's own "message preview" choice (off caps the level at `sender`) and the files.
 *
 * Stateless (FrankenPHP worker mode, kernel reset false).
 */
final readonly class ChatNotificationPreviews implements ChatNotificationPreviewsInterface
{
    /** How much text is rendered before the cut to {@see ChatNotificationPreview::TEXT_MAX_LENGTH} grapheme clusters. */
    private const int RENDER_LENGTH = 1000;

    /**
     * @param ChatMessageRepository $messages Messages by uuid
     * @param ChatParticipantRepository $participants The viewer's mute
     * @param ChatVoter $voter The web UI's read rule
     * @param ChatAccess $access Channel names, the peer of a direct conversation
     * @param ChatAccessInterface $uuidAccess Read checks by uuid (canRead)
     * @param ChatNotificationPreviewPolicyInterface $policy The host's maximum
     * @param ChatMarkdownRenderer $markdown Plain text
     * @param TranslatorInterface $translator The deleted-user, support and buzz texts
     * @param ChatReferences $references #references as the viewer may see them
     * @param ChatUserSettingsRepository $settings The viewer's own "message preview" choice
     * @param ChatAttachmentViews|null $attachments The files of a message (null while attachments are off)
     * @param ClockInterface $clock Clock of the mute check
     */
    public function __construct(
        private ChatMessageRepository $messages,
        private ChatParticipantRepository $participants,
        private ChatVoter $voter,
        private ChatAccess $access,
        private ChatAccessInterface $uuidAccess,
        private ChatNotificationPreviewPolicyInterface $policy,
        private ChatMarkdownRenderer $markdown,
        private TranslatorInterface $translator,
        private ChatReferences $references,
        private ChatUserSettingsRepository $settings,
        private ?ChatAttachmentViews $attachments = null,
        private ClockInterface $clock = new Clock(),
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function preview(ChatUserInterface $viewer, string $messageUuid, ChatPreviewLevel $requested, ?string $contextKey = null): ?ChatNotificationPreview
    {
        $message = $this->messages->findOneByUuid($messageUuid);
        $visible = $message instanceof ChatMessage && $this->voter->decide(ChatVoter::VIEW, $message->getConversation(), $viewer);

        return $this->previewOf($viewer, $message, $visible, $requested, $contextKey);
    }

    /**
     * {@inheritDoc}
     */
    public function canRead(ChatUserInterface|string $viewer, string $messageUuid): bool
    {
        $message = $this->messages->findOneByUuid($messageUuid);

        return $message instanceof ChatMessage && !$message->isDeleted() && $this->uuidAccess->canView($viewer, $message->getConversation()->getUuid());
    }

    /**
     * The preview of a message already looked up (the client API checks visibility with its context first).
     *
     * @internal
     *
     * @param ChatUserInterface $viewer The viewer
     * @param ChatMessage|null $message The message; null when the uuid is unknown
     * @param bool $visible Whether the viewer may read its conversation now (in the request's context)
     * @param ChatPreviewLevel $requested The requested level
     * @param string|null $contextKey The client API context
     *
     * @return ChatNotificationPreview|null The preview; null for every refusal
     */
    public function previewOf(ChatUserInterface $viewer, ?ChatMessage $message, bool $visible, ChatPreviewLevel $requested, ?string $contextKey = null): ?ChatNotificationPreview
    {
        // The mute lookup runs for every case (an id that matches nothing for an unknown message): no early exit.
        $muted = $this->isMuted($viewer, $message);
        if (!$message instanceof ChatMessage || !$visible || $message->isDeleted() || $muted) {
            return null;
        }
        $conversation = $message->getConversation();
        $level        = $requested->clamp($this->policy->maximumFor($viewer, $this->reference($conversation, $viewer), $contextKey));
        if ($level === ChatPreviewLevel::Text && !$this->settings->forUser($viewer)->isPushPreview()) {
            // The person's own "message preview" choice (off: no text on lock screens), read on the shown path only.
            $level = ChatPreviewLevel::Sender;
        }
        // 2.42 (spec 027): the routing flag at every level (never the root's excerpt or author).
        $broadcast = $message->isThreadBroadcast();
        $preview   = new ChatNotificationPreview($level, $message->getUuid(), $conversation->getUuid(), threadBroadcast: $broadcast);
        if ($level === ChatPreviewLevel::None) {
            return $preview;
        }
        $locale = $viewer->getChatLocale();
        // A system line has no actor: no sender (never "Deleted user").
        $sender = $message->isSystem() ? null : $this->sender($message, $conversation, $locale);
        $place  = $this->place($conversation);
        if ($level === ChatPreviewLevel::Sender) {
            return new ChatNotificationPreview($level, $message->getUuid(), $conversation->getUuid(), $sender, $place, threadBroadcast: $broadcast);
        }

        return new ChatNotificationPreview(
            $level,
            $message->getUuid(),
            $conversation->getUuid(),
            $sender,
            $place,
            $this->text($message, $conversation, $viewer, $sender, $locale, $contextKey),
            count($this->attachments?->forMessages([$message])[(int) $message->getId()] ?? []),
            $broadcast,
        );
    }

    /**
     * Text cut at {@see ChatNotificationPreview::TEXT_MAX_LENGTH} grapheme clusters (the last one an ellipsis when
     * cut); null when empty.
     *
     * @param string $text The plain text
     *
     * @return string|null The preview text
     */
    public static function cut(string $text): ?string
    {
        $text = trim(mb_scrub($text, 'UTF-8'));
        if ($text === '') {
            return null;
        }
        preg_match_all('/\X/u', $text, $matches);
        $graphemes = $matches[0];
        if (count($graphemes) <= ChatNotificationPreview::TEXT_MAX_LENGTH) {
            return $text;
        }

        return rtrim(implode('', array_slice($graphemes, 0, ChatNotificationPreview::TEXT_MAX_LENGTH - 1))) . '…';
    }

    private function isMuted(ChatUserInterface $viewer, ?ChatMessage $message): bool
    {
        $id  = (int) $message?->getConversation()->getId();
        $row = $this->participants->findForUser($viewer, [$id])[$id] ?? null;

        return $row !== null && $row->isMuted($this->clock->now());
    }

    private function reference(ChatConversation $conversation, ChatUserInterface $viewer): ChatClientConversationRef
    {
        return ChatClientVisibility::referenceOf($this->access, $conversation, $viewer);
    }

    private function sender(ChatMessage $message, ChatConversation $conversation, ?string $locale): string
    {
        $author = $message->getAuthor();
        if ($conversation->isSupport() && !ChatUserReferences::same($author, $conversation->getSupportOwner())) {
            // The support team answers as the team (as the Web Push title), never as the agent.
            return $this->translator->trans('chat.support_title', [], 'NowoChatKitBundle', $locale);
        }

        // 2.16: a bot card reads as its bot, never "Deleted user".
        return $message->getBot()['name'] ?? $author?->getChatDisplayName() ?? $this->translator->trans('chat.deleted_user', [], 'NowoChatKitBundle', $locale);
    }

    /**
     * @return array{type: string, name?: string}
     */
    private function place(ChatConversation $conversation): array
    {
        return match (true) {
            $conversation->isChannel() => ['type' => 'channel', 'name' => $this->access->channel((string) $conversation->getChannelKey())->label ?? ''],
            $conversation->isSupport() => ['type' => 'support'],
            default                    => ['type' => 'direct'],
        };
    }

    private function text(ChatMessage $message, ChatConversation $conversation, ChatUserInterface $viewer, ?string $sender, ?string $locale, ?string $contextKey): ?string
    {
        if ($message->isSystem()) {
            return null;
        }
        if ($message->isBuzz()) {
            return self::cut($this->translator->trans('chat.buzz_received', ['%name%' => $sender], 'NowoChatKitBundle', $locale));
        }
        $body = $message->getBody();
        if ($body === '') {
            return null;
        }

        return self::cut($this->references->plainText($this->markdown, $body, $viewer, self::RENDER_LENGTH, $locale, $conversation, $contextKey, true, $message->getBotKey()));
    }
}
