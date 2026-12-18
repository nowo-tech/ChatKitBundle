<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Channel;

use ArrayObject;
use DateTimeImmutable;
use LogicException;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Channel\ChatChannelRowMap;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

use function array_values;
use function count;

/**
 * 2.23.1: the per-request identity map of channel rows and rules (hits, misses, "not found", batches, reset, request
 * change, a row the manager no longer holds, no request).
 */
final class ChatChannelRowMapTest extends TestCase
{
    private ChatChannelRepository&MockObject $channels;

    private ChatChannelRuleRepository&MockObject $rules;

    private RequestStack $requests;

    /** @var array<int, true> Rows the manager holds */
    private array $managed = [];

    protected function setUp(): void
    {
        $this->channels = $this->createMock(ChatChannelRepository::class);
        $this->rules    = $this->createMock(ChatChannelRuleRepository::class);
        $this->requests = new RequestStack();
        $this->requests->push(new Request());
        $this->channels->method('manages')->willReturnCallback(fn (ChatChannel $row): bool => isset($this->managed[(int) $row->getId()]));
    }

    public function testAKeyIsReadOnceAndNotFoundIsKept(): void
    {
        $row = $this->row(1, 'chatkit:a');
        $this->channels->expects(self::exactly(2))->method('findOneByKey')->willReturnCallback(static fn (string $key): ?ChatChannel => $key === 'chatkit:a' ? $row : null);
        $this->channels->expects(self::never())->method('findOneByChannelUuid');
        $map = $this->map();

        self::assertSame($row, $map->byKey('chatkit:a'));
        self::assertSame($row, $map->byKey('chatkit:a'));
        self::assertNull($map->byKey('chatkit:missing'));
        self::assertNull($map->byKey('chatkit:missing'), 'a repeated miss does not query again');
        // The row read by key answers its uuid too.
        self::assertSame($row, $map->byUuid($row->getUuid()));
    }

    public function testAUuidIsReadOnceAndNotFoundIsKept(): void
    {
        $row = $this->row(1, 'chatkit:a');
        $this->channels->expects(self::exactly(2))->method('findOneByChannelUuid')->willReturnCallback(static fn (string $uuid): ?ChatChannel => $uuid === $row->getUuid() ? $row : null);
        $this->channels->expects(self::never())->method('findOneByKey');
        $map = $this->map();

        self::assertSame($row, $map->byUuid($row->getUuid()));
        self::assertSame($row, $map->byUuid($row->getUuid()));
        self::assertNull($map->byUuid('nope'));
        self::assertNull($map->byUuid('nope'));
        self::assertSame($row, $map->byKey('chatkit:a'));
    }

    public function testPrimedRowsAndTheirRulesAreReadInOneBatch(): void
    {
        $a     = $this->row(1, 'chatkit:a');
        $b     = $this->row(2, 'chatkit:b');
        $c     = $this->row(3, 'chatkit:c');
        $ruleA = ChatChannelRule::group($a, new ChatGroupRef('team', 'x'), null, new DateTimeImmutable());
        $this->channels->expects(self::never())->method('findOneByKey');
        $this->channels->expects(self::once())->method('findManyByKeys')->with(['chatkit:c', 'chatkit:none'])->willReturn(['chatkit:c' => $c]);
        $this->rules->expects(self::never())->method('rulesOf');
        $this->rules->expects(self::once())->method('rulesOfMany')->with([1, 2, 3])->willReturn([1 => [$ruleA]]);
        $map = $this->map();

        $map->prime([$a, $b]);
        $map->primeKeys(['chatkit:a', 'chatkit:c', 'chatkit:none', 'chatkit:none']);
        $map->primeKeys(['chatkit:a', 'chatkit:none']);
        self::assertSame($a, $map->byKey('chatkit:a'));
        self::assertSame($c, $map->byKey('chatkit:c'));
        self::assertNull($map->byKey('chatkit:none'));

        self::assertSame([$ruleA], $map->rulesOf($a));
        self::assertSame([], $map->rulesOf($b), 'a channel without rules is kept as such');
        self::assertSame([], $map->rulesOf($c));
        self::assertSame([$ruleA], $map->rulesOf($a));
    }

    public function testARowNotKeptYetJoinsTheNextBatch(): void
    {
        $a = $this->row(1, 'chatkit:a');
        $this->rules->expects(self::exactly(2))->method('rulesOfMany')->willReturnCallback(static fn (array $ids): array => array_values($ids) === [1] ? [] : throw new LogicException('unexpected'));
        $map = $this->map();

        self::assertSame([], $map->rulesOf($a));
        // Another instance of the same id (the manager read it again): its rules are read again.
        $again = $this->row(1, 'chatkit:a');
        self::assertSame([], $map->rulesOf($again));
        self::assertSame([], $map->rulesOf($again));
    }

    public function testResetForgetsEverything(): void
    {
        $row = $this->row(1, 'chatkit:a');
        $this->channels->expects(self::exactly(2))->method('findOneByKey')->willReturn($row);
        $this->rules->expects(self::exactly(2))->method('rulesOfMany')->willReturn([]);
        $map = $this->map();

        $map->byKey('chatkit:a');
        $map->rulesOf($row);
        $map->reset();
        $map->byKey('chatkit:a');
        $map->rulesOf($row);
    }

