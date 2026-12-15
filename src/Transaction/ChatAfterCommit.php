<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Transaction;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Doctrine\PrivateEntityManagerConnection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function array_filter;
use function array_map;
use function array_shift;
use function array_values;
use function count;
use function max;

/**
 * 2.20 (CK-MCP-ORIGIN, `defer_side_effects_to_commit: true`): holds ChatKit's side effects — the events it dispatches,
 * the realtime publishes, the Web Push and digest dispatches — while a transaction the application opened around a
 * ChatKit write is still open, runs them once that transaction committed and drops them when it rolls back. Without an
 * open transaction (ChatKit's own unit of work has committed: the usual case) an effect runs at once, as before.
 *
 * How it knows: {@see PrivateEntityManagerConnection} (the DBAL 4 middleware on ChatKit's
 * connection) reports every outermost begin, commit, failed commit and rollback, and every savepoint rolled back or
 * released. Each held effect remembers the nesting level it was held at:
 *
 * - a savepoint rolled back at level k drops the effects held at k or deeper (DBAL's `DOCTRINE_<k>`; a savepoint of
 *   unknown level drops everything held, never sends a maybe-undone message);
 * - a savepoint released at level k moves the effects held at k or deeper to k - 1 (the parent now owns them);
 * - the outermost commit makes them ready; a failed commit or a rollback drops them;
 * - a new outermost transaction (or a defer outside any) while effects are still held means their transaction ended
 *   without a commit this service saw (the lost-savepoint repair closes the connection after a deadlock): they are
 *   dropped and logged.
 *
 * Ready effects never run inside DBAL's commit() (its nesting level is updated after the driver commit returns, and a
 * listener writing there would start a savepoint on a finished transaction); they run at the next safe point: the next
 * ChatKit side effect outside a transaction, or the end of the main request (`kernel.response`), command, or Messenger
 * message. A failing held effect is logged (its class only) and the others still run.
 *
 * FrankenPHP worker mode (kernel reset false): the held and ready lists are per request; the main `kernel.request` and
 * {@see self::reset()} empty them, so nothing of one request reaches the next.
 *
 * @internal
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class ChatAfterCommit implements ResetInterface
{
    /** @var list<array{int, Closure(): mixed}> Effects of an open transaction, with the nesting level they were held at */
    private array $held = [];

    /** @var list<Closure(): mixed> Effects of a committed transaction, waiting for a safe point */
    private array $ready = [];

    private bool $running = false;

    /**
     * @param EntityManagerInterface $entityManager ChatKit's manager (its connection is the one the middleware watches)
     * @param LoggerInterface $logger Dropped effects (info) and failing ones (warning, the exception class only)
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Runs the effect now outside a transaction (after the ready ones), or holds it for the commit of the open one.
     *
     * @param Closure(): mixed $effect The side effect
     */
    public function defer(Closure $effect): void
    {
        $level = $this->entityManager->getConnection()->getTransactionNestingLevel();
        if ($level > 0) {
            $this->held[] = [$level, $effect];

            return;
        }
        $this->settle();
        // Outside a transaction the effect runs exactly as without this service (its exception reaches the caller).
        $effect();
    }

    /**
     * Middleware: an outermost transaction began. Effects still held belong to a transaction that ended unseen.
     */
    public function begun(): void
    {
        $this->dropHeld('a transaction that ended without a commit');
    }

    /**
     * Middleware: the outermost transaction committed. Its effects are ready (they run at the next safe point).
     */
    public function committed(): void
    {
        foreach ($this->held as [, $effect]) {
            $this->ready[] = $effect;
        }
        $this->held = [];
    }

    /**
     * Middleware: a rollback. Level 1 (or a failed commit): the outermost transaction, every held effect is dropped;
     * level k: a savepoint, the effects held at k or deeper; null: a savepoint of unknown level, every held effect.
     *
     * @param int|null $level The nesting level rolled back
     */
    public function rolledBack(?int $level): void
    {
        if ($level === null || $level <= 1) {
            $this->dropHeld('a rolled-back transaction');

            return;
        }
        $kept       = array_values(array_filter($this->held, static fn (array $held): bool => $held[0] < $level));
        $dropped    = count($this->held) - count($kept);
        $this->held = $kept;
        if ($dropped > 0) {
            $this->logger->info('ChatKit: side effects of a rolled-back savepoint were dropped.', ['count' => $dropped]);
        }
    }

    /**
     * Middleware: the savepoint of level k was released; its effects now belong to level k - 1.
     *
     * @param int $level The nesting level released
     */
    public function released(int $level): void
    {
        $this->held = array_map(static fn (array $held): array => [$held[0] >= $level ? max(1, $level - 1) : $held[0], $held[1]], $this->held);
    }

    /**
     * A safe point: outside a transaction, runs the ready effects (and drops held ones whose transaction ended unseen).
     * Listens to `console.terminate` and Messenger's handled / failed message events (wired by the extension).
     */
    public function flush(): void
    {
        if ($this->entityManager->getConnection()->getTransactionNestingLevel() === 0) {
            $this->settle();
        }
    }

    /**
     * The end of a main request: a safe point before the response leaves.
     *
     * @param ResponseEvent $event The response event
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->flush();
        }
    }

    /**
     * After the response is sent: a safe point for effects made ready by a commit in post-response work.
     *
     * @param TerminateEvent $event The terminate event
     */
    public function onKernelTerminate(TerminateEvent $event): void
    {
        $this->flush();
    }

    /**
     * The start of a main request: nothing of a previous request survives (worker mode).
     *
     * @param RequestEvent $event The request event
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->reset();
        }
    }

    /**
     * Whether effects are held or waiting.
     *
     * @return bool True while something is held or ready
     */
    public function hasPending(): bool
    {
        return $this->held !== [] || $this->ready !== [];
    }

    /**
     * Forgets everything held and ready (end of a request in a long-lived worker).
     */
    public function reset(): void
    {
        if ($this->hasPending()) {
            $this->logger->warning('ChatKit: side effects left at a request boundary were dropped.', ['count' => count($this->held) + count($this->ready)]);
        }
        $this->held    = [];
        $this->ready   = [];
        $this->running = false;
    }

    /**
     * Outside a transaction: held effects can no longer be committed (dropped); ready ones run, in order. An effect that
     * itself causes ChatKit side effects adds them to the list this loop is running.
     */
    private function settle(): void
    {
        $this->dropHeld('a transaction that ended without a commit');
        if ($this->running) {
            return;
        }
        $this->running = true;
        try {
            while ($this->ready !== []) {
                $effect = array_shift($this->ready);
                try {
                    $effect();
                } catch (Throwable $failure) {
                    $this->logger->warning('ChatKit: a side effect after the commit failed.', ['exception_class' => $failure::class]);
                }
            }
        } finally {
            $this->running = false;
        }
    }

    private function dropHeld(string $why): void
    {
        if ($this->held === []) {
            return;
        }
        $this->logger->info('ChatKit: side effects of ' . $why . ' were dropped.', ['count' => count($this->held)]);
        $this->held = [];
    }
}
