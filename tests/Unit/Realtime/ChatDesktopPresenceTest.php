<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Realtime;

use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatDesktopPresence;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * 2.11: the default desktop heartbeat store: per person and context, 120 s, `false` at once, a repeated `true` within
 * 30 s not written again.
 */
final class ChatDesktopPresenceTest extends TestCase
{
    public function testTrueCountsForOneHundredTwentySecondsInItsContextOnly(): void
    {
        $clock    = new MockClock('2026-11-29 10:00:00');
        $cache    = new ArrayAdapter();
        $presence = new ChatDesktopPresence($cache, $clock);
        $ana      = $this->user('ana');

        $presence->record($ana, 'tok', true, 'org:a');
        self::assertTrue($presence->canShowNotifications($ana, 'org:a'));
        self::assertTrue($presence->canShowNotifications('ana', 'org:a'));
        self::assertFalse($presence->canShowNotifications($ana, 'org:b'));
        self::assertFalse($presence->canShowNotifications($ana));
        self::assertFalse($presence->canShowNotifications('bea', 'org:a'));

        // A repeated true within 30 s is not written again (the first write's time stays).
        $clock->sleep(20);
        $presence->record($ana, 'tok', true, 'org:a');
        self::assertSame($clock->now()->getTimestamp() - 20, $cache->getItem(ChatDesktopPresence::key('ana', 'org:a'))->get());
        // After 30 s it is.
        $clock->sleep(15);
        $presence->record($ana, 'tok', true, 'org:a');
        self::assertSame($clock->now()->getTimestamp(), $cache->getItem(ChatDesktopPresence::key('ana', 'org:a'))->get());
        $clock->sleep(119);
        self::assertTrue($presence->canShowNotifications($ana, 'org:a'));
        $clock->sleep(1);
        self::assertFalse($presence->canShowNotifications($ana, 'org:a'));
    }

    public function testFalseAppliesAtOnceAndOnlyToItsContext(): void
    {
        $clock    = new MockClock('2026-11-29 10:00:00');
        $presence = new ChatDesktopPresence(new ArrayAdapter(), $clock);
        $ana      = $this->user('ana');
        $presence->record($ana, 'tok', true, 'org:a');
        $presence->record($ana, 'tok', true);
        $clock->sleep(1);
        $presence->record($ana, 'tok', false, 'org:a');
        self::assertFalse($presence->canShowNotifications($ana, 'org:a'));
        self::assertTrue($presence->canShowNotifications($ana));
        // A stored time from the future (a clock skew between workers) never counts.
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem(ChatDesktopPresence::key('ana', null))->set($clock->now()->getTimestamp() + 60));
        $skewed = new ChatDesktopPresence($cache, $clock);
        self::assertFalse($skewed->canShowNotifications('ana'));
        $skewed->record($ana, 'tok', true);
        self::assertTrue($skewed->canShowNotifications('ana'));
    }

    public function testKeysDifferPerPersonAndContext(): void
    {
        self::assertNotSame(ChatDesktopPresence::key('ana', null), ChatDesktopPresence::key('ana', ''));
        self::assertNotSame(ChatDesktopPresence::key('ana', 'org:a'), ChatDesktopPresence::key('ana', 'org:b'));
        self::assertMatchesRegularExpression('/^nowo_chat_desktop_[0-9a-f]{64}$/', ChatDesktopPresence::key('ana', 'org:a'));
    }

    private function user(string $id): ChatUserInterface
    {
        $user = $this->createStub(ChatUserInterface::class);
        $user->method('getChatPublicId')->willReturn($id);

        return $user;
    }
}
