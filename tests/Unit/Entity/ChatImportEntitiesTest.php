<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Entity;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatImportChannel;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * 2.25 (spec 011): the import rows and the imported message factories.
 */
final class ChatImportEntitiesTest extends TestCase
{
    public function testGuestAuthor(): void
    {
        $now   = new DateTimeImmutable('2026-01-01');
        $later = new DateTimeImmutable('2026-01-02');
        $guest = new ChatGuestAuthor('org:1', 'other_chat', 'U1', 'Ana', $now);
        self::assertNull($guest->getId());
        self::assertSame(['org:1', 'other_chat', 'U1', 'Ana'], [$guest->getScopeKey(), $guest->getSource(), $guest->getExternalId(), $guest->getDisplayName()]);
        self::assertSame([$now, $now], [$guest->getCreatedAt(), $guest->getUpdatedAt()]);
        self::assertFalse($guest->rename('Ana', $later));
        self::assertTrue($guest->rename('Ana B', $later));
        self::assertSame($later, $guest->getUpdatedAt());
        $guest->erase($later);
        self::assertTrue($guest->isErased());
        self::assertSame($later, $guest->getErasedAt());
        self::assertSame(['', 'erased:' . $guest->getUuid()], [$guest->getDisplayName(), $guest->getExternalId()]);
        self::assertFalse($guest->rename('Back', $later), 'an erased guest keeps no name');
    }

    public function testRunRowsAndRefs(): void
    {
        $now = new DateTimeImmutable('2026-01-01');
        $ana = new TestUser('Ana', 'ana@example.test');
        (new ReflectionProperty(TestUser::class, 'id'))->setValue($ana, 7);
        $run = new ChatImport('org:1', 'other_chat', 'job', $ana, 'Label', $now);
        self::assertSame(['Label', ChatImport::RUNNING, false, $ana, $now, null, null, null, [], 1], [$run->getLabel(), $run->getState(), $run->isFinished(), $run->getStartedBy(), $run->getStartedAt(), $run->getFinishedAt(), $run->getLeaseOwner(), $run->getLeaseUntil(), $run->getCounts(), $run->getVersion()]);
        self::assertSame('7', $run->getStartedByReference());
        $run->finish(['messages' => 2], $now);
        self::assertSame([true, ['messages' => 2], $now], [$run->isFinished(), $run->getCounts(), $run->getFinishedAt()]);

        $conversation = ChatConversation::channel('chatkit:1');
        $channel      = new ChatChannel($conversation, 'org:1', 'general', null, ChatChannelVisibility::Public, null, $now, '0190a000-0000-7000-8000-000000000001');
        self::assertNull($channel->getImportState());
        $channel->importing(true);
        self::assertSame(ChatChannel::IMPORTING, $channel->getImportState());

        $row = new ChatImportChannel($run, $channel);
        self::assertNull($row->getId());
        self::assertNull($row->getSealedAt());
        $row->seal($now);
        self::assertSame($now, $row->getSealedAt());

        $ref = new ChatImportRef($run, 'org:1', ChatImportRef::MESSAGE, 3, 'ext', 9, $now);
        self::assertNull($ref->getId());
        (new ReflectionProperty(ChatImportRef::class, 'id'))->setValue($ref, '12');
        self::assertSame([12, $run, 'org:1', ChatImportRef::MESSAGE, 3, 'ext', 9, $now], [$ref->getId(), $ref->getImport(), $ref->getScopeKey(), $ref->getKind(), $ref->getContainerId(), $ref->getExternalId(), $ref->getTargetId(), $ref->getCreatedAt()]);
    }

    public function testAMessageHasOneAuthorKind(): void
    {
        $now          = new DateTimeImmutable('2026-01-01');
        $conversation = ChatConversation::channel('chatkit:1');
        $ana          = new TestUser('Ana', 'ana@example.test');
        $guest        = new ChatGuestAuthor('org:1', 'other_chat', 'U1', 'Guest', $now);
        try {
            ChatMessage::imported($conversation, $ana, $guest, 'x', '<p>x</p>', $now, 'other_chat', $now);
            self::fail('both');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('author_conflict', $refused->getMessage());
        }
        $placeholder = ChatMessage::importPlaceholder($conversation, $now, 'other_chat', $now);
        self::assertNull($placeholder->getAuthor());
        self::assertNull($placeholder->getGuestAuthor());
        $this->expectExceptionObject(new InvalidArgumentException('author_conflict'));
        $placeholder->fillImported($ana, $guest, 'x', '<p>x</p>', $now, null);
    }
}
