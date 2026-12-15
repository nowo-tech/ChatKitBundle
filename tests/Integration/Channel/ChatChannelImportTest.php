<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelImporter;
use Nowo\ChatKitBundle\Command\ChatChannelsImportCommand;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatChannelChange;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Model\ChatChannelImport;
use Nowo\ChatKitBundle\Model\ChatChannelImportRule;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelImportSource;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_column;
use function str_repeat;

/**
 * 2.19 (spec 010, amendment D): `nowo:chat:channels:import` moves host channels in, keeping keys and uuids, renaming
 * instead of refusing, idempotent.
 */
final class ChatChannelImportTest extends ChannelTestCase
{
    protected function chatKitConfig(): array
    {
        $config                                                     = self::channelsConfig();
        $config['profiles']['default']['channels']['import_source'] = TestChannelImportSource::class;

        return $config;
    }

    public function testTheCommandPlansImportsRenamesAndSkipsOnTheSecondRun(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $this->createChannel($ana, 'Design');
        $at                       = new DateTimeImmutable('2026-01-02 03:04:05');
        $this->source()->channels = [
            self::row('chatkit:11111111-1111-4111-8111-111111111111', '11111111-1111-4111-8111-111111111111', 'des1gn', $ana, $at, [ChatChannelImportRule::person($ana, ChatChannelRole::Admin), ChatChannelImportRule::person($luis), ChatChannelImportRule::person($luis), ChatChannelImportRule::group(new ChatGroupRef('user_group', 'design'))], "Line\u{202E}one"),
            self::row('chatkit:22222222-2222-4222-8222-222222222222', '22222222-2222-4222-8222-222222222222', 'Ops', null, $at, [], null, $at),
            self::row('chatkit:33333333-3333-4333-8333-333333333333', '33333333-3333-4333-8333-333333333333', "\u{202E}", $ana, $at),
            self::row('chatkit:44444444-4444-4444-8444-444444444444', '44444444-4444-4444-8444-444444444444', 'Ops', null, $at, [], '   '),
            self::row('project:acme', '55555555-5555-4555-8555-555555555555', 'Host', $ana, $at),
        ];
        // The conversation of a creator-less channel may exist already (messages written before the import): it is kept.
        $existing = ChatConversation::channel('chatkit:22222222-2222-4222-8222-222222222222', $at);
        $this->em->persist($existing);
        $this->em->flush();
        $heard = $this->record(ChatChannelChangedEvent::class);

        $tester = new CommandTester($this->get(ChatChannelsImportCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute(['--dry-run' => true, '--batch' => '2']));
        self::assertStringContainsString('Dry run: 1 added, 3 renamed, 0 skipped, 1 refused.', $tester->getDisplay());
        self::assertCount(1, $this->get(ChatChannelRepository::class)->findAll());

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Import: 1 added, 3 renamed, 0 skipped, 1 refused.', $tester->getDisplay());
        $first = $this->get(ChatChannelRepository::class)->findOneByKey('chatkit:11111111-1111-4111-8111-111111111111') ?? self::fail('not imported');
        self::assertSame('des1gn-2', $first->getName());
        self::assertSame('11111111-1111-4111-8111-111111111111', $first->getUuid());
        self::assertSame('Line one', $first->getDescription());
        self::assertCount(3, $this->get(ChatChannelRuleRepository::class)->rulesOf($first));
        $ops = $this->get(ChatChannelRepository::class)->findOneByKey('chatkit:22222222-2222-4222-8222-222222222222') ?? self::fail('not imported');
        self::assertTrue($ops->isArchived());
        self::assertSame($existing->getUuid(), $ops->getConversation()->getUuid());
        self::assertSame('Ops-2', $this->get(ChatChannelRepository::class)->findOneByKey('chatkit:44444444-4444-4444-8444-444444444444')?->getName());
        self::assertNull($this->get(ChatChannelRepository::class)->findOneByKey('chatkit:44444444-4444-4444-8444-444444444444')?->getDescription());
        self::assertSame('channel-33333333', $this->get(ChatChannelRepository::class)->findOneByKey('chatkit:33333333-3333-4333-8333-333333333333')?->getName());
        $imported = array_filter($heard->events, static fn (ChatChannelChangedEvent $event): bool => $event->change === ChatChannelChange::Imported);
        self::assertCount(4, $imported);
        foreach ($imported as $event) {
            self::assertSame(ChatChannelOrigin::Import, $event->origin);
        }

        self::assertSame(Command::FAILURE, $tester->execute(['--after-key' => 'chatkit:1']));
        self::assertStringContainsString('Import: 0 added, 0 renamed, 4 skipped, 1 refused.', $tester->getDisplay());
    }

    public function testThePageReportsEachRowAndADryRunKeepsTrackOfNamesItPlanned(): void
    {
        $ana                      = $this->user('Ana');
        $at                       = new DateTimeImmutable('2026-01-02');
        $this->source()->channels = [
            self::row('chatkit:66666666-6666-4666-8666-666666666666', '66666666-6666-4666-8666-666666666666', 'Same', $ana, $at),
            self::row('chatkit:77777777-7777-4777-8777-777777777777', '77777777-7777-4777-8777-777777777777', 'same', $ana, $at),
            self::row('chatkit:88888888-8888-4888-8888-888888888888', 'not-a-uuid', 'x1', $ana, $at),
            self::row('chatkit:99999999-9999-4999-8999-999999999999', '99999999-9999-4999-8999-999999999999', str_repeat('a', 70), $ana, $at),
        ];
        $importer = $this->get(ChatChannelImporter::class);
        self::assertTrue($importer->hasSource());
        $taken = [];
        $rows  = $importer->page(null, 10, true, $taken);

        self::assertSame([ChatChannelImporter::ADDED, ChatChannelImporter::RENAMED, ChatChannelImporter::REFUSED, ChatChannelImporter::RENAMED], array_column($rows, 'action'));
        self::assertSame('same-2', $rows[1]['name']);
        self::assertSame(str_repeat('a', 60), $rows[3]['name']);
        self::assertCount(3, $taken);
    }

    /**
     * @param list<ChatChannelImportRule> $rules
     */
    private static function row(string $key, string $uuid, string $name, ?TestUser $creator, DateTimeImmutable $at, array $rules = [], ?string $description = null, ?DateTimeImmutable $archivedAt = null): ChatChannelImport
    {
        return new ChatChannelImport($key, $uuid, 'org:acme', $name, $description, ChatChannelVisibility::Public, $archivedAt, $creator, $creator, $at, $rules);
    }

    private function source(): TestChannelImportSource
    {
        return $this->get(TestChannelImportSource::class);
    }
}
