<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * 2.5 (client API v1 writes): a client wrote through the API, after the write committed. For the host's audit log
 * (which token wrote what): ids only — never the token, the text, the emoji or a full IP. The chat's own events
 * (ChatMessageSentEvent, ChatMentionEvent, ChatThreadReplyEvent, ChatMessageEditedEvent, ChatMessageDeletedEvent) are
 * dispatched as for the web UI; this one only adds the client. A replay (same Idempotency-Key) is dispatched again with
 * `replayed: true` and wrote nothing. A listener must not throw.
 */
final class ChatClientApiWriteEvent extends Event
{
    public const string SEND            = 'send';
    public const string THREAD_REPLY    = 'thread_reply';
    public const string REACTION_ADD    = 'reaction_add';
    public const string REACTION_REMOVE = 'reaction_remove';
    public const string EDIT            = 'edit';
    public const string DELETE          = 'delete';

    /** 2.13: `POST` / `DELETE conversations/{uuid}/mute` (no message: `messageUuid` is null). */
    public const string MUTE   = 'mute';
    public const string UNMUTE = 'unmute';

    /** 2.18: `POST` / `DELETE conversations/{uuid}/close` (the caller's list only; `messageUuid` is null). */
    public const string CLOSE  = 'close';
    public const string REOPEN = 'reopen';

    /** 2.21: `POST channels/{key}/join` (`conversationUuid` is the channel's conversation; `messageUuid` is null). */
    public const string CHANNEL_JOIN = 'channel_join';

    /** 2.28: `POST direct` (`conversationUuid` is the pair's conversation, new or not; `messageUuid` is null). */
    public const string OPEN_DIRECT = 'open_direct';

    /**
     * 2.30: `POST conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}/actions/{action}` ran the host's handler
     * (`messageUuid` is the card's message; never the card id, the action or the value).
     */
    public const string CARD_ACTION = 'card_action';

    /** 2.32: save / unsave a message for later, pin / unpin a message. */
    public const string SAVE   = 'save';
    public const string UNSAVE = 'unsave';
    public const string PIN    = 'pin';
    public const string UNPIN  = 'unpin';

    /** 2.33: one copy of a forward (the target conversation and the copy). */
    public const string FORWARD = 'forward';

    /**
     * 2.34 (the person): the person's own state changed — status, automatic reply, chat settings, sidebar state, a
     * quick reply added, changed or removed, "Close all read". No conversation: `conversationUuid` is `""` and
     * `messageUuid` is null (never the text, the quick reply or a setting's value).
     */
    public const string STATUS             = 'status';
    public const string AUTO_REPLY         = 'auto_reply';
    public const string SETTINGS           = 'settings';
    public const string SIDEBAR            = 'sidebar';
    public const string QUICK_REPLY_ADD    = 'quick_reply_add';
    public const string QUICK_REPLY_EDIT   = 'quick_reply_edit';
    public const string QUICK_REPLY_REMOVE = 'quick_reply_remove';
    public const string CLOSE_READ         = 'close_read';

    /** 2.34: a buzz (the direct conversation and the buzz line). */
    public const string BUZZ = 'buzz';

    /**
     * 2.35: a pinned link of the conversation added, changed or removed (`messageUuid` is null; never the URL or the
     * title).
     */
    public const string PINNED_LINK_ADD    = 'pinned_link_add';
    public const string PINNED_LINK_EDIT   = 'pinned_link_edit';
    public const string PINNED_LINK_REMOVE = 'pinned_link_remove';

    /**
     * 2.36 (own support tickets): support opened (the ticket or the draft it answered), the draft's topic chosen, a
     * ticket continued, a ticket reopened (`messageUuid` is null; never the page context or the topic's text).
     */
    public const string SUPPORT_OPEN   = 'support_open';
    public const string SUPPORT_TOPIC  = 'support_topic';
    public const string SUPPORT_RESUME = 'support_resume';
    public const string SUPPORT_STATUS = 'support_status';

    /**
     * 2.37 (the agents' inbox): an agent's status change, assignment and topic change of a ticket (`messageUuid` is null;
     * never the assignee or the topic).
     */
    public const string SUPPORT_AGENT_STATUS = 'support_agent_status';
    public const string SUPPORT_AGENT_ASSIGN = 'support_agent_assign';
    public const string SUPPORT_AGENT_TOPIC  = 'support_agent_topic';

    /**
     * @param string $action One of the constants of this class
     * @param string $tokenId The token's id from the principal (never the token)
     * @param string $userPublicId The public id of the token's person
     * @param string $conversationUuid The conversation written to (2.34: `""` for the person's own state)
     * @param string|null $messageUuid The message created or changed (for reactions: the message reacted to)
     * @param bool $replayed True when an earlier request with the same Idempotency-Key wrote it (nothing written now)
     * @param string|null $contextKey The request's context; null when the host has no tenants
     * @param string|null $ipPrefix The client's network: an IPv4 /24 or IPv6 /64; null when unknown
     */
    public function __construct(
        public readonly string $action,
        public readonly string $tokenId,
        public readonly string $userPublicId,
        public readonly string $conversationUuid,
        public readonly ?string $messageUuid,
        public readonly bool $replayed,
        public readonly ?string $contextKey = null,
        public readonly ?string $ipPrefix = null,
    ) {
    }
}
