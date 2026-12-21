<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Card;

use ArrayIterator;
use LogicException;
use Nowo\ChatKitBundle\Card\ChatCards;
use Nowo\ChatKitBundle\Contract\ChatCardActionBatchHandlerInterface;
use Nowo\ChatKitBundle\Contract\ChatCardActionHandlerInterface;
use Nowo\ChatKitBundle\Contract\ChatCardPreviewLineInterface;
use Nowo\ChatKitBundle\Contract\ChatCardProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatComposerActionProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatMessageMenuSlotProviderInterface;
use Nowo\ChatKitBundle\Enum\ChatCardActionKind;
use Nowo\ChatKitBundle\Enum\ChatCardState;
use Nowo\ChatKitBundle\Enum\ChatMenuSlotTarget;
use Nowo\ChatKitBundle\Model\ChatCard;
use Nowo\ChatKitBundle\Model\ChatCardAction;
use Nowo\ChatKitBundle\Model\ChatCardActionResult;
use Nowo\ChatKitBundle\Model\ChatCardFact;
use Nowo\ChatKitBundle\Model\ChatCardScope;
use Nowo\ChatKitBundle\Model\ChatComposerAction;
use Nowo\ChatKitBundle\Model\ChatComposerScope;
use Nowo\ChatKitBundle\Model\ChatMenuSlot;
use Nowo\ChatKitBundle\Tests\Support\Card\FlakyCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_column;
use function array_map;
use function array_slice;
use function json_encode;
use function mb_strlen;
use function range;
use function str_repeat;
use function str_replace;

use const JSON_THROW_ON_ERROR;

/**
 * 2.6 (spec 259): ChatCards isolates every provider (a failure denies and is logged without ids or texts), keeps keys
 * unique, batches renders and keeps only what was asked.
 */
final class ChatCardsTest extends TestCase
{
    public function testEmptyServiceOffersNothing(): void
    {
        $cards = new ChatCards();
        self::assertFalse($cards->isEnabled());
        self::assertFalse($cards->hasSlots());
        self::assertFalse($cards->hasMenuSlots());
        self::assertFalse($cards->isCardType('vault_item'));
        self::assertTrue($cards->isSecret('vault_item'), 'an unknown type counts as a secret');
        self::assertNull($cards->typeView('vault_item'));
        self::assertSame([], $cards->types());
        self::assertFalse($cards->canShare(self::scope(), 'vault_item', 'v1'));
        self::assertSame([], $cards->render(self::scope(), 'vault_item', ['v1']));
        self::assertSame([], $cards->composerActions(self::composer()));
        self::assertSame([], $cards->menuSlots(self::composer()));
        // Generators (not countable) are walked.
        $lazy = new ChatCards(self::lazy([]), self::lazy([self::actions([])]), self::lazy([]));
        self::assertTrue($lazy->hasSlots());
        self::assertFalse((new ChatCards(self::lazy([]), self::lazy([]), self::lazy([])))->hasSlots());
    }

    public function testRenderBatchesKeepsAskedIdsAndDeniesOnFailure(): void
    {
        $provider = self::provider('vault_item');
        $logger   = new RecordingLogger();
        $cards    = new ChatCards([$provider], [], [], $logger);
        self::assertTrue($cards->isEnabled());
        self::assertTrue($cards->hasSlots());
        self::assertSame(['vault_item'], $cards->keys());
        self::assertSame([['key' => 'vault_item', 'label' => 'Vault item', 'icon' => 'key', 'secret' => true]], $cards->types());

        $ids      = array_map('strval', range(1, 120));
        $rendered = $cards->render(self::scope(), 'vault_item', $ids);
        self::assertCount(119, $rendered, 'an answer that is not a card is left out');
        self::assertArrayNotHasKey('1', $rendered);
        self::assertInstanceOf(ChatCard::class, $rendered['120'] ?? null, 'int keys match the asked string ids');
        self::assertSame([50, 50, 20], array_map('count', $provider->batches));
        self::assertArrayNotHasKey('zz', $rendered, 'only what was asked');
        self::assertSame([], $cards->render(self::scope(), 'vault_item', []));
        self::assertSame([], $cards->render(self::scope(), 'other', ['1']));

        self::assertTrue($cards->canShare(self::scope(), 'vault_item', 'v1'));
        self::assertFalse($cards->canShare(self::scope(), 'vault_item', 'bad id'), 'a malformed id is never asked');
        self::assertFalse($cards->canShare(self::scope(), 'note', 'v1'));

        $provider->fail = true;
        self::assertFalse($cards->canShare(self::scope(), 'vault_item', 'v1'));
        self::assertSame([], $cards->render(self::scope(), 'vault_item', ['v1']));
        self::assertTrue($cards->isSecret('vault_item'));
        self::assertNull($cards->typeView('vault_item'));
        self::assertSame([], $cards->types());
        self::assertNotSame([], $logger->lines);
        self::assertStringNotContainsString('v1', json_encode($logger->lines, JSON_THROW_ON_ERROR), 'no id in the log');
    }

