<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Entity\ChatReadMark;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatConversationDeletedEvent;
use Nowo\ChatKitBundle\Hold\ChatHoldAwarePurge;
use Nowo\ChatKitBundle\Model\ChatChannel as ProviderChannel;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Console\Tester\CommandTester;

use function array_map;
use function sprintf;

/**
 * 2.51 (spec 028, contract points 1 to 4, 10, 12, 14 and 15): what the retention purge, the channel trash and the whole
 * deletions keep while the host holds it.
 */
final class ChatHoldPurgeTest extends HoldTestCase
{
    public function testAHeldConversationKeepsItsExpiredMessagesAndTheirRows(): void
    {
        [$ana, $luis, $eve] = [$this->user('Ana'), $this->user('Luis'), $this->user('Eve')];
        $held               = $this->direct($ana, $luis);
        $free               = $this->direct($ana, $eve);
        $file               = $this->attach($ana, $held, 'evidence');
        $kept               = $this->say($ana, $held, sprintf('hi @[Luis](%s) https://example.test/a', $luis->getChatPublicId()));
        $this->em->getConnection()->executeStatement("UPDATE nowo_chat_attachment SET message_id = ?, state = 'clean' WHERE uuid = ?", [$kept->getId(), $file]);
        $this->get(ChatService::class)->toggleReaction($luis, $kept, '👍');
        $gone = $this->say($ana, $free, 'free');
        $this->expire($kept, $gone);
        $before = array_map($this->rowsOf(...), $tables = ['nowo_chat_message_mention', 'nowo_chat_reaction', 'nowo_chat_message_link']);
        self::assertSame([1, 1, 1], $before);

        $this->hold()->conversations = [$held->getUuid()];
        $printed                     = $this->purge();

        self::assertStringContainsString('Deleted 1 chat message(s)', $printed);
        self::assertStringContainsString('Kept: 1.', $printed);
        self::assertInstanceOf(ChatMessage::class, $this->message($kept->getUuid()));
        self::assertNull($this->message($gone->getUuid()));
        self::assertSame($before, array_map($this->rowsOf(...), $tables));
        // The bytes stay stored, and nobody is served the file any more.
        self::assertSame('held', $this->fileState($file));
        self::assertTrue($this->isHidden($kept->getUuid()));

        // No answer is kept: the next run asks again, and deletes what is not held any more.
        $this->hold()->conversations = [];
        self::assertStringContainsString('Deleted 1 chat message(s)', $this->purge());
        self::assertNull($this->message($kept->getUuid()));
        self::assertSame('deleted', $this->fileState($file));
        // (The mention goes by the foreign key's cascade, which SQLite does not enforce here.)
        self::assertSame([0, 0], array_map($this->rowsOf(...), ['nowo_chat_reaction', 'nowo_chat_message_link']));
    }

    public function testAHeldAuthorKeepsTheirMessagesInAnUnheldConversation(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        [$hers, $his] = [$this->say($ana, $chat, 'hers'), $this->say($luis, $chat, 'his')];
        $this->expire($hers, $his);

        $this->hold()->authors = [$this->author($ana)];
        self::assertStringContainsString('Kept: 1.', $this->purge());

        self::assertInstanceOf(ChatMessage::class, $this->message($hers->getUuid()));
        self::assertNull($this->message($his->getUuid()));
        // What the host was asked: the conversation described with its ids, the keys of the authors.
        self::assertSame([['conversation' => $chat->getUuid(), 'scope' => '', 'channel' => null]], $this->asked('heldConversations'));
        self::assertEqualsCanonicalizing([$this->author($ana), $this->author($luis)], $this->asked('heldAuthors'));
    }

    /**
     * Point 1: a kept reply keeps its root with its text; replies that are not held go, and the root counts the rest.
     */
    public function testAHeldReplyKeepsItsRoot(): void
    {
        [$ana, $luis, $eve] = [$this->user('Ana'), $this->user('Luis'), $this->user('Eve')];
        $channel            = $this->createChannel($ana, 'Ops', ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member, $eve->getChatPublicId() => ChatChannelRole::Member])->getConversation();
        $root               = $this->say($ana, $channel, 'the root');
        $threads            = $this->get(ChatThreads::class);
        [$held]             = $threads->reply($luis, $root, 'held reply', 'k-1');
        [$free]             = $threads->reply($eve, $root, 'free reply', 'k-2');
        $this->expire($root, $held, $free);

