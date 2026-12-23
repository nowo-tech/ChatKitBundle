<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Card;

use LogicException;
use Nowo\ChatKitBundle\Contract\ChatCardActionBatchHandlerInterface;
use Nowo\ChatKitBundle\Contract\ChatCardActionHandlerInterface;
use Nowo\ChatKitBundle\Contract\ChatCardPreviewLineInterface;
use Nowo\ChatKitBundle\Contract\ChatCardProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatComposerActionProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatMessageMenuSlotProviderInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatCard;
use Nowo\ChatKitBundle\Model\ChatCardAction;
use Nowo\ChatKitBundle\Model\ChatCardScope;
use Nowo\ChatKitBundle\Model\ChatCardText;
use Nowo\ChatKitBundle\Model\ChatComposerAction;
use Nowo\ChatKitBundle\Model\ChatComposerScope;
use Nowo\ChatKitBundle\Model\ChatMenuSlot;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;
use UnexpectedValueException;

use function array_chunk;
use function array_filter;
use function array_keys;
use function array_slice;
use function count;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_countable;
use function preg_match;
use function preg_replace;
use function sprintf;
use function usort;

/**
 * 2.6 (spec 259): typed cards, composer action slots and message menu slots, through the tagged host providers.
 *
 * - Every provider call is isolated: a provider that throws or answers something else is logged (class and message
 *   only, never ids or texts) and treated as "deny" (canShare false, the card hidden, no action, no slot).
 * - Keys are checked once: an invalid or repeated card type is a configuration error (LogicException). Composer
 *   actions and slots with a repeated key keep the first; a slash alias that is a reference or card type, or repeated,
 *   is dropped (the action stays as a button).
 *
 * - 2.17 (Beacon spec 275 FR-017): a card's `post` / `select` actions are kept only when the card type's
 *   ChatCardActionHandlerInterface::isAllowed() says yes for this reader (a refusal or an exception drops the action), so
 *   an action the host refuses is never rendered, inline or in the dock's "More" menu, nor listed by the client API.
 *   Without a handler for the type the actions stay as rendered (the card action route answers 404 for them).
 * - 2.18 (audit ZJS-L1): a handler that implements ChatCardActionBatchHandlerInterface is asked once per type and
 *   batch of cards (allowedActions()); a failing handler is logged once per render() call.
 *
 * Stateless apart from the provider and handler maps built once from the container's immutable tagged services
 * (worker mode).
 */
final class ChatCards
{
    /** Card ids per render() call at most. */
    public const int RENDER_BATCH = 50;

    /** Composer actions offered at most. */
    public const int MAX_ACTIONS = 8;

    /** Message menu slots offered at most. */
    public const int MAX_SLOTS = 8;

    /** 2.29: characters kept of a provider's generic line. */
    public const int PREVIEW_LINE_MAX = 80;

    /**
     * 2.29: a character that shows something. Unicode counts some blank ones as letters or symbols (audit ZOC-I1): the
     * Hangul fillers and the empty Braille pattern.
     */
    private const string VISIBLE = '/(?![\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}])[\p{L}\p{N}\p{P}\p{S}]/u';

    /** @var array<string, ChatCardProviderInterface>|null */
    private ?array $byKey = null;

    /** @var array<string, ChatCardActionHandlerInterface>|null */
    private ?array $handlersByType = null;

    /**
     * @param iterable<ChatCardProviderInterface> $cardProviders The application's card providers
     * @param iterable<ChatComposerActionProviderInterface> $actionProviders The application's composer action providers
     * @param iterable<ChatMessageMenuSlotProviderInterface> $slotProviders The application's message menu slot providers
     * @param LoggerInterface|null $logger Where a failing provider is reported
     * @param iterable<ChatCardActionHandlerInterface> $actionHandlers 2.17: the application's card action handlers (the
     *                                                                 `post` / `select` actions they refuse are dropped)
     */
    public function __construct(
        #[AutowireIterator(ChatCardProviderInterface::TAG)]
        private readonly iterable $cardProviders = [],
        #[AutowireIterator(ChatComposerActionProviderInterface::TAG)]
        private readonly iterable $actionProviders = [],
        #[AutowireIterator(ChatMessageMenuSlotProviderInterface::TAG)]
        private readonly iterable $slotProviders = [],
        private readonly ?LoggerInterface $logger = null,
        #[AutowireIterator(ChatCardActionHandlerInterface::TAG)]
        private readonly iterable $actionHandlers = [],
    ) {
    }

