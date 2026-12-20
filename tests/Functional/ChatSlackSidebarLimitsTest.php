<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Model\ChatSidebarSection;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestSidebarProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_fill_keys;
use function array_map;
use function assert;
use function json_decode;
use function range;

use const JSON_THROW_ON_ERROR;

/**
 * 2.26: the sidebar state write is rate limited (the action limiter), and the entity keeps only a valid state.
 */
final class ChatSlackSidebarLimitsTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => [
            'limits' => ['actions_per_minute' => 1],
            'web_ui' => ['sidebar' => ['state_storage' => 'person']],
        ]]];
    }

    protected function sidebarProviders(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testTheStateWriteIsRateLimited(): void
    {
        $provider = $this->get(TestSidebarProvider::class);
        assert($provider instanceof TestSidebarProvider);
        $provider->sections = [new ChatSidebarSection('channels', 'Channels')];
        $this->client->loginUser($this->user('Ana'));
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string} $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $server = ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json'];

        $this->client->request(Request::METHOD_PATCH, '/chat/api/sidebar/state', server: $server, content: '{"collapsed":{"channels":true}}');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request(Request::METHOD_PATCH, '/chat/api/sidebar/state', server: $server, content: '{"collapsed":{"channels":false}}');
        self::assertSame(429, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('rate_limited', (string) $this->client->getResponse()->getContent());
    }

    public function testTheEntityKeepsOnlyAValidState(): void
    {
        $settings = new ChatUserSettings($this->user('Ana'));
        self::assertSame(['collapsed' => [], 'mode' => 'recent'], $settings->getSidebarState());
        $settings->setSidebarState(['channels' => true, 'x.y:z-1' => false], 'unread');
        self::assertSame(['collapsed' => ['channels' => true, 'x.y:z-1' => false], 'mode' => 'unread'], $settings->getSidebarState());
        $settings->setSidebarState([], 'recent');
        self::assertSame(['collapsed' => [], 'mode' => 'recent'], $settings->getSidebarState());

        foreach ([
            [array_fill_keys(array_map(static fn (int $i): string => 's' . $i, range(1, 21)), true), 'recent', 'at most'],
            [['Bad Key' => true], 'recent', 'Invalid sidebar section key'],
            [['channels' => 'yes'], 'recent', 'Invalid sidebar section key'],
            [['channels' => true], 'all', 'Unknown sidebar mode'],
        ] as [$collapsed, $mode, $message]) {
            try {
                /* @phpstan-ignore argument.type (invalid input on purpose) */
                $settings->setSidebarState($collapsed, $mode);
                self::fail('refused: ' . $message);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
    }
}
