<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Card;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatBotIdentityProviderInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;

use function in_array;

/**
 * 2.16 (Beacon spec 275): the bots of `nowo_chat_kit.bots` — who may post bot cards, of which card types, and under
 * which name per conversation. A card type a bot lists is **bot-only**: no person may put it in a message
 * (`card_not_allowed`, whatever the card provider's canShare() says), so a member can never post as the bot.
 *
 * Stateless: the configuration is immutable and the providers are asked on every call (FrankenPHP worker mode).
 */
final readonly class ChatBots
{
    /** Error code of a bot key that is not configured. */
    public const string UNKNOWN_BOT = 'unknown_bot';

    /**
     * @param array<string, array{name: string, avatar_url: string|null, card_types: list<string>}> $bots The configured bots by key
     * @param iterable<ChatBotIdentityProviderInterface> $identities The host's per-conversation identities
     * @param LoggerInterface|null $logger Where a failing provider is reported
     */
    public function __construct(
        private array $bots = [],
        #[AutowireIterator(ChatBotIdentityProviderInterface::TAG)]
        private iterable $identities = [],
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Whether a bot key is configured.
     *
     * @param string $botKey The key
     */
    public function exists(string $botKey): bool
    {
        return isset($this->bots[$botKey]);
    }

    /**
     * Whether the bot may post cards of the type (deny by default: only the types it lists).
     *
     * @param string $botKey The key
     * @param string $type The card type
     */
    public function mayPost(string $botKey, string $type): bool
    {
        return in_array($type, $this->bots[$botKey]['card_types'] ?? [], true);
    }

    /**
     * Whether a card type belongs to a bot (people may not share it).
     *
     * @param string $type The card type
     */
    public function isBotOnly(string $type): bool
    {
        foreach ($this->bots as $bot) {
            if (in_array($type, $bot['card_types'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The identity of the bot in the conversation: the first host answer with the same key, else the configured one.
     *
     * @param string $botKey The key
     * @param ChatConversation $conversation The conversation
     *
     * @throws InvalidArgumentException `unknown_bot` when the key is not configured
     */
    public function identity(string $botKey, ChatConversation $conversation): ChatBotIdentity
    {
        $bot = $this->bots[$botKey] ?? throw new InvalidArgumentException(self::UNKNOWN_BOT);
        foreach ($this->identities as $provider) {
            try {
                $identity = $provider->identity($botKey, $conversation->getUuid(), $conversation->isChannel() ? $conversation->getChannelKey() : null);
            } catch (Throwable $exception) {
                $this->logger?->error('Chat bot identity provider {provider} failed ({exception}).', ['provider' => $provider::class, 'exception' => $exception::class]);

                continue;
            }
            if ($identity instanceof ChatBotIdentity && $identity->key === $botKey) {
                return $identity;
            }
        }

        return new ChatBotIdentity($botKey, $bot['name'], $bot['avatar_url']);
    }
}