    /**
     * Whether any card provider is registered (`me.features.cards`, the `cards` write field).
     */
    public function isEnabled(): bool
    {
        return $this->providers() !== [];
    }

    /**
     * Whether the dock needs its slot dialog: any card, composer action or message menu slot provider.
     */
    public function hasSlots(): bool
    {
        return $this->isEnabled() || $this->any($this->actionProviders) || $this->any($this->slotProviders);
    }

    /**
     * Whether any message menu slot provider is registered.
     */
    public function hasMenuSlots(): bool
    {
        return $this->any($this->slotProviders);
    }

    /**
     * Whether a type is a card type.
     *
     * @param string $type The type key
     */
    public function isCardType(string $type): bool
    {
        return isset($this->providers()[$type]);
    }

    /**
     * Whether a card type is a secret (an unknown type counts as one: never show its title).
     *
     * @param string $type The type key
     */
    public function isSecret(string $type): bool
    {
        $provider = $this->providers()[$type] ?? null;
        if ($provider === null) {
            return true;
        }
        try {
            return $provider->isSecret();
        } catch (Throwable $exception) {
            $this->failed($provider, $exception);

            return true;
        }
    }

    /**
     * 2.29: the generic line the provider of a secret card type gives instead of `chat.card_secret`, as one line of plain
     * text (the caller escapes it for HTML). Asked with the locale only, never a card.
     *
     * @param string $type The type key
     * @param string|null $locale The reader's locale; null for the current one
     *
     * @return string|null The line; null to use `chat.card_secret` (no ChatCardPreviewLineInterface, a type that is not a
     *                     secret, nothing visible, or an exception)
     */
    public function previewLine(string $type, ?string $locale = null): ?string
    {
        $provider = $this->providers()[$type] ?? null;
        if (!$provider instanceof ChatCardPreviewLineInterface || !$this->isSecret($type)) {
            return null;
        }
        try {
            $line = ChatCardText::clip((string) preg_replace('/\s+/u', ' ', $provider->previewLine($locale)), self::PREVIEW_LINE_MAX);
        } catch (Throwable $exception) {
            $this->failed($provider, $exception);

            return null;
        }

        return preg_match(self::VISIBLE, $line) === 1 ? $line : null;
    }

    /**
     * The card type keys (for the reference/card key uniqueness check).
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->providers());
    }

    /**
     * The label and icon of a card type; null for an unknown type.
     *
     * @param string $type The type key
     *
     * @return array{label: string, icon: string, secret: bool}|null
     */
    public function typeView(string $type): ?array
    {
        $provider = $this->providers()[$type] ?? null;
        if ($provider === null) {
            return null;
        }
        try {
            return ['label' => ChatCardText::clip($provider->label(), 60), 'icon' => ChatCardText::icon($provider->icon(), 'key'), 'secret' => $provider->isSecret()];
        } catch (Throwable $exception) {
            $this->failed($provider, $exception);

            return null;
        }
    }

    /**
     * Every card type with its label and icon (the dock's composer: chips and the insert check).
     *
     * @return list<array{key: string, label: string, icon: string, secret: bool}>
     */
    public function types(): array
    {
        $types = [];
        foreach ($this->keys() as $key) {
            $view = $this->typeView($key);
            if ($view !== null) {
                $types[] = ['key' => $key] + $view;
            }
        }

        return $types;
    }

    /**
     * The card scope of a person in a conversation.
     *
     * @param ChatUserInterface $user The author or reader
     * @param ChatConversation $conversation The conversation
     * @param string|null $contextKey The client API context (null on the web)
     * @param bool $api Whether the request comes through the client API
     */
    public static function scope(ChatUserInterface $user, ChatConversation $conversation, ?string $contextKey = null, bool $api = false): ChatCardScope
    {
        return new ChatCardScope($user->getChatPublicId(), $conversation->getUuid(), $conversation->getKind()->value, $conversation->isChannel() ? $conversation->getChannelKey() : null, $contextKey, $api);
    }

