<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelExplorer;
use Nowo\ChatKitBundle\Channel\ChatChannelImporter;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Command\ChatChannelsImportCommand;
use Nowo\ChatKitBundle\Contract\ChatAccessPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelsInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Model\ChatChannelDecision;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatChannelImport;
use Nowo\ChatKitBundle\Model\ChatRequestContext;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Security\ChatChannelVoter;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelImportSource;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_column;
use function array_keys;
use function array_map;
use function sprintf;

/**
 * 2.22 (spec 010, explorable scopes and visibility by scope): ChatChannelExplorePolicyInterface narrows where a person
 * finds, opens and joins public channels without touching their membership; ChatChannelVisibilityPolicyInterface
 * decides where a channel may be public (create, update, import).
 */
final class ChatChannelExploreScopesTest extends ChannelTestCase
{
    protected function chatKitConfig(): array
    {
        $config                                                     = self::channelsConfig();
        $config['profiles']['default']['channels']['import_source'] = TestChannelImportSource::class;

        return $config;
    }

    public function testExploreAndJoinOnlyInExplorableScopesWhileMembershipStays(): void
    {
        $ana                         = $this->user('Ana');
        $bea                         = $this->user('Bea');
        $acme                        = $this->createChannel($ana, 'Acme');
        $this->policy()->extraScopes = ['Ana' => ['org:beta'], 'Bea' => ['org:beta']];
        $beta                        = $this->betaChannel($ana, 'Beta');
        $mine                        = $this->betaChannel($ana, 'Beta mine', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $secret                      = $this->betaChannel($ana, 'Beta secret', ChatChannelVisibility::Private, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        // Unknown scopes and non-strings in the host's answer are ignored.
        $this->policy()->explorable = ['Bea' => [TestChannelPolicy::SCOPE, 'org:zzz', 42]];
        $facade                     = $this->get(ChatChannelsInterface::class);
        $owned                      = $this->get(ChatOwnedChannels::class);
        $voter                      = $this->get(ChatChannelVoter::class);

        self::assertSame([TestChannelPolicy::SCOPE], $owned->explorableScopesOf($bea));
        self::assertSame([TestChannelPolicy::SCOPE, 'org:beta'], $owned->scopesOf($bea));
        self::assertSame([], $owned->explorableScopesOf($this->user('Gone Gil')));
        $rows = array_column($facade->explore($bea)['channels'], null, 'name');
        self::assertSame(['Acme', 'Beta mine', 'Beta secret'], array_keys($rows), 'own channels are listed whatever their scope');
        self::assertTrue($rows['Acme']['canJoin']);
        self::assertSame([true, false], [$rows['Beta mine']['joined'], $rows['Beta mine']['canJoin']]);

        // Join and look-up of a public channel outside the explorable scopes: the same 404 as out of scope.
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->join($bea, $beta->getUuid()));
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->join($bea, $beta->getKey()));
        self::assertFalse($voter->decide(ChatChannelVoter::SEE, $beta, $bea));
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->get($bea, $beta->getUuid()));
        // Membership, reading and counts keep using scopesOf().
        self::assertTrue($facade->canWrite($bea, $mine->getUuid()));
        self::assertTrue($facade->canWrite($bea, $secret->getUuid()));
        self::assertTrue($voter->decide(ChatChannelVoter::SEE, $mine, $bea));
        self::assertSame(2, $facade->get($bea, $mine->getUuid())['membersCount']);
        self::assertContains($mine->getUuid(), array_map(static fn (array $channel): string => (string) $channel['uuid'], $facade->channelsFor($bea)));

        // The scope's moderator still sees and manages it; Ana (every scope explorable) still finds it.
        self::assertTrue($voter->decide(ChatChannelVoter::SEE, $acme, $this->user('Mod Mia')));
        self::assertContains('Beta', array_column($facade->explore($ana)['channels'], 'name'));

