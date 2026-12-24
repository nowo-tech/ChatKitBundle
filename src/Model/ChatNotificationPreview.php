<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;

/**
 * 2.11: the notification preview of a message for one viewer (`GET <prefix>/chat/v1/notifications/preview/{uuid}`),
 * holding only the fields its level allows:
 *
 * - `none`: ids only (`sender`, `place` and `text` null, `attachments` 0);
 * - `sender`: `sender` (the author's display name; null for a system line, "Deleted user" for a deleted account) and `place` (`{type: channel, name}`, `{type: direct}` or
 *   `{type: support}`);
 * - `text`: also `text` (at most {@see self::TEXT_MAX_LENGTH} characters, #references the viewer may not open as the
 *   neutral "not visible", null for a message of files only) and `attachments` (how many files, never their names).
 *
 * 2.42 (spec 027): at every level, `threadBroadcast: true` on a thread reply also sent to the conversation (absent
 * otherwise), so a click can open the timeline or the thread; never the root's excerpt or author (B3).
 */
final readonly class ChatNotificationPreview
{
    /** The longest preview text, in characters (grapheme clusters). */
    public const int TEXT_MAX_LENGTH = 100;

    /**
     * @param ChatPreviewLevel $level The effective level (the requested one clamped to the host's maximum)
     * @param string $messageUuid The message
     * @param string $conversationUuid Its conversation
     * @param string|null $sender The author's display name (`sender` and `text`)
     * @param array{type: string, name?: string}|null $place Where it was written (`sender` and `text`)
     * @param string|null $text The text as the viewer may read it (`text`)
     * @param int $attachments How many files the message has (`text`; 0 otherwise)
     * @param bool $threadBroadcast 2.42: a thread reply also sent to the conversation (every level)
     */
    public function __construct(
        public ChatPreviewLevel $level,
        public string $messageUuid,
        public string $conversationUuid,
        public ?string $sender = null,
        public ?array $place = null,
        public ?string $text = null,
        public int $attachments = 0,
        public bool $threadBroadcast = false,
    ) {
    }

    /**
     * The JSON body of the client API (without `ok`).
     *
     * @return array{level: string, messageUuid: string, conversationUuid: string, sender: string|null, place: array{type: string, name?: string}|null, text: string|null, attachments: int, threadBroadcast?: true}
     */
    public function toArray(): array
    {
        return [
            'level'            => $this->level->value,
            'messageUuid'      => $this->messageUuid,
            'conversationUuid' => $this->conversationUuid,
            'sender'           => $this->sender,
            'place'            => $this->place,
            'text'             => $this->text,
            'attachments'      => $this->attachments,
        ] + ($this->threadBroadcast ? ['threadBroadcast' => true] : []);
    }
}