    /**
     * The composer / menu scope of a person in a conversation.
     *
     * @param ChatUserInterface $user The person
     * @param ChatConversation $conversation The conversation
     * @param bool $canSend Whether the person may write in it
     * @param string|null $contextKey The client API context (null on the web)
     * @param bool $api 2.35: whether the request comes through the client API
     */
    public static function composerScope(ChatUserInterface $user, ChatConversation $conversation, bool $canSend, ?string $contextKey = null, bool $api = false): ChatComposerScope
    {
        return new ChatComposerScope($user->getChatPublicId(), $conversation->getUuid(), $conversation->getKind()->value, $conversation->isChannel() ? $conversation->getChannelKey() : null, $contextKey, $canSend, $api);
    }

    /**
     * Whether the author may share the card here (deny on any failure).
     *
     * @param ChatCardScope $scope The author's scope
     * @param string $type The card type
     * @param string $id The card id
     */
    public function canShare(ChatCardScope $scope, string $type, string $id): bool
    {
        $provider = $this->providers()[$type] ?? null;
        if ($provider === null || preg_match(ChatCardText::ID_PATTERN, $id) !== 1) {
            return false;
        }
        try {
            return $provider->canShare($scope, $id) === true;
        } catch (Throwable $exception) {
            $this->failed($provider, $exception);

            return false;
        }
    }

    /**
     * The cards of one type the reader may see, batched by RENDER_BATCH; ids the provider did not answer (or answered
     * with something else) are left out. 2.17: `post` / `select` actions the type's handler refuses for the reader are
     * dropped (see the class comment).
     *
     * @param ChatCardScope $scope The reader's scope
     * @param string $type The card type
     * @param list<string> $ids The card ids
     *
     * @return array<string, ChatCard> id => card
     */
    public function render(ChatCardScope $scope, string $type, array $ids): array
    {
        $provider = $this->providers()[$type] ?? null;
        if ($provider === null || $ids === []) {
            return [];
        }
        $cards = [];
        // 2.18 (audit ZJS-L1): a failing action handler is logged once per render() call, not once per action.
        $handlerFailed = false;
        foreach (array_chunk($ids, self::RENDER_BATCH) as $chunk) {
            try {
                $found = $provider->render($scope, $chunk);
            } catch (Throwable $exception) {
                $this->failed($provider, $exception);

                continue;
            }
            $rendered = [];
            foreach ($chunk as $id) {
                // Only what was asked, matched byte for byte (numeric ids may come back as int keys).
                $card = $found[$id] ?? null;
                if ($card instanceof ChatCard) {
                    $rendered[] = [$id, $card];
                }
            }
            foreach ($this->permitted($scope, $type, $rendered, $handlerFailed) as [$id, $card]) {
                $cards[$id] = $card;
            }
        }

        return $cards;
    }

    /**
     * The composer actions offered to the writer, by order then key.
     *
     * @param ChatComposerScope $scope The writer and the conversation
     * @param list<string> $reserved Keys a slash alias may not take (reference and card types)
     *
     * @return list<array{key: string, label: string, icon: string, slash: string|null, dialogUrl: string}>
     */
    public function composerActions(ChatComposerScope $scope, array $reserved = []): array
    {
        if (!$scope->canSend) {
            return [];
        }
        /** @var list<ChatComposerAction> $actions */
        $actions = [];
        $keys    = [];
        foreach ($this->actionProviders as $provider) {
            foreach ($this->collect($provider, static fn (): iterable => $provider->actions($scope), ChatComposerAction::class) as $action) {
                if (!isset($keys[$action->key])) {
                    $keys[$action->key] = true;
                    $actions[]          = $action;
                }
            }
        }
        usort($actions, static fn (ChatComposerAction $a, ChatComposerAction $b): int => [$a->order, $a->key] <=> [$b->order, $b->key]);
        $slashes = [];
        $view    = [];
        foreach (array_slice($actions, 0, self::MAX_ACTIONS) as $action) {
            $slash = $action->slash;
            if ($slash !== null && (in_array($slash, $reserved, true) || isset($slashes[$slash]))) {
                $this->logger?->warning('Chat composer action {key}: the slash alias collides with a reference or card type or another action; it is ignored.', ['key' => $action->key]);
                $slash = null;
            }
            if ($slash !== null) {
                $slashes[$slash] = true;
            }
            $view[] = ['key' => $action->key, 'label' => $action->label, 'icon' => $action->icon, 'slash' => $slash, 'dialogUrl' => $action->dialogUrl];
        }

        return $view;
    }

