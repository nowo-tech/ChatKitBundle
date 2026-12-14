<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use InvalidArgumentException;

use function mb_strtoupper;
use function mb_substr;

/**
 * 2.16 (Beacon spec 275): the author identity of a bot card message ("Beacon alerts"): a key of `nowo_chat_kit.bots`,
 * a display name and an optional same-origin avatar path. It is **not a person**: no account, no public user id, never a
 * participant. The dock and the client API always show it with the "Bot" badge and never link it to a profile or a
 * direct conversation, so a name that looks like a member's cannot pass for that member.
 *
 * Snapshotted into the message when it is posted (`meta.bot`): a later rename applies to new posts only.
 */
final readonly class ChatBotIdentity
{
    /** Longest display name (characters). */
    public const int NAME_MAX = 60;

    public string $key;

    public string $name;

    public ?string $avatarUrl;

    /**
     * @param string $key The bot key (card type key grammar: `[a-z][a-z0-9_-]{0,31}`)
     * @param string $name Display name (plain text; control and bidirectional characters removed, clipped)
     * @param string|null $avatarUrl Same-origin path of the avatar image; null for the initials
     *
     * @throws InvalidArgumentException When the key, the name or the avatar path is not valid
     */
    public function __construct(string $key, string $name, ?string $avatarUrl = null)
    {
        $this->key       = ChatCardText::key($key, 'A chat bot');
        $this->name      = ChatCardText::required($name, self::NAME_MAX, 'A chat bot');
        $this->avatarUrl = $avatarUrl === null || $avatarUrl === '' ? null : ChatCardText::path($avatarUrl, 'A chat bot avatar');
    }

    /**
     * The initials shown without an avatar (the first character of the name, upper case).
     */
    public function initials(): string
    {
        return mb_strtoupper(mb_substr($this->name, 0, 1));
    }

    /**
     * The `meta.bot` snapshot stored with the message.
     *
     * @return array{key: string, name: string, avatar: string|null}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'name' => $this->name, 'avatar' => $this->avatarUrl];
    }
}
