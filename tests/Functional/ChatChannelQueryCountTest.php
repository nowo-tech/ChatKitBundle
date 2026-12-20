<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelRef;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatSidebarItem;
use Nowo\ChatKitBundle\Model\ChatSidebarSection;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestSidebarProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestWebContextResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_filter;
use function array_map;
use function array_replace_recursive;
use function assert;
use function count;
use function implode;
use function json_decode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * 2.23.1 (Beacon): the SQL statements of the dock's channel lists do not grow with the number of ChatKit-owned channels
 * the viewer is a member of (ChatChannelRowMap: rows and rules read once per request, in batches). Each list is
 * measured with 1, 5 and 25 channels; the counts must be identical. 2.24: the same with the host's web context
 * (ChatWebContextResolverInterface), which adds no query: its counts equal the unfiltered ones.
 */
final class ChatChannelQueryCountTest extends ChannelTestCase
{
    use ClientApiCalls;

    private KernelBrowser $client;

    /** 2.24: the web context of the measured request (null: no filter). */
    private ?string $context = null;

    /** 2.27: whether the viewer is a member of `org:acme` (the hidden channels are then counted as unread elsewhere). */
    private bool $acme = false;

    /** 2.24: Bea also has a direct conversation with Ana, older than every channel. */
    private bool $direct = false;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::channelsConfig(), self::clientApiConfig(['client_api' => ['web_context_resolver' => TestWebContextResolver::class]]));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    protected function sidebarProviders(): bool
    {
        return true;
    }

    public function testTheSidebarDoesNotScaleWithChannels(): void
    {
        $this->assertConstant('/chat/api/sidebar', static function (array $body): int {
            /** @var list<array{items: list<mixed>}> $sections */
            $sections = $body['sections'];

            return count($sections[0]['items'] ?? []);
        });
    }

    public function testExploreDoesNotScaleWithChannels(): void
    {
        $this->assertConstant('/chat/api/channels?limit=50', static function (array $body): int {
            /** @var list<array{joined: bool, membersCount: int}> $channels */
            $channels = $body['channels'];
            foreach ($channels as $channel) {
                self::assertTrue($channel['joined']);
                self::assertSame(3, $channel['membersCount'], 'Ana, Bea and the group member Gil');
            }

            return count($channels);
        });
    }

    public function testTheConversationListDoesNotScaleWithChannels(): void
    {
        $this->assertConstant('/chat/api/conversations', static function (array $body): int {
            /** @var list<array{channel: array{myRole: string|null}|null}> $rows */
            $rows     = $body['conversations'];
            $channels = 0;
            foreach ($rows as $row) {
                if ($row['channel'] !== null) {
                    self::assertSame('member', $row['channel']['myRole']);
                    ++$channels;
                }
            }

            return $channels;
        });
    }

    /**
     * 2.24: the sidebar, Explore and the conversation list narrowed to the channels' context run the same SQL as
     * without a context, whatever the number of channels.
     */
    public function testAContextFilterDoesNotAddQueries(): void
    {
        $sidebar = static function (array $body): int {
            /** @var list<array{items: list<mixed>}> $sections */
            $sections = $body['sections'];
            self::assertContains($body['hiddenUnread'], [null, 0]);

            return count($sections[0]['items'] ?? []);
        };
        $explore = static function (array $body): int {
            /** @var list<mixed> $channels */
            $channels = $body['channels'];

            return count($channels);
        };
        $list = static function (array $body): int {
            /** @var list<array{channel: array<string, mixed>|null}> $rows */
            $rows = $body['conversations'];
            self::assertContains($body['hiddenUnread'], [null, 0]);

            return count(array_filter($rows, static fn (array $row): bool => $row['channel'] !== null));
        };
        foreach (['/chat/api/sidebar' => $sidebar, '/chat/api/channels?limit=50' => $explore, '/chat/api/conversations' => $list] as $url => $listed) {
            $this->context = null;
            $plain         = $this->assertConstant($url, $listed);
            $this->context = 'org:acme';
            self::assertSame($plain, $this->assertConstant($url, $listed), sprintf('%s: a context filter adds no query', $url));
        }
    }

    /**
     * 2.24: a context that hides every channel keeps the counts constant too, and `hiddenUnread` counts them.
     */
    public function testAContextHidingTheChannelsDoesNotScaleWithChannels(): void
    {
        $this->context = 'personal';
        $counts        = [];
        foreach ([1, 5, 25] as $channels) {
            [$queries, $seen] = $this->measure($channels, '/chat/api/conversations', static function (array $body): int {
                self::assertSame([], $body['conversations'], 'no channel is listed');
                self::assertIsInt($body['hiddenUnread']);

                return $body['hiddenUnread'];
            });
            self::assertSame($channels, $seen, 'every hidden channel has an unread message');
            $counts[$channels] = $queries;
        }

        self::assertSame($counts[1], $counts[5], self::describe($counts));
        self::assertSame($counts[1], $counts[25], self::describe($counts));
    }

    /**
     * 2.27 (spec 305): `hiddenUnreadMessages` and `hiddenUnreadContexts` of the person's other context add no query and
     * do not scale with the hidden channels (one aggregate unread count for every row; contextsFor() asked once).
     */
    public function testUnreadElsewhereDoesNotScaleWithChannels(): void
    {
        $this->context = 'personal';
        $this->acme    = true;
        $counts        = [];
        foreach ([1, 5, 25] as $channels) {
            [$queries, $seen] = $this->measure($channels, '/chat/api/conversations', static function (array $body): int {
                self::assertIsInt($body['hiddenUnreadMessages']);
                self::assertSame([['key' => 'org:acme', 'name' => 'Acme', 'unread' => $body['hiddenUnreadMessages']]], $body['hiddenUnreadContexts']);

                return $body['hiddenUnreadMessages'];
            });
            self::assertSame($channels, $seen, 'one unread message per hidden channel');
            $counts[$channels] = $queries;
        }

        self::assertSame($counts[1], $counts[5], self::describe($counts));
        self::assertSame($counts[1], $counts[25], self::describe($counts));
        $this->acme = false;
    }

    /**
     * 2.24 (audit ZMM-L1): with a context, the list reads past the 50 it shows. Bea's direct conversation is older than
     * every channel; with 60 channels the first 50 rows are all hidden, and the direct conversation is still listed —
     * with the same SQL as for one channel.
     */
    public function testAQuietContextBehindTheListLimitIsStillListed(): void
    {
        $this->context = 'personal';
        $this->direct  = true;
        $counts        = [];
        foreach ([1, 60] as $channels) {
            [$queries, $seen] = $this->measure($channels, '/chat/api/conversations', static function (array $body): int {
                /** @var list<array{kind: string}> $rows */
                $rows = $body['conversations'];
                self::assertSame(['direct'], array_column($rows, 'kind'));
                self::assertIsInt($body['hiddenUnread']);

                return $body['hiddenUnread'];
            });
            self::assertSame($channels, $seen, 'every channel is hidden and counted');
            $counts[$channels] = $queries;
        }

        self::assertSame($counts[1], $counts[60], self::describe($counts));
    }

    /**
     * @param callable(array<string, mixed>): int $listed How many channels the answer lists
     *
     * @return int The queries of one request (the same for every number of channels)
     */
    private function assertConstant(string $url, callable $listed): int
    {
        $counts = [];
        foreach ([1, 5, 25] as $channels) {
            [$queries, $seen] = $this->measure($channels, $url, $listed);
            self::assertSame($channels, $seen, sprintf('%s lists the %d channels', $url, $channels));
            $counts[$channels] = $queries;
        }

        self::assertSame($counts[1], $counts[5], sprintf('%s: the same SQL for 1 and 5 channels (%s)', $url, self::describe($counts)));
        self::assertSame($counts[1], $counts[25], sprintf('%s: the same SQL for 1 and 25 channels (%s)', $url, self::describe($counts)));

        return $counts[1];
    }

    /**
     * Seeds a fresh database with `$channels` channels Bea is a member of (person rule; a group rule too), signs Bea in
     * and counts the SQL statements of one GET.
     *
     * @param callable(array<string, mixed>): int $listed
     *
     * @return array{int, int} queries, channels listed
     */
    private function measure(int $channels, string $url, callable $listed): array
    {
        $this->tearDown();
        $this->setUp();
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        $this->user('Gil');
        if ($this->direct) {
            $chat = $this->get(ChatService::class);
            $chat->send($ana, $chat->openDirect($ana, $bea), 'Hola');
        }
        $this->groupSource()->members["user_group\nteam"] = ['Gil'];
        for ($i = 0; $i < $channels; ++$i) {
            $this->createChannel($ana, sprintf('Channel %02d', $i), ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member], [new ChatGroupRef('user_group', 'team')]);
        }
        $this->em->clear();
        $this->sidebarLikeBeacon($bea);
        $this->get(TestWebContextResolver::class)->key = $this->context;
        if ($this->acme) {
            $this->contexts()->acmeMembers = [$bea->getChatPublicId() => true];
        }

        $this->client->loginUser($bea);
        $this->client->request(Request::METHOD_GET, '/page');
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        $this->client->request(Request::METHOD_GET, $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return [$counter->count(), $listed($body)];
    }

    /**
     * A host sidebar section like Beacon's: the viewer's channels through channelRefsFor(), one row each.
     */
    private function sidebarLikeBeacon(TestUser $viewer): void
    {
        $channels                                     = $this->get(ChatChannelsInterface::class);
        $this->get(TestSidebarProvider::class)->build = static fn (): iterable => [new ChatSidebarSection('channels', 'Channels', items: array_map(
            static fn (ChatChannelRef $ref): ChatSidebarItem => new ChatSidebarItem($ref->uuid, $ref->name, conversationUuid: $ref->conversationUuid, unread: $ref->unread),
            $channels->channelRefsFor($viewer),
        ))];
    }

    /**
     * @param array<int, int> $counts
     */
    private static function describe(array $counts): string
    {
        $parts = [];
        foreach ($counts as $channels => $queries) {
            $parts[] = sprintf('%d channels: %d queries', $channels, $queries);
        }

        return implode(', ', $parts);
    }
}
