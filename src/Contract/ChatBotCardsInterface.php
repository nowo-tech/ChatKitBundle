<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Model\ChatMessageView;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;

/**
 * 2.16 (Beacon spec 275): typed cards posted by a **bot identity** of the host ("Beacon alerts"), not by a person.
 * Server-only and without an actor (like ChatMessagingInterface::postSystemLine()): check access in your own use case
 * first. BC-promised; autowire it.
 *
 * - The bot is a key of `nowo_chat_kit.bots`; it may post only the card types it lists, and those types are bot-only
 *   (no person may share them, so nobody can post as the bot). Its name and avatar come from the configuration or from
 *   ChatBotIdentityProviderInterface (per tenant), are snapshotted into the message and always shown with the "Bot"
 *   badge, never as a person.
 * - The card is rendered per viewer by its ChatCardProviderInterface, exactly like a card a person shared: canShare() is
 *   not asked (the host posts it), render() decides what each reader sees (a reader it leaves out gets the neutral
 *   "Content not visible" chip), isSecret() keeps its title out of push, digest, previews and search.
 * - Conversations and messages are named by public uuid and compared byte for byte; a thread root must be a message
 *   of the same conversation (ChatKit has no tenant of its own: the conversation is the boundary; the host maps a
 *   channel key to its tenant).
 * - Run after the host's transaction commits; ChatKit writes in its own unit of work. Stateless (FrankenPHP worker mode).
 */
interface ChatBotCardsInterface
{
    /** Error code: the message is not a bot card (people's messages are never updated through this port). */
    public const string NOT_BOT_CARD = 'not_bot_card';

    /** Error code: another update changed the card first (the expected revision is not the stored one). */
    public const string CONFLICT = 'card_conflict';

    /** Error code: a malformed card type or id. */
    public const string INVALID_CARD = 'invalid_card';

    /** Error code: the type is not a registered card type, or not one the bot lists. */
    public const string CARD_NOT_ALLOWED = 'card_not_allowed';

    /** Error code: the bot key is not configured. */
    public const string UNKNOWN_BOT = 'unknown_bot';

    /** Error code: threads are off, or the root cannot take a thread (deleted, a reply, a line). */
    public const string NOT_THREADABLE = 'not_threadable';

    /**
     * Posts the card `#[…](type:id)` as the bot, in the main timeline or (with `$threadRootUuid`) as a thread reply. Its
     * readers get it live, with Web Push and digest as any message (a secret card type shows its generic line there).
     *
     * @param string $conversationUuid Public uuid of the conversation
     * @param string $botKey A key of `nowo_chat_kit.bots`
     * @param string $type The card type (ChatCardProviderInterface::key()), one the bot lists
     * @param string $id The opaque card id (`[A-Za-z0-9_-]{1,64}`)
     * @param string|null $threadRootUuid Public uuid of the thread root, a message of the same conversation; null for the main timeline
     *
     * @throws ChatNotFoundException `conversation` when no conversation has exactly this uuid; `message` when the root is not a message of it
     * @throws InvalidArgumentException `unknown_bot`, `invalid_card`, `card_not_allowed` or `not_threadable`
     *
     * @return ChatMessageView The stored message (kind `card`, revision 1)
     */
    public function post(string $conversationUuid, string $botKey, string $type, string $id, ?string $threadRootUuid = null): ChatMessageView;

    /**
     * Updates a bot card in place: replaces its card (another id or type of the same bot, or the same one to make every
     * reader render it again), moves its revision forward and sends `message_updated` (no card content travels; each
     * reader renders it with their own permissions). Not an edit: no "edited" marker, no previous text. Updates of one
     * conversation are serialized under its row lock; with `$expectedRevision` a stale update is refused.
     *
     * @param string $conversationUuid Public uuid of the conversation
     * @param string $messageUuid Public uuid of the bot card message (of that conversation)
     * @param string $type The card type, one the message's bot lists
     * @param string $id The opaque card id
     * @param int|null $expectedRevision The revision the caller read (ChatMessageView::$cardRevision); null: last writer wins
     *
     * @throws ChatNotFoundException `conversation` or `message` when unknown, of another conversation, or deleted
     * @throws InvalidArgumentException `not_bot_card`, `invalid_card`, `card_not_allowed` or `card_conflict`
     *
     * @return ChatMessageView The message after the update
     */
    public function update(string $conversationUuid, string $messageUuid, string $type, string $id, ?int $expectedRevision = null): ChatMessageView;
}