    /**
     * The message menu slots offered to the reader.
     *
     * @param ChatComposerScope $scope The reader and the conversation
     *
     * @return list<array{key: string, label: string, icon: string, target: string, cardTypes: list<string>, ownOnly: bool, dialogUrl: string}>
     */
    public function menuSlots(ChatComposerScope $scope): array
    {
        $view = [];
        $keys = [];
        foreach ($this->slotProviders as $provider) {
            foreach ($this->collect($provider, static fn (): iterable => $provider->slots($scope), ChatMenuSlot::class) as $slot) {
                if (isset($keys[$slot->key]) || count($view) >= self::MAX_SLOTS) {
                    continue;
                }
                $keys[$slot->key] = true;
                $view[]           = ['key' => $slot->key, 'label' => $slot->label, 'icon' => $slot->icon, 'target' => $slot->target->value, 'cardTypes' => $slot->cardTypes, 'ownOnly' => $slot->ownOnly, 'dialogUrl' => $slot->dialogUrl];
            }
        }

        return $view;
    }

    /**
     * 2.17 (FR-017): the cards without the `post` / `select` actions the type's handler refuses for the reader (deny on
     * any failure). Links (`open`, `request_access`, `host`) are the provider's own decision and stay. 2.18 (audit
     * ZJS-L1): one allowedActions() call for the whole batch when the handler implements
     * ChatCardActionBatchHandlerInterface, isAllowed() per action otherwise; either way a failure is logged once per
     * render() call ($handlerFailed).
     *
     * @param list<array{0: string, 1: ChatCard}> $cards Card id and card, in order
     *
     * @return list<array{0: string, 1: ChatCard}>
     */
    private function permitted(ChatCardScope $scope, string $type, array $cards, bool &$handlerFailed): array
    {
        $handler = $this->actionHandlers()[$type] ?? null;
        if ($handler === null) {
            return $cards;
        }
        /** @var array<string, list<string>> $asked */
        $asked = [];
        foreach ($cards as [$id, $card]) {
            foreach ($card->actions as $action) {
                if ($action->kind->isHandled()) {
                    $asked[$id][] = $action->key;
                }
            }
        }
        if ($asked === []) {
            return $cards;
        }
        $allowed = $handler instanceof ChatCardActionBatchHandlerInterface
            ? $this->allowedInBatch($handler, $scope, $asked, $handlerFailed)
            : $this->allowedOneByOne($handler, $scope, $asked, $handlerFailed);
        $permitted = [];
        foreach ($cards as [$id, $card]) {
            $kept        = array_filter($card->actions, static fn (ChatCardAction $action): bool => !$action->kind->isHandled() || isset($allowed[$id][$action->key]));
            $permitted[] = [$id, count($kept) === count($card->actions) ? $card : new ChatCard($card->state, $card->title, $card->subtitle, $card->badge, $card->tone, $card->facts, $kept)];
        }

        return $permitted;
    }

    /**
     * isAllowed() for each asked action (an exception refuses that action).
     *
     * @param array<string, list<string>> $asked Card id => action keys
     *
     * @return array<string, array<string, true>> Card id => allowed action keys
     */
    private function allowedOneByOne(ChatCardActionHandlerInterface $handler, ChatCardScope $scope, array $asked, bool &$handlerFailed): array
    {
        $allowed = [];
        foreach ($asked as $id => $keys) {
            foreach ($keys as $key) {
                try {
                    $yes = $handler->isAllowed($scope, (string) $id, $key);
                } catch (Throwable $exception) {
                    $this->handlerFailed($handler, $exception, $handlerFailed);
                    $yes = false;
                }
                if ($yes) {
                    $allowed[$id][$key] = true;
                }
            }
        }

        return $allowed;
    }

