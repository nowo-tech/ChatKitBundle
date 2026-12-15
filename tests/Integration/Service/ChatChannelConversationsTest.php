<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Service;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatChannelConversations;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.18.1: ChatChannelConversations creates the missing rows of the channels a user may use — each key once, never for
 * a key that breaks the format or a channel the user may not use, at most `maxPerCall` per call — and no participant row.
 */
final class ChatChannelConversationsTest extends DatabaseTestCase
{
    public function testCreatesTheMissingRowsOfUsableChannelsOnlyAndAtMostTheCapPerCall(): void
    {
        $ensure = new ChatChannelConversations($this->get(ChatConversationRepository::class), $this->get(ChatAccess::class), $this->get(ChatService::class), 1);
        $ana    = $this->user('Ana');
        $acme   = new ChatChannel(TestChannelProvider::KEY, 'Acme');
        $offer  = [$acme, $acme, new ChatChannel('Not a key', 'Bad'), new ChatChannel('project:unknown', 'Unknown'), new ChatChannel(TestChannelProvider::ARCHIVE_KEY, 'Archive')];

        $ensure->ensure($ana, $offer);
        self::assertSame([TestChannelProvider::KEY], $this->keys(), 'one row per call (the cap), the first usable key');
        $ensure->ensure($ana, $offer);
        self::assertSame([TestChannelProvider::KEY, TestChannelProvider::ARCHIVE_KEY], $this->keys(), 'the next call creates the rest');
        $ensure->ensure($ana, $offer);
        self::assertCount(2, $this->keys(), 'nothing left to create');
        self::assertSame(0, $this->em->getRepository(ChatParticipant::class)->count([]));

        $ensure->ensure($this->user('Stranger Eve'), [new ChatChannel('room:other', 'Other')]);
        $ensure->ensure($ana, []);
        self::assertCount(2, $this->keys());
    }

    public function testCreateOnListOffWritesNothing(): void
    {
        $ensure = new ChatChannelConversations($this->get(ChatConversationRepository::class), $this->get(ChatAccess::class), $this->get(ChatService::class), createOnList: false);
        $ensure->ensure($this->user('Ana'), [new ChatChannel(TestChannelProvider::KEY, 'Acme')]);
        self::assertSame([], $this->keys());
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        $this->em->clear();
        $keys = [];
        foreach ($this->em->getRepository(ChatConversation::class)->findBy([], ['channelKey' => 'ASC']) as $conversation) {
            $keys[] = (string) $conversation->getChannelKey();
        }

        return $keys;
    }
}