    public function testInvalidOrRepeatedCardKeysFailLoudly(): void
    {
        foreach ([[self::provider('Bad Key')], [self::provider('vault_item'), self::provider('vault_item')]] as $providers) {
            try {
                (new ChatCards($providers))->isEnabled();
                self::fail('a broken provider list must fail');
            } catch (LogicException $exception) {
                self::assertStringContainsString('is invalid or already taken', $exception->getMessage());
            }
        }
    }

    public function testComposerActionsAndMenuSlots(): void
    {
        $logger  = new RecordingLogger();
        $actions = self::actions([
            new ChatComposerAction('b', 'B', 'key', '/b', 'task', 2),
            new ChatComposerAction('a', 'A', 'key', '/a', 'secret', 1),
            new ChatComposerAction('c', 'C', 'key', '/c', 'secret', 3),
            new ChatComposerAction('a', 'Again', 'key', '/a2'),
        ]);
        $broken = new class implements ChatComposerActionProviderInterface {
            public function actions(ChatComposerScope $scope): iterable
            {
                // @phpstan-ignore generator.valueType (a wrong item, on purpose)
                yield 'not an action';
            }
        };
        $many  = self::actions(array_map(static fn (int $i): ChatComposerAction => new ChatComposerAction('m' . $i, 'M', 'key', '/m', null, 10 + $i), range(1, 10)));
        $cards = new ChatCards([], [$actions, $broken, $many], [], $logger);
        $view  = $cards->composerActions(self::composer(), ['task']);
        self::assertSame(['a', 'b', 'c', 'm1', 'm2', 'm3', 'm4', 'm5'], array_column($view, 'key'), 'by order, at most MAX_ACTIONS');
        self::assertSame(['secret', null, null], array_column(array_slice($view, 0, 3), 'slash'), 'a reserved or repeated slash is dropped');
        self::assertSame([], $cards->composerActions(new ChatComposerScope('u', 'c', 'channel', null, null, false)), 'nothing to a reader');
        self::assertNotSame([], $logger->lines);

        $slots = new class implements ChatMessageMenuSlotProviderInterface {
            public function slots(ChatComposerScope $scope): iterable
            {
                foreach (range(1, 10) as $i) {
                    yield new ChatMenuSlot('s' . $i, 'S', 'bad icon', ChatMenuSlotTarget::Message, '/s');
                }
                yield new ChatMenuSlot('s1', 'Again', 'key', ChatMenuSlotTarget::Message, '/s');
            }
        };
        $failing = new class implements ChatMessageMenuSlotProviderInterface {
            public function slots(ChatComposerScope $scope): iterable
            {
                throw new RuntimeException('boom');
            }
        };
        $cards = new ChatCards([], [], [$failing, $slots]);
        self::assertTrue($cards->hasMenuSlots());
        $menu = $cards->menuSlots(self::composer());
        self::assertCount(ChatCards::MAX_SLOTS, $menu);
        self::assertSame(['key' => 's1', 'label' => 'S', 'icon' => 'key', 'target' => 'message', 'cardTypes' => [], 'ownOnly' => false, 'dialogUrl' => '/s'], $menu[0]);
    }

