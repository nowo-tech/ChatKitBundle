<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Channel\ChatChannelSettingsLinks;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelSettingsLinks;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_filter;
use function array_keys;
use function array_values;
use function assert;
use function count;
use function json_decode;
use function json_encode;
use function str_contains;

use const JSON_THROW_ON_ERROR;

/**
 * 2.46: the host links of the dock's Channel settings — `GET /chat/api/channels/{uuid}` answers `links` from the
 * application's ChatChannelSettingsLinksInterface (decided per viewer), as plain JSON values; a failing provider or a
 * stray element never breaks the settings, and the list is capped. The other channel answers are unchanged.
 */
final class ChatChannelSettingsLinksApiTest extends ChannelTestCase
{
    private KernelBrowser $client;

    private string $csrf = '';

    protected function channelSettingsLinks(): bool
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

    public function testTheSettingsCarryTheLinksTheHostGivesEachViewer(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $mod     = $this->user('Mod Marta');
        $channel = $this->createChannel($ana, 'Design', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $url     = '/chat/api/channels/' . $channel->getUuid();
        $links   = $this->provider();

        // An admin manages the channel: the host gives the link (its markup is plain text in the JSON, never HTML).
        $this->login($ana);
        $this->client->request(Request::METHOD_GET, $url);
        $raw = (string) $this->client->getResponse()->getContent();
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('<b>', $raw, 'JSON escapes markup');
        /** @var array{channel: array<string, mixed>, links: list<array<string, string>>} $answer */
        $answer = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['channel', 'links'], array_keys($answer));
        self::assertSame([['label' => TestChannelSettingsLinks::LABEL, 'url' => '/chat/channels/' . $channel->getUuid() . '/histories', 'icon' => 'history']], $answer['links']);
        $asked = $links->calls[0];
        self::assertSame('Ana', $asked['viewer']);
        self::assertSame($channel->getUuid(), $asked['channel']->uuid);
        self::assertSame('org:acme', $asked['channel']->scopeKey);
        self::assertSame('admin', $asked['channel']->myRole);
        self::assertTrue($asked['channel']->canManage);

        // A member who does not manage it: an empty list (the key stays: a provider exists).
        $this->login($luis);
        self::assertSame([], $this->call('GET', $url)['links']);
        self::assertFalse($links->calls[1]['channel']->canManage);
        self::assertSame('member', $links->calls[1]['channel']->myRole);

        // A moderator of the scope manages a public channel without being in it.
        $this->login($mod);
        self::assertCount(1, $this->call('GET', $url)['links']);
        self::assertNull($links->calls[2]['channel']->myRole);
        self::assertTrue($links->calls[2]['channel']->canManage);

        // Only the settings read asks the host: a change answers `{channel}` as before.
        $this->login($ana);
        $calls   = count($links->calls);
        $patched = $this->call('PATCH', $url, ['description' => 'Weekly']);
        self::assertSame(['channel'], array_keys($patched));
        self::assertCount($calls, $links->calls);

        // Someone who cannot see the channel gets the same 404, and the host is not asked.
        $this->login($this->user('Stranger Eve'));
        self::assertSame('not_found', $this->call('GET', $url, expect: 404)['error']);
        self::assertCount($calls, $links->calls);
    }

    public function testAFailingProviderOrAStrayElementNeverBreaksTheSettings(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $url     = '/chat/api/channels/' . $channel->getUuid();
        $links   = $this->provider();
        $this->login($ana);

        $links->mode = 'throw';
        $answer      = $this->call('GET', $url);
        self::assertSame('Ops', $answer['channel']['name']);
        self::assertSame([], $answer['links']);
        $failure = $this->logLines('provider failed');
        self::assertCount(1, $failure);
        self::assertStringContainsString('RuntimeException', $failure[0]);
        self::assertStringNotContainsString('host failure', $failure[0], 'the message is never logged');

        $links->mode = 'stray';
        self::assertSame(['/board/' . $channel->getUuid()], array_column($this->call('GET', $url)['links'], 'url'));
        self::assertCount(1, $this->logLines('something else than a ChatHostLink'));

        $links->mode = 'many';
        self::assertCount(ChatChannelSettingsLinks::MAX_LINKS, $this->call('GET', $url)['links']);
    }

    private function provider(): TestChannelSettingsLinks
    {
        return $this->get(TestChannelSettingsLinks::class);
    }

    /**
     * @return list<string> The recorded log lines that contain the text
     */
    private function logLines(string $text): array
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);
        $logger = $container->get('logger');
        assert($logger instanceof RecordingLogger);

        return array_values(array_filter($logger->lines, static fn (string $line): bool => str_contains($line, $text)));
    }

    private function login(TestUser $user): void
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array{csrf: string} $config */
        $config     = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $this->csrf = $config['csrf'];
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $url, ?array $body = null, int $expect = 200): array
    {
        $this->client->request($method, $url, server: ['HTTP_X_CSRF_TOKEN' => $this->csrf, 'CONTENT_TYPE' => 'application/json'], content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        self::assertSame($expect, $response->getStatusCode(), $method . ' ' . $url . ': ' . $response->getContent());
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }
}