        $this->hold()->authors = [$this->author($luis)];
        $this->purge();

        $row = $this->message($root->getUuid()) ?? self::fail('the root went');
        self::assertSame(['the root', 1], [$row->getBody(), $row->getThreadReplyCount()]);
        self::assertInstanceOf(ChatMessage::class, $this->message($held->getUuid()));
        self::assertNull($this->message($free->getUuid()));

        $this->hold()->authors = [];
        $this->purge();
        self::assertNull($this->message($root->getUuid()));
        self::assertNull($this->message($held->getUuid()));
    }

    /**
     * Point 2: kept rows are passed over once per run and never hide the ones behind them, whatever `--max-batches` is.
     */
    public function testKeptRowsNeitherUseUpTheRunNorHideTheOnesBehind(): void
    {
        [$ana, $luis]       = [$this->user('Ana'), $this->user('Luis')];
        $chat               = $this->direct($ana, $luis);
        [$anaRow, $luisRow] = [$this->em->find(TestUser::class, $ana->getId()), $this->em->find(TestUser::class, $luis->getId())];
        // More kept rows than two pages, all of the same second, before the one that may go.
        for ($i = 0; $i < 2 * ChatHoldAwarePurge::PAGE + 1; ++$i) {
            $this->em->persist(new ChatMessage($chat, $anaRow, 'kept', 'kept'));
        }
        $this->em->flush();
        $behind = new ChatMessage($chat, $luisRow, 'behind', 'behind');
        $this->em->persist($behind);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET created_at = ?', ['2000-01-01 00:00:00']);
        $this->em->clear();

        $this->hold()->authors = [$this->author($ana)];
        $printed               = $this->purge(['--max-batches' => '1']);

        self::assertStringContainsString('Deleted 1 chat message(s)', $printed);
        self::assertStringContainsString(sprintf('Kept: %d.', 2 * ChatHoldAwarePurge::PAGE + 1), $printed);
        self::assertNull($this->message($behind->getUuid()));
        // Asked once per page, never once per message.
        self::assertSame(3, $this->hold()->count('heldConversations'));
    }

    /**
     * Point 10: a throwing hook keeps the whole batch, with one warning of ids only, and the run goes on.
     */
    public function testAThrowingHookKeepsTheWholeBatch(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $chat         = $this->direct($ana, $luis);
        $message      = $this->say($ana, $chat, 'private text');
        $this->expire($message);

        foreach (['heldConversations', 'heldAuthors'] as $question) {
            $this->hold()->failing = $question;
            self::assertStringContainsString('Kept: 1.', $this->purge());
            self::assertInstanceOf(ChatMessage::class, $this->message($message->getUuid()));
            self::assertSame(1, preg_match_all('/hold service failed.*' . $question . '/', $this->log()));
        }
        self::assertStringNotContainsString('private text', $this->log());
        self::assertStringNotContainsString('hold service down', $this->log(), 'the message of the host\'s exception is not logged');

        // An answer that is no list of strings is a failure too; integer ids are accepted as strings.
        $this->hold()->failing = null;
        $this->hold()->raw     = [[$chat->getUuid()]];
        self::assertStringContainsString('Kept: 1.', $this->purge());
        $this->hold()->raw = [7];
        self::assertStringContainsString('Kept: 0.', $this->purge());
        self::assertNull($this->message($message->getUuid()));
    }

    public function testPinnedLinksAndReadTimesOfAHeldConversationStay(): void
    {
        [$ana, $luis, $eve] = [$this->user('Ana'), $this->user('Luis'), $this->user('Eve')];
        $held               = $this->direct($ana, $luis);
        $free               = $this->direct($ana, $eve);
        $old                = new DateTimeImmutable('2000-01-01');
        foreach ([$held, $free] as $chat) {
            $chat        = $this->em->find(ChatConversation::class, $chat->getId()) ?? self::fail('chat');
            $participant = $this->em->getRepository(ChatParticipant::class)->findOneBy(['conversation' => $chat]) ?? self::fail('participant');
            $this->em->persist(new ChatConversationLink($chat, $participant->getUser(), 'https://example.test/' . $chat->getUuid(), 'example.test', 'title', $old));
            $this->em->persist(new ChatReadMark($participant, 1, $old));
            $this->em->flush();
        }

        $this->hold()->conversations = [$held->getUuid()];
        $this->purge();
        self::assertSame([1, 1], [$this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark')]);
        self::assertStringContainsString($held->getUuid(), (string) $this->em->getConnection()->fetchOne('SELECT url FROM nowo_chat_conversation_link'));

        $this->hold()->failing = 'heldConversations';
        $this->purge();
        self::assertSame([1, 1], [$this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark')]);

        [$this->hold()->failing, $this->hold()->conversations] = [null, []];
        $this->purge();
        self::assertSame([0, 0], [$this->rowsOf('nowo_chat_conversation_link'), $this->rowsOf('nowo_chat_read_mark')]);
    }

    /**
     * Point 4.
     */
    public function testAHeldConversationIsNeverDeletedWhole(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $messaging    = $this->get(ChatMessagingInterface::class);
        $channel      = $messaging->openChannel($ana, new ProviderChannel(TestChannelProvider::KEY, 'Acme'));
        $sent         = $messaging->send($ana, $channel->uuid, 'evidence');
        $direct       = $this->direct($ana, $luis);
        $events       = $this->record(ChatConversationDeletedEvent::class);

        $this->hold()->conversations = [$channel->uuid];
        self::assertFalse($messaging->purgeChannel(TestChannelProvider::KEY));
        self::assertFalse($messaging->deleteConversation($channel->uuid));
        // By one of its authors, and by a text kept of a deleted message.
        $this->hold()->conversations = [];
        $this->hold()->authors       = [$this->author($ana)];
        self::assertFalse($messaging->purgeChannel(TestChannelProvider::KEY));
        $this->hold()->authors = [];
        $this->hold()->deleted = true;
        $messaging->delete($ana, $channel->uuid, $sent->uuid);
        self::assertFalse($messaging->purgeChannel(TestChannelProvider::KEY));
        $this->hold()->deleted = false;
        $this->hold()->failing = 'heldConversations';
        self::assertFalse($messaging->purgeChannel(TestChannelProvider::KEY));
        self::assertInstanceOf(ChatMessage::class, $this->message($sent->uuid));
        self::assertSame('evidence', $this->heldBody($sent->uuid));
        self::assertSame([], $events->events);
        self::assertSame(5, preg_match_all('/a conversation was kept by a hold; nothing was deleted\. ' . $channel->uuid . '/', $this->log()));

        $this->hold()->failing = null;
        self::assertTrue($messaging->deleteConversation($direct->getUuid()));
        self::assertTrue($messaging->purgeChannel(TestChannelProvider::KEY));
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
    }

    /**
     * Point 3: a trashed channel stays whole and hidden, by its conversation or by one author, and uses up no batch.
     */
    public function testAHeldChannelStaysWholeInTheTrash(): void
    {
        [$ana, $luis]                       = [$this->user('Ana'), $this->user('Luis')];
        [$byConversation, $byAuthor, $free] = array_map(fn (string $name): ChatChannel => $this->createChannel($ana, $name, ChatChannelVisibility::Public, [$luis->getChatPublicId() => ChatChannelRole::Member]), ['One', 'Two', 'Three']);
        $this->say($luis, $byAuthor->getConversation(), 'evidence');
        foreach ([$byConversation, $byAuthor, $free] as $channel) {
            $this->trash($ana, $channel);
        }
        $lines = $this->rowsOf('nowo_chat_message');

        $this->hold()->conversations = [$byConversation->getConversation()->getUuid()];
        $this->hold()->authors       = [$this->author($luis)];
        self::assertSame(['channels' => 1, 'messages' => 1, 'kept' => 2], $this->get(ChatChannelTrash::class)->purge(1));
        $this->em->clear();

        self::assertNull($this->channelRow($free));
        foreach ([$byConversation, $byAuthor] as $channel) {
            $row = $this->channelRow($channel) ?? self::fail('the held channel went');
            self::assertTrue($row->isHidden());
            self::assertFalse($row->isPurging(), 'asked before the purge begins');
        }
        self::assertSame($lines - 1, $this->rowsOf('nowo_chat_message'));
        self::assertContains(['conversation' => $byAuthor->getConversation()->getUuid(), 'scope' => $byAuthor->getScopeKey(), 'channel' => $byAuthor->getUuid()], $this->asked('heldConversations'));
        self::assertStringContainsString('Kept: 2.', $this->purge());
        self::assertStringContainsString('a channel was kept by a hold; nothing was deleted. ' . $byAuthor->getUuid(), $this->log());

        $this->hold()->conversations = $this->hold()->authors = [];
        self::assertSame(['channels' => 2, 'messages' => $lines - 1, 'kept' => 0], $this->get(ChatChannelTrash::class)->purge());
    }

    /**
     * Point 3: a hold that arrives between two units of a purge stops it there; the rest goes when the hold ends.
     */
    public function testAHoldThatArrivesDuringAPurgeStopsIt(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Big');
        $author  = $this->em->find(TestUser::class, $ana->getId());
        for ($i = 0; $i < 600; ++$i) {
            $this->em->persist(new ChatMessage($channel->getConversation(), $author, 'm', 'm'));
        }
        $this->em->flush();
        $this->trash($ana, $channel);
        $lines = $this->rowsOf('nowo_chat_message');
        $uuid  = $channel->getConversation()->getUuid();
        $asked = 0;

        // Placed while the first unit runs, after its question: that unit ends, the next one keeps the rest.
        $this->hold()->hook = function (string $question) use (&$asked, $uuid): void {
            if ($question === 'heldConversations' && ++$asked === 2) {
                $this->hold()->conversations = [$uuid];
            }
        };
        $result = $this->get(ChatChannelTrash::class)->purge();
        $left   = $this->rowsOf('nowo_chat_message');
        self::assertSame(1, $result['kept'] ?? null);
        self::assertSame(0, $result['channels']);
        self::assertGreaterThan(0, $left);
        self::assertLessThan($lines, $left);
        $this->em->clear();
        self::assertTrue(($this->channelRow($channel) ?? self::fail('row'))->isPurging(), 'begun: never restorable');

        $this->hold()->hook = null;
        self::assertSame(['channels' => 0, 'messages' => 0, 'kept' => 1], $this->get(ChatChannelTrash::class)->purge());
        $this->hold()->conversations = [];
        self::assertSame(['channels' => 1, 'messages' => $left, 'kept' => 0], $this->get(ChatChannelTrash::class)->purge());
    }

    /**
     * Point 12.
     */
    public function testTheRunLogsWhatItKept(): void
    {
        [$ana, $luis] = [$this->user('Ana'), $this->user('Luis')];
        $message      = $this->say($ana, $this->direct($ana, $luis), 'x');
        $this->expire($message);
        $this->hold()->authors = [$this->author($ana)];
        $command               = new ChatPurgeCommand($this->get(ChatMessageRepository::class), 365, holds: $this->get(ChatHoldAwarePurge::class), logger: $logger = new class extends AbstractLogger {
            /** @var array<string, array<mixed>> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[(string) $message] = $context;
            }
        });
        (new CommandTester($command))->execute([]);
        self::assertTrue($logger->records['Chat purge started.']['holds']);
        $finished = $logger->records['Chat purge finished.'];
        self::assertSame([1, 0, 0, 0], [$finished['kept'], $finished['kept_channels'], $finished['kept_texts'], $finished['released']]);
    }

    /**
     * What the host was asked by the last question of this kind.
     */
    private function asked(string $question): mixed
    {
        $all = [];
        foreach ($this->hold()->asked as [$name, $about]) {
            if ($name === $question) {
                $all = $question === 'heldConversations' ? [...$all, ...$about] : $about;
            }
        }

        return $all;
    }

    private function trash(TestUser $by, ChatChannel $channel): void
    {
        $row = $this->channelRow($channel) ?? self::fail('row');
        $this->get(ChatChannelTrash::class)->delete($by, $row, $row->getName(), ChatChannelOrigin::Web);
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE id = ?', [(new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), $channel->getId()]);
        $this->em->clear();
    }

    private function channelRow(ChatChannel $channel): ?ChatChannel
    {
        return $this->em->find(ChatChannel::class, $channel->getId());
    }
}
