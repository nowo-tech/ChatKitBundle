<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatRefusalReason;
use Nowo\ChatKitBundle\Hold\ChatHeldMessages;
use Nowo\ChatKitBundle\Hold\ChatHeldShelf;
use Nowo\ChatKitBundle\Hold\ChatPurgeHolds;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatImportedDirectDiscardResult;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_fill;
use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function method_exists;
use function preg_replace;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function substr_count;

/**
 * 2.51 (spec 028, D25): an application whose hold service is missing. While anything a hold kept is stored, a missing
 * service counts as one that fails: nothing is deleted, until the host says that its holds ended.
 */
final class ChatHoldWithoutServiceTest extends HoldTestCase
{
    protected function purgeHolds(): bool
    {
        return false;
    }

    /**
     * Only for its recording logger.
     */
    protected function channelSettingsLinks(): bool
    {
        return true;
    }

    /**
     * Each kind of trace, alone, stops the run before the trash, the expired messages and their files.
     */
    #[DataProvider('traces')]
    public function testATraceStopsTheRunAndTheOptionEndsTheHold(string $trace): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $kept         = $this->leave($trace, $ana, $luis);
        $file         = $this->attach($ana, $chat, 'expired bytes');
        $expired      = $this->sent($this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'expired', [$file])->uuid);
        $recent       = $this->say($ana, $chat, 'recent');
        $this->expire($expired);
        $channel = $this->trashed($ana, 'Ops');
        $before  = $this->stored();

        [$code, $printed] = $this->purgeRun();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('Nothing was deleted', $printed);
        self::assertStringContainsString('--without-holds', $printed);
        self::assertStringContainsString('If you never had a hold, read UPGRADING first.', $printed);
        self::assertMatchesRegularExpression('/^error Chat purge aborted: no hold service is configured/m', $this->log());
        self::assertSame($before, $this->stored());
        self::assertSame('clean', $this->fileState($file));
        self::assertNotNull($this->em->find(ChatChannel::class, $channel->getId()));

        [$code, $printed] = $this->purgeRun(['--without-holds' => true]);

        self::assertSame(Command::SUCCESS, $code, $printed);
        self::assertStringNotContainsString('again', $printed);
        self::assertFalse($this->get(ChatPurgeHolds::class)->traces());
        self::assertSame([null, 'deleted', null], [$this->message($expired->getUuid()), $this->fileState($file), $this->em->find(ChatChannel::class, $channel->getId())]);
        self::assertNotNull($this->message($recent->getUuid()));
        self::assertSame($trace === 'a hidden conversation', !$this->message($kept->getUuid()) instanceof ChatMessage, 'a kept text or file goes, its recent message stays');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM nowo_chat_attachment WHERE state <> 'deleted'"));
        self::assertSame(Command::SUCCESS, $this->purgeRun()[0], 'and the next run needs no option');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function traces(): iterable
    {
        foreach (['a hidden conversation', 'a kept text', 'a held file'] as $trace) {
            yield $trace => [$trace];
        }
    }

    /**
     * Without a trace nothing changes: the statements of a host that never had a hold, and three existence reads by
     * an index, then one of the conversations' keys.
     */
    public function testWithoutATraceTheRunIsTheOneWithoutTheFeature(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $expired      = $this->say($ana, $chat, 'expired');
        $recent       = $this->say($ana, $chat, 'recent');
        $this->expire($expired);
        $channel = $this->trashed($ana, 'Ops');
        $counter = $this->get(QueryCounter::class);
        $counter->clear();

        [$code, $printed] = $this->purgeRun();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('Deleted 1 chat message(s)', $printed);
        self::assertStringContainsString('Deleted 1 channel(s) from the trash. Kept: 0.', $printed);
        self::assertSame([null, null], [$this->message($expired->getUuid()), $this->em->find(ChatChannel::class, $channel->getId())]);
        self::assertNotNull($this->message($recent->getUuid()));
        self::assertCount(4, $this->existenceReads($counter->queries()), 'for the whole run');
        self::assertStringNotContainsString('error', $this->log());
        $first = array_values(array_filter($counter->queries(), static fn (string $sql): bool => str_contains($sql, 'nowo_chat_')))[0];
        self::assertStringContainsString('channel_key >=', $first, 'asked before anything else');
    }

    /**
     * Each of the first three reads goes by an index, or stops at the first row of an empty table. The last one, only when
     * they found nothing, reads the keys of the conversations once.
     */
    public function testTheExistenceReadsUseAnIndex(): void
    {
        $connection = $this->em->getConnection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // The servers choose by the size of the table: an EXPLAIN over a few rows says nothing.
            $this->expectNotToPerformAssertions();

            return;
        }
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        self::assertFalse($this->get(ChatPurgeHolds::class)->traces());
        $plans = array_map(static fn (string $sql): string => implode(' ', array_map(static fn (array $row): string => (string) $row['detail'], $connection->fetchAllAssociative('EXPLAIN QUERY PLAN ' . $sql, array_fill(0, substr_count($sql, '?'), 'x')))), $this->existenceReads($counter->queries()));
        self::assertCount(4, $plans);
        self::assertMatchesRegularExpression('/^SEARCH c USING COVERING INDEX uniq_nowo_chat_conversation_channel \(channel_key>\? AND channel_key<\?\)$/', $plans[0]);
        self::assertStringNotContainsString('TEMP B-TREE', $plans[1]);
        self::assertStringContainsString('SEARCH a USING INDEX idx_nowo_chat_attachment_pending (state=?)', $plans[2]);
        self::assertSame('SCAN c USING COVERING INDEX uniq_nowo_chat_conversation_channel', $plans[3]);
    }

    /**
     * A column whose sort order puts this uuid after the end of the range: the key is found all the same, by its bytes.
     */
    public function testNoSortOrderHidesAHiddenConversation(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $hidden       = $this->leave('a hidden conversation', $ana, $luis);
        $connection   = $this->em->getConnection();
        $platform     = $connection->getDatabasePlatform();
        $key          = ChatChannelKey::SHELF . 'aa90a7c2-5b1e-7c3d-9f00-1a2b3c4d5e6f';
        self::assertSame(1, $connection->executeStatement('UPDATE nowo_chat_conversation SET channel_key = ? WHERE channel_key LIKE ?', [$key, ChatHeldShelf::LIKE]));
        // Danish and Norwegian sort "aa" after "z".
        if ($platform instanceof SQLitePlatform) {
            $native = $connection->getNativeConnection();
            self::assertIsObject($native);
            $create = [$native, method_exists($native, 'createCollation') ? 'createCollation' : 'sqliteCreateCollation'];
            self::assertIsCallable($create);
            $create('danish', static fn (string $a, string $b): int => strcmp(str_replace('aa', '~', $a), str_replace('aa', '~', $b)));
            $connection->executeStatement('ALTER TABLE nowo_chat_conversation RENAME COLUMN channel_key TO plain_key');
            $connection->executeStatement('ALTER TABLE nowo_chat_conversation ADD COLUMN channel_key VARCHAR(120) DEFAULT NULL COLLATE danish');
            $connection->executeStatement('UPDATE nowo_chat_conversation SET channel_key = plain_key');
        } elseif ($platform instanceof AbstractMySQLPlatform) {
            $connection->executeStatement('ALTER TABLE nowo_chat_conversation MODIFY channel_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_danish_ci NULL');
        } else {
            $connection->executeStatement('ALTER TABLE nowo_chat_conversation ALTER COLUMN channel_key TYPE VARCHAR(120) COLLATE "da-x-icu"');
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_conversation WHERE channel_key >= ? AND channel_key < ?', [ChatChannelKey::SHELF, ChatChannelKey::SHELF . 'g']), 'the range alone misses it');

        self::assertSame(Command::FAILURE, $this->purgeRun()[0]);
        self::assertNotNull($this->message($hidden->getUuid()));

        self::assertSame(Command::SUCCESS, $this->purgeRun(['--without-holds' => true])[0]);
        self::assertNull($this->message($hidden->getUuid()));
        self::assertSame(Command::SUCCESS, $this->purgeRun()[0]);
    }

    /**
     * Whole deletions read their own conversation only: they never go through the conversations' keys.
     */
    public function testAWholeDeletionLooksAtItsOwnConversationOnly(): void
    {
        $ana  = $this->user('Ana');
        $chat = $this->direct($ana, $this->user('Luis'));
        $this->say($ana, $chat, 'nothing kept');
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        self::assertTrue($this->get(ChatMessagingInterface::class)->deleteConversation($chat->getUuid()));
        self::assertSame([], array_values(array_filter($counter->queries(), static fn (string $sql): bool => str_contains($sql, 'channel_key >=') || str_contains($sql, 'channel_key LIKE'))));
    }

    /**
     * The purge keeps working before the new tables are there (UPGRADING says so).
     */
    public function testWithoutTheNewTableTheRetentionStillRuns(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $expired      = $this->say($ana, $this->direct($ana, $luis), 'expired');
        $this->expire($expired);
        $this->em->getConnection()->executeStatement('DROP TABLE nowo_chat_message_held');
        // Inside a transaction of the application too.
        self::assertFalse($this->em->wrapInTransaction(function (): bool {
            $traces = $this->get(ChatPurgeHolds::class)->traces();
            $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message');

            return $traces;
        }));

        self::assertStringContainsString('Deleted 1 chat message(s)', $this->purgeRun()[1]);
        self::assertNull($this->message($expired->getUuid()));
    }

    /**
     * What is left when the run is out of batches still stops the next one, and the command says so.
     */
    public function testARunThatIsOutOfBatchesSaysThatSomethingIsLeft(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $this->leave('a hidden conversation', $ana, $luis);
        $row = $this->em->find(ChatMessage::class, $this->say($ana, $this->direct($ana, $this->user('Eve')), 'edited')->getId()) ?? self::fail('row');
        for ($i = 0; $i <= 500; ++$i) {
            $message = new ChatMessage($row->getConversation(), $row->getAuthor(), 'm' . $i, 'm');
            $this->em->persist($message);
            $this->em->persist(new ChatMessageHeld($message, ChatMessageHeld::PREVIOUS, 'before', null, $this->author($ana), new DateTimeImmutable()));
        }
        $this->em->flush();

        [$code, $printed] = $this->purgeRun(['--without-holds' => true, '--max-batches' => '1']);
        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('Run the command with --without-holds again', $printed);
        self::assertSame(Command::FAILURE, $this->purgeRun()[0]);
        self::assertStringNotContainsString('again', $this->purgeRun(['--without-holds' => true])[1]);
        self::assertSame(Command::SUCCESS, $this->purgeRun()[0]);
    }

    /**
     * What deletes a whole conversation answers as it does while the service fails, for a conversation with a trace only.
     */
    #[DataProvider('traces')]
    public function testAConversationWithATraceIsNotDeletedWhole(string $trace): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $messaging    = $this->get(ChatMessagingInterface::class);
        $kept         = $this->leave($trace, $ana, $luis);
        $chat         = $this->direct($ana, $luis);
        $free         = $this->direct($ana, $this->user('Eve'));
        $this->say($ana, $free, 'nothing kept here');

        self::assertFalse($messaging->deleteConversation($chat->getUuid()));
        self::assertNotNull($this->message($kept->getUuid()));
        self::assertMatchesRegularExpression('/^error ChatKit: no hold service is configured, but a hold kept something/m', $this->log());
        self::assertTrue($messaging->deleteConversation($free->getUuid()), 'the others go as always');

        // By its key: a channel the application gave.
        $connection = $this->em->getConnection();
        $connection->executeStatement('UPDATE nowo_chat_conversation SET kind = ?, channel_key = ?, direct_key = NULL WHERE id = ?', ['channel', 'project:acme', $chat->getId()]);
        $this->em->clear();
        self::assertFalse($messaging->purgeChannel('project:acme'));
        self::assertNotNull($this->message($kept->getUuid()));

        self::assertSame(Command::SUCCESS, $this->purgeRun(['--without-holds' => true])[0]);
        self::assertTrue($messaging->purgeChannel('project:acme'));
        self::assertNull($this->message($kept->getUuid()));
    }

    /**
     * The trash purge called by the application itself, and the discard of an imported direct conversation.
     */
    #[DataProvider('traces')]
    public function testAChannelWithATraceIsNeitherPurgedNorDiscarded(string $trace): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $trash        = $this->get(ChatChannelTrash::class);
        $discards     = $this->get(ChatImportedDirectChannelsInterface::class);
        $rows         = [];
        foreach (['trash', 'discard'] as $name) {
            $channel = $this->createChannel($ana, $name, ChatChannelVisibility::Private);
            $this->leave($trace, $ana, $luis, $channel->getConversation());
            $rows[$name] = $channel;
        }
        $this->trash($ana, $rows['trash']);
        $free = $this->trashed($ana, 'free');
        ($this->em->find(ChatChannel::class, $rows['discard']->getId()) ?? self::fail('row'))->markImportedDirect(new DateTimeImmutable());
        $this->em->flush();

        self::assertSame(1, $trash->purge(1)['kept'] ?? null);
        self::assertNotNull($row = $this->em->find(ChatChannel::class, $rows['trash']->getId()));
        self::assertFalse($row->isPurging());
        self::assertNull($this->em->find(ChatChannel::class, $free->getId()), 'a kept channel does not hide the next one');
        $refused = $discards->discard($rows['discard']->getUuid());
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, 0, ChatRefusalReason::Held], [$refused->state, $refused->messages, $refused->reason]);

        self::assertSame(Command::SUCCESS, $this->purgeRun(['--without-holds' => true])[0]);
        $this->em->clear();
        self::assertNull($this->em->find(ChatChannel::class, $rows['trash']->getId()));
        self::assertTrue($discards->discard($rows['discard']->getUuid())->isDone());
    }

    /**
     * A restore of the history drops a duplicate row with something kept: its text stays with the row that stays, as
     * when the service fails. One with nothing kept goes as without the feature.
     */
    public function testARestoreKeepsTheTextOfARowWithATrace(): void
    {
        [$ana, $luis]                     = [$this->user('Ana'), $this->user('Luis')];
        $chat                             = $this->direct($ana, $luis);
        [$traced, $stays, $plain, $other] = array_map(fn (string $text): int => (int) $this->say($ana, $chat, $text)->getId(), ['dropped, with a trace', 'stays', 'dropped', 'other']);
        $this->em->persist(new ChatMessageHeld($this->em->find(ChatMessage::class, $traced) ?? self::fail('row'), ChatMessageHeld::PREVIOUS, 'before an edit', null, $this->author($ana), new DateTimeImmutable()));
        $this->em->flush();

        $this->em->wrapInTransaction(fn () => $this->get(ChatHeldMessages::class)->beforeDrop([$traced => $stays, $plain => $other], (int) $chat->getId(), new DateTimeImmutable()));

        self::assertSame([[$stays, 'before an edit'], [$stays, 'dropped, with a trace']], array_map(static fn (array $row): array => [(int) $row['message_id'], $row['body']], $this->em->getConnection()->fetchAllAssociative('SELECT message_id, body FROM nowo_chat_message_held ORDER BY id')));
    }

    /**
     * An erasure is the host's decision and never asked a hold service: with or without one, it takes what was kept.
     */
    public function testAnErasureTakesWhatWasKeptAsWithAService(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $this->leave('a kept text', $ana, $luis);
        $this->get(ChatPersonalData::class)->erase($ana);
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
    }

    /**
     * What a hold left behind: `$what` and nothing else.
     */
    private function leave(string $what, TestUser $ana, TestUser $luis, ?ChatConversation $place = null): ChatMessage
    {
        $place ??= $this->direct($ana, $luis);
        $now = new DateTimeImmutable();
        if ($what === 'a held file') {
            $message = $this->sent($this->get(ChatAttachments::class)->send($ana, $place->getUuid(), 'with a file', [$this->attach($ana, $place, 'kept bytes' . $place->getUuid())])->uuid);
            $this->em->getConnection()->executeStatement('UPDATE nowo_chat_attachment SET state = ? WHERE message_id = ?', ['held', $message->getId()]);

            return $message;
        }
        $message = $this->say($ana, $place, 'evidence');
        if ($what === 'a kept text') {
            $row = $this->em->find(ChatMessage::class, $message->getId()) ?? self::fail('row');
            $this->em->persist(new ChatMessageHeld($row, ChatMessageHeld::PREVIOUS, 'before an edit', null, $this->author($ana), $now));
            $this->em->flush();
            $this->em->clear();

            return $message;
        }
        // Hidden while the retention was shorter: its date is inside the window of today.
        $this->em->wrapInTransaction(fn (): bool => $this->get(ChatHeldShelf::class)->messages([(int) $message->getId() => (int) $place->getId()], $now));
        $this->em->clear();
        self::assertTrue($this->isHidden($message->getUuid()));

        return $message;
    }

    private function trashed(TestUser $ana, string $name): ChatChannel
    {
        $channel = $this->createChannel($ana, $name);
        $this->trash($ana, $channel);

        return $channel;
    }

    private function trash(TestUser $ana, ChatChannel $channel): void
    {
        $row = $this->em->find(ChatChannel::class, $channel->getId()) ?? self::fail('row');
        $this->get(ChatChannelTrash::class)->delete($ana, $row, $row->getName(), ChatChannelOrigin::Web);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE id = ?', ['2024-01-01 00:00:00', $channel->getId()]);
        $this->em->clear();
    }

    /**
     * One run of nowo:chat:purge, whatever its exit code.
     *
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function purgeRun(array $options = []): array
    {
        $tester = new CommandTester($this->get(ChatPurgeCommand::class));
        $code   = $tester->execute($options);
        $this->em->clear();

        return [$code, (string) preg_replace('/\s+/', ' ', $tester->getDisplay())];
    }

    /**
     * The rows of every chat table.
     *
     * @return array<string, int>
     */
    private function stored(): array
    {
        $rows = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if (str_starts_with($metadata->getTableName(), 'nowo_chat_')) {
                $rows[$metadata->getTableName()] = $this->rowsOf($metadata->getTableName());
            }
        }

        return $rows;
    }

    /**
     * The statements that look for something a hold kept.
     *
     * @param list<string> $queries
     *
     * @return list<string>
     */
    private function existenceReads(array $queries): array
    {
        return array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'channel_key >=') || str_ends_with($sql, 'c WHERE c.channel_key LIKE ?') || str_contains($sql, 'nowo_chat_message_held h ORDER BY') || str_contains($sql, 'a.state = ? AND a.message_id IS NOT NULL')));
    }
}
