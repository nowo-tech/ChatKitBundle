<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatWebUrlTarget;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestWebUrlResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Psr\Container\ContainerInterface;

use function array_column;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function assert;
use function json_encode;
use function sprintf;
use function str_repeat;
use function str_starts_with;

use const JSON_THROW_ON_ERROR;

/**
 * 2.18 (Beacon Desktop, "Open in the browser"): `webUrl` on conversations, messages and threads, built by the host's
 * ChatWebUrlResolverInterface for the reader, only for what the reader may open in the request's context. Anything the
 * reader may not open answers the same 404 as an unknown item, and the resolver is never asked for it.
 */
final class ChatClientApiWebUrlTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const string WEB = 'https://chat.example.test/messages/';

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['message_menu' => ['threads' => ['enabled' => true]]]);
    }

    protected function webUrls(): bool
    {
        return true;
    }

    public function testConversationsMessagesAndThreadsCarryTheReadersWebUrl(): void
    {
        [$conversation, $root, $reply] = $this->thread();
        $uuid                          = $conversation->getUuid();
        $base                          = self::WEB . $uuid;

        $list = $this->ok('GET', self::API . '/conversations', 'luis')['conversations'];
        self::assertSame([$base], array_column($list, 'webUrl'));
        self::assertSame($base, $this->ok('GET', self::API . '/conversations/' . $uuid, 'luis')['conversation']['webUrl']);

        $messages = $this->ok('GET', self::API . '/conversations/' . $uuid . '/messages', 'luis')['messages'];
        self::assertSame($base . '#m-' . $root->getUuid(), $messages[0]['webUrl']);
        self::assertSame($base . '/thread/' . $root->getUuid(), $messages[0]['thread']['webUrl']);
        self::assertSame($base . '#m-' . $root->getUuid(), $this->ok('GET', self::API . '/conversations/' . $uuid . '/messages/' . $root->getUuid(), 'luis')['message']['webUrl']);

        $thread = $this->ok('GET', self::API . '/conversations/' . $uuid . '/messages/' . $reply->getUuid() . '/thread', 'luis');
        self::assertSame($base . '/thread/' . $root->getUuid(), $thread['webUrl']);
        self::assertSame($base . '/thread/' . $root->getUuid() . '#m-' . $reply->getUuid(), $thread['replies'][0]['webUrl']);

        // Every question names this reader, the request's context and the conversation.
        $asked = $this->resolver()->asked;
        self::assertSame([$this->luisId], array_values(array_unique(array_map(static fn (ChatWebUrlTarget $target): string => $target->viewerPublicId, $asked))));
        self::assertSame(['personal'], array_values(array_unique(array_map(static fn (ChatWebUrlTarget $target): ?string => $target->contextKey, $asked))));
        self::assertSame([$uuid], array_values(array_unique(array_map(static fn (ChatWebUrlTarget $target): string => $target->conversationUuid, $asked))));
        self::assertSame(['direct'], array_values(array_unique(array_map(static fn (ChatWebUrlTarget $target): string => $target->conversationKind, $asked))));
        self::assertNull($asked[0]->channelKey);
    }

    public function testWhatTheReaderMayNotOpenIs404LikeAnUnknownItemAndNeverAsked(): void
    {
        [$conversation, $root] = $this->thread();
        $uuid                  = $conversation->getUuid();
        $unknown               = '00000000-0000-4000-8000-000000000000';
        $paths                 = [
            '/conversations/%s',
            '/conversations/%s/messages',
            '/conversations/%s/messages/' . $root->getUuid(),
            '/conversations/%s/messages/' . $root->getUuid() . '/thread',
        ];
        $this->resolver()->asked = [];

        // Someone outside the conversation, and a member in a context that does not include it: the unknown item's 404.
        foreach ($paths as $path) {
            self::assertError($this->call('GET', self::API . sprintf($path, $unknown), 'bea'), 404, 'not_found');
            self::assertError($this->call('GET', self::API . sprintf($path, $uuid), 'bea'), 404, 'not_found');
        }
        self::assertSame([], $this->ok('GET', self::API . '/conversations', 'bea')['conversations']);
        $this->contexts()->hidden = [$uuid];
        foreach ($paths as $path) {
            self::assertError($this->call('GET', self::API . sprintf($path, $uuid), 'luis'), 404, 'not_found');
        }
        self::assertSame([], $this->ok('GET', self::API . '/conversations', 'luis')['conversations']);
        self::assertSame([], $this->resolver()->asked, 'nothing the reader may not open reaches the resolver');
    }

    public function testUnusableOrFailingUrlsAreNull(): void
    {
        [$conversation] = $this->thread();
        $path           = self::API . '/conversations/' . $conversation->getUuid();
        foreach (['/messages/1', 'javascript:alert(1)', 'https://', "https://chat.example.test/\n", 'ftp://chat.example.test/x', 'https://user@chat.example.test/', 'http:///x', 'https://chat.example.test/' . str_repeat('a', 2048), ''] as $answer) {
            $this->resolver()->answer = $answer;
            self::assertNull($this->ok('GET', $path, 'luis')['conversation']['webUrl'], json_encode($answer, JSON_THROW_ON_ERROR));
        }
        // Plain `http:` (a host on a private network) is kept.
        $this->resolver()->answer = 'http://chat.internal/messages';
        self::assertSame('http://chat.internal/messages', $this->ok('GET', $path, 'luis')['conversation']['webUrl']);

        $this->resolver()->answer = null;
        $this->resolver()->fail   = true;
        self::assertNull($this->ok('GET', $path, 'luis')['conversation']['webUrl']);
        $lines = json_encode(array_values(array_filter($this->logger()->lines, static fn (string $line): bool => str_starts_with($line, 'error '))), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('RuntimeException', $lines);
        self::assertStringNotContainsString($conversation->getUuid(), $lines, 'no id in the log');
    }

    private string $luisId = '';

    /**
     * Ana and Luis's direct conversation, a root by Ana and a reply by Luis; tokens for Luis and Bea (not a member).
     *
     * @return array{ChatConversation, ChatMessage, ChatMessage}
     */
    private function thread(): array
    {
        $ana          = $this->user('Ana');
        $luis         = $this->user('Luis');
        $bea          = $this->user('Bea');
        $this->luisId = $luis->getChatPublicId();
        $this->tokens()->grant('luis', $luis);
        $this->tokens()->grant('bea', $bea);
        $service      = $this->get(ChatService::class);
        $conversation = $service->openDirect($ana, $luis);
        $root         = $service->send($ana, $conversation, 'Root');
        [$reply]      = $this->get(ChatThreads::class)->reply($luis, $root, 'Reply', 'key-1');

        return [$conversation, $root, $reply];
    }

    private function resolver(): TestWebUrlResolver
    {
        return $this->get(TestWebUrlResolver::class);
    }

    private function logger(): RecordingLogger
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);
        $logger = $container->get('logger');
        assert($logger instanceof RecordingLogger);

        return $logger;
    }
}
