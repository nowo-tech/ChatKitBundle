<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Card;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Contract\ChatCardActionHandlerInterface;
use Nowo\ChatKitBundle\Contract\ChatCardUpdatesInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatCardActionKind;
use Nowo\ChatKitBundle\Model\ChatCard;
use Nowo\ChatKitBundle\Model\ChatCardActionOption;
use Nowo\ChatKitBundle\Model\ChatCardActionResult;
use Nowo\ChatKitBundle\Model\ChatCardScope;
use Nowo\ChatKitBundle\Model\ChatCardText;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatIdempotencyConflict;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;
use UnexpectedValueException;

use function count;
use function get_debug_type;
use function in_array;
use function preg_match;
use function sprintf;

/**
 * 2.16 (Beacon spec 275): the `post` and `select` actions of typed cards, run by the host's ChatCardActionHandlerInterface
 * (one per card type). The caller (the dock route) has already checked that the person may read the conversation and
 * found the message in it; this service checks the rest, deny by default:
 *
 * 1. a handler exists for the type and the message (not deleted) holds the exact card token outside code (`not_found`);
 * 2. the card as rendered for this person **now** offers the action with that kind (`card_action_forbidden`), so per
 *    viewer rendering decides what may be done, exactly as what may be seen;
 * 3. the handler's isAllowed() (`card_action_forbidden`; an exception counts as a refusal);
 * 4. `select`: the value is one of the options() given to this person now; `post`: no value (`card_action_invalid_value`).
 *
 * The run is idempotent under an `Idempotency-Key` (ChatIdempotency: the same key again answers without a second host
 * call; concurrent requests with one key run it once). After a run every reader's card is rendered again
 * (ChatCardUpdatesInterface::changed()). Stateless apart from the handler map built once from the container's immutable
 * tagged services (FrankenPHP worker mode).
 */
final class ChatCardActions
{
    /** Options of a `select` kept at most. */
    public const int MAX_OPTIONS = 100;

    /** Error: no such card on that message, or no handler for its type. */
    public const string NOT_FOUND = 'not_found';

    /** Error: the card does not offer the action to this person, or the handler refused it. */
    public const string FORBIDDEN = 'card_action_forbidden';

    /** Error: the value is not one of the options (or a `post` got one). */
    public const string INVALID_VALUE = 'card_action_invalid_value';

    /** Error: the handler failed (nothing of ChatKit's is kept). */
    public const string FAILED = 'card_action_failed';

    /** @var array<string, ChatCardActionHandlerInterface>|null */
    private ?array $byType = null;

    private readonly TransactionRunnerInterface $transactions;

