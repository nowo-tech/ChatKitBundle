<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Transaction;

use Closure;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\TransactionContract\TransactionRunnerInterface;
use PDOException;

/**
 * 2.19 (REQ-RUNTIME-003): stages a race around one unit of work — `$before` runs first (another request committing),
 * then the work runs on the given runner, unless `$loseUniqueRace` is set: the unit of work is then the loser of a
 * unique-key race (UniqueConstraintViolationException, nothing written). Each setting is used once.
 */
final class HookedTransactionRunner implements TransactionRunnerInterface
{
    /** @var (Closure(): void)|null */
    public ?Closure $before = null;

    public bool $loseUniqueRace = false;

    public function __construct(private readonly TransactionRunnerInterface $inner)
    {
    }

    public function run(callable $operation): mixed
    {
        $before       = $this->before;
        $this->before = null;
        if ($before instanceof Closure) {
            $before();
        }
        if ($this->loseUniqueRace) {
            $this->loseUniqueRace = false;

            throw new UniqueConstraintViolationException(PdoDriverException::new(new PDOException('UNIQUE constraint failed')), null);
        }

        return $this->inner->run($operation);
    }
}
