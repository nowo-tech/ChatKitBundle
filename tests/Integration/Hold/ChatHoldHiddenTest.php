<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Event\ChatMentionsErasedEvent;
use Nowo\ChatKitBundle\Hold\ChatHeldShelf;
use Nowo\ChatKitBundle\Hold\ChatHoldAwarePurge;
use Nowo\ChatKitBundle\Hold\ChatPurgeHolds;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatConversationLinkRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatReadMarkRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_column;
use function array_map;
use function method_exists;
use function preg_replace;
use function str_contains;
use function strtolower;
use function strval;
use function substr;

use const PHP_INT_MAX;

/**
 * 2.51 (spec 028, D16): what the host is told of hidden messages, which conversations count as hidden, and what is left of
 * them when a channel is purged or the hold service is removed.
 */
final class ChatHoldHiddenTest extends HoldTestCase
{
    /**
     * An erasure rewrites a hidden text too, but names only the messages people see.
     */
    public function testAMentionErasureTellsNothingOfTheHiddenMessages(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $text         = 'hi @[Luis](' . $luis->getChatPublicId() . ')';
        $hidden       = $this->say($ana, $chat, $text);
        $broken       = $this->say($ana, $chat, $text);
        $seen         = $this->say($ana, $chat, $text);
        $this->expire($hidden, $broken);
        $this->hold()->conversations = [$chat->getUuid()];
        $this->purge();
        $connection = $this->em->getConnection();
        $sqlite     = $connection->getDatabasePlatform() instanceof SQLitePlatform;
        if ($sqlite) {
            // Text that cannot be scanned (the servers refuse to store it).
            $connection->executeStatement('UPDATE nowo_chat_message SET body = ? WHERE id = ?', [$text . "\xC3", $broken->getId()]);
        }
        $told                = $this->record(ChatMentionsErasedEvent::class);
        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];

        $erasure = $this->get(ChatPersonalData::class)->eraseMentions($luis);

