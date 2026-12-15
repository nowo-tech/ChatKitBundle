<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Event\ChatChannelDeniedEvent;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;

/**
 * 2.20 (ZKM-M-1): with `defer_side_effects_to_commit: true`, a refusal is a fact about an attempt: its event reaches the
 * listeners at once and survives the rollback the refusal causes in the host's transaction.
 */
final class ChatChannelDeniedAfterCommitTest extends ChannelTestCase
{
    protected function chatKitConfig(): array
    {
        $config                                                        = self::channelsConfig();
        $config['profiles']['default']['defer_side_effects_to_commit'] = true;

        return $config;
    }

    public function testADenialSurvivesTheRollbackOfTheHostTransaction(): void
    {
        $ana        = $this->user('Ana');
        $bea        = $this->user('Bea');
        $channel    = $this->createChannel($ana, 'design');
        $denied     = $this->record(ChatChannelDeniedEvent::class);
        $connection = $this->em->getConnection();

        $connection->beginTransaction();
        try {
            $this->manager()->update($bea, $channel, null, 'Changed', null, null, ChatChannelOrigin::Mcp);
            self::fail('refusal expected');
        } catch (ChatChannelActionException $refused) {
            self::assertSame('manage_forbidden', $refused->error);
        }
        $connection->rollBack();

        self::assertCount(1, $denied->events, 'heard although the transaction rolled back');
        self::assertSame(ChatChannelOrigin::Mcp, $denied->events[0]->origin);
    }
}
