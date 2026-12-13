<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Card;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatCardText;
use Nowo\ChatKitBundle\Model\ChatMessageView;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatMenuOptions;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Service\ChatService;

use function preg_match;

/**
 * 2.16 (Beacon spec 275): default ChatBotCardsInterface (aliased to it). Validates the bot, the card and the thread
 * root by public uuid (byte for byte, same conversation), then writes through ChatService::postBotCard() /
 * replaceBotCard(). Stateless (FrankenPHP worker mode).
 */
final readonly class ChatBotCards implements ChatBotCardsInterface
{
    /**
     * @param ChatService $chat The writes
     * @param ChatBots $bots The configured bots and their identities
     * @param ChatCards $cards The registered card types
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatMessageRepository $messages Messages by uuid
     * @param ChatMenuOptions $options Whether threads are on
     * @param ChatMarkdownRenderer $markdown The views' HTML
     */
    public function __construct(
        private ChatService $chat,
        private ChatBots $bots,
        private ChatCards $cards,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatMenuOptions $options,
        private ChatMarkdownRenderer $markdown,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function post(string $conversationUuid, string $botKey, string $type, string $id, ?string $threadRootUuid = null): ChatMessageView
    {
        if (!$this->bots->exists($botKey)) {
            throw new InvalidArgumentException(self::UNKNOWN_BOT);
        }
        $token        = $this->token($botKey, $type, $id);
        $conversation = $this->conversation($conversationUuid);
        $root         = null;
        if ($threadRootUuid !== null) {
            $root = $this->message($conversation, $threadRootUuid);
            if (!$this->options->threadsEnabled() || !$root->canStartThread()) {
                throw new InvalidArgumentException(self::NOT_THREADABLE);
            }
        }

        return ChatMessageView::of($this->chat->postBotCard($conversation, $this->bots->identity($botKey, $conversation), $token, $root), $this->markdown);
    }

    /**
     * {@inheritDoc}
     */
    public function update(string $conversationUuid, string $messageUuid, string $type, string $id, ?int $expectedRevision = null): ChatMessageView
    {
        $message = $this->message($this->conversation($conversationUuid), $messageUuid);
        $bot     = $message->getBot();
        if ($bot === null) {
            throw new InvalidArgumentException(self::NOT_BOT_CARD);
        }
        $token = $this->token($bot['key'], $type, $id);
        try {
            $updated = $this->chat->replaceBotCard($message, $token, $expectedRevision);
        } catch (InvalidArgumentException $exception) {
            // Deleted between the read above and the row lock.
            throw $exception->getMessage() === 'not_found' ? new ChatNotFoundException('message', $messageUuid) : $exception;
        }

        return ChatMessageView::of($updated, $this->markdown);
    }

    /**
     * The card token, once the type is a registered card type the bot lists and the id has the token's shape.
     *
     * @throws InvalidArgumentException `invalid_card` or `card_not_allowed`
     */
    private function token(string $botKey, string $type, string $id): string
    {
        if (preg_match(ChatCardText::KEY_PATTERN, $type) !== 1 || preg_match(ChatCardText::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException(self::INVALID_CARD);
        }
        if (!$this->cards->isCardType($type) || !$this->bots->mayPost($botKey, $type)) {
            throw new InvalidArgumentException(self::CARD_NOT_ALLOWED);
        }

        return '#[' . ChatReferences::NEUTRAL_TITLE . '](' . $type . ':' . $id . ')';
    }

    /**
     * The conversation with exactly this uuid (REQ-SEC-006: byte for byte).
     *
     * @throws ChatNotFoundException `conversation`
     */
    private function conversation(string $uuid): ChatConversation
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid) {
            throw new ChatNotFoundException('conversation', $uuid);
        }

        return $conversation;
    }

    /**
     * A message of the conversation with exactly this uuid, not deleted.
     *
     * @throws ChatNotFoundException `message`
     */
    private function message(ChatConversation $conversation, string $uuid): ChatMessage
    {
        $message = $this->messages->findOneInConversation($conversation, $uuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $uuid || $message->isDeleted()) {
            throw new ChatNotFoundException('message', $uuid);
        }

        return $message;
    }
}
