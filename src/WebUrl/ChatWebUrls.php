<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\WebUrl;

use Nowo\ChatKitBundle\Contract\ChatWebUrlResolverInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\ChatWebUrlTarget;
use Psr\Log\LoggerInterface;
use Throwable;

use function is_array;
use function is_string;
use function parse_url;
use function preg_match;
use function strlen;
use function strtolower;

/**
 * 2.18: the client API's `webUrl` of a conversation, a message or a thread, through the application's
 * ChatWebUrlResolverInterface. The caller asks only for items the reader may open (the client API presents nothing
 * else). A URL that is not absolute `https:` / `http:` with a host, longer than MAX_LENGTH or holding whitespace or
 * control characters is dropped (null); a resolver that throws is logged by class name only and gives null.
 *
 * Stateless (worker mode).
 */
final class ChatWebUrls
{
    /** Longest URL kept. */
    public const int MAX_LENGTH = 2048;

    /**
     * @param ChatWebUrlResolverInterface $resolver The application's resolver (default: none)
     * @param LoggerInterface|null $logger Where a failing resolver is reported
     */
    public function __construct(
        private readonly ChatWebUrlResolverInterface $resolver,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Whether a resolver is configured (the default answers null for everything, so nothing is asked).
     */
    public function isEnabled(): bool
    {
        return !$this->resolver instanceof NullChatWebUrlResolver;
    }

    /**
     * The URL of a conversation the reader may open.
     *
     * @param ChatUserInterface $reader The reader
     * @param ChatConversation $conversation The conversation
     * @param string|null $contextKey The client API context of the request
     */
    public function conversation(ChatUserInterface $reader, ChatConversation $conversation, ?string $contextKey = null): ?string
    {
        return $this->resolve(ChatWebUrlTarget::CONVERSATION, $reader, $conversation, null, null, $contextKey);
    }

    /**
     * The URL of a message the reader may open (a thread reply names its root).
     *
     * @param ChatUserInterface $reader The reader
     * @param ChatMessage $message The message
     * @param string|null $contextKey The client API context of the request
     */
    public function message(ChatUserInterface $reader, ChatMessage $message, ?string $contextKey = null): ?string
    {
        return $this->resolve(ChatWebUrlTarget::MESSAGE, $reader, $message->getConversation(), $message->getUuid(), $message->getThreadRoot()?->getUuid(), $contextKey);
    }

    /**
     * The URL of the thread panel of a root the reader may open.
     *
     * @param ChatUserInterface $reader The reader
     * @param ChatMessage $root The thread root
     * @param string|null $contextKey The client API context of the request
     */
    public function thread(ChatUserInterface $reader, ChatMessage $root, ?string $contextKey = null): ?string
    {
        return $this->resolve(ChatWebUrlTarget::THREAD, $reader, $root->getConversation(), null, $root->getUuid(), $contextKey);
    }

    /**
     * Whether a URL may be handed to a client: absolute `https:` / `http:`, with a host, no whitespace or control
     * characters, at most MAX_LENGTH bytes.
     *
     * @param string $url The URL
     */
    public static function isAcceptable(string $url): bool
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\s\x00-\x1F\x7F]/', $url) !== 0) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : '';

        return ($scheme === 'https' || $scheme === 'http') && ($parts['host'] ?? '') !== '' && !isset($parts['user']);
    }

    private function resolve(string $type, ChatUserInterface $reader, ChatConversation $conversation, ?string $messageUuid, ?string $threadRootUuid, ?string $contextKey): ?string
    {
        if (!$this->isEnabled()) {
            return null;
        }
        $target = new ChatWebUrlTarget($type, $reader->getChatPublicId(), $conversation->getUuid(), $conversation->getKind()->value, $conversation->isChannel() ? $conversation->getChannelKey() : null, $messageUuid, $threadRootUuid, $contextKey);
        try {
            $url = $this->resolver->urlFor($target);
        } catch (Throwable $exception) {
            // Class names only: the message could hold ids.
            $this->logger?->error('Chat web URL resolver {resolver} failed ({exception}).', ['resolver' => $this->resolver::class, 'exception' => $exception::class]);

            return null;
        }

        return $url !== null && self::isAcceptable($url) ? $url : null;
    }
}
