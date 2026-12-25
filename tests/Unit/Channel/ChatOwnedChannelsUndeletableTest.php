<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Channel;

use ArrayObject;
use DateTimeImmutable;
use LogicException;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Channel\ChatChannelUndeletableScope;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\ChatAccessPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelBatchDeletePolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelDeletePolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelDeleteRef;
use Nowo\ChatKitBundle\Contract\ChatChannelPolicyInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;

/**
 * 2.43: the undeletable marks of a channel list — one batch question (names first, no port call for them), the
 * per-row fallback of a single-only policy, fail closed (an exception, an answer that is not a list of strings, uuids
 * not asked) and the call-scoped marks (cleared after an exception, nested scopes).
 */
final class ChatOwnedChannelsUndeletableTest extends TestCase
{
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testAListAsksTheBatchPolicyOnceAndConfiguredNamesSkipThePort(): void
    {
        [$general, $ops, $dev, $qa] = $this->rows('General', 'Ops', 'Dev', 'Qa');
        $policy                     = $this->batchPolicy();
        $policy->expects(self::never())->method('isUndeletable');
        $policy->expects(self::once())->method('undeletableUuids')
            ->with(self::callback(static fn (array $refs): bool => array_map(static fn (ChatChannelDeleteRef $ref): array => [$ref->scopeKey, $ref->channelKey, $ref->channelUuid], $refs) === array_map(static fn (ChatChannel $row): array => ['org:acme', $row->getKey(), $row->getUuid()], [$ops, $dev, $qa])))
            ->willReturn([$dev->getUuid()]);

        self::assertSame([$general->getUuid() => true, $dev->getUuid() => true], $this->owned($policy)->undeletableAmong([$general, $ops, $dev, $qa]));
    }

    public function testOnlyNamedRowsOrNoDeletePolicyNeverAskThePort(): void
    {
        [$general, $ops] = $this->rows('Genera1', 'Ops');
        $policy          = $this->batchPolicy();
        $policy->expects(self::never())->method('undeletableUuids');

        self::assertSame([$general->getUuid() => true], $this->owned($policy)->undeletableAmong([$general]), 'a look-alike of a configured name');
        self::assertSame([$general->getUuid() => true], $this->owned($this->createMock(ChatChannelPolicyInterface::class))->undeletableAmong([$general, $ops]));
        self::assertSame([], $this->owned($policy)->undeletableAmong([]));
    }

    public function testTheListScopeAnswersEveryRowFromOneBatchCall(): void
    {
        [$general, $ops, $dev] = $this->rows('General', 'Ops', 'Dev');
        $policy                = $this->batchPolicy();
        $policy->expects(self::once())->method('undeletableUuids')->willReturn([$dev->getUuid()]);
        $policy->expects(self::once())->method('isUndeletable')->with('org:acme', $ops->getKey(), $ops->getUuid())->willReturn(false);
        $owned = $this->owned($policy);

        $marks = $owned->withUndeletableScope([$general, $ops, $dev], static fn (): array => array_map($owned->isUndeletable(...), [$general, $ops, $dev, $general, $ops, $dev]));

        self::assertSame([true, false, true, true, false, true], $marks);
        // Outside the scope the port is asked again (the single question, never a memo).
        self::assertFalse($owned->isUndeletable($ops));
    }

    public function testTheScopeAsksNothingUntilARowIsAskedAndNamesNeverAsk(): void
    {
        [$general, $ops] = $this->rows('General', 'Ops');
        $policy          = $this->batchPolicy();
        $policy->expects(self::never())->method('undeletableUuids');
        $policy->expects(self::never())->method('isUndeletable');
        $owned = $this->owned($policy);

        self::assertSame('built', $owned->withUndeletableScope([$general, $ops], static fn (): string => 'built'), 'a viewer who manages nothing');
        self::assertTrue($owned->withUndeletableScope([$general, $ops], static fn (): bool => $owned->isUndeletable($general)), 'a configured name answers without the port');
    }