    /**
     * @param ChatCards $cards Renders the card for the person
     * @param ChatReferences $references The exact card tokens of a body
     * @param ChatIdempotency $idempotency `Idempotency-Key` claims
     * @param ChatCardUpdatesInterface $updates Renders the card again for every reader
     * @param EntityManagerInterface $entityManager ChatKit's manager (the key claim)
     * @param iterable<ChatCardActionHandlerInterface> $handlers The host's handlers
     * @param TransactionRunnerInterface|null $transactions ChatKit's runner; null uses the default one
     * @param LoggerInterface|null $logger Where a failing handler is reported (class names only)
     */
    public function __construct(
        private readonly ChatCards $cards,
        private readonly ChatReferences $references,
        private readonly ChatIdempotency $idempotency,
        private readonly ChatCardUpdatesInterface $updates,
        private readonly EntityManagerInterface $entityManager,
        #[AutowireIterator(ChatCardActionHandlerInterface::TAG)]
        private readonly iterable $handlers = [],
        ?TransactionRunnerInterface $transactions = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * Whether any handler is registered (the dock wires the buttons only then).
     */
    public function isEnabled(): bool
    {
        return $this->handlers() !== [];
    }

    /**
     * The options of a `select` action for the person, after the same checks as run().
     *
     * @param ChatUserInterface $user The person
     * @param ChatMessage $message A message of a conversation the person may read
     * @param string $type The card type
     * @param string $id The card id
     * @param string $action The action key
     * @param string|null $contextKey The client API context (null on the web)
     * @param bool $api Whether the request comes through the client API
     *
     * @throws ChatCardActionRefused `not_found` or `card_action_forbidden`
     *
     * @return list<ChatCardActionOption>
     */
    public function options(ChatUserInterface $user, ChatMessage $message, string $type, string $id, string $action, ?string $contextKey = null, bool $api = false): array
    {
        return $this->selectOptions($user, $message, $type, $id, $action, $contextKey, $api)['options'];
    }

    /**
     * 2.30 (client API): options() and whether the handler offered more than MAX_OPTIONS distinct values.
     *
     * @param ChatUserInterface $user The person
     * @param ChatMessage $message A message of a conversation the person may read
     * @param string $type The card type
     * @param string $id The card id
     * @param string $action The action key
     * @param string|null $contextKey The client API context (null on the web)
     * @param bool $api Whether the request comes through the client API
     *
     * @throws ChatCardActionRefused `not_found` or `card_action_forbidden`
     *
     * @return array{options: list<ChatCardActionOption>, truncated: bool}
     */
    public function selectOptions(ChatUserInterface $user, ChatMessage $message, string $type, string $id, string $action, ?string $contextKey = null, bool $api = false): array
    {
        [$handler, $scope]     = $this->check($user, $message, $type, $id, $action, ChatCardActionKind::Select, $contextKey, $api);
        [$options, $truncated] = $this->optionsOf($handler, $scope, $id, $action);

        return ['options' => $options, 'truncated' => $truncated];
    }

    /**
     * 2.30: whether a handler runs the actions of the card type (a `post` / `select` action of another type is never run).
     *
     * @param string $type The card type
     */
    public function handles(string $type): bool
    {
        return isset($this->handlers()[$type]);
    }

    /**
     * Runs the action for the person.
     *
     * @param ChatUserInterface $user The person
     * @param ChatMessage $message A message of a conversation the person may read
     * @param string $type The card type
     * @param string $id The card id
     * @param string $action The action key
     * @param string|null $value The chosen option (`select`); null for `post`
     * @param string|null $key A valid `Idempotency-Key` (ChatIdempotency::isValidKey()); null runs without one
     * @param string|null $contextKey The client API context (null on the web)
     * @param bool $api Whether the request comes through the client API
     *
     * @throws ChatCardActionRefused `not_found`, `card_action_forbidden`, `card_action_invalid_value` or `card_action_failed`
     * @throws InvalidArgumentException `idempotency_mismatch` when the key was used for another request
     *
     * @return array{notice: string, replayed: bool} The handler's notice (empty on a replay) and whether an earlier request with the key ran it
     */
    public function run(ChatUserInterface $user, ChatMessage $message, string $type, string $id, string $action, ?string $value, ?string $key = null, ?string $contextKey = null, bool $api = false): array
    {
        $kind = $value === null ? ChatCardActionKind::Post : ChatCardActionKind::Select;
        $hash = ChatIdempotency::hash(['card_action', $message->getUuid(), $type, $id, $action, $value]);
        // Audit ZJK-2: a retry of a request that already ran answers its replay before the card is checked again (the
        // card may have changed since, e.g. resolved: no "forbidden" for the second click of a double submit). The caller
        // has already passed the conversation's 404 gate.
        if ($key !== null && $this->idempotency->hasRun($user, $key, $hash)) {
            return ['notice' => '', 'replayed' => true];
        }
        [$handler, $scope] = $this->check($user, $message, $type, $id, $action, $kind, $contextKey, $api);
        if ($value !== null && !$this->isOffered($this->optionsOf($handler, $scope, $id, $action)[0], $value)) {
            throw new ChatCardActionRefused(self::INVALID_VALUE);
        }
        $call = function () use ($handler, $scope, $id, $action, $value): ChatCardActionResult {
            try {
                $result = $handler->handle($scope, $id, $action, $value);
            } catch (Throwable $exception) {
                $this->failed($handler, $exception);

                throw new ChatCardActionRefused(self::FAILED, $exception);
            }

            return $result;
        };
        if ($key === null) {
            $notice   = $call()->notice;
            $replayed = false;
        } else {
            $notice = '';
            // The key is claimed first in ChatKit's unit of work; a second request with it waits, then answers without a
            // second host call (the handler commits its own work on the host's connection).
            [, $replayed] = $this->idempotency->run(
                $user,
                $key,
                $hash,
                function (Closure $before, Closure $after) use ($call, &$notice): array {
                    return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, static function () use ($before, $after, $call, &$notice): array {
                        if ($before() !== true) {
                            throw new ChatIdempotencyConflict();
                        }
                        $notice = $call()->notice;
                        $after([]);

                        return [];
                    });
                },
            );
        }
        // After the commit: every reader's card shows the new state (never throws). A replay changed nothing.
        if (!$replayed) {
            $this->updates->changed($type, $id, $message->getConversation()->getUuid());
        }

        return ['notice' => $notice, 'replayed' => $replayed];
    }

