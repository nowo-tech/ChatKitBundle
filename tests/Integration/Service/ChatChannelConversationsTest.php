<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Service;

use ArrayObject;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatParticipant;
use Nowo\ChatKitBundle\Event\ChatChannelOpeningEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatChannelConversations;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

use function array_map;
use function range;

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

    public function testARefusedOrFailingChannelNeitherCountsTowardTheCapNorFailsTheListNorIsAskedTwice(): void
    {
        /** @var ArrayObject<int, string> $asked */
        $asked = new ArrayObject();
        $this->get(EventDispatcherInterface::class)->addListener(ChatChannelOpeningEvent::class, static function (ChatChannelOpeningEvent $event) use ($asked): void {
            $asked->append($event->channel->key);
            if ($event->channel->key === TestChannelProvider::KEY) {
                $event->deny('no');
            }
            if ($event->channel->key === TestChannelProvider::ARCHIVE_KEY) {
                throw new RuntimeException('host listener bug with private details');
            }
        });
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, array<array-key, mixed>}> */
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = [(string) $message, $context];
            }
        };
        $ensure = new ChatChannelConversations($this->get(ChatConversationRepository::class), $this->get(ChatAccess::class), $this->get(ChatService::class), 1, $this->get(ChatChannelRequestMemo::class), $logger);
        $offer  = [new ChatChannel(TestChannelProvider::KEY, 'Acme'), new ChatChannel(TestChannelProvider::ARCHIVE_KEY, 'Archive')];
        $ana    = $this->user('Ana');
        $this->get(RequestStack::class)->push(Request::create('/'));

        $ensure->ensure($ana, $offer);
        $ensure->ensure($ana, $offer);
        self::assertSame([TestChannelProvider::KEY, TestChannelProvider::ARCHIVE_KEY], $asked->getArrayCopy(), 'each refused key asked once per request, the refusal did not use the cap');
        self::assertSame([['ChatKit could not create a channel conversation before a list ({class}).', ['class' => RuntimeException::class]]], $logger->lines);
        self::assertSame([], $this->keys());

        // A cap of 0 creates nothing and asks nobody.
        $this->get(RequestStack::class)->pop();
        $asked->exchangeArray([]);
        (new ChatChannelConversations($this->get(ChatConversationRepository::class), $this->get(ChatAccess::class), $this->get(ChatService::class), 0))->ensure($ana, $offer);
        self::assertSame([], $asked->getArrayCopy());
    }

    /**
     * 2.51: a new channel cannot have a key with ChatKit's prefix. The list tries none: no event, no warning, no attempt
     * taken from the others. One that has its conversation already stays as it is.
     */
    public function testAReservedKeyIsNeverTried(): void
    {
        $ana = $this->user('Ana');
        $old = ChatConversation::channel('project:x');
        $this->em->persist($old);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_conversation SET channel_key = ?', ['chat-kit.held:old']);
        $reserved                                      = ['chat-kit.held:old', ...array_map(static fn (int $i): string => 'Chat-Kit.Held:ops-' . $i, range(1, 40))];
        $this->get(TestChannelProvider::class)->others = $reserved;
        $logger                                        = new RecordingLogger();
        /** @var ArrayObject<int, string> $asked */
        $asked = new ArrayObject();
        $this->get(EventDispatcherInterface::class)->addListener(ChatChannelOpeningEvent::class, static function (ChatChannelOpeningEvent $event) use ($asked): void {
            $asked->append($event->channel->key);
        });
        $ensure = new ChatChannelConversations($this->get(ChatConversationRepository::class), $this->get(ChatAccess::class), $this->get(ChatService::class), 1, null, $logger);

        $ensure->ensure($ana, [...array_map(static fn (string $key): ChatChannel => new ChatChannel($key, 'Other'), $reserved), new ChatChannel(TestChannelProvider::KEY, 'Acme')]);

        self::assertSame(['chat-kit.held:old', TestChannelProvider::KEY], $this->keys());
        self::assertSame([[TestChannelProvider::KEY], []], [$asked->getArrayCopy(), $logger->lines]);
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
