<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support;

use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\Command\ChatPurgeCommand;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPurgeHold;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function array_filter;
use function array_values;
use function file_put_contents;
use function implode;
use function is_string;
use function json_encode;
use function str_contains;
use function sys_get_temp_dir;
use function tempnam;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 2.51 (spec 028): ChatKit with owned channels, files and a host hold service (TestPurgeHold), on SQLite or on the server
 * database of CHAT_KIT_RACE_DATABASE_URL.
 */
abstract class HoldTestCase extends ChannelTestCase
{
    protected function runsOnServerDatabase(): bool
    {
        return true;
    }

    protected function purgeHolds(): bool
    {
        return true;
    }

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        $config                                        = self::channelsConfig();
        $config['profiles']['default']['attachments']  = ['enabled' => true, 'scanner' => TestScanner::class];
        $config['profiles']['default']['message_menu'] = ['threads' => ['enabled' => true]] + $this->menuConfig();

        return $config;
    }

    /**
     * @return array<string, mixed> Extra `message_menu` options
     */
    protected function menuConfig(): array
    {
        return [];
    }

    protected function hold(): TestPurgeHold
    {
        return $this->get(TestPurgeHold::class);
    }

    protected function direct(TestUser $a, TestUser $b): ChatConversation
    {
        return $this->get(ChatService::class)->openDirect($a, $b);
    }

    protected function say(TestUser $author, ChatConversation $conversation, string $text): ChatMessage
    {
        return $this->get(ChatService::class)->send($author, $conversation, $text);
    }

    /**
     * Makes the messages older than any retention window.
     */
    protected function expire(ChatMessage ...$messages): void
    {
        foreach ($messages as $message) {
            $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET created_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $message->getId()]);
        }
        $this->em->clear();
    }

    /**
     * One run of nowo:chat:purge; what it printed.
     *
     * @param array<string, mixed> $options
     */
    protected function purge(array $options = []): string
    {
        $tester = new CommandTester($this->get(ChatPurgeCommand::class));
        self::assertSame(0, $tester->execute($options), $tester->getDisplay());
        $this->em->clear();

        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    protected function attach(TestUser $user, ChatConversation $conversation, string $bytes, string $name = 'f.txt'): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chat-hold-');
        file_put_contents($path, $bytes);
        $uuid = $this->get(ChatAttachments::class)->upload($user, $conversation->getUuid(), $path, $name)->uuid;
        $this->get(ChatAttachmentScan::class)->scan((int) $this->em->getConnection()->fetchOne('SELECT id FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]));

        return $uuid;
    }

    protected function sent(string $uuid): ChatMessage
    {
        return $this->message($uuid) ?? self::fail('no message ' . $uuid);
    }

    /**
     * What the host reads of the text of a deleted message.
     */
    protected function heldBody(string $uuid): ?string
    {
        return $this->get(ChatHeldContentInterface::class)->heldBody($uuid);
    }

    /**
     * Whether the message is hidden: kept, and in no conversation of the application.
     */
    protected function isHidden(string $uuid): bool
    {
        $message = $this->message($uuid);

        return $message instanceof ChatMessage && $message->getConversation()->isShelf()
            && $this->em->getRepository(ChatMessage::class)->findOneByUuid($uuid) === null;
    }

    protected function fileState(string $uuid): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT state FROM nowo_chat_attachment WHERE uuid = ?', [$uuid]);
    }

    protected function message(string $uuid): ?ChatMessage
    {
        $this->em->clear();

        return $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $uuid]);
    }

    protected function author(TestUser $user): string
    {
        return (string) ChatUserReferences::key($user);
    }

    protected function rowsOf(string $table): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    /**
     * The tables with a row that contains the text, of the whole database.
     *
     * @return list<string>
     */
    protected function tablesWith(string $text): array
    {
        $found      = [];
        $connection = $this->em->getConnection();
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            $table = $metadata->getTableName();
            foreach ($connection->fetchAllAssociative('SELECT * FROM ' . $connection->getDatabasePlatform()->quoteSingleIdentifier($table)) as $row) {
                if (str_contains(json_encode(array_values(array_filter($row, is_string(...))), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '', $text)) {
                    $found[$table] = $table;
                }
            }
        }

        return array_values($found);
    }

    /**
     * The warnings and notices of the run, one line each.
     */
    protected function log(): string
    {
        $logger = $this->get(LoggerInterface::class);
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return implode("\n", $logger->lines);
    }
}