    public function testAFailureOnTheFirstQuestionKeepsTheWholeScopeUndeletableWithoutRetry(): void
    {
        [$ops, $dev] = $this->rows('Ops', 'Dev');
        $policy      = $this->batchPolicy();
        $policy->expects(self::once())->method('undeletableUuids')->willThrowException(new RuntimeException('down'));
        $policy->expects(self::never())->method('isUndeletable');
        $owned = $this->owned($policy);

        $marks = $owned->withUndeletableScope([$ops, $dev], static fn (): array => array_map($owned->isUndeletable(...), [$ops, $dev, $ops, $dev]));

        self::assertSame([true, true, true, true], $marks);
        self::assertCount(1, $this->logger->lines);
    }

    public function testARowOutsideTheScopeAsksTheSinglePort(): void
    {
        [$ops, $outside] = $this->rows('Ops', 'Outside');
        $policy          = $this->batchPolicy();
        $policy->expects(self::never())->method('undeletableUuids');
        $policy->expects(self::once())->method('isUndeletable')->with('org:acme', $outside->getKey(), $outside->getUuid())->willReturn(true);
        $owned = $this->owned($policy);

        self::assertTrue($owned->withUndeletableScope([$ops], static fn (): bool => $owned->isUndeletable($outside)));
    }

    public function testAPolicyThatCallsBackIntoChatKitMakesOneBatchCallAndNeverRecurses(): void
    {
        [$ops, $dev, $qa] = $this->rows('Ops', 'Dev', 'Qa');
        $policy           = $this->batchPolicy();
        $policy->expects(self::never())->method('isUndeletable');
        $owned = $this->owned($policy);
        /** @var ArrayObject<string, mixed> $inner */
        $inner = new ArrayObject();
        $policy->expects(self::once())->method('undeletableUuids')->willReturnCallback(static function () use ($owned, $ops, $dev, $qa, $inner): array {
            // Re-entrant reads of the same list, and a nested list started from inside the batch call.
            $inner['ops']    = $owned->isUndeletable($ops);
            $inner['dev']    = $owned->isUndeletable($dev);
            $inner['nested'] = $owned->withUndeletableScope([$qa], static fn (): bool => $owned->isUndeletable($qa));

            return [];
        });

        $marks = $owned->withUndeletableScope([$ops, $dev], static fn (): array => [$owned->isUndeletable($ops), $owned->isUndeletable($dev)]);

        self::assertSame(['ops' => true, 'dev' => true, 'nested' => true], $inner->getArrayCopy(), 'fail closed while the batch call runs');
        self::assertSame([false, false], $marks, 'the outer answer wins');
    }

    public function testAMalformedAnswerLogsThePolicyClassButNeverThePayload(): void
    {
        [$ops]  = $this->rows('Ops');
        $policy = $this->batchPolicy();
        $policy->method('undeletableUuids')->willReturn([424242, 'payload-uuid-secret']);

        self::assertSame([$ops->getUuid() => true], $this->owned($policy)->undeletableAmong([$ops]));
        self::assertCount(1, $this->logger->lines);
        self::assertStringContainsString($policy::class, $this->logger->lines[0]);
        self::assertStringNotContainsString('424242', $this->logger->lines[0]);
        self::assertStringNotContainsString('payload-uuid-secret', $this->logger->lines[0]);
    }

    public function testASingleOnlyPolicyIsAskedPerRowWithTheSameAnswers(): void
    {
        [$general, $ops, $dev, $qa] = $this->rows('General', 'Ops', 'Dev', 'Qa');
        /** @var ArrayObject<int, string> $asked */
        $asked  = new ArrayObject();
        $policy = $this->createMockForIntersectionOfInterfaces([ChatChannelPolicyInterface::class, ChatChannelDeletePolicyInterface::class]);
        $policy->method('isUndeletable')->willReturnCallback(static function (string $scope, string $key, string $uuid) use ($asked, $dev): bool {
            $asked[] = $uuid;

            return $uuid === $dev->getUuid();
        });
        $owned = $this->owned($policy);

        self::assertSame([$general->getUuid() => true, $dev->getUuid() => true], $owned->undeletableAmong([$general, $ops, $dev, $qa]));
        self::assertSame([$ops->getUuid(), $dev->getUuid(), $qa->getUuid()], $asked->getArrayCopy(), 'once per row not matched by name');

        $asked->exchangeArray([]);
        $marks = $owned->withUndeletableScope([$general, $ops, $dev, $qa], static fn (): array => array_map($owned->isUndeletable(...), [$general, $ops, $dev, $qa]));
        self::assertSame([true, false, true, false], $marks);
        self::assertSame([$ops->getUuid(), $dev->getUuid(), $qa->getUuid()], $asked->getArrayCopy(), 'the per-row behaviour of 2.42');
    }

