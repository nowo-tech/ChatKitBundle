<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface;
use Nowo\ChatKitBundle\Digest\ChatDigestScheduler;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Support\ChatSupportPolicy;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

use function assert;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.14 (REQ-RUNTIME-004 rules 3 and 4): a host aliases the settings port to its own provider (here an in-memory
 * "database" the test edits between uses). One kernel stays alive, as in FrankenPHP worker mode with kernel reset off:
 * after every unit of work the services resetter runs, and the next use reads the value saved meanwhile, with no
 * container rebuild. The retention deletes data: an invalid value stops the purge.
 */
final class ChatRuntimeSettingsTest extends DatabaseTestCase
{
    private const int ROUNDS = 25;

    protected function settingsProvider(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['retention_days' => 120, 'web_ui' => ['channels_url' => '/rooms']]]];
    }

    public function testAWorkerLoopReadsEveryChangeWithoutARebuild(): void
    {
        $host     = $this->get(MutableChatKitConfigProvider::class);
        $policy   = $this->get(ChatSupportPolicy::class);
        $resetter = $this->kernel->getContainer()->get('services_resetter');
        assert($resetter instanceof ResetInterface);
        $retention = $this->get(RetentionPolicyProviderInterface::class);

        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $host->config = new ChatKitConfig(30 + $round, $round, $round + 1);

            self::assertSame($round + 1, $policy->resumeAfterDays(), 'round ' . $round);
            self::assertEquals((new DateTimeImmutable('-' . $round . ' days'))->format('Y-m-d'), $policy->closeCutoff()?->format('Y-m-d'));
            self::assertSame(30 + $round, $retention->retentionDays());
            $resetter->reset();
        }
        self::assertGreaterThanOrEqual(self::ROUNDS * 3, $host->calls, 'asked on every use, never memoized');
    }

    public function testThePurgeFollowsTheHostRetentionAndFailsClosedOnAnInvalidOne(): void
    {
        $host = $this->get(MutableChatKitConfigProvider::class);
        $this->messagesAged([200, 100, 10]);

        self::assertStringContainsString('older than 120 days', $this->purge()[1], 'nothing set by the host: the configured retention_days');
        self::assertSame(2, $this->messageCount());

        $host->config = new ChatKitConfig(60);
        self::assertStringContainsString('older than 60 days', $this->purge()[1]);
        self::assertSame(1, $this->messageCount());

        $this->messagesAged([400]);
        $host->config     = new ChatKitConfig(5);
        [$code, $display] = $this->purge();
        self::assertSame(1, $code, $display);
        self::assertSame(2, $this->messageCount(), 'an invalid retention deletes nothing');

        $host->config  = new ChatKitConfig(90);
        $host->failing = true;
        self::assertSame(1, $this->purge()[0], 'a failing settings provider deletes nothing either');
        self::assertSame(2, $this->messageCount());
    }

    public function testTheDockLinkAndTheDigestDelayFollowTheHostAndUntrustedLinksAreRefused(): void
    {
        $host   = $this->get(MutableChatKitConfigProvider::class);
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $client->loginUser($this->user('Ana'));

        $host->config = new ChatKitConfig(channelsUrl: '/rooms');
        self::assertSame('/rooms', $this->dockConfig($client)['channelsUrl'] ?? null);
        $host->config = new ChatKitConfig(channelsUrl: '/team/channels');
        self::assertSame('/team/channels', $this->dockConfig($client)['channelsUrl'] ?? null, 'the next request, same kernel');
        $host->config = new ChatKitConfig(channelsUrl: 'https://evil.example/rooms');
        self::assertSame('/rooms', $this->dockConfig($client)['channelsUrl'] ?? null, 'not allowed: the configured link');

        $settings     = $this->get(ChatKitConfigProviderInterface::class);
        $host->config = new ChatKitConfig(pushUrl: 'javascript:alert(1)', digestDelayMinutes: 3);
        self::assertSame('/?chat={uuid}', $settings->current()->pushUrl());
        self::assertSame(3, $settings->current()->digestDelayMinutes());
        self::assertInstanceOf(ChatDigestScheduler::class, $this->get(ChatDigestScheduler::class));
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

    /**
     * @return array{int, string}
     */
    private function purge(): array
    {
        $app = new Application($this->kernel);
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        $code   = $app->run(new ArrayInput(['command' => 'nowo:chat:purge', '--no-interaction' => true]), $output);

        return [$code, $output->fetch()];
    }

    /**
     * @param list<int> $ages Ages in days
     */
    private function messagesAged(array $ages): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $dm   = ChatConversation::direct($ana, $luis);
        $this->em->persist($dm);
        foreach ($ages as $age) {
            $this->em->persist(new ChatMessage($dm, $luis, 'aged ' . $age, '<p>aged</p>', new DateTimeImmutable('-' . $age . ' days')));
        }
        $this->em->flush();
        $this->em->clear();
    }

    private function messageCount(): int
    {
        $this->em->clear();

        return $this->em->getRepository(ChatMessage::class)->count([]);
    }
}
