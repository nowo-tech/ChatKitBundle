<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatSidebarItem;
use Nowo\ChatKitBundle\Model\ChatSidebarSection;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestSidebarProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestWebContextResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_filter;
use function array_map;
use function array_replace_recursive;
use function array_search;
use function array_values;
use function assert;
use function is_array;
use function json_decode;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;

/**
 * 2.25 (spec 011) with the 2.24 web context (spec 305): a channel being imported is in no list, Explore or sidebar,
 * with or without a context, and is not counted in `hiddenUnread`; once sealed, its imported history is read (the read
 * floor), so only a native message after it counts.
 */
final class ChatImportWebContextTest extends ImportTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(parent::chatKitConfig(), self::clientApiConfig(['client_api' => ['web_context_resolver' => TestWebContextResolver::class]]));
    }

    protected function sidebarProviders(): bool
    {
        return true;
    }

    public function testImportingChannelsStayHiddenAndImportedHistoryIsNeverHiddenUnread(): void
    {
        $ana  = $this->user('Ana');
        $bea  = $this->user('Bea');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($ana), new ChatImportMember($bea)]);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', $bea, 'Old news', 1)]);
        $uuid = $view->conversationUuid;
        // A host row naming the imported conversation directly (channelRefsFor() already follows the context).
        $this->get(TestSidebarProvider::class)->build = static fn (): iterable => [
            new ChatSidebarSection('more', 'More', items: [new ChatSidebarItem('general', 'general', conversationUuid: $uuid)]),
        ];
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $client->loginUser($ana);

        foreach ([null, 'personal', 'org:acme'] as $key) {
            $this->get(TestWebContextResolver::class)->key = $key;
            $list                                          = $this->json($client, '/chat/api/conversations');
            self::assertNotContains($view->conversationUuid, array_column($list['conversations'], 'uuid'));
            self::assertSame($key === null ? null : 0, $list['hiddenUnread']);
            self::assertSame([], $this->json($client, '/chat/api/channels')['channels']);
            $sidebar = $this->json($client, '/chat/api/sidebar');
            self::assertSame([], $sidebar['sections'][0]['items'], 'an importing channel is no row');
            self::assertSame($key === null ? null : 0, $sidebar['hiddenUnread']);
        }

        $this->importer()->sealChannel($run, $view->channelKey);
        $this->get(TestWebContextResolver::class)->key = 'org:acme';
        $list                                          = $this->json($client, '/chat/api/conversations');
        self::assertContains($view->conversationUuid, array_column($list['conversations'], 'uuid'));
        self::assertSame(0, $list['unreadTotal'], 'imported history is read');
        self::assertSame(['general'], array_column($this->json($client, '/chat/api/channels')['channels'], 'name'));

        $conversation                                  = $this->row($view->channelKey)->getConversation();
        $this->get(TestWebContextResolver::class)->key = 'personal';
        self::assertSame(0, $this->json($client, '/chat/api/conversations')['hiddenUnread'], 'imported history is never hidden unread');
        self::assertSame(0, $this->json($client, '/chat/api/sidebar')['hiddenUnread']);
        $this->get(ChatService::class)->send($bea, $conversation, 'Native');
        self::assertSame(1, $this->json($client, '/chat/api/conversations')['hiddenUnread']);
        self::assertSame(1, $this->json($client, '/chat/api/sidebar')['hiddenUnread']);
    }

    /**
     * The client API (Bearer) keeps its payloads: an importing channel is in no list, the imported history is read, and
     * messages carry no new keys; only values change (a guest's name, the import line's text, a placeholder's empty
     * body).
     */
    public function testTheClientApiHidesImportingChannelsAndAddsNoMessageKeys(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        $this->tokens()->grant('ana-token', $ana);
        $this->contexts()->acmeMembers[$ana->getChatPublicId()] = true;
        $run                                                    = $this->begin($ana);
        $view                                                   = $this->upsert($run, members: [new ChatImportMember($ana), new ChatImportMember($bea)]);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', 'u9', 'From a guest', 1), self::text('2', $bea, 'Reply', 2, parent: 'missing')]);

        self::assertNotContains($view->conversationUuid, array_column($this->ok('GET', self::API . '/conversations', 'ana-token', 'org:acme')['conversations'], 'uuid'));
        self::assertSame(404, $this->call('GET', self::API . '/conversations/' . $view->conversationUuid . '/messages', 'ana-token', 'org:acme')->getStatusCode());

        $this->importer()->sealChannel($run, $view->channelKey);
        $rows = array_column($this->ok('GET', self::API . '/conversations', 'ana-token', 'org:acme')['conversations'], null, 'uuid');
        self::assertSame(0, $rows[$view->conversationUuid]['unread'] ?? null, 'imported history is read');
        $messages = $this->ok('GET', self::API . '/conversations/' . $view->conversationUuid . '/messages', 'ana-token', 'org:acme')['messages'];
        self::assertIsArray($messages);
        foreach ($messages as $message) {
            self::assertIsArray($message);
            foreach (['imported', 'importPlaceholder', 'authorGuest'] as $key) {
                self::assertArrayNotHasKey($key, $message);
            }
        }
        $byKind = array_column($messages, null, 'kind');
        self::assertArrayHasKey('system', $byKind, 'the import line');
        // Audit ZMP-L7: no cursor yet, but everything imported is read (the floor is the import line).
        self::assertSame($byKind['system']['id'], $this->ok('GET', self::API . '/conversations/' . $view->conversationUuid . '/messages', 'ana-token', 'org:acme')['readUpTo']);
        $web = $this->client();
        $web->loginUser($ana);
        self::assertSame($byKind['system']['id'], $this->json($web, '/chat/api/conversations/' . $view->conversationUuid . '/messages')['readUpTo']);
        $names = array_map(static fn (array $message): mixed => $message['author']['name'] ?? null, $messages);
        self::assertContains('Guest u9 (Other chat)', $names);
        $guest = $messages[array_search('Guest u9 (Other chat)', $names, true)];
        self::assertNull($guest['author']['uuid']);
        // Only the placeholder root carries `placeholder` (audit ZMP-L6): no text, authored by no one, at the source's time.
        self::assertSame([true], array_values(array_filter(array_column($messages, 'placeholder'))));
        $this->tokens()->grant('bea-token', $bea);
        $this->contexts()->acmeMembers[$bea->getChatPublicId()] = true;
        $rows                                                   = $this->ok('GET', self::API . '/conversations/' . $view->conversationUuid . '/messages', 'bea-token', 'org:acme')['messages'];
        self::assertIsArray($rows);
        $placeholder = array_values(array_filter($rows, static fn (mixed $message): bool => is_array($message) && ($message['placeholder'] ?? false) === true))[0];
        self::assertIsArray($placeholder);
        self::assertFalse($placeholder['mine'], 'never the replier\'s');
        self::assertNull($placeholder['author']['uuid']);
        self::assertSame('Unknown author', $placeholder['author']['name']);
        self::assertSame([], $placeholder['body']['blocks'] ?? []);
        self::assertSame(self::at(2)->modify('-1 second')->format(DATE_ATOM), $placeholder['createdAt'], 'the source time, not the import time');
        self::assertArrayHasKey('thread', $placeholder);
    }

    private function client(): KernelBrowser
    {
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();

        return $client;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $client, string $url): array
    {
        $client->request(Request::METHOD_GET, $url);
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($data));

        /* @var array<string, mixed> $data */
        return $data;
    }
}
