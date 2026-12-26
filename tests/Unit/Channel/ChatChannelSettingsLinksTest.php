<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Channel;

use ArrayObject;
use Closure;
use Error;
use Nowo\ChatKitBundle\Channel\ChatChannelSettingsLinks;
use Nowo\ChatKitBundle\Contract\ChatChannelSettingsLinksInterface;
use Nowo\ChatKitBundle\Model\ChatChannelView;
use Nowo\ChatKitBundle\Model\ChatHostLink;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_column;
use function array_map;
use function count;
use function range;
use function str_contains;

/**
 * 2.46: the host links of Channel settings — no provider means no `links`, the port sees the channel as the viewer
 * does, a provider that throws shows none of its links (logged without the message), a stray element is dropped alone,
 * and the list is capped. Stateless: every call asks again.
 */
final class ChatChannelSettingsLinksTest extends TestCase
{
    public function testWithoutAProviderThereAreNoLinks(): void
    {
        $links = new ChatChannelSettingsLinks();

        self::assertFalse($links->enabled());
        self::assertNull($links->linksFor(new TestUser('Ana'), self::channel()));
    }

    public function testTheProviderSeesTheChannelAsTheViewerDoesAndDecidesPerViewer(): void
    {
        /** @var ArrayObject<int, ChatChannelView> $seen */
        $seen     = new ArrayObject();
        $provider = self::provider(static function (ChatUserInterface $viewer, ChatChannelView $channel) use ($seen): array {
            $seen->append($channel);

            // Beacon: "Previous histories" only for managers.
            return $channel->canManage ? [new ChatHostLink('Previous histories', '/chat/channels/' . $channel->uuid . '/histories', 'history')] : [];
        });
        $links = new ChatChannelSettingsLinks([$provider]);
        $ana   = new TestUser('Ana');

        self::assertTrue($links->enabled());
        self::assertSame([['label' => 'Previous histories', 'url' => '/chat/channels/ch-1/histories', 'icon' => 'history']], $links->linksFor($ana, self::channel()));
        self::assertSame([], $links->linksFor($ana, self::channel(manage: false, role: 'member')), 'a member who does not manage gets an empty list');

        self::assertCount(2, $seen, 'asked on every call (nothing memoised)');
        [$view, $second] = $seen->getArrayCopy();
        self::assertSame('ch-1', $view->uuid);
        self::assertSame('chatkit:ch-1', $view->key);
        self::assertSame('c-1', $view->conversationUuid);
        self::assertSame('org:acme', $view->scopeKey);
        self::assertSame('Design', $view->name);
        self::assertSame('private', $view->visibility);
        self::assertTrue($view->archived);
        self::assertSame('admin', $view->myRole);
        self::assertTrue($view->canManage);
        self::assertSame('member', $second->myRole);
        self::assertFalse($second->canManage);
    }

    public function testAMalformedChannelObjectStillGivesAView(): void
    {
        /** @var ArrayObject<int, ChatChannelView> $views */
        $views = new ArrayObject();
        $links = new ChatChannelSettingsLinks([self::provider(static function (ChatUserInterface $viewer, ChatChannelView $channel) use ($views): array {
            $views->append($channel);

            return [];
        })]);

        self::assertSame([], $links->linksFor(new TestUser('Ana'), ['uuid' => 7, 'permissions' => 'x', 'myRole' => 3, 'archived' => 'yes']));
        self::assertCount(1, $views);
        [$seen] = $views->getArrayCopy();
        self::assertSame('', $seen->uuid);
        self::assertNull($seen->myRole);
        self::assertFalse($seen->archived);
        self::assertFalse($seen->canManage);
    }

    public function testAThrowingProviderShowsNoneOfItsLinksAndTheOthersStillShow(): void
    {
        $logger   = new RecordingLogger();
        $throwing = self::provider(static function (): array {
            throw new RuntimeException('secret detail of ana@example.com');
        });
        // A link refused by its own constructor while the host builds the list: the same as a throwing provider.
        $invalid = self::provider(static fn (): array => [new ChatHostLink('Fine', '/fine', 'link'), new ChatHostLink('Evil', '//evil.example', 'link')]);
        $broken  = self::provider(static function (): array {
            throw new Error('type error in the host');
        });
        $good  = self::provider(static fn (): array => [new ChatHostLink('Board', '/board', 'layout-board')]);
        $links = new ChatChannelSettingsLinks([$throwing, $invalid, $broken, $good], $logger);

        self::assertSame([['label' => 'Board', 'url' => '/board', 'icon' => 'layout-board']], $links->linksFor(new TestUser('Ana'), self::channel()));
        self::assertCount(3, $logger->lines);
        foreach ($logger->lines as $line) {
            self::assertStringStartsWith('warning ChatKit: a channel settings links provider failed', $line);
            self::assertFalse(str_contains($line, 'ana@example.com'), 'the message is never logged');
        }
        self::assertStringContainsString('RuntimeException', $logger->lines[0]);
        self::assertStringContainsString('InvalidArgumentException', $logger->lines[1]);
        self::assertStringEndsWith(' Error', $logger->lines[2]);
    }