    public function testRenderDropsTheHandledActionsTheHostRefuses(): void
    {
        // 2.17 (Beacon spec 275 FR-017): each of the five actions is asked of isAllowed() for this reader; a `post` or
        // `select` it refuses (or that throws) is dropped, links stay, a type without a handler is left as rendered.
        $actions = [
            ChatCardAction::post('resolve', 'Resolve'),
            ChatCardAction::post('archive', 'Archive'),
            ChatCardAction::select('assign', 'Assign'),
            ChatCardAction::post('analyze', 'Analyze with AI'),
            new ChatCardAction('open', 'Open issue', ChatCardActionKind::Open, '/issues/1'),
            ChatCardAction::post('escalate', 'Escalate'),
        ];
        $provider = self::fixed('issue', $actions);
        $handler  = self::handler('issue', ['archive' => false, 'analyze' => 'throw']);
        $logger   = new RecordingLogger();
        $cards    = new ChatCards([$provider, self::fixed('note', $actions)], [], [], $logger, [$handler]);

        $card = $cards->render(self::scope(), 'issue', ['i1'])['i1'] ?? null;
        self::assertInstanceOf(ChatCard::class, $card);
        self::assertSame(['resolve', 'assign', 'open'], array_map(static fn (ChatCardAction $action): string => $action->key, $card->actions));
        self::assertSame([['u1', 'i1', 'resolve'], ['u1', 'i1', 'archive'], ['u1', 'i1', 'assign'], ['u1', 'i1', 'analyze']], $handler->asked, 'the five kept by the cap, links not asked');
        self::assertSame(['Title', 'Sub', 'Badge', 'danger', 'open'], [$card->title, $card->subtitle, $card->badge, $card->tone, $card->state->value]);
        self::assertCount(1, $card->facts);
        self::assertStringContainsString('RuntimeException', json_encode($logger->lines, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('i1', json_encode($logger->lines, JSON_THROW_ON_ERROR), 'no id in the log');

        // Nothing refused: the very same card. A type without a handler: as rendered (the action route answers 404).
        $all  = self::handler('issue', []);
        $same = new ChatCards([$provider], [], [], null, self::lazy([$all]));
        self::assertSame(['resolve', 'archive', 'assign', 'analyze', 'open'], array_map(static fn (ChatCardAction $action): string => $action->key, ($same->render(self::scope(), 'issue', ['i1'])['i1'] ?? self::fail())->actions));
        $note = $cards->render(self::scope(), 'note', ['n1'])['n1'] ?? self::fail();
        self::assertCount(ChatCard::MAX_ACTIONS, $note->actions);

        // Every handled action refused: only the link is left.
        $none = new ChatCards([$provider], [], [], null, [self::handler('issue', ['resolve' => false, 'archive' => false, 'assign' => false, 'analyze' => false])]);
        self::assertSame(['open'], array_map(static fn (ChatCardAction $action): string => $action->key, ($none->render(self::scope(), 'issue', ['i1'])['i1'] ?? self::fail())->actions));
    }

    public function testAFailingHandlerIsLoggedOncePerRender(): void
    {
        // 2.18 (audit ZJS-L1): two cards, two throwing actions each: every action is still refused, one log line.
        $actions = [ChatCardAction::post('resolve', 'Resolve'), ChatCardAction::post('archive', 'Archive'), ChatCardAction::post('analyze', 'Analyze')];
        $handler = self::handler('issue', ['resolve' => 'throw', 'archive' => 'throw']);
        $logger  = new RecordingLogger();
        $cards   = new ChatCards([self::fixed('issue', $actions)], [], [], $logger, [$handler]);

        $rendered = $cards->render(self::scope(), 'issue', ['i1', 'i2']);
        foreach (['i1', 'i2'] as $id) {
            self::assertSame(['analyze'], array_map(static fn (ChatCardAction $action): string => $action->key, ($rendered[$id] ?? self::fail())->actions));
        }
        self::assertCount(6, $handler->asked);
        self::assertCount(1, $logger->lines);
        // A second render (another request) logs again: no state is kept between calls.
        $cards->render(self::scope(), 'issue', ['i1']);
        self::assertCount(2, $logger->lines);
    }

    public function testABatchHandlerIsAskedOncePerBatch(): void
    {
        // 2.18 (audit ZJS-L1): one allowedActions() call per type and batch; only the listed keys of an asked id stay.
        $actions = [ChatCardAction::post('resolve', 'Resolve'), ChatCardAction::select('assign', 'Assign'), new ChatCardAction('open', 'Open', ChatCardActionKind::Open, '/issues/1')];
        $handler = self::batchHandler('issue', [
            'i1'    => ['assign', 'unknown'],
            '7'     => ['resolve', 'assign'],
            'i3'    => 'not a list',
            'other' => ['resolve'],
        ]);
        $cards = new ChatCards([self::fixed('issue', $actions), self::fixed('link', [new ChatCardAction('open', 'Open', ChatCardActionKind::Open, '/x')])], [], [], null, [$handler, self::batchHandler('link', [])]);

        $rendered = $cards->render(self::scope(), 'issue', ['i1', '7', 'i3', 'i4']);
        $keys     = array_map(static fn (ChatCard $card): array => array_map(static fn (ChatCardAction $action): string => $action->key, $card->actions), $rendered);
        self::assertSame(['i1' => ['assign', 'open'], 7 => ['resolve', 'assign', 'open'], 'i3' => ['open'], 'i4' => ['open']], $keys);
        self::assertSame([['u1', ['i1' => ['resolve', 'assign'], 7 => ['resolve', 'assign'], 'i3' => ['resolve', 'assign'], 'i4' => ['resolve', 'assign']]]], $handler->batches);
        self::assertSame([], $handler->asked, 'isAllowed() is not asked at render time');

        // Cards with links only: the handler is not asked at all.
        $links = self::batchHandler('link', []);
        (new ChatCards([self::fixed('link', [new ChatCardAction('open', 'Open', ChatCardActionKind::Open, '/x')])], [], [], null, [$links]))->render(self::scope(), 'link', ['l1']);
        self::assertSame([], $links->batches);

        // More ids than RENDER_BATCH: one call per batch.
        $many = self::batchHandler('issue', []);
        (new ChatCards([self::fixed('issue', $actions)], [], [], null, [$many]))->render(self::scope(), 'issue', array_map(static fn (int $n): string => 'i' . $n, range(1, ChatCards::RENDER_BATCH + 1)));
        self::assertCount(2, $many->batches);

        // A throwing batch: every handled action refused, logged once without ids.
        $logger  = new RecordingLogger();
        $broken  = self::batchHandler('issue', [], true);
        $refused = (new ChatCards([self::fixed('issue', $actions)], [], [], $logger, [$broken]))->render(self::scope(), 'issue', array_map(static fn (int $n): string => 'i' . $n, range(1, ChatCards::RENDER_BATCH + 1)));
        self::assertSame(['open'], array_map(static fn (ChatCardAction $action): string => $action->key, ($refused['i1'] ?? self::fail())->actions));
        self::assertCount(1, $logger->lines);
        self::assertStringNotContainsString('i1', json_encode($logger->lines, JSON_THROW_ON_ERROR));
    }

    public function testInvalidOrRepeatedHandlerTypesFailLoudly(): void
    {
        $provider = self::fixed('issue', [ChatCardAction::post('resolve', 'Resolve')]);
        foreach ([[self::handler('Bad Type', [])], [self::handler('issue', []), self::handler('issue', [])]] as $handlers) {
            try {
                (new ChatCards([$provider], [], [], null, $handlers))->render(self::scope(), 'issue', ['i1']);
                self::fail('a broken handler list must fail');
            } catch (LogicException $exception) {
                self::assertStringContainsString('is invalid or already handled', $exception->getMessage());
            }
        }
    }

    public function testAPreviewLineIsOneShortPlainLineOrNothing(): void
    {
        $logger = new RecordingLogger();
        $line   = static fn (string $text, bool $secret = true, ?RuntimeException $failure = null): ?string => (new ChatCards([self::lined($text, $secret, $failure)], [], [], $logger))->previewLine('issue', 'es');

        self::assertSame('🚨 Issue alert (es)', $line('🚨 Issue alert (%s)'), 'asked in the reader\'s language');
        self::assertSame('Issue alert, second line', $line("  Issue\r\n\talert,\n\n second\u{2028}line "));
        self::assertSame('<b>Issue</b> & *alert*', $line('<b>Issue</b> & *alert*'), 'plain text: the caller escapes it');
        self::assertSame('Issue alert', $line("Issue\u{202E}alert\u{200B}"), 'no bidirectional or invisible character');
        self::assertSame(ChatCards::PREVIEW_LINE_MAX, mb_strlen((string) $line(str_repeat('é', 500))));
        foreach (['', " \n ", "\u{200D}\u{FE0F}", "\xC3\x28", "\u{2800}", "\u{3164}", "\u{115F}\u{1160} \u{FFA0}\u{034F}"] as $nothing) {
            self::assertNull($line($nothing));
        }
        self::assertSame("\u{2800}Issue alert", $line("\u{2800}Issue alert"), 'only a line of blanks is nothing');
        self::assertNull($line('Issue alert', false), 'only a secret type has a generic line');
        self::assertSame([], $logger->lines);

        self::assertNull($line('x', true, new RuntimeException('Checkout is down')));
        self::assertCount(1, $logger->lines);
        self::assertStringNotContainsString('Checkout', $logger->lines[0], 'class names only');

        $cards = new ChatCards([self::provider('vault_item')]);
        self::assertNull($cards->previewLine('vault_item'), 'no contract');
        self::assertNull($cards->previewLine('unknown'));
    }

    public function testScopes(): void
    {
        $scope = new ChatCardScope('u1', 'c1', 'channel', 'acme', 'ctx', true);
        self::assertSame("u1\nc1\nctx\n1", $scope->key());
        self::assertSame("u1\nc1\n\n0", (new ChatCardScope('u1', 'c1', 'direct'))->key());
    }

    private static function scope(): ChatCardScope
    {
        return new ChatCardScope('u1', 'c1', 'direct');
    }

    /**
     * A provider with a generic line (`%s` is the locale asked), or one that throws.
     */
    private static function lined(string $line, bool $secret, ?RuntimeException $failure): ChatCardPreviewLineInterface
    {
        return new class($line, $secret, $failure) implements ChatCardPreviewLineInterface {
            public function __construct(private readonly string $line, private readonly bool $secret, private readonly ?RuntimeException $failure)
            {
            }

            public function key(): string
            {
                return 'issue';
            }

            public function label(): string
            {
                return 'Issue';
            }

            public function icon(): string
            {
                return 'bell';
            }

            public function isSecret(): bool
            {
                return $this->secret;
            }

            public function canShare(ChatCardScope $authorScope, string $id): bool
            {
                return true;
            }

            public function render(ChatCardScope $readerScope, array $ids): array
            {
                return [];
            }

            public function previewLine(?string $locale = null): string
            {
                if ($this->failure instanceof RuntimeException) {
                    throw $this->failure;
                }

                return str_replace('%s', $locale ?? '', $this->line);
            }
        };
    }

    /**
     * A provider rendering every asked id with the same actions.
     *
     * @param list<ChatCardAction> $actions
     */
    private static function fixed(string $type, array $actions): ChatCardProviderInterface
    {
        return new class($type, $actions) implements ChatCardProviderInterface {
            /**
             * @param list<ChatCardAction> $actions
             */
            public function __construct(private readonly string $type, private readonly array $actions)
            {
            }

            public function key(): string
            {
                return $this->type;
            }

            public function label(): string
            {
                return 'Issue';
            }

            public function icon(): string
            {
                return 'bell';
            }

            public function isSecret(): bool
            {
                return false;
            }

            public function canShare(ChatCardScope $authorScope, string $id): bool
            {
                return true;
            }

            public function render(ChatCardScope $readerScope, array $ids): array
            {
                $cards = [];
                foreach ($ids as $id) {
                    $cards[$id] = new ChatCard(ChatCardState::Open, 'Title', 'Sub', 'Badge', 'danger', [new ChatCardFact('Status', 'open')], $this->actions);
                }

                return $cards;
            }
        };
    }

    /**
     * A handler answering isAllowed() per action key (missing: allowed; `throw`: an exception), recording each question.
     *
     * @param array<string, bool|string> $answers
     *
     * @return ChatCardActionHandlerInterface&object{asked: list<array{string, string, string}>}
     */
    private static function handler(string $type, array $answers): ChatCardActionHandlerInterface
    {
        return new class($type, $answers) implements ChatCardActionHandlerInterface {
            /** @var list<array{string, string, string}> */
            public array $asked = [];

            /**
             * @param array<string, bool|string> $answers
             */
            public function __construct(private readonly string $type, private readonly array $answers)
            {
            }

            public function cardType(): string
            {
                return $this->type;
            }

            public function isAllowed(ChatCardScope $scope, string $id, string $action): bool
            {
                $this->asked[] = [$scope->viewerPublicId, $id, $action];
                $answer        = $this->answers[$action] ?? true;
                if ($answer === 'throw') {
                    throw new RuntimeException('tracker down for ' . $id);
                }

                return $answer === true;
            }

            public function options(ChatCardScope $scope, string $id, string $action): iterable
            {
                return [];
            }

            public function handle(ChatCardScope $scope, string $id, string $action, ?string $value): ChatCardActionResult
            {
                return new ChatCardActionResult('');
            }
        };
    }

    /**
     * A batch handler answering allowedActions() from a fixed map (or throwing), recording each batch.
     *
     * @param array<array-key, mixed> $answer
     *
     * @return ChatCardActionBatchHandlerInterface&object{asked: list<array{string, string, string}>, batches: list<array{string, array<string, list<string>>}>}
     */
    private static function batchHandler(string $type, array $answer, bool $throw = false): ChatCardActionBatchHandlerInterface
    {
        return new class($type, $answer, $throw) implements ChatCardActionBatchHandlerInterface {
            /** @var list<array{string, string, string}> */
            public array $asked = [];

            /** @var list<array{string, array<string, list<string>>}> */
            public array $batches = [];

            /**
             * @param array<array-key, mixed> $answer
             */
            public function __construct(private readonly string $type, private readonly array $answer, private readonly bool $throw)
            {
            }

            public function cardType(): string
            {
                return $this->type;
            }

            public function isAllowed(ChatCardScope $scope, string $id, string $action): bool
            {
                $this->asked[] = [$scope->viewerPublicId, $id, $action];

                return false;
            }

            public function allowedActions(ChatCardScope $scope, array $actions): array
            {
                $this->batches[] = [$scope->viewerPublicId, $actions];
                if ($this->throw) {
                    throw new RuntimeException('tracker down for i1');
                }

                return $this->answer;
            }

            public function options(ChatCardScope $scope, string $id, string $action): iterable
            {
                return [];
            }

            public function handle(ChatCardScope $scope, string $id, string $action, ?string $value): ChatCardActionResult
            {
                return new ChatCardActionResult('');
            }
        };
    }

    private static function composer(): ChatComposerScope
    {
        return new ChatComposerScope('u1', 'c1', 'direct');
    }

    /**
     * @template T of object
     *
     * @param list<T> $services
     *
     * @return iterable<T>
     */
    private static function lazy(array $services): iterable
    {
        yield from new ArrayIterator($services);
    }

    /**
     * @param list<ChatComposerAction> $actions
     */
    private static function actions(array $actions): ChatComposerActionProviderInterface
    {
        return new class($actions) implements ChatComposerActionProviderInterface {
            /**
             * @param list<ChatComposerAction> $list
             */
            public function __construct(private readonly array $list)
            {
            }

            public function actions(ChatComposerScope $scope): iterable
            {
                return $this->list;
            }
        };
    }

    private static function provider(string $key): FlakyCardProvider
    {
        return new FlakyCardProvider($key);
    }
}
