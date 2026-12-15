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
use function str_contains;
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
     * Whether a URL may be handed to a client: absolute `https:` / `http:`, with a host and no user info, at most
     * MAX_LENGTH bytes, and (2.18.1, audit ZKA-L1) nothing a client could read another way:
     * - no whitespace, control, format or separator character anywhere (ASCII and Unicode: `[\p{C}\p{Z}]`, which covers
     *   U+202E RIGHT-TO-LEFT OVERRIDE, U+2028 LINE SEPARATOR and U+0085 NEXT LINE); a URL that is not valid UTF-8 is refused;
     * - no backslash anywhere (WHATWG parsers read `\` as `/` in an http URL: `https://evil.example\good.example`);
     * - an ASCII host only (an internationalised host must be given in punycode, `xn--…`): a homoglyph host such as
     *   Cyrillic `аррӏе.com` is refused.
     * A `@` after the host (path, query or fragment, e.g. `https://good.example/#@evil.example`) is accepted: every parser
     * reads the host before it, so it cannot change where the link goes; a `@` before the host is user info and refused.
     *
     * @param string $url The URL
     */
    public static function isAcceptable(string $url): bool
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || str_contains($url, '\\') || preg_match('/[\s\x00-\x1F\x7F]/', $url) !== 0
            || preg_match('/[\p{C}\p{Z}]/u', $url) !== 0) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : '';
        $host   = $parts['host'] ?? '';

        return ($scheme === 'https' || $scheme === 'http') && $host !== '' && preg_match('/^[\x21-\x7E]+$/', $host) === 1 && !isset($parts['user']);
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