    public function testAStrayElementIsDroppedAlone(): void
    {
        $logger = new RecordingLogger();
        $mixed  = self::provider(static fn (): array => [new ChatHostLink('One', '/one', 'link'), ['label' => 'Array', 'url' => '/a', 'icon' => 'link'], '/two', null, new ChatHostLink('Three', '/three', 'link')]);
        $links  = new ChatChannelSettingsLinks([$mixed], $logger);

        self::assertSame(['/one', '/three'], array_column($links->linksFor(new TestUser('Ana'), self::channel()) ?? [], 'url'));
        self::assertCount(3, $logger->lines);
        self::assertStringContainsString('something else than a ChatHostLink', $logger->lines[0]);
        self::assertStringContainsString('array', $logger->lines[0]);
        self::assertStringContainsString('string', $logger->lines[1]);
        self::assertStringContainsString('null', $logger->lines[2]);
    }

    public function testTheListIsCappedAndLaterProvidersAreNotAsked(): void
    {
        $logger = new RecordingLogger();
        $many   = self::provider(static fn (): array => array_map(static fn (int $index): ChatHostLink => new ChatHostLink('L' . $index, '/l/' . $index, 'link'), range(1, ChatChannelSettingsLinks::MAX_LINKS + 3)));
        /** @var ArrayObject<int, true> $asked */
        $asked = new ArrayObject();
        $later = self::provider(static function () use ($asked): array {
            $asked->append(true);

            return [new ChatHostLink('Late', '/late', 'link')];
        });
        $links = new ChatChannelSettingsLinks([$many, $later], $logger);

        $answer = $links->linksFor(new TestUser('Ana'), self::channel());

        self::assertNotNull($answer);
        self::assertCount(ChatChannelSettingsLinks::MAX_LINKS, $answer);
        self::assertSame('/l/1', $answer[0]['url']);
        self::assertSame('/l/' . ChatChannelSettingsLinks::MAX_LINKS, $answer[count($answer) - 1]['url']);
        self::assertCount(0, $asked, 'the list is full: the next provider is not asked');
        self::assertCount(2, $logger->lines);
        self::assertStringStartsWith('notice ', $logger->lines[0]);
    }

    public function testTwoProvidersKeepTheirOrder(): void
    {
        $first  = self::provider(static fn (): array => [new ChatHostLink('A', '/a', 'link')]);
        $second = self::provider(static fn (): array => [new ChatHostLink('B', '/b', 'link'), new ChatHostLink('C', '/c', 'link')]);

        self::assertSame(['/a', '/b', '/c'], array_column((new ChatChannelSettingsLinks([$first, $second]))->linksFor(new TestUser('Ana'), self::channel()) ?? [], 'url'));
    }

    /**
     * @param Closure(ChatUserInterface, ChatChannelView): array<mixed> $answer
     */
    private static function provider(Closure $answer): ChatChannelSettingsLinksInterface
    {
        return new readonly class($answer) implements ChatChannelSettingsLinksInterface {
            /**
             * @param Closure(ChatUserInterface, ChatChannelView): array<mixed> $answer
             */
            public function __construct(private Closure $answer)
            {
            }

            public function linksFor(ChatUserInterface $viewer, ChatChannelView $channel): array
            {
                /** @var list<ChatHostLink> $links the test answers anything on purpose */
                $links = ($this->answer)($viewer, $channel);

                return $links;
            }
        };
    }

    /**
     * The dock's `channel` object (ChatChannelViews::channel()).
     *
     * @return array<string, mixed>
     */
    private static function channel(bool $manage = true, ?string $role = 'admin'): array
    {
        return [
            'uuid'             => 'ch-1',
            'key'              => 'chatkit:ch-1',
            'conversationUuid' => 'c-1',
            'name'             => 'Design',
            'description'      => null,
            'visibility'       => 'private',
            'archived'         => true,
            'archivedAt'       => null,
            'archivedBy'       => null,
            'scope'            => 'org:acme',
            'version'          => 3,
            'membersCount'     => 2,
            'myRole'           => $role,
            'permissions'      => ['manage' => $manage, 'archive' => $manage, 'leave' => true, 'addMembers' => false, 'makePublic' => $manage, 'delete' => $manage],
        ];
    }
}
