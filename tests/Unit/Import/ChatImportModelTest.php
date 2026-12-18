<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Import;

use Closure;
use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Import\ChatImportRules;
use Nowo\ChatKitBundle\Model\Import\ChatImportAuthor;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportChunkView;
use Nowo\ChatKitBundle\Model\Import\ChatImportFile;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportMember;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReaction;
use Nowo\ChatKitBundle\Model\Import\ChatImportReport;
use Nowo\ChatKitBundle\Model\Import\ChatImportRunView;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function mb_strlen;
use function str_repeat;

/**
 * 2.25 (spec 011): the import value objects and format rules.
 */
final class ChatImportModelTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(): mixed, string}>
     */
    public static function refusals(): iterable
    {
        yield 'scope' => [static fn (): mixed => new ChatImportStart('', 'other_chat', 'k'), ChatImportException::INVALID_EXTERNAL_ID];
        yield 'source' => [static fn (): mixed => new ChatImportStart('org:1', 'the source', 'k'), ChatImportException::INVALID_EXTERNAL_ID];
        yield 'run key' => [static fn (): mixed => new ChatImportStart('org:1', 'other_chat', ''), ChatImportException::INVALID_EXTERNAL_ID];
        yield 'channel key' => [static fn (): mixed => new ChatImportChannel(' C1', 'general'), ChatImportException::INVALID_EXTERNAL_ID];
        yield 'guest id' => [static fn (): mixed => new ChatImportGuest("U\u{202E}1", 'Ana'), ChatImportException::INVALID_EXTERNAL_ID];
        yield 'guest name' => [static fn (): mixed => new ChatImportGuest('U1', '   '), ChatImportException::INVALID_NAME];
        yield 'author id' => [static fn (): mixed => ChatImportAuthor::guest(str_repeat('x', 192)), ChatImportException::INVALID_EXTERNAL_ID];
        yield 'author name' => [static fn (): mixed => ChatImportAuthor::guest('U1', ''), ChatImportException::INVALID_NAME];
        yield 'message id' => [static fn (): mixed => new ChatImportMessage('', ChatImportAuthor::guest('U1'), 'x', new DateTimeImmutable()), ChatImportException::INVALID_EXTERNAL_ID];
        yield 'parent id' => [static fn (): mixed => new ChatImportMessage('1', ChatImportAuthor::guest('U1'), 'x', new DateTimeImmutable(), threadParentExternalId: "\x00"), ChatImportException::INVALID_EXTERNAL_ID];
    }

    /**
     * @param Closure(): mixed $build
     */
    #[DataProvider('refusals')]
    public function testRefusals(Closure $build, string $reason): void
    {
        try {
            $build();
            self::fail('Expected ' . $reason);
        } catch (ChatImportException $refused) {
            self::assertSame($reason, $refused->reason);
            self::assertNull($refused->retryAfterSeconds);
            self::assertSame('Chat import refused: ' . $reason, $refused->getMessage());
        }
    }

    public function testConflictCarriesItsCode(): void
    {
        $previous = new RuntimeException('cause');
        $conflict = new ChatImportException(ChatImportException::CONFLICT, 2, $previous);
        self::assertSame('Chat import refused: conflict (CONFLICT_001)', $conflict->getMessage());
        self::assertSame(2, $conflict->retryAfterSeconds);
        self::assertSame($previous, $conflict->getPrevious());
    }

    public function testValueObjects(): void
    {
        $ana   = new TestUser('Ana', 'ana@example.test');
        $start = new ChatImportStart('org:1', 'other_chat', 'job-1', $ana, 'Workspace');
        self::assertSame(['org:1', 'other_chat', 'job-1', $ana, 'Workspace'], [$start->scopeKey, $start->source, $start->runKey, $start->actor, $start->label]);

        $member  = new ChatImportMember($ana);
        $channel = new ChatImportChannel('other_chat:T1:C1', 'general', 'Topic', ChatChannelVisibility::Private, [$member], $ana, new DateTimeImmutable('2024-01-01'), true);
        self::assertSame(ChatChannelRole::Member, $member->role);
        self::assertTrue($channel->archived);
        self::assertSame([$member], $channel->members);

        $guest = ChatImportAuthor::guest('U1', "  Mar\u{0007}ía  ");
        self::assertTrue($guest->isGuest());
        self::assertSame("Mar\u{FFFD}ía", $guest->guestDisplayName);
        self::assertNull(ChatImportAuthor::guest('U1')->guestDisplayName);
        self::assertFalse(ChatImportAuthor::user($ana)->isGuest());

        $file     = new ChatImportFile('F1', '/tmp/x', 'x.png', 'image/png', 10);
        $reaction = new ChatImportReaction('👍', [$ana], 3);
        $message  = new ChatImportMessage('1.0', ChatImportAuthor::user($ana), 'Hi', new DateTimeImmutable(), null, null, [$reaction], [$file], true, $ana, [$ana]);
        self::assertSame([$file], $message->files);
        self::assertSame(3, $message->reactions[0]->unmappedCount);
        self::assertSame(10, $file->size);

        self::assertSame(2, (new ChatImportChunkView(1, 0, [], ['messages' => 2]))->count('messages'));
        self::assertSame(0, (new ChatImportChunkView(1, 0))->count('pins'));
        self::assertSame(4, (new ChatImportReport('r', ChatImportRunView::RUNNING, [], ['reactions' => 4]))->count('reactions'));
        self::assertSame(0, (new ChatImportReport('r', ChatImportRunView::FINISHED))->count('reactions'));
        $view = new ChatImportChannelView('chatkit:1', 'C1', '1', '2', 'general', ChatImportChannelView::SEALED, counts: ['pins' => 1]);
        self::assertSame([1, 0], [$view->count('pins'), $view->count('replies')]);
        self::assertFalse((new ChatImportRunView('r', ChatImportRunView::RUNNING))->resumed);
    }

    public function testRules(): void
    {
        self::assertTrue(ChatImportRules::isExternalId('other_chat:T1:C1'));
        self::assertFalse(ChatImportRules::isExternalId("\xff"));
        self::assertFalse(ChatImportRules::isExternalId('abc', 2));
        self::assertTrue(ChatImportRules::isSource('my_chat'));
        self::assertFalse(ChatImportRules::isSource('x'));
        self::assertNull(ChatImportRules::displayName("\xff"));
        self::assertSame(str_repeat('a', 80), ChatImportRules::displayName(str_repeat('a', 90)));
        self::assertNull(ChatImportRules::plain(null, 10));
        self::assertNull(ChatImportRules::plain("\xff", 10));
        self::assertNull(ChatImportRules::plain("\u{200B}", 10));
        self::assertSame('a b', ChatImportRules::plain("a\nb", 10));
        self::assertSame('abc', ChatImportRules::plain('abcdef', 3));

        self::assertSame(['short', false], ChatImportRules::shorten('short'));
        [$cut, $truncated] = ChatImportRules::shorten(str_repeat('word ', 1000));
        self::assertTrue($truncated);
        self::assertLessThanOrEqual(ChatMessage::MAX_LENGTH, mb_strlen($cut));
        self::assertStringEndsWith('word' . ChatImportRules::SHORTENED, $cut);
        [$solid] = ChatImportRules::shorten(str_repeat('x', 5000));
        self::assertSame(ChatMessage::MAX_LENGTH, mb_strlen($solid));
    }
}
