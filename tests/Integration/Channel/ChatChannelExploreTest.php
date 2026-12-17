<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelExplorer;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatChannelDiscoveryInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Model\ChatDiscoveredChannel;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;

use function array_column;
use function array_map;
use function base64_encode;
use function count;
use function rtrim;
use function sprintf;
use function str_repeat;
use function strtr;

/**
 * 2.21 (spec 010, Explore / join): the list behind *Explore channels* (web, client API, MCP) and joining a channel —
 * which channels are listed (Q-A-10: private ones to members only, moderators included), the look-alike search on
 * the name and the description, cursor paging, the host's channels (ChatChannelDiscoveryInterface) and the 404 of
 * every channel that cannot be joined.
 */
final class ChatChannelExploreTest extends ChannelTestCase
{
    public function testExploreListsPublicChannelsAndTheCallersOwnOnly(): void
    {
        $ana    = $this->user('Ana');
        $luis   = $this->user('Luis');
        $mod    = $this->user('Mod Mia');
        $facade = $this->get(ChatChannelsInterface::class);
        $this->createChannel($ana, 'Zeta', ChatChannelVisibility::Public, [], [], 'Last one');
        $this->createChannel($ana, 'Alpha');
        $board = $this->createChannel($ana, 'Board', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $this->createChannel($ana, 'Secret', ChatChannelVisibility::Private);
        $old = $this->createChannel($ana, 'Old', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        $this->manager()->archive($ana, $old, true, ChatChannelOrigin::Web);
        $gone = $this->createChannel($ana, 'Gone');
        $this->manager()->archive($ana, $gone, true, ChatChannelOrigin::Web);

        $page = $facade->explore($luis);
        self::assertNull($page['nextCursor']);
        self::assertSame(['Alpha', 'Board', 'Old', 'Zeta'], array_column($page['channels'], 'name'));
        $rows = array_column($page['channels'], null, 'name');
        self::assertSame(['key', 'name', 'description', 'membersCount', 'membersCountCapped', 'joined', 'canJoin', 'uuid', 'conversationUuid', 'visibility', 'archived'], array_keys($rows['Alpha']));
        self::assertSame(['joined' => false, 'canJoin' => true, 'membersCount' => 1], ['joined' => $rows['Alpha']['joined'], 'canJoin' => $rows['Alpha']['canJoin'], 'membersCount' => $rows['Alpha']['membersCount']]);
        self::assertSame([true, false, 'private'], [$rows['Board']['joined'], $rows['Board']['canJoin'], $rows['Board']['visibility']]);
        self::assertSame([true, false, true], [$rows['Old']['joined'], $rows['Old']['canJoin'], $rows['Old']['archived']]);
        self::assertSame($board->getKey(), $rows['Board']['key']);
        self::assertSame('Last one', $rows['Zeta']['description']);

        // Q-A-10: a moderator who is not a member never finds private channels here.
        self::assertSame(['Alpha', 'Zeta'], array_column($facade->explore($mod)['channels'], 'name'));
        // Ana is a member of everything she created, archived ones included.
        self::assertSame(['Alpha', 'Board', 'Gone', 'Old', 'Secret', 'Zeta'], array_column($facade->explore($ana)['channels'], 'name'));
        // Out of the scope: nothing; out of the client context: nothing.
        self::assertSame([], $facade->explore($this->user('Stranger Sam'))['channels']);
        self::assertSame([], $facade->explore($luis, null, null, 50, 'personal')['channels']);
        self::assertSame(['Alpha', 'Board', 'Old', 'Zeta'], array_column($facade->explore($luis, null, null, 50, 'org:acme')['channels'], 'name'));
    }

    public function testTheSearchFoldsLookAlikesOnTheNameAndTheDescription(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        // A Cyrillic "е" in an otherwise Cyrillic-free name is refused at create (mixed script), so the look-alike
        // spelling lives in the description, and the name search folds case, accents and separators.
        $this->createChannel($ana, 'Design Team');
        $this->createChannel($ana, 'Café-Ops', ChatChannelVisibility::Public, [], [], 'Nightly dеsign review');
        $this->createChannel($ana, 'Support', ChatChannelVisibility::Public, [], [], str_repeat('ab ', 80) . 'zebra');
        $facade = $this->get(ChatChannelsInterface::class);

        // Audit ZMH-I3: the whole description is searched (its skeleton is not cut to the key length).
        self::assertSame(['Support'], array_column($facade->explore($bea, 'zebra')['channels'], 'name'));

        self::assertSame(['Café-Ops', 'Design Team'], array_column($facade->explore($bea, ' DESIGN ')['channels'], 'name'));
        self::assertSame(['Café-Ops'], array_column($facade->explore($bea, 'cafe ops')['channels'], 'name'));
        self::assertSame(['Café-Ops'], array_column($facade->explore($bea, 'review')['channels'], 'name'));
        self::assertSame([], $facade->explore($bea, 'nothing like it')['channels']);
        self::assertCount(3, $facade->explore($bea, '   ')['channels']);
        // A query of separators only folds to nothing: every channel matches.
        self::assertCount(3, $facade->explore($bea, '--')['channels']);
    }

    public function testCursorPagingMergesMemberChannelsInNameOrder(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        foreach (['Bravo', 'Delta', 'Foxtrot', 'Hotel'] as $name) {
            $this->createChannel($ana, $name);
        }
        foreach (['Alpha', 'Charlie', 'Echo', 'Golf'] as $name) {
            $this->createChannel($ana, $name, ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member]);
        }
        // Small batches: the member rows are merged at every batch boundary.
        $explorer = new ChatChannelExplorer($this->get(ChatOwnedChannels::class), $this->get(ChatChannelVoter::class), $this->get(ChatChannelRepository::class), null, 2, 500);

        $names  = [];
        $cursor = null;
        $pages  = 0;
        do {
            $page   = $explorer->explore($luis, null, $cursor, 3);
            $names  = [...$names, ...array_column($page['channels'], 'name')];
            $cursor = $page['nextCursor'];
            ++$pages;
        } while ($cursor !== null && $pages < 10);
        self::assertSame(['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf', 'Hotel'], $names);
        self::assertSame(3, $pages);

        // The limit is clamped to 1–50.
        self::assertCount(1, $explorer->explore($luis, null, null, 0)['channels']);
        self::assertCount(8, $explorer->explore($luis, null, null, 500)['channels']);
        // A last page that fills the limit exactly has no cursor.
        self::assertNull($explorer->explore($luis, null, null, 8)['nextCursor']);
    }

    public function testThePageStopsAtTheScanCapWithACursor(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo'] as $name) {
            $this->createChannel($ana, $name);
        }
        $explorer = new ChatChannelExplorer($this->get(ChatOwnedChannels::class), $this->get(ChatChannelVoter::class), $this->get(ChatChannelRepository::class), null, 2, 4);

        $first = $explorer->explore($bea, 'echo', null);
        self::assertSame([], $first['channels'], 'four rows read, none matched');
        self::assertNotNull($first['nextCursor']);
        $second = $explorer->explore($bea, 'echo', $first['nextCursor']);
        self::assertSame(['Echo'], array_column($second['channels'], 'name'));
        self::assertNull($second['nextCursor']);
    }

