<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Database;

use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Database\Support\LoadDatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestUnfurlFetcher;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;

/**
 * 2.13 (audit ZEU-v-I1, REQ-RUNTIME-003): a delete or an erasure that commits while the host fetches a link card leaves
 * no card row, on a real database (MySQL 8.4, MariaDB 11.4, PostgreSQL 16; DBAL 3 and 4 in CI). The other session
 * tombstones the message first, then deletes its card rows, and commits a second later. The worker's card insert lands
 * meanwhile; its re-read of the message waits (PostgreSQL: `FOR SHARE`; MySQL / MariaDB: the insert's foreign key check
 * already waits) and then sees the tombstone, so the card goes.
 */
final class UnfurlErasureRaceTest extends LoadDatabaseTestCase
{
    protected function createKernel(): TestKernel
    {
        return new TestKernel(['profiles' => ['default' => [
            'attachments' => ['enabled' => true, 'scanner' => TestScanner::class],
            'unfurls'     => ['enabled' => true, 'fetcher' => TestUnfurlFetcher::class],
        ]]], attachments: true);
    }

    public function testATombstoneCommittedDuringTheFetchLeavesNoCard(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($luis, $chat->openDirect($ana, $luis), 'https://news.example/slow');
        $id      = (int) $message->getId();

        $this->get(TestUnfurlFetcher::class)->during = function () use ($id): void {
            // ChatPersonalData::erase() order since 2.13: the tombstone first, then the card rows; commit a second later.
            $other = $this->otherSession();
            self::assertSame('OK', $other->execute('START TRANSACTION'));
            self::assertSame('OK', $other->execute('UPDATE nowo_chat_message SET deleted_at = CURRENT_TIMESTAMP WHERE id = ' . $id));
            self::assertSame('OK', $other->execute('DELETE FROM nowo_chat_message_unfurl WHERE message_id = ' . $id));
            $other->send($this->sleepStatement(1));
            $other->send('COMMIT');
        };

        self::assertSame(0, $this->get(ChatLinkUnfurls::class)->unfurl($id));
        self::assertSame(['OK', 'OK'], [$this->otherSession()->await(), $this->otherSession()->await()]);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl'), 'no card, not even a "none" row');
        $this->assertHealthy();
    }

    public function testALiveMessageKeepsItsCard(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $chat    = $this->get(ChatService::class);
        $message = $chat->send($luis, $chat->openDirect($ana, $luis), 'https://news.example/kept');

        self::assertSame(1, $this->get(ChatLinkUnfurls::class)->unfurl((int) $message->getId()));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_unfurl'));
        $this->assertHealthy();
    }
}
