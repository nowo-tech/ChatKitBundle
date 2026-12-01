<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\ClientApi\ChatClientFilesController;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestUnfurlFetcher;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_column;
use function array_fill;
use function array_pop;
use function implode;
use function sprintf;

/**
 * 2.15 (CLIENTS requests, Beacon Desktop): the client API's unfurl calls with writes on — `me.features.unfurlRemove`,
 * 400 `too_many_messages` above 50 uuids, and the per-link `states` (`ready`, `pending`, terminal `none` with
 * `refused` / `removed`).
 */
#[CoversClass(ChatClientFilesController::class)]
#[CoversClass(ChatLinkUnfurls::class)]
final class ChatClientApiUnfurls215Test extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private TestUser $ana;

    private TestUser $luis;

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'  => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'attachments' => ['enabled' => true, 'scanner' => TestScanner::class],
            'unfurls'     => ['enabled' => true, 'fetcher' => TestUnfurlFetcher::class, 'max_per_message' => 3],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->tokens()->grant('ana', $this->ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $this->tokens()->grant('luis', $this->luis, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-luis');
    }

    public function testMeOffersRemovePreview(): void
    {
        $features = $this->ok('GET', self::API . '/me', 'ana')['features'];

        self::assertTrue($features['unfurls']);
        self::assertTrue($features['unfurlRemove']);

        // Audit ZFV-I3: a token without chat:write could not call the route.
        $this->tokens()->grant('reader', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-reader');
        self::assertFalse($this->ok('GET', self::API . '/me', 'reader')['features']['unfurlRemove']);
    }

    public function testEachLinkHasAStateAndNoneIsTerminal(): void
    {
        $chat    = $this->get(ChatService::class);
        $dm      = $chat->openDirect($this->ana, $this->luis);
        $message = $chat->send($this->ana, $dm, 'see https://news.example/a https://none.example/b https://fail.example/c https://later.example/d');
        $plain   = $chat->send($this->ana, $dm, 'no links here');
        $gone    = $chat->send($this->ana, $dm, 'gone https://news.example/g');
        $api     = self::API . '/conversations/' . $dm->getUuid() . '/unfurls?messages=';

        $before = $this->ok('GET', $api . $message->getUuid(), 'luis');
        self::assertSame([
            ['url' => 'https://news.example/a', 'status' => 'pending'],
            ['url' => 'https://none.example/b', 'status' => 'pending'],
            ['url' => 'https://fail.example/c', 'status' => 'pending'],
        ], $before['states'][$message->getUuid()], 'the first max_per_message links, not fetched yet');

        $this->get(ChatLinkUnfurls::class)->unfurl((int) $message->getId());
        $chat->delete($this->ana, $gone);
        $after = $this->ok('GET', $api . implode(',', [$message->getUuid(), $plain->getUuid(), $gone->getUuid(), '00000000-0000-7000-8000-000000000000']), 'luis');
        self::assertSame([
            ['url' => 'https://news.example/a', 'status' => 'ready'],
            ['url' => 'https://none.example/b', 'status' => 'none', 'reason' => 'refused'],
            ['url' => 'https://fail.example/c', 'status' => 'none', 'reason' => 'refused'],
        ], $after['states'][$message->getUuid()]);
        self::assertSame([], $after['states'][$plain->getUuid()], 'no link: nothing to wait for');
        self::assertSame([], $after['states'][$gone->getUuid()], 'a deleted message: nothing will come');
        self::assertArrayNotHasKey('00000000-0000-7000-8000-000000000000', $after['states'], 'unknown uuids are left out');
        self::assertSame(['https://news.example/a'], array_column($after['unfurls'][$message->getUuid()], 'url'));

        self::assertSame(200, $this->call('DELETE', self::API . '/conversations/' . $dm->getUuid() . '/messages/' . $message->getUuid() . '/unfurls', 'ana')->getStatusCode());
        $removed = $this->ok('GET', $api . $message->getUuid(), 'luis');
        self::assertSame(['removed', 'removed', 'removed'], array_column($removed['states'][$message->getUuid()], 'reason'));
        self::assertSame(['none', 'none', 'none'], array_column($removed['states'][$message->getUuid()], 'status'));
        self::assertSame([], (array) ($removed['unfurls'] ?? []));
    }

    public function testMoreThanFiftyMessagesAreRefused(): void
    {
        $chat = $this->get(ChatService::class);
        $dm   = $chat->openDirect($this->ana, $this->luis);
        $api  = self::API . '/conversations/' . $dm->getUuid() . '/unfurls?messages=';
        $uuid = static fn (int $i): string => sprintf('00000000-0000-7000-8000-%012d', $i);
        $list = [];
        for ($i = 1; $i <= 51; ++$i) {
            $list[] = $uuid($i);
        }

        self::assertError($this->call('GET', $api . implode(',', $list), 'luis'), 400, 'too_many_messages');
        array_pop($list);
        self::assertSame(200, $this->call('GET', $api . implode(',', $list), 'luis')->getStatusCode(), 'fifty is the most');
        self::assertSame(200, $this->call('GET', $api . implode(',', array_fill(0, 60, $uuid(1))), 'luis')->getStatusCode(), 'repeated uuids count once');

        $eve = $this->user('Eve');
        $this->tokens()->grant('eve', $eve, [ChatClientPrincipal::SCOPE_READ], null, 'tok-eve');
        $list[] = $uuid(51);
        self::assertSame(404, $this->call('GET', $api . implode(',', $list), 'eve')->getStatusCode(), 'a non-member gets the uniform 404 first');
    }
}
