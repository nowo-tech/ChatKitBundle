<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Channel\ChatChannelTrash;
use Nowo\ChatKitBundle\Contract\ChatChannelHistoryInterface;
use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatImportChannelAdvanceInterface;
use Nowo\ChatKitBundle\Contract\ChatImportedDirectChannelsInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageRevision;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\Enum\ChatRefusalReason;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Model\ChatImportedDirectDiscardResult;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPurgeHold;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReplacePolicy;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;

/**
 * 2.51 (spec 028): holds and imported content. An imported direct conversation under a hold is not discarded, a history
 * snapshot follows the hold of its channel, a restore loses nothing a hold keeps, and a discarded import (nobody ever
 * saw it) asks nothing.
 */
final class ChatHoldImportTest extends ImportTestCase
{
    protected function purgeHolds(): bool
    {
        return true;
    }

    protected function importConfig(): array
    {
        return ['replace_policy' => TestReplacePolicy::class, 'merge_batch' => 2];
    }

    public function testAHeldImportedDirectConversationIsNotDiscarded(): void
    {
        [$ana, $bob] = [$this->user('Ana'), $this->user('Bob')];
        $run         = $this->begin($ana);
        $view        = $this->importer()->upsertChannel($run, new ChatImportChannel('other_chat:T1:D1', 'mpdm', null, ChatChannelVisibility::Private, [new ChatImportMember($ana), new ChatImportMember($bob)], direct: true));
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1.0', $bob, 'evidence', 1)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $this->importer()->finish($run);
        $host    = $this->get(ChatImportedDirectChannelsInterface::class);
        $uuid    = $this->row($view->channelKey)->getUuid();
        $changes = $this->record(ChatChannelChangedEvent::class);

        $this->hold()->authors = [(string) ChatUserReferences::key($bob)];
        $result                = $host->discard($uuid);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, 0, false, ChatRefusalReason::Held], [$result->state, $result->messages, $result->isDone(), $result->reason]);
        self::assertFalse(($host->get($uuid) ?? self::fail('gone'))->discarding, 'nothing changed: the purge did not begin');
        self::assertCount(2, $this->messagesOf($view->channelKey));
        self::assertSame([], $changes->events);

        // The hold ends, the discard begins; one placed in between stops the rest.
        $this->hold()->authors = [];
        $unfinished            = $host->discard($uuid, maxBatches: 1);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, null], [$unfinished->state, $unfinished->reason], 'only out of batches: call again');
        $this->hold()->conversations = [$this->row($view->channelKey)->getConversation()->getUuid()];
        $stopped                     = $host->discard($uuid);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDING, ChatRefusalReason::Held], [$stopped->state, $stopped->reason]);
        $this->hold()->conversations = [];
        $done                        = $host->discard($uuid);
        self::assertSame([ChatImportedDirectDiscardResult::DISCARDED, null], [$done->state, $done->reason]);
        self::assertNull($host->discard($uuid)->reason, 'gone');
    }

    public function testAHistorySnapshotFollowsTheHoldOfItsChannel(): void
    {
        [$ana, $channel, $snapshot] = $this->replaced();
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_channel SET deleted_at = ? WHERE uuid = ?', [(new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), $snapshot]);

        $this->hold()->conversations = [$channel->getConversation()->getUuid()];
        self::assertSame(['channels' => 0, 'messages' => 0, 'kept' => 1], $this->get(ChatChannelTrash::class)->purge());
        $asked = $this->hold()->asked[0][1];
        self::assertSame([['conversation' => $channel->getConversation()->getUuid(), 'scope' => self::SCOPE, 'channel' => $channel->getUuid()]], $asked, 'described as the channel it belongs to');
        self::assertSame('Ana', $ana->getChatDisplayName());

        $this->hold()->conversations = [];
        self::assertSame(1, $this->get(ChatChannelTrash::class)->purge()['channels']);
    }

    /**
     * The restore drops the first export's row of a message the second export brought again: under a hold its text stays
     * with the row that stays.
     */
    public function testARestoreUnderAHoldLosesNoText(): void
    {
        [$ana, $channel, $snapshot, $edited] = $this->replaced(true);
        $this->hold()->deleted               = true;

        $this->get(ChatChannelHistoryInterface::class)->restoreHistory($ana, $channel->getUuid(), $snapshot);

        $bodies = array_map(static fn (ChatMessage $message): string => $message->getBody(), $this->messagesOf($channel->getKey()));
        self::assertNotContains('from the first export', $bodies);
        $stays = array_values(array_filter($this->messagesOf($channel->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'from the second export'))[0];
        self::assertSame(['before an edit', 'from the first export'], array_column($this->get(ChatHeldContentInterface::class)->previousTexts($stays->getUuid()), 'text'));
        self::assertNull($this->em->find(ChatMessage::class, $edited));
    }

    public function testARestoreWithoutAHoldKeepsNothing(): void
    {
        [$ana, $channel, $snapshot] = $this->replaced();
        $this->get(ChatChannelHistoryInterface::class)->restoreHistory($ana, $channel->getUuid(), $snapshot);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message_held'));
    }

    public function testADiscardedImportAsksNothing(): void
    {
        $ana                   = $this->user('Ana');
        $this->hold()->deleted = true;
        $this->hold()->authors = [(string) ChatUserReferences::key($ana)];
        $run                   = $this->begin($ana);
        $view                  = $this->upsert($run);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', $ana, 'never seen', 1)]);
        $this->importer()->discardChannel($run, $view->channelKey);

        self::assertSame([], $this->hold()->asked);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message'));
    }

    /**
     * Point 11 for a guest author.
     */
    public function testAGuestsErasureTakesTheirKeptTexts(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run, members: [new ChatImportMember($ana, ChatChannelRole::Admin)]);
        $this->importer()->upsertGuests($run, [new ChatImportGuest('U9', 'Guest')]);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', 'U9', 'zebracorn', 1)]);
        $this->importer()->sealChannel($run, $view->channelKey);
        $message = array_values(array_filter($this->messagesOf($view->channelKey), static fn (ChatMessage $row): bool => $row->getBody() === 'zebracorn'))[0];
        $guest   = $message->getGuestAuthor()?->getUuid() ?? self::fail('no guest');

        $this->hold()->deleted = true;
        $this->get(ChatService::class)->delete($ana, $message);
        self::assertSame('zebracorn', $this->get(ChatMessagingInterface::class)->heldBody($message->getUuid()));
        $counts = $this->get(ChatHeldContentInterface::class)->countsForGuest($guest);
        self::assertSame([1, 0], [$counts?->messages, $counts?->files]);

        $this->get(ChatPersonalData::class)->eraseGuest($guest);
        self::assertNull($this->get(ChatMessagingInterface::class)->heldBody($message->getUuid()));
    }

    private function hold(): TestPurgeHold
    {
        return $this->get(TestPurgeHold::class);
    }

    /**
     * A channel whose first import was replaced by a second one that brought the same message again.
     *
     * @return array{TestUser, ChatChannel, string, int} Ana, the channel, the snapshot's uuid, the first export's message id
     */
    private function replaced(bool $edited = false): array
    {
        $ana = $this->user('Ana');
        $run = $this->begin($ana);
        $this->upsert($run, 'other_chat:T1:C1', 'imported', [new ChatImportMember($ana, ChatChannelRole::Admin)]);
        $this->importer()->importMessages($run, 'other_chat:T1:C1', [self::text('m1', $ana, 'from the first export', 1)]);
        $channel = $this->row($this->importer()->sealChannel($run, 'other_chat:T1:C1')->channelKey);
        $this->importer()->finish($run);
        $first = array_values(array_filter($this->messagesOf($channel->getKey()), static fn (ChatMessage $message): bool => $message->getBody() === 'from the first export'))[0];
        if ($edited) {
            $this->em->persist(new ChatMessageRevision($first, 'before an edit', new DateTimeImmutable()));
            $this->em->flush();
        }
        $again = $this->begin($ana, 'job-2');
        $this->importer()->upsertChannel($again, new ChatImportChannel('other_chat:T1:C1', $channel->getName(), null, ChatChannelVisibility::Public, targetChannelUuid: $channel->getUuid(), nativeMode: ChatImportNativeMode::Replace));
        $this->get(ChatImportChannelAdvanceInterface::class)->advanceChannel($again, 'other_chat:T1:C1');
        $this->importer()->importMessages($again, 'other_chat:T1:C1', [self::text('m1', $ana, 'from the second export', 1)]);
        $snapshot = (string) $this->importer()->sealChannel($again, 'other_chat:T1:C1')->snapshotUuid;

        return [$ana, $this->row($channel->getKey()), $snapshot, (int) $first->getId()];
    }
}