        // Asked again on the next request (worker mode: nothing kept between requests).
        $this->policy()->explorable = ['Bea' => [TestChannelPolicy::SCOPE, 'org:beta']];
        $this->get(ChatChannelRequestMemo::class)->reset();
        self::assertFalse($facade->join($bea, $beta->getUuid())['replayed']);
        $this->policy()->explorable = ['Bea' => []];
        $this->get(ChatChannelRequestMemo::class)->reset();
        self::assertSame(['Beta', 'Beta mine', 'Beta secret'], array_column($facade->explore($bea)['channels'], 'name'), 'nothing public to find; joined channels stay');
    }

    public function testWithoutTheOptionalPortsEveryScopeIsExplorableAndPublicIsAllowed(): void
    {
        $ana   = $this->user('Ana');
        $plain = new class implements ChatChannelPolicyInterface {
            public function scopesOf(ChatUserInterface $user): array
            {
                return [TestChannelPolicy::SCOPE];
            }

            public function defaultScope(ChatUserInterface $user, ?ChatRequestContext $page, ?string $clientContext): ?string
            {
                return null;
            }

            public function contextOf(string $scopeKey): ?string
            {
                return null;
            }

            public function canCreate(ChatUserInterface $user, string $scopeKey): ChatChannelDecision
            {
                return ChatChannelDecision::allow();
            }

            public function isModerator(ChatUserInterface $user, string $scopeKey): bool
            {
                return false;
            }

            public function peopleFor(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit): array
            {
                return [];
            }
        };
        $owned = new ChatOwnedChannels($this->get(ChatChannelRepository::class), $this->get(ChatChannelRuleRepository::class), $this->get(ChatChannelRequestMemo::class), $this->get(ChatAccessPolicyInterface::class), true, 'chatkit:', $plain);

        self::assertSame([TestChannelPolicy::SCOPE], $owned->explorableScopesOf($ana));
        self::assertTrue($owned->isExplorable($ana, TestChannelPolicy::SCOPE));
        self::assertTrue($owned->allowsPublic($ana, TestChannelPolicy::SCOPE));
        self::assertTrue($owned->allowsPublic(null, TestChannelPolicy::SCOPE));
    }

    /**
     * 2.22.1 (audit ZMI-v-I1): canJoin is the voter's JOIN rule, which first asks whether ChatKit owns the key — a
     * channel stored under another key prefix (the prefix was changed) is listed to its members but never joinable.
     */
    public function testCanJoinNeedsAKeyChatKitOwns(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        $this->createChannel($ana, 'Ops');
        $owned    = new ChatOwnedChannels($this->get(ChatChannelRepository::class), $this->get(ChatChannelRuleRepository::class), $this->get(ChatChannelRequestMemo::class), $this->get(ChatAccessPolicyInterface::class), true, 'renamed:', $this->policy());
        $explorer = new ChatChannelExplorer($owned, $this->get(ChatChannelRepository::class));

        self::assertSame([['Ops', false, false]], array_map(static fn (array $row): array => [$row['name'], $row['joined'], $row['canJoin']], $explorer->explore($bea)['channels']));
        // The configured prefix: joinable.
        self::assertSame([true], array_column($this->get(ChatChannelsInterface::class)->explore($bea)['channels'], 'canJoin'));
    }

    public function testThePublicRuleOnCreateAndUpdate(): void
    {
        $ana                         = $this->user('Ana');
        $admin                       = $this->user('Admin Ada');
        $this->policy()->privateOnly = [TestChannelPolicy::SCOPE => true];
        $facade                      = $this->get(ChatChannelsInterface::class);
        $denied                      = $this->record(ChatChannelDeniedEvent::class);

        self::assertRefused('visibility_forbidden', 403, static fn (): mixed => $facade->create($ana, new ChatChannelDraft('Ops')));
        self::assertSame(['visibility_forbidden', TestChannelPolicy::SCOPE, null], [$denied->events[0]->error, $denied->events[0]->scopeKey, $denied->events[0]->channelUuid]);
        $private = $facade->create($ana, new ChatChannelDraft('Ops', null, ChatChannelVisibility::Private))['channel'];
        self::assertSame('private', $private['visibility']);
        self::assertFalse($private['permissions']['makePublic']);
        $public = $facade->create($admin, new ChatChannelDraft('Town hall'))['channel'];
        self::assertTrue($public['permissions']['makePublic']);

        // Making a private channel public is refused; renaming, describing and making private are not.
        self::assertRefused('visibility_forbidden', 403, static fn (): mixed => $facade->update($ana, (string) $private['uuid'], visibility: ChatChannelVisibility::Public));
        self::assertSame($private['uuid'], $denied->events[1]->channelUuid);
        self::assertSame('Ops room', $facade->update($ana, (string) $private['uuid'], 'Ops room')['name']);
        // An existing public channel keeps its visibility: an update that keeps it public asks nothing.
        $this->policy()->visibilityCalls = [];
        self::assertSame('Agenda', $facade->update($admin, (string) $public['uuid'], null, 'Agenda', ChatChannelVisibility::Public)['description']);
        self::assertSame([], $this->policy()->visibilityCalls);
        self::assertSame('private', $facade->update($admin, (string) $public['uuid'], visibility: ChatChannelVisibility::Private)['visibility']);
        self::assertSame('public', $facade->update($admin, (string) $public['uuid'], visibility: ChatChannelVisibility::Public)['visibility']);

        // The scopes payload says where a create may be public.
        $scopes = $this->get(ChatChannels::class)->scopes($ana)['scopes'];
        self::assertSame([['key' => TestChannelPolicy::SCOPE, 'default' => false, 'canCreate' => true, 'canCreatePublic' => false]], $scopes);
        self::assertTrue($this->get(ChatChannels::class)->scopes($admin)['scopes'][0]['canCreatePublic']);
        self::assertFalse($this->get(ChatChannels::class)->scopes($this->user('Viewer Vic'))['scopes'][0]['canCreatePublic']);
    }

    public function testTheImportMakesPublicChannelsPrivateWhereTheyAreNotAllowed(): void
    {
        $ana                                                 = $this->user('Ana');
        $this->policy()->extraScopes                         = ['Ana' => ['org:beta']];
        $this->policy()->privateOnly                         = [TestChannelPolicy::SCOPE => true];
        $at                                                  = new DateTimeImmutable('2026-01-02');
        $this->get(TestChannelImportSource::class)->channels = [
            new ChatChannelImport('chatkit:11111111-1111-4111-8111-111111111111', '11111111-1111-4111-8111-111111111111', TestChannelPolicy::SCOPE, 'Lobby', null, ChatChannelVisibility::Public, null, $ana, $ana, $at, []),
            new ChatChannelImport('chatkit:22222222-2222-4222-8222-222222222222', '22222222-2222-4222-8222-222222222222', TestChannelPolicy::SCOPE, 'Board', null, ChatChannelVisibility::Private, null, $ana, $ana, $at, []),
            new ChatChannelImport('chatkit:33333333-3333-4333-8333-333333333333', '33333333-3333-4333-8333-333333333333', 'org:beta', 'Beta', null, ChatChannelVisibility::Public, null, $ana, $ana, $at, []),
        ];
        $tester = new CommandTester($this->get(ChatChannelsImportCommand::class));

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('1 made private', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Import: 3 added, 0 renamed, 0 skipped, 0 refused.', $tester->getDisplay());
        self::assertStringContainsString('1 made private', $tester->getDisplay());
        $repository = $this->get(ChatChannelRepository::class);
        self::assertTrue($repository->findOneByKey('chatkit:11111111-1111-4111-8111-111111111111')?->isPrivate());
        self::assertTrue($repository->findOneByKey('chatkit:22222222-2222-4222-8222-222222222222')?->isPrivate());
        self::assertFalse($repository->findOneByKey('chatkit:33333333-3333-4333-8333-333333333333')?->isPrivate());
        self::assertContains([null, TestChannelPolicy::SCOPE], $this->policy()->visibilityCalls, 'asked with no actor');

        // A re-run skips what was imported (nothing made private twice).
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Import: 0 added, 0 renamed, 3 skipped, 0 refused.', $tester->getDisplay());
        self::assertStringContainsString('0 made private', $tester->getDisplay());
        self::assertSame([false, false, false], array_column($this->get(ChatChannelImporter::class)->page(null, 10, true), 'madePrivate'));
    }

    /**
     * Audit ZMI-I4: an archived public channel comes back private where the unarchiving person may not make it public.
     */
    public function testUnarchiveMakesAPublicChannelPrivateWhereNoLongerAllowed(): void
    {
        $ana    = $this->user('Ana');
        $admin  = $this->user('Admin Ada');
        $facade = $this->get(ChatChannelsInterface::class);
        $lobby  = $this->createChannel($ana, 'Lobby');
        $hall   = $this->createChannel($admin, 'Hall');
        $facade->archive($ana, $lobby->getUuid());
        $facade->archive($admin, $hall->getUuid());
        $this->policy()->privateOnly = [TestChannelPolicy::SCOPE => true];
        $heard                       = $this->record(ChatChannelChangedEvent::class);

        $back = $facade->archive($ana, $lobby->getUuid(), false);
        self::assertSame(['private', false], [$back['visibility'], $back['archived']]);
        self::assertSame([ChatChannelChange::Unarchived, ChatChannelChange::VisibilityChanged], array_map(static fn (ChatChannelChangedEvent $event): ChatChannelChange => $event->change, $heard->events));
        self::assertSame('public', $facade->archive($admin, $hall->getUuid(), false)['visibility'], 'allowed for this person: kept');
    }

    /**
     * Audit ZMI-L1: a failing optional port denies (nothing public to find, join or create; the import goes on).
     */
    public function testFailingPortsDeny(): void
    {
        $ana                     = $this->user('Ana');
        $bea                     = $this->user('Bea');
        $ops                     = $this->createChannel($ana, 'Ops');
        $mine                    = $this->createChannel($ana, 'Mine', ChatChannelVisibility::Private, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $this->policy()->failing = true;
        $facade                  = $this->get(ChatChannelsInterface::class);
        $denied                  = $this->record(ChatChannelDeniedEvent::class);

        self::assertSame(['Mine'], array_column($facade->explore($bea)['channels'], 'name'));
        self::assertRefused('not_found', 404, static fn (): mixed => $facade->join($bea, $ops->getUuid()));
        self::assertTrue($facade->canWrite($bea, $mine->getUuid()));
        self::assertFalse($this->get(ChatChannels::class)->scopes($ana)['scopes'][0]['canCreatePublic']);
        self::assertRefused('visibility_forbidden', 403, static fn (): mixed => $facade->create($ana, new ChatChannelDraft('Lobby')));
        self::assertSame(['visibility_forbidden'], array_map(static fn (ChatChannelDeniedEvent $event): string => $event->error, $denied->events));

        $this->get(TestChannelImportSource::class)->channels = [
            new ChatChannelImport('chatkit:44444444-4444-4444-8444-444444444444', '44444444-4444-4444-8444-444444444444', TestChannelPolicy::SCOPE, 'Imported', null, ChatChannelVisibility::Public, null, null, null, new DateTimeImmutable('2026-01-02'), []),
        ];
        $tester = new CommandTester($this->get(ChatChannelsImportCommand::class));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('1 made private', $tester->getDisplay());
    }

    /**
     * @param array<string, ChatChannelRole> $people
     */
    private function betaChannel(ChatUserInterface $actor, string $name, ChatChannelVisibility $visibility = ChatChannelVisibility::Public, array $people = []): ChatChannel
    {
        return $this->manager()->create($actor, new ChatChannelDraft($name, null, $visibility, 'org:beta', $people), ChatChannelOrigin::Web)[0];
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
