<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentOptions;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Search\ChatSearchQueryException;
use Nowo\ChatKitBundle\Service\ChatMenuOptions;
use Nowo\ChatKitBundle\Service\ChatMessageActions;
use Nowo\ChatKitBundle\Service\ChatReadTimes;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestUnfurlFetcher;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

use function assert;
use function json_decode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.15 (REQ-RUNTIME-004 wave 1, the rest; rules 3 and 4): the limits, sizes and TTLs come from the settings port on
 * every use. One kernel stays alive (FrankenPHP worker mode, kernel reset off): after every unit of work the services
 * resetter runs, and the next use reads the value saved meanwhile in the host's store, with no rebuild.
 */
final class ChatRuntimeLimitsTest extends DatabaseTestCase
{
    private const int ROUNDS = 12;

    protected function settingsProvider(): bool
    {
        return true;
    }

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => [
            'attachments'  => ['enabled' => true, 'scanner' => TestScanner::class],
            'unfurls'      => ['enabled' => true, 'fetcher' => TestUnfurlFetcher::class],
            'search'       => ['enabled' => true],
            'message_menu' => [
                'save'         => ['enabled' => true],
                'message_info' => ['enabled' => true],
                'forward'      => ['enabled' => true],
                'edit_history' => ['enabled' => true],
            ],
        ]]];
    }

    public function testAWorkerLoopReadsEveryLimitOnEveryUse(): void
    {
        $host     = $this->get(MutableChatKitConfigProvider::class);
        $resetter = $this->kernel->getContainer()->get('services_resetter');
        assert($resetter instanceof ResetInterface);
        $options = $this->get(ChatAttachmentOptions::class);
        $menu    = $this->get(ChatMenuOptions::class);
        $times   = $this->get(ChatReadTimes::class);
        $links   = $this->get(ChatLinks::class);
        $search  = $this->get(ChatMessageSearch::class);

        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $host->config = new ChatKitConfig(limits: [
                ChatKitSettings::ATTACHMENTS_MAX_PER_MESSAGE          => $round,
                ChatKitSettings::ATTACHMENTS_MAX_BYTES                => 1000 + $round,
                ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS     => 10 + $round,
                ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS       => 100 + $round,
                ChatKitSettings::ATTACHMENTS_DOWNLOAD_URL_TTL_SECONDS => 60 + $round,
                ChatKitSettings::FORWARD_MAX_TARGETS                  => $round,
                ChatKitSettings::EDIT_HISTORY_MAX_REVISIONS           => $round + 1,
                ChatKitSettings::MESSAGE_INFO_PER_PERSON_MAX_MEMBERS  => $round + 2,
                ChatKitSettings::LINKS_MAX_PINNED                     => $round + 3,
                ChatKitSettings::SEARCH_MAX_QUERY_LENGTH              => 10 + $round,
            ]);

            $now = $options->now();
            self::assertSame($round, $now->maxPerMessage, 'round ' . $round);
            self::assertSame(1000 + $round, $now->maxBytes);
            self::assertSame(10 + $round, $now->scanTimeoutSeconds);
            self::assertSame(100 + $round, $now->leaseSeconds);
            self::assertSame(60 + $round, $now->urlTtlSeconds);
            self::assertSame($round, $menu->maxForwardTargets());
            self::assertSame($round + 1, $menu->maxRevisions());
            self::assertSame($round + 2, $times->perPersonMax());
            self::assertSame($round + 3, $links->maxPinned());
            $search->query(str_repeat('a', 10 + $round));
            try {
                $search->query(str_repeat('a', 11 + $round));
                self::fail('longer than search_max_query_length');
            } catch (ChatSearchQueryException) {
                $this->addToAssertionCount(1);
            }
            $resetter->reset();
        }
        self::assertGreaterThanOrEqual(self::ROUNDS * 6, $host->calls, 'asked on every use, never memoized');
        self::assertSame(10, $options->maxPerMessage, 'the configured value stays on the options themselves');
    }

    public function testPinsSavesAndUnfurlsFollowTheHost(): void
    {
        $host = $this->get(MutableChatKitConfigProvider::class);
        $chat = $this->get(ChatService::class);
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $dm   = $chat->openDirect($ana, $luis);
        $one  = $chat->send($ana, $dm, 'one https://news.example/a https://news.example/b');
        $two  = $chat->send($ana, $dm, 'two');

        $host->config = new ChatKitConfig(limits: [ChatKitSettings::MAX_PINS => 1, ChatKitSettings::SAVE_MAX_PER_USER => 1, ChatKitSettings::UNFURLS_MAX_PER_MESSAGE => 1]);
        $chat->pin($ana, $one, true);
        try {
            $chat->pin($ana, $two, true);
            self::fail('max_pins 1');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('too_many_pins', $refused->getMessage());
        }
        $actions = $this->get(ChatMessageActions::class);
        $actions->markSaved($luis, $one, true);
        try {
            $actions->markSaved($luis, $two, true);
            self::fail('save max_per_user 1');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('too_many_saved', $refused->getMessage());
        }
        $unfurls = $this->get(ChatLinkUnfurls::class);
        self::assertCount(1, $unfurls->statesOf($dm, [$one->getUuid()])['states'][$one->getUuid()]);

        // Saved meanwhile (same kernel): the next use takes the new values.
        $host->config = new ChatKitConfig(limits: [ChatKitSettings::MAX_PINS => 2, ChatKitSettings::SAVE_MAX_PER_USER => 0, ChatKitSettings::UNFURLS_MAX_PER_MESSAGE => 2]);
        $chat->pin($ana, $two, true);
        $actions->markSaved($luis, $two, true);
        self::assertCount(2, $unfurls->statesOf($dm, [$one->getUuid()])['states'][$one->getUuid()]);
    }

    public function testTheDockFollowsTheHost(): void
    {
        $host = $this->get(MutableChatKitConfigProvider::class);
        $ana  = $this->user('Ana');

        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $client->loginUser($ana);
        $host->config = new ChatKitConfig(limits: [ChatKitSettings::AUTO_AWAY_MINUTES => 3, ChatKitSettings::QUOTE_MAX_LENGTH => 50, ChatKitSettings::FORWARD_MAX_TARGETS => 2, ChatKitSettings::ATTACHMENTS_MAX_PER_MESSAGE => 4]);
        $config       = $this->dockConfig($client);
        self::assertSame(3, $config['autoAwayMinutes']);
        self::assertSame(50, $config['menu']['quoteMaxLength']);
        self::assertSame(2, $config['menu']['forwardMaxTargets']);
        self::assertSame(4, $config['attachments']['maxPerMessage']);

        $host->config = new ChatKitConfig(limits: [ChatKitSettings::AUTO_AWAY_MINUTES => 0]);
        self::assertSame(0, $this->dockConfig($client)['autoAwayMinutes'], 'the next request, same kernel');
    }

    /**
     * @return array<string, mixed>
     */
    private function dockConfig(KernelBrowser $client): array
    {
        $crawler = $client->request(Request::METHOD_GET, '/page');
        /** @var array<string, mixed> $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);

        return $config;
    }
}
