<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestUnfurlFetcher;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

use function assert;

/**
 * 2.12 (spec 008): with `attachments.files_tab: false`, links off and the client API writes off, the tab's routes and
 * *Remove preview* on the client API answer the uniform 404.
 */
final class ChatFilesTabOffTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'  => ['limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000]],
            'attachments' => ['enabled' => true, 'scanner' => TestScanner::class, 'files_tab' => false],
            'links'       => ['enabled' => false],
            'unfurls'     => ['enabled' => true, 'fetcher' => TestUnfurlFetcher::class],
        ]);
    }

    public function testTheRoutesAreOff(): void
    {
        $ana     = $this->user('Ana');
        $dm      = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $message = $this->get(ChatService::class)->send($ana, $dm, 'https://news.example/x');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $conv = self::API . '/conversations/' . $dm->getUuid();

        self::assertFalse($this->ok('GET', self::API . '/me', 'ana')['features']['filesTab']);
        self::assertSame(404, $this->call('GET', $conv . '/files', 'ana')->getStatusCode());
        self::assertSame(404, $this->call('GET', $conv . '/links', 'ana')->getStatusCode());
        // 2.15: writes off — a member learns why (403 feature_disabled), anybody else gets the uniform 404.
        self::assertFalse($this->ok('GET', self::API . '/me', 'ana')['features']['unfurlRemove']);
        self::assertError($this->call('DELETE', $conv . '/messages/' . $message->getUuid() . '/unfurls', 'ana'), 403, 'feature_disabled');
        $this->tokens()->grant('eve', $this->user('Eve'), [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-eve');
        self::assertSame(404, $this->call('DELETE', $conv . '/messages/' . $message->getUuid() . '/unfurls', 'eve')->getStatusCode(), 'a non-member: 404');
        self::assertSame(404, $this->call('DELETE', self::API . '/conversations/00000000-0000-7000-8000-000000000000/messages/' . $message->getUuid() . '/unfurls', 'ana')->getStatusCode(), 'an unknown conversation: 404');

        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->loginUser($ana);
        $client->request('GET', '/chat/api/conversations/' . $dm->getUuid() . '/files');
        self::assertSame(404, $client->getResponse()->getStatusCode());
    }
}