    public function testAFailingBatchMarksEveryRowAskedAndLogsTheClassOnly(): void
    {
        [$ops, $dev] = $this->rows('Ops', 'Dev');
        $policy      = $this->batchPolicy();
        $policy->method('undeletableUuids')->willThrowException(new RuntimeException('secret detail'));

        self::assertSame([$ops->getUuid() => true, $dev->getUuid() => true], $this->owned($policy)->undeletableAmong([$ops, $dev]));
        self::assertCount(1, $this->logger->lines);
        self::assertStringStartsWith('warning ChatKit: the channel delete policy failed', $this->logger->lines[0]);
        self::assertStringContainsString(RuntimeException::class, $this->logger->lines[0]);
        self::assertStringNotContainsString('secret detail', $this->logger->lines[0]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badAnswers(): iterable
    {
        yield 'a non-string entry' => [['x', 7]];
        yield 'not a list' => [['a' => 'x']];
        yield 'null entry' => [[null]];
    }

    #[DataProvider('badAnswers')]
    public function testABatchAnswerThatIsNotAListOfStringsFailsClosed(mixed $answer): void
    {
        [$ops, $dev] = $this->rows('Ops', 'Dev');
        $policy      = $this->batchPolicy();
        $policy->method('undeletableUuids')->willReturn($answer);

        self::assertSame([$ops->getUuid() => true, $dev->getUuid() => true], $this->owned($policy)->undeletableAmong([$ops, $dev]));
        self::assertStringStartsWith('warning ChatKit: the channel delete policy answered something else than a list of uuids', $this->logger->lines[0] ?? '');
    }

    public function testUuidsThatWereNotAskedAreIgnored(): void
    {
        [$general, $ops, $dev] = $this->rows('General', 'Ops', 'Dev');
        $policy                = $this->batchPolicy();
        $policy->method('undeletableUuids')->willReturn(['0190a1b2-0000-7000-8000-0000000000ff', $dev->getUuid(), $general->getUuid()]);
        $owned = $this->owned($policy);

        self::assertSame([$general->getUuid() => true, $dev->getUuid() => true], $owned->undeletableAmong([$general, $ops, $dev]));
        // A uuid the list did not hold stays outside the marks: the single question answers it.
        $policy->expects(self::once())->method('isUndeletable')->willReturn(false);
        $outside = $this->rows('Outside')[0];
        self::assertFalse($owned->withUndeletableScope([$ops, $dev], static fn (): bool => $owned->isUndeletable($outside)));
        self::assertSame([], $this->logger->lines);
    }

    public function testTheMarksAreClearedWhenTheListThrows(): void
    {
        [$ops]  = $this->rows('Ops');
        $policy = $this->batchPolicy();
        $policy->expects(self::once())->method('undeletableUuids')->willReturn([$ops->getUuid()]);
        $policy->expects(self::once())->method('isUndeletable')->willReturn(false);
        $owned = $this->owned($policy);

        try {
            $owned->withUndeletableScope([$ops], static function () use ($owned, $ops): never {
                self::assertTrue($owned->isUndeletable($ops));

                throw new LogicException('the list failed');
            });
        } catch (LogicException $failure) {
            self::assertSame('the list failed', $failure->getMessage());
        }

        self::assertFalse($owned->isUndeletable($ops), 'after the failed list the port is asked again');
    }

    public function testTheResolvingFlagIsPutBackWhenTheComputeClosureThrowsAndASecondScopeAsksTheBatchAgain(): void
    {
        $scope = new ChatChannelUndeletableScope();
        self::assertFalse($scope->resolving());

        try {
            $scope->resolveWith(static function () use ($scope): never {
                self::assertTrue($scope->resolving(), 'true while the batch call runs');

                throw new LogicException('the batch call failed');
            });
            self::fail('The exception must escape resolveWith().');
        } catch (LogicException $failure) {
            self::assertSame('the batch call failed', $failure->getMessage());
        }

        self::assertFalse($scope->resolving(), 'put back in the finally');
        self::assertNull($scope->marks(), 'nothing was resolved');

        // A second scope on the same ChatOwnedChannels instance asks the batch policy again (never a memo).
        [$ops, $dev] = $this->rows('Ops', 'Dev');
        $policy      = $this->batchPolicy();
        $policy->expects(self::exactly(2))->method('undeletableUuids')->willReturn([$dev->getUuid()]);
        $policy->expects(self::never())->method('isUndeletable');
        $owned = $this->owned($policy);

        self::assertSame([false, true], $owned->withUndeletableScope([$ops, $dev], static fn (): array => [$owned->isUndeletable($ops), $owned->isUndeletable($dev)]));
        self::assertSame([false, true], $owned->withUndeletableScope([$ops, $dev], static fn (): array => [$owned->isUndeletable($ops), $owned->isUndeletable($dev)]));
    }

    public function testANestedScopePutsTheOuterMarksBack(): void
    {
        [$ops, $dev] = $this->rows('Ops', 'Dev');
        $policy      = $this->batchPolicy();
        $policy->expects(self::exactly(2))->method('undeletableUuids')->willReturnCallback(static fn (array $refs): array => array_map(static fn (ChatChannelDeleteRef $ref): string => $ref->channelUuid, $refs));
        // Inside the inner list (Dev only) Ops is asked singly; outside both, Ops and Dev are asked once each.
        $single = [];
        $policy->method('isUndeletable')->willReturnCallback(static function (string $scope, string $key, string $uuid) use (&$single): bool {
            $single[] = $uuid;

            return false;
        });
        $owned = $this->owned($policy);

        $seen = $owned->withUndeletableScope([$ops], static fn (): array => [
            $owned->isUndeletable($ops),
            $owned->withUndeletableScope([$dev], static fn (): array => [$owned->isUndeletable($dev), $owned->isUndeletable($ops)]),
            $owned->isUndeletable($ops),
            $owned->isUndeletable($dev),
        ]);

        self::assertSame([true, [true, false], true, false], $seen);
        self::assertSame([$ops->getUuid(), $dev->getUuid()], $single);
        self::assertFalse($owned->isUndeletable($ops));
        self::assertFalse($owned->isUndeletable($dev));
        self::assertCount(4, $single);
    }

    public function testWithoutABatchPolicyOrRowsTheListRunsAsIs(): void
    {
        $policy = $this->batchPolicy();
        $policy->expects(self::never())->method('undeletableUuids');

        self::assertSame('built', $this->owned($policy)->withUndeletableScope([], static fn (): string => 'built'));
        self::assertSame('built', $this->owned(null)->withUndeletableScope($this->rows('Ops'), static fn (): string => 'built'));
        self::assertSame('built', $this->owned($this->createMock(ChatChannelPolicyInterface::class))->withUndeletableScope($this->rows('Ops'), static fn (): string => 'built'));
    }

    /**
     * @return ChatChannelBatchDeletePolicyInterface&ChatChannelPolicyInterface&MockObject
     */
    private function batchPolicy(): MockObject
    {
        /* @var ChatChannelPolicyInterface&ChatChannelBatchDeletePolicyInterface&MockObject */
        return $this->createMockForIntersectionOfInterfaces([ChatChannelPolicyInterface::class, ChatChannelBatchDeletePolicyInterface::class]);
    }

    private function owned(?ChatChannelPolicyInterface $policy): ChatOwnedChannels
    {
        return new ChatOwnedChannels(
            $this->createMock(ChatChannelRepository::class),
            $this->createMock(ChatChannelRuleRepository::class),
            new ChatChannelRequestMemo(),
            $this->createMock(ChatAccessPolicyInterface::class),
            true,
            'chatkit:',
            $policy,
            null,
            $this->logger,
            null,
            ['General'],
        );
    }

    /**
     * @return list<ChatChannel>
     */
    private function rows(string ...$names): array
    {
        $rows = [];
        foreach ($names as $name) {
            $rows[] = new ChatChannel(ChatConversation::channel('chatkit:' . $name), 'org:acme', $name, null, ChatChannelVisibility::Public, null, new DateTimeImmutable());
        }

        return $rows;
    }
}