        self::assertSame([[(int) $seen->getId()], []], [$erasure->messageIds, $erasure->skippedMessageIds]);
        self::assertSame([[[(int) $seen->getId()], []]], array_map(static fn (ChatMentionsErasedEvent $event): array => [$event->messageIds, $event->skippedMessageIds], $told->events));
        self::assertCount(1, $realtime->published);
        self::assertStringNotContainsString($luis->getChatPublicId(), (string) $this->message($hidden->getUuid())?->getBody());
        self::assertSame($sqlite, str_contains($this->log(), 'could not be scanned'), 'the log says that something is left, without its id');
    }

    /**
     * A channel an application named with ChatKit's prefix before 2.51 keeps working, and no purge takes it for a hidden
     * conversation; a new one is refused.
     */
    public function testAChannelOfTheHostWithTheReservedPrefixKeepsWorking(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            // A legacy column that ignores case.
            $connection->executeStatement('ALTER TABLE nowo_chat_conversation MODIFY channel_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL');
        }
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // The same on SQLite, whose LIKE ignores case already: the exact check in PHP is all that is left.
            $native = $connection->getNativeConnection();
            $fold   = static fn (?string $text, int $from, int $length = PHP_INT_MAX): ?string => $text === null ? null : strtolower(substr($text, $from - 1, $length));
            self::assertIsObject($native);
            $create = [$native, method_exists($native, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction'];
            self::assertIsCallable($create);
            $create('SUBSTR', $fold);
            self::assertSame('chat', $connection->fetchOne("SELECT SUBSTR('Chat-Kit', 1, 4)"));
        }
        $ana    = $this->user('Ana');
        $places = [];
        foreach (['Chat-Kit.Held:ops', 'chat-kit.held:dev', 'Chat-Kit.Held:0190a7c2-5b1e-7c3d-9f00-1a2b3c4d5e6f', 'Chat-Kit.Held:0190a7c2-5b1e-7c3d-9f00-000000000000'] as $i => $key) {
            $places[$key] = ChatConversation::channel('project:' . $i);
            $this->em->persist($places[$key]);
            $this->em->flush();
            $connection->executeStatement('UPDATE nowo_chat_conversation SET channel_key = ? WHERE id = ?', [$key, $places[$key]->getId()]);
        }
        $this->em->clear();
        $service                                       = $this->get(ChatService::class);
        $this->get(TestChannelProvider::class)->others = ['Chat-Kit.Held:ops', 'chat-kit.held:dev', 'Chat-Kit.Held:new'];
        $today                                         = [];
        foreach (['Chat-Kit.Held:ops', 'chat-kit.held:dev'] as $key) {
            self::assertSame($key, $this->get(ChatAccess::class)->channel($key)?->key);
            $place = $service->openChannel($ana, new ChatChannel($key, 'Other'));
            self::assertSame([$places[$key]->getUuid(), false], [$place->getUuid(), $place->isShelf()]);
            $old     = $this->say($ana, $place, 'old');
            $today[] = $this->say($ana, $place, 'today')->getUuid();
            $connection->executeStatement('UPDATE nowo_chat_message SET created_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $old->getId()]);
        }
        foreach ($places as $key => $place) {
            $row    = $this->em->find(ChatConversation::class, $place->getId()) ?? self::fail($key);
            $person = $this->em->find(TestUser::class, $ana->getId()) ?? self::fail('Ana');
            if ($key === 'Chat-Kit.Held:0190a7c2-5b1e-7c3d-9f00-1a2b3c4d5e6f') {
                $message = new ChatMessage($row, $person, 'today', 'today');
                $member  = new ChatParticipant($row, $person);
                $this->em->persist($message);
                $this->em->persist($member);
                $this->em->persist(new ChatConversationLink($row, $person, 'https://example.test/x', 'example.test', 'title', new DateTimeImmutable()));
                $this->em->persist(new ChatReadMark($member, 1, new DateTimeImmutable()));
                $this->em->flush();
                $today[] = $message->getUuid();
            }
        }
        $marks = $this->rowsOf('nowo_chat_read_mark');

        self::assertStringContainsString('Deleted 2 chat message(s)', $this->purge());

        self::assertSame($today, array_map(strval(...), $connection->fetchFirstColumn('SELECT uuid FROM nowo_chat_message ORDER BY id')));
        self::assertSame([4, 1, $marks], [$this->rowsOf('nowo_chat_conversation'), $this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark')]);

        $asked = $this->record(ChatChannelOpeningEvent::class);
        try {
            $service->openChannel($ana, new ChatChannel('Chat-Kit.Held:new', 'New'));
            self::fail('a new channel took the prefix');
        } catch (ChatNotFoundException $refused) {
            self::assertSame(['channel', 'Chat-Kit.Held:new'], [$refused->what, $refused->uuid]);
        }
        self::assertSame([], $asked->events);
    }

    /**
     * The comparison of the prefix in SQL, on its own: a channel whose key only looks like one of a hidden conversation is
     * under the retention as any other (LIKE ignores case on SQLite).
     */
    public function testTheRetentionTakesAChannelWithALookAlikeKey(): void
    {
        $ana   = $this->user('Ana');
        $place = ChatConversation::channel('project:x');
        $this->em->persist($place);
        $member = new ChatParticipant($place, $this->em->find(TestUser::class, $ana->getId()) ?? self::fail('Ana'));
        $this->em->persist($member);
        $this->em->persist(new ChatMessage($place, $member->getUser(), 'old', 'old'));
        $this->em->persist(new ChatConversationLink($place, $member->getUser(), 'https://example.test/x', 'example.test', 'title', new DateTimeImmutable('2000-01-01')));
        $this->em->persist(new ChatReadMark($member, 1, new DateTimeImmutable('2000-01-01')));
        $this->em->flush();
        $connection = $this->em->getConnection();
        $connection->executeStatement('UPDATE nowo_chat_message SET created_at = ?', ['2000-01-01 00:00:00']);
        $connection->executeStatement('UPDATE nowo_chat_conversation SET channel_key = ?', ['Chat-Kit.Held:0190a7c2-5b1e-7c3d-9f00-1a2b3c4d5e6f']);
        $this->em->clear();

        self::assertStringContainsString('Deleted 1 chat message(s) and 1 pinned link(s)', $this->purge());
        self::assertSame([0, 0, 1], [$this->rowsOf('nowo_chat_message'), $this->rowsOf('nowo_chat_read_mark'), $this->rowsOf('nowo_chat_conversation')]);
    }

    /**
     * Its author's export says nothing of a forward that is hidden, and a repeated request does not bring one back.
     */
    public function testAHiddenMessageIsInNoExportOfForwardsAndInNoReplay(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, 'forwarded');
        $this->em->createQuery('UPDATE ' . ChatMessage::class . ' m SET m.forwarded = true')->execute();
        $this->expire($message);
        $export = $this->get(ChatPersonalData::class);
        self::assertSame([$message->getUuid()], array_column($export->export($ana)['forwards'], 'message_uuid'));
        self::assertSame([[$message->getUuid()], false], $this->request($ana, $message));
        self::assertSame([[$message->getUuid()], true], $this->request($ana, $message));

        $this->hold()->conversations = [$chat->getUuid()];
        $this->purge();
        self::assertTrue($this->isHidden($message->getUuid()));
        self::assertSame([], $export->export($ana)['forwards']);
        self::assertSame([[], true], $this->request($ana, $message));
    }

    /**
     * A request that created the message, sent with the same key each time.
     *
     * @phpstan-impure
     *
     * @return array{list<string>, bool} The messages it answers, and whether an earlier request created them
     */
    private function request(TestUser $user, ChatMessage $message): array
    {
        [$messages, $replayed] = $this->get(ChatIdempotency::class)->run($user, 'key-1', ChatIdempotency::hash(['x']), fn (callable $claim, callable $complete): array => $this->em->wrapInTransaction(static function () use ($claim, $complete, $message): array {
            $claim();
            $complete([$message]);

            return [$message];
        }));

        return [array_map(static fn (ChatMessage $row): string => $row->getUuid(), $messages), $replayed];
    }

    /**
     * The purge of a channel takes the hidden messages first, so a hidden reply never goes with its root before its file is
     * marked deleted.
     */
    public function testThePurgeOfAChannelTakesTheHiddenMessagesFirst(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $place   = $channel->getConversation();
        $root    = $this->say($ana, $place, 'root');
        $file    = $this->attach($ana, $place, 'evidence');
        [$reply] = $this->get(ChatThreads::class)->reply($ana, $root, 'reply', 'k-1');
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_attachment SET message_id = ?', [$reply->getId()]);
        $this->expire($reply);
        $this->hold()->conversations = [$place->getUuid()];
        $this->purge();
        self::assertSame([true, false, 'held'], [$this->isHidden($reply->getUuid()), $this->isHidden($root->getUuid()), $this->fileState($file)]);

        $this->get(ChatChannelTrash::class)->delete($ana, $channel, 'Ops', ChatChannelOrigin::Web);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ?', ['2024-01-01 00:00:00']);
        $this->em->clear();
        $this->hold()->conversations = [];
        $this->get(ChatChannelTrash::class)->purge(1, 1);
        self::assertSame([null, 'deleted'], [$this->message($reply->getUuid()), $this->fileState($file)]);
        self::assertNotNull($this->message($root->getUuid()));
    }

    /**
     * The service is gone, by mistake or not, and the application keeps messages for longer than when they were hidden:
     * a run deletes nothing. Only with `--without-holds` it deletes what is hidden, whatever the retention is by then, and
     * the kept texts; the option is refused while there is a service.
     */
    public function testARunWithoutTheServiceDeletesNothingUntilTheHostEndsItsHolds(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $file         = $this->attach($ana, $chat, 'evidence');
        $hidden       = $this->sent($this->get(ChatAttachments::class)->send($ana, $chat->getUuid(), 'hidden', [$file])->uuid);
        $gone         = $this->say($ana, $chat, 'deleted by Ana');
        $row          = $this->em->find(ChatConversation::class, $chat->getId()) ?? self::fail('chat');
        $member       = $this->em->getRepository(ChatParticipant::class)->findOneBy(['conversation' => $row]) ?? self::fail('participant');
        $this->em->persist(new ChatConversationLink($row, $member->getUser(), 'https://example.test/x', 'example.test', 'title', new DateTimeImmutable('2000-01-01')));
        $this->em->persist(new ChatReadMark($member, 1, new DateTimeImmutable('2000-01-01')));
        $this->em->flush();
        $this->hold()->conversations = [$chat->getUuid()];
        $this->get(ChatService::class)->delete($this->em->find(TestUser::class, $ana->getId()) ?? self::fail('Ana'), $this->sent($gone->getUuid()));
        $this->expire($hidden);
        $this->purge();
        self::assertTrue($this->isHidden($hidden->getUuid()));
        // The application keeps messages for longer from now on.
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET created_at = ?', [(new DateTimeImmutable())->format('Y-m-d H:i:s')]);
        $expired = $this->say($luis, $chat, 'expired');
        $recent  = $this->say($luis, $chat, 'recent');
        $this->expire($expired);
        $this->hold()->asked = [];
        $rows                = [$this->rowsOf('nowo_chat_message'), $this->rowsOf('nowo_chat_conversation'), $this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark')];

        self::assertStringContainsString('Nothing was deleted', $this->purgeWithoutAService(Command::FAILURE));
        self::assertTrue($this->isHidden($hidden->getUuid()));
        self::assertSame(['held', 'deleted by Ana'], [$this->fileState($file), $this->heldBody($gone->getUuid())]);

        // With the service the option is refused.
        $tester = new CommandTester($this->get(ChatPurgeCommand::class));
        self::assertSame(Command::INVALID, $tester->execute(['--without-holds' => true]));
        self::assertStringContainsString('Nothing was deleted: --without-holds is only for an application without a hold service', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertStringContainsString('error Chat purge aborted: --without-holds was given, but a hold service is configured.', $this->log());
        self::assertSame($rows, [$this->rowsOf('nowo_chat_message'), $this->rowsOf('nowo_chat_conversation'), $this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark')]);
        self::assertSame([], $this->hold()->asked);

        self::assertStringContainsString('Deleted 2 chat message(s) and 1 pinned link(s)', $this->purgeWithoutAService(Command::SUCCESS, ['--without-holds' => true]));
        self::assertSame([null, null, 'deleted'], [$this->message($hidden->getUuid()), $this->message($expired->getUuid()), $this->fileState($file)]);
        self::assertNotNull($this->message($recent->getUuid()));
        self::assertNull($this->heldBody($gone->getUuid()));
        self::assertSame([1, 0, 0], [$this->rowsOf('nowo_chat_conversation'), $this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark')], 'and the hidden conversation is gone');
        self::assertSame([], $this->hold()->asked);
        self::assertStringContainsString('Deleted 0 chat message(s)', $this->purgeWithoutAService(Command::SUCCESS));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function purgeWithoutAService(int $expected, array $options = []): string
    {
        $kept    = $this->get(ChatMessageHeldRepository::class);
        $rows    = $this->get(ChatMessageRepository::class);
        $holds   = new ChatHoldAwarePurge($this->em, new ChatKitTransactionRunner($this->em), new ChatPurgeHolds($this->em, $kept), $this->get(ChatConversationRepository::class), $rows, $kept, $this->get(ChatHeldShelf::class), attachments: $this->get(ChatAttachmentCleanup::class));
        $command = new ChatPurgeCommand($rows, links: $this->get(ChatConversationLinkRepository::class), readMarks: $this->get(ChatReadMarkRepository::class), holds: $holds);
        $tester  = new CommandTester($command);
        self::assertSame($expected, $tester->execute($options), $tester->getDisplay());
        $this->em->clear();

        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