    /**
     * One allowedActions() call; only the asked keys it lists for an asked id are kept (an exception refuses them all).
     *
     * @param array<string, list<string>> $asked Card id => action keys
     *
     * @return array<string, array<string, true>> Card id => allowed action keys
     */
    private function allowedInBatch(ChatCardActionBatchHandlerInterface $handler, ChatCardScope $scope, array $asked, bool &$handlerFailed): array
    {
        try {
            $answer = $handler->allowedActions($scope, $asked);
        } catch (Throwable $exception) {
            $this->handlerFailed($handler, $exception, $handlerFailed);

            return [];
        }
        $allowed = [];
        foreach ($asked as $id => $keys) {
            $listed = $answer[$id] ?? null;
            if (!is_array($listed)) {
                continue;
            }
            foreach ($keys as $key) {
                if (in_array($key, $listed, true)) {
                    $allowed[$id][$key] = true;
                }
            }
        }

        return $allowed;
    }

    /** Logs a failing action handler once per render() call. */
    private function handlerFailed(ChatCardActionHandlerInterface $handler, Throwable $exception, bool &$handlerFailed): void
    {
        if (!$handlerFailed) {
            $handlerFailed = true;
            $this->failed($handler, $exception);
        }
    }

    /**
     * Card action handlers by card type; an invalid or repeated type fails loudly (as in ChatCardActions).
     *
     * @return array<string, ChatCardActionHandlerInterface>
     */
    private function actionHandlers(): array
    {
        if ($this->handlersByType === null) {
            $byType = [];
            foreach ($this->actionHandlers as $handler) {
                $type = $handler->cardType();
                if (preg_match(ChatCardText::KEY_PATTERN, $type) !== 1 || isset($byType[$type])) {
                    throw new LogicException(sprintf('Chat card action handler %s: the card type "%s" is invalid or already handled.', $handler::class, $type));
                }
                $byType[$type] = $handler;
            }
            // @igor-ignore - built once from the container's immutable handler list, not per-request state.
            $this->handlersByType = $byType;
        }

        return $this->handlersByType;
    }

    /**
     * What one provider yields, all of the expected class or nothing (a wrong item or an exception fails that provider
     * only).
     *
     * @template T of object
     *
     * @param callable(): iterable<mixed> $call
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function collect(object $provider, callable $call, string $class): array
    {
        $items = [];
        try {
            foreach ($call() as $item) {
                if (!$item instanceof $class) {
                    throw new UnexpectedValueException(sprintf('Expected %s, got %s.', $class, get_debug_type($item)));
                }
                $items[] = $item;
            }
        } catch (Throwable $exception) {
            $this->failed($provider, $exception);

            return [];
        }

        return $items;
    }

    /**
     * Providers by key; an invalid or repeated key fails loudly.
     *
     * @return array<string, ChatCardProviderInterface>
     */
    private function providers(): array
    {
        if ($this->byKey === null) {
            $byKey = [];
            foreach ($this->cardProviders as $provider) {
                $key = $provider->key();
                if (preg_match(ChatCardText::KEY_PATTERN, $key) !== 1 || isset($byKey[$key])) {
                    throw new LogicException(sprintf('Chat card provider %s: the key "%s" is invalid or already taken.', $provider::class, $key));
                }
                $byKey[$key] = $provider;
            }
            // @igor-ignore - built once from the container's immutable provider list, not per-request state.
            $this->byKey = $byKey;
        }

        return $this->byKey;
    }

    /**
     * Whether a tagged iterator holds a service (counted without creating them when possible).
     *
     * @param iterable<mixed> $services
     */
    private function any(iterable $services): bool
    {
        if (is_countable($services)) {
            return count($services) > 0;
        }
        foreach ($services as $service) {
            return true;
        }

        return false;
    }

    private function failed(object $provider, Throwable $exception): void
    {
        // Class names only: a provider's message could hold ids or texts.
        $this->logger?->error('Chat card or slot provider {provider} failed ({exception}).', ['provider' => $provider::class, 'exception' => $exception::class]);
    }
}