    public function testInvalidCursorsAndChannelsOff(): void
    {
        $bea    = $this->user('Bea');
        $facade = $this->get(ChatChannelsInterface::class);
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        foreach (['not a cursor!', str_repeat('a', 3000), $encode('v1.2026-01-01T00:00:00.1'), $encode("x1\no\n0\nname"), $encode("x1\no\n5\n"), $encode("x1\nz\n1\nname"), $encode("x1\no\n01\nname"), $encode("x1\no\n1")] as $cursor) {
            self::assertRefused('invalid_cursor', 400, static fn (): mixed => $facade->explore($bea, null, $cursor));
        }
        // A host cursor without a discovery source answers an empty last page.
        self::assertSame(['channels' => [], 'nextCursor' => null], $facade->explore($bea, null, $encode("x1\nh\n0\n")));
    }

    public function testJoinAddsAMemberOnceAndRefusesEverythingElseWith404(): void
    {
        $ana      = $this->user('Ana');
        $bea      = $this->user('Bea');
        $facade   = $this->get(ChatChannelsInterface::class);
        $ops      = $this->createChannel($ana, 'Ops');
        $private  = $this->createChannel($ana, 'Board', ChatChannelVisibility::Private);
        $archived = $this->createChannel($ana, 'Old');
        $this->manager()->archive($ana, $archived, true, ChatChannelOrigin::Web);
        $heard = $this->record(ChatChannelChangedEvent::class);

        $joined = $facade->join($bea, $ops->getUuid(), ChatChannelOrigin::Mcp, 'join-1');
        self::assertFalse($joined['replayed']);
        self::assertSame('member', $joined['channel']['myRole']);
        self::assertSame(2, $joined['channel']['membersCount']);
        self::assertSame([ChatChannelChange::Joined], array_map(static fn (ChatChannelChangedEvent $event): ChatChannelChange => $event->change, $heard->events));
        self::assertSame(ChatChannelOrigin::Mcp, $heard->events[0]->origin);
        $lines = $this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $ops->getConversation()], ['id' => 'ASC']);
        self::assertStringContainsString('joined', (string) $lines[count($lines) - 1]->getBody());

        // The same key, or no key while already a member: the same answer, nothing written.
        self::assertTrue($facade->join($bea, $ops->getUuid(), ChatChannelOrigin::Mcp, 'join-1')['replayed']);
        self::assertTrue($facade->join($bea, $ops->getKey())['replayed']);
        self::assertCount(1, $heard->events);
        $rows = array_column($facade->explore($bea)['channels'], null, 'name');
        self::assertTrue($rows['Ops']['joined']);
        self::assertFalse($rows['Ops']['canJoin']);

        // Private (not a member), archived, unknown, look-alike key, out of scope, unreachable, channels off: 404.
        $stranger = $this->user('Stranger Sam');
        $disabled = $this->user('Disabled Dan');
        foreach ([[$bea, $private->getUuid()], [$bea, $archived->getUuid()], [$bea, '0190a1b2-0000-7000-8000-000000000000'], [$bea, $ops->getKey() . ' '], [$bea, 'CHATKIT:' . $ops->getUuid()], [$bea, ''], [$stranger, $ops->getUuid()], [$disabled, $ops->getUuid()]] as [$user, $channel]) {
            self::assertRefused('not_found', 404, static fn (): mixed => $facade->join($user, $channel));
        }
        self::assertCount(1, $heard->events);
    }

    public function testAReplayAfterLeavingAnswersTheStateNow(): void
    {
        $ana    = $this->user('Ana');
        $bea    = $this->user('Bea');
        $ops    = $this->createChannel($ana, 'Ops');
        $facade = $this->get(ChatChannelsInterface::class);

        self::assertFalse($facade->join($bea, $ops->getUuid(), ChatChannelOrigin::Mcp, 'join-1')['replayed']);
        $facade->leave($bea, $ops->getUuid());
        // Audit ZMH-I4: the same key no longer reports a success without the membership.
        self::assertRefused('not_member', 409, static fn (): mixed => $facade->join($bea, $ops->getUuid(), ChatChannelOrigin::Mcp, 'join-1'));
        self::assertFalse($facade->explore($bea)['channels'][0]['joined']);
        // Made private meanwhile: the replay is a 404 like any channel out of sight.
        $board = $this->createChannel($ana, 'Board');
        $facade->join($bea, $board->getUuid(), ChatChannelOrigin::Mcp, 'join-b');
        $facade->leave($bea, $board->getUuid());
        $this->manager()->update($ana, $board, null, null, ChatChannelVisibility::Private, null, ChatChannelOrigin::Web);
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->join($bea, $board->getUuid(), ChatChannelOrigin::Mcp, 'join-b'));
        // A new key joins again.
        self::assertFalse($facade->join($bea, $ops->getUuid(), ChatChannelOrigin::Mcp, 'join-2')['replayed']);
        self::assertTrue($facade->join($bea, $ops->getUuid(), ChatChannelOrigin::Mcp, 'join-2')['replayed']);
    }

    public function testTheMemberCountOfALargeGroupChannelIsCapped(): void
    {
        $ana   = $this->user('Ana');
        $names = [];
        for ($i = 0; $i < ChatOwnedChannels::MEMBERS_COUNT_CAP + 5; ++$i) {
            $names[] = sprintf('Member %04d', $i);
            $this->em->persist(new TestUser($names[$i], sprintf('member%04d@example.test', $i)));
        }
        $this->em->flush();
        $this->groupSource()->members["user_group\neveryone"] = $names;
        $all                                                  = $this->createChannel($ana, 'All hands', ChatChannelVisibility::Public, [], [new ChatGroupRef('user_group', 'everyone')]);
        $small                                                = $this->createChannel($ana, 'Small');
        $owned                                                = $this->get(ChatOwnedChannels::class);

        // Audit ZMH-L1: at most MEMBERS_COUNT_CAP candidates are examined; the count is then a lower bound.
        $rows = array_column($this->get(ChatChannelsInterface::class)->explore($ana)['channels'], null, 'name');
        self::assertSame([ChatOwnedChannels::MEMBERS_COUNT_CAP, true], [$rows['All hands']['membersCount'], $rows['All hands']['membersCountCapped']]);
        self::assertSame([1, false], [$rows['Small']['membersCount'], $rows['Small']['membersCountCapped']]);
        self::assertSame(['count' => 2, 'capped' => true], $owned->memberCount($all, 2));
        self::assertSame(['count' => 1, 'capped' => false], $owned->memberCount($small, 1));

        // Unreachable people and duplicates (a person rule and a group) are not counted.
        $this->user('Disabled Dan');
        $this->groupSource()->members["user_group\ngated"] = ['Ana', 'Disabled Dan', 'Member 0000'];
        $gated                                             = $this->createChannel($ana, 'Gated', ChatChannelVisibility::Public, [], [new ChatGroupRef('user_group', 'gated')]);
        self::assertSame(['count' => 2, 'capped' => false], $owned->memberCount($gated));
    }

    public function testJoinAsAGroupMemberIsANoOpAndAMismatchedKeyIsRefused(): void
    {
        $ana                                                = $this->user('Ana');
        $luis                                               = $this->user('Luis');
        $bea                                                = $this->user('Bea');
        $this->groupSource()->members["user_group\ndesign"] = ['Luis'];
        $ops                                                = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [], [new ChatGroupRef('user_group', 'design')]);
        $other                                              = $this->createChannel($ana, 'Other');
        $facade                                             = $this->get(ChatChannelsInterface::class);

        $answer = $facade->join($luis, $ops->getUuid(), ChatChannelOrigin::Web, 'k');
        self::assertTrue($answer['replayed']);
        self::assertSame('member', $answer['channel']['myRole']);

        $facade->join($bea, $ops->getUuid(), ChatChannelOrigin::Web, 'k');
        // The key is scoped to the channel: the same key on another channel is another request.
        self::assertFalse($facade->join($bea, $other->getUuid(), ChatChannelOrigin::Web, 'k')['replayed']);
    }

    public function testTheHostsChannelsFollowChatKitsOwn(): void
    {
        $ana                         = $this->user('Ana');
        $bea                         = $this->user('Bea');
        $this->policy()->extraScopes = ['Bea' => ['org:beta']];
        $this->createChannel($ana, 'Ops');
        $discovery = new class implements ChatChannelDiscoveryInterface {
            /** @var list<array{string, string|null, string|null}> */
            public array $calls = [];

            public function discoverable(ChatUserInterface $user, string $scopeKey, ?string $query, ?string $cursor, int $limit): array
            {
                $this->calls[] = [$scopeKey, $query, $cursor];
                if ($scopeKey === 'org:beta') {
                    return ['channels' => [new ChatDiscoveredChannel('project:beta', 'Beta project', null, 5000, true)], 'nextCursor' => null];
                }

                return $cursor === null
                    ? ['channels' => [new ChatDiscoveredChannel('project:atlas', 'Atlas', 'The atlas project', -1), new ChatDiscoveredChannel('chatkit:forged', 'Forged'), new ChatDiscoveredChannel('bad ', 'Bad')], 'nextCursor' => 'p2']
                    : ['channels' => [new ChatDiscoveredChannel('project:zulu', 'Zulu')], 'nextCursor' => ''];
            }
        };
        $explorer = new ChatChannelExplorer($this->get(ChatOwnedChannels::class), $this->get(ChatChannelVoter::class), $this->get(ChatChannelRepository::class), $discovery);

        $first = $explorer->explore($bea);
        self::assertSame(['Ops'], array_column($first['channels'], 'name'));
        $second = $explorer->explore($bea, null, $first['nextCursor']);
        self::assertSame([['key' => 'project:atlas', 'name' => 'Atlas', 'description' => 'The atlas project', 'membersCount' => 0, 'membersCountCapped' => false, 'joined' => false, 'canJoin' => false, 'uuid' => null, 'conversationUuid' => null, 'visibility' => null, 'archived' => false]], $second['channels']);
        $third = $explorer->explore($bea, null, $second['nextCursor']);
        self::assertSame(['Zulu'], array_column($third['channels'], 'name'));
        $fourth = $explorer->explore($bea, null, $third['nextCursor']);
        self::assertSame([['Beta project', true, 1000, true]], array_map(static fn (array $row): array => [$row['name'], $row['joined'], $row['membersCount'], $row['membersCountCapped']], $fourth['channels']));
        self::assertNull($fourth['nextCursor']);
        self::assertSame([['org:acme', null, null], ['org:acme', null, 'p2'], ['org:beta', null, null]], $discovery->calls);

        // No owned match: the host phase starts in the same request.
        $discovery->calls = [];
        self::assertSame(['Atlas'], array_column($explorer->explore($bea, 'atlas')['channels'], 'name'));
        self::assertSame([['org:acme', 'atlas', null]], $discovery->calls);
        // A full first page of owned channels keeps a cursor towards the host phase.
        self::assertNotNull($explorer->explore($bea, null, null, 1)['nextCursor']);
        // Nobody in scope: no host phase.
        self::assertSame(['channels' => [], 'nextCursor' => null], $explorer->explore($this->user('Gone Gus')));
    }

    /**
     * @param callable(): mixed $action
     */
    private static function assertRefused(string $error, int $status, callable $action): void
    {
        try {
            $action();
            self::fail(sprintf('Expected %s.', $error));
        } catch (ChatChannelActionException $refused) {
            self::assertSame([$error, $status], [$refused->error, $refused->status]);
        }
    }
}