    /**
     * The handler and the person's scope, once the card offers the action of that kind and the handler allows it.
     *
     * @throws ChatCardActionRefused `not_found` (also for a card the person may not see) or `card_action_forbidden`
     *
     * @return array{ChatCardActionHandlerInterface, ChatCardScope}
     */
    private function check(ChatUserInterface $user, ChatMessage $message, string $type, string $id, string $action, ChatCardActionKind $kind, ?string $contextKey, bool $api): array
    {
        $handler = $this->handlers()[$type] ?? null;
        // Audit ZJK-1: a bot-only card type acts only in a card message of a bot that lists it (never in a person's
        // message or automatic reply, nor in one shared before the type became bot-only).
        if (!$handler instanceof ChatCardActionHandlerInterface || preg_match(ChatCardText::ID_PATTERN, $id) !== 1 || $message->isDeleted()
            || !$this->references->isHonoured($type, $message->getBotKey())
            || !in_array(['type' => $type, 'id' => $id], $this->references->cardTokens($message->getBody()), true)) {
            throw new ChatCardActionRefused(self::NOT_FOUND);
        }
        $scope = ChatCards::scope($user, $message->getConversation(), $contextKey, $api);
        $card  = $this->cards->render($scope, $type, [$id])[$id] ?? null;
        // A card the person may not see answers like one the message does not hold.
        if (!$card instanceof ChatCard) {
            throw new ChatCardActionRefused(self::NOT_FOUND);
        }
        if (!$this->offers($card, $action, $kind) || !$this->allowed($handler, $scope, $id, $action)) {
            throw new ChatCardActionRefused(self::FORBIDDEN);
        }

        return [$handler, $scope];
    }

    private function offers(ChatCard $card, string $action, ChatCardActionKind $kind): bool
    {
        foreach ($card->actions as $offered) {
            if ($offered->key === $action && $offered->kind === $kind) {
                return true;
            }
        }

        return false;
    }

    private function allowed(ChatCardActionHandlerInterface $handler, ChatCardScope $scope, string $id, string $action): bool
    {
        try {
            return $handler->isAllowed($scope, $id, $action);
        } catch (Throwable $exception) {
            $this->failed($handler, $exception);

            return false;
        }
    }

    /**
     * The handler's options (at most MAX_OPTIONS, the first value of a repeated one) and whether a further distinct value
     * was offered (2.30: the handler is not read past it); none when it fails.
     *
     * @return array{0: list<ChatCardActionOption>, 1: bool}
     */
    private function optionsOf(ChatCardActionHandlerInterface $handler, ChatCardScope $scope, string $id, string $action): array
    {
        $options = [];
        $seen    = [];
        try {
            foreach ($handler->options($scope, $id, $action) as $option) {
                if (!$option instanceof ChatCardActionOption) {
                    throw new UnexpectedValueException(sprintf('Expected %s, got %s.', ChatCardActionOption::class, get_debug_type($option)));
                }
                if (isset($seen[$option->value])) {
                    continue;
                }
                if (count($options) >= self::MAX_OPTIONS) {
                    return [$options, true];
                }
                $seen[$option->value] = true;
                $options[]            = $option;
            }
        } catch (Throwable $exception) {
            $this->failed($handler, $exception);

            return [[], false];
        }

        return [$options, false];
    }

    /**
     * Whether the value is one of the options, byte for byte.
     *
     * @param list<ChatCardActionOption> $options
     */
    private function isOffered(array $options, string $value): bool
    {
        foreach ($options as $option) {
            if ($option->value === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Handlers by card type; an invalid or repeated type fails loudly.
     *
     * @return array<string, ChatCardActionHandlerInterface>
     */
    private function handlers(): array
    {
        if ($this->byType === null) {
            $byType = [];
            foreach ($this->handlers as $handler) {
                $type = $handler->cardType();
                if (preg_match(ChatCardText::KEY_PATTERN, $type) !== 1 || isset($byType[$type])) {
                    throw new LogicException(sprintf('Chat card action handler %s: the card type "%s" is invalid or already handled.', $handler::class, $type));
                }
                $byType[$type] = $handler;
            }
            // @igor-ignore - built once from the container's immutable handler list, not per-request state.
            $this->byType = $byType;
        }

        return $this->byType;
    }

    private function failed(object $handler, Throwable $exception): void
    {
        // Class names only: a handler's message could hold ids or texts.
        $this->logger?->error('Chat card action handler {handler} failed ({exception}).', ['handler' => $handler::class, 'exception' => $exception::class]);
    }
}