    public function testTheRequestMemoResetEmptiesTheMap(): void
    {
        $this->channels->expects(self::exactly(2))->method('findOneByKey')->willReturn(null);
        $map  = $this->map();
        $memo = new ChatChannelRequestMemo($this->requests, $map);

        $map->byKey('chatkit:new');
        $map->byKey('chatkit:new');
        // After a write (ChatChannelManager resets the memo): a channel created meanwhile is found.
        $memo->reset();
        $map->byKey('chatkit:new');
    }

    public function testTheRequestMemoKeepsTheAnswersOfANestedCall(): void
    {
        $memo  = new ChatChannelRequestMemo($this->requests);
        $calls = new ArrayObject();
        $inner = static function () use ($memo, $calls): string {
            return $memo->remember('inner', static function () use ($calls): string {
                $calls->append('inner');

                return 'computed ' . count($calls);
            });
        };

        self::assertSame('computed 1', $memo->remember('outer', $inner));
        self::assertSame('computed 1', $memo->remember('outer', $inner));
        self::assertSame('computed 1', $inner(), 'the inner answer remembered inside the outer computation is kept');
        self::assertCount(1, $calls);
    }

    public function testANewMainRequestStartsEmpty(): void
    {
        $this->channels->expects(self::exactly(2))->method('findOneByKey')->willReturn(null);
        $map = $this->map();

        $map->byKey('chatkit:a');
        $this->requests->pop();
        $this->requests->push(new Request());
        $map->byKey('chatkit:a');
        $map->byKey('chatkit:a');
    }

    public function testARowTheManagerNoLongerHoldsIsReadAgain(): void
    {
        $row = $this->row(1, 'chatkit:a');
        $new = $this->row(1, 'chatkit:a');
        $this->channels->expects(self::exactly(2))->method('findOneByKey')->willReturnOnConsecutiveCalls($row, $new);
        $this->rules->expects(self::exactly(2))->method('rulesOfMany')->willReturn([]);
        $this->rules->expects(self::once())->method('rulesOf')->with($row)->willReturn([]);
        $map = $this->map();

        self::assertSame($row, $map->byKey('chatkit:a'));
        self::assertSame([], $map->rulesOf($row));
        // The manager was replaced (a rollback) or cleared: the kept row and its rules are not used.
        unset($this->managed[1]);
        self::assertSame([], $map->rulesOf($row), 'read from the database, not kept');
        $this->managed[1] = true;
        self::assertSame($new, $map->byKey('chatkit:a'));
        self::assertSame([], $map->rulesOf($new));
    }

    public function testAStaleRowIsReadAgainByUuid(): void
    {
        $row = $this->row(1, 'chatkit:a');
        $this->channels->expects(self::exactly(2))->method('findOneByChannelUuid')->willReturn($row);
        $map = $this->map();

        $map->byUuid($row->getUuid());
        unset($this->managed[1]);
        $map->byUuid($row->getUuid());
    }

    public function testWithoutARequestNothingIsKept(): void
    {
        $row = $this->row(1, 'chatkit:a');
        $this->channels->expects(self::exactly(2))->method('findOneByKey')->willReturn($row);
        $this->channels->expects(self::exactly(2))->method('findOneByChannelUuid')->willReturn($row);
        $this->channels->expects(self::never())->method('findManyByKeys');
        $this->rules->expects(self::exactly(2))->method('rulesOf')->willReturn([]);
        $this->rules->expects(self::never())->method('rulesOfMany');
        $map = new ChatChannelRowMap($this->channels, $this->rules);

        $map->prime([$row]);
        $map->primeKeys(['chatkit:a']);
        $map->byKey('chatkit:a');
        $map->byKey('chatkit:a');
        $map->byUuid($row->getUuid());
        $map->byUuid($row->getUuid());
        $map->rulesOf($row);
        $map->rulesOf($row);
    }

    public function testAnUnsavedRowIsNeitherKeptNorBatched(): void
    {
        $row = $this->row(null, 'chatkit:a');
        $this->rules->expects(self::exactly(2))->method('rulesOf')->willReturn([]);
        $this->rules->expects(self::never())->method('rulesOfMany');
        $map = $this->map();

        $map->prime([$row]);
        $map->rulesOf($row);
        $map->rulesOf($row);
    }

    private function map(): ChatChannelRowMap
    {
        return new ChatChannelRowMap($this->channels, $this->rules, $this->requests);
    }

    private function row(?int $id, string $key): ChatChannel
    {
        $row = new ChatChannel(ChatConversation::channel($key), 'org:acme', 'Name ' . $key, null, ChatChannelVisibility::Public, null, new DateTimeImmutable());
        if ($id !== null) {
            (new ReflectionProperty(ChatChannel::class, 'id'))->setValue($row, $id);
            $this->managed[$id] = true;
        }

        return $row;
    }
}
