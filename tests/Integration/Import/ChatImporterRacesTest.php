<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Import;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\ChatKitBundle\Contract\ChatImportInterface;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Import\ChatImportChunkWriter;
use Nowo\ChatKitBundle\Import\ChatImporter;
use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatImportRepository;
use Nowo\ChatKitBundle\Tests\Support\ImportTestCase;
use Nowo\ChatKitBundle\Tests\Support\Transaction\HookedTransactionRunner;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use PDOException;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

use function array_map;
use function array_unique;

use const SORT_REGULAR;

/**
 * 2.25 (spec 011, REQ-RUNTIME-003): the losing side of each import race, staged with a runner that lets another
 * request commit first or loses a unique-key race: a duplicate key is retried once under the locks, then `conflict`
 * (CONFLICT_001); a transient storage failure is `conflict` with its retry hint; a run's lease refuses a second call
 * (`run_busy`); a seal or discard committed meanwhile ends the late chunk (`channel_sealed`).
 */
final class ChatImporterRacesTest extends ImportTestCase
{
    private HookedTransactionRunner $runner;

    private ChatImporter $racing;

    protected function setUp(): void
    {
        parent::setUp();
        $importer     = $this->get(ChatImporter::class);
        $this->runner = new HookedTransactionRunner(self::runnerOf($importer));
        $writer       = self::rebuilt($this->get(ChatImportChunkWriter::class), ['transactions' => $this->runner]);
        $this->racing = self::rebuilt($importer, ['transactions' => $this->runner, 'writer' => $writer]);
    }

    public function testTheImporterIsTheFacade(): void
    {
        self::assertSame($this->get(ChatImporter::class), $this->get(ChatImportInterface::class));
    }

    public function testBeginLosingToAParallelBeginResumesTheWinner(): void
    {
        $winner               = null;
        $this->runner->before = function () use (&$winner): void {
            $winner = $this->begin(null, 'same');
        };
        $this->runner->loseUniqueRace = true;
        $view                         = $this->racing->begin(new ChatImportStart(self::SCOPE, 'other_chat', 'same'));
        self::assertTrue($view->resumed);
        self::assertSame($winner, $view->uuid);
        self::assertSame(1, $this->em->getRepository(ChatImport::class)->count([]));
    }

    public function testBeginLosingWithoutAWinnerIsAConflict(): void
    {
        $this->runner->loseUniqueRace = true;
        $refused                      = self::refused(fn (): mixed => $this->racing->begin(new ChatImportStart(self::SCOPE, 'other_chat', 'gone')));
        self::assertSame([ChatImportException::CONFLICT, 1], [$refused->reason, $refused->retryAfterSeconds]);
    }

    public function testADuplicateKeyIsRetriedOnce(): void
    {
        $run                          = $this->begin();
        $this->runner->loseUniqueRace = true;
        $ids                          = $this->racing->upsertGuests($run, [new ChatImportGuest('U1', 'One')]);
        self::assertCount(1, $ids);
    }

    public function testTwoDuplicateKeysAreAConflict(): void
    {
        $run    = $this->begin();
        $always = new class implements TransactionRunnerInterface {
            public function run(callable $operation): mixed
            {
                throw new UniqueConstraintViolationException(PdoDriverException::new(new PDOException('UNIQUE constraint failed')), null);
            }
        };
        $importer = self::rebuilt($this->get(ChatImporter::class), ['transactions' => $always]);
        $refused  = self::refused(static fn (): mixed => $importer->upsertGuests($run, [new ChatImportGuest('U1', 'One')]));
        self::assertSame([ChatImportException::CONFLICT, 1], [$refused->reason, $refused->retryAfterSeconds]);
        self::assertInstanceOf(UniqueConstraintViolationException::class, $refused->getPrevious());
        // The lease was released: the next call works.
        self::assertCount(1, $this->importer()->upsertGuests($run, [new ChatImportGuest('U1', 'One')]));
    }

    public function testATransientFailureIsAConflictWithItsHint(): void
    {
        $run     = $this->begin();
        $failing = new class implements TransactionRunnerInterface {
            public ?int $hint = 3;

            public function run(callable $operation): mixed
            {
                throw new TransientStorageFailure($this->hint);
            }
        };
        $importer = self::rebuilt($this->get(ChatImporter::class), ['transactions' => $failing]);
        self::assertSame(3, self::refused(static fn (): mixed => $importer->upsertGuests($run, []))->retryAfterSeconds);
        $failing->hint = null;
        self::assertSame(1, self::refused(static fn (): mixed => $importer->upsertGuests($run, []))->retryAfterSeconds);
    }

    public function testASecondCallOfABusyRunWaitsAndAnExpiredLeaseIsTaken(): void
    {
        $run  = $this->begin();
        $row  = $this->get(ChatImportRepository::class)->findOneByUuid($run) ?? self::fail('run');
        $runs = $this->get(ChatImportRepository::class);
        self::assertTrue($runs->claimLease($row, 'other-worker', new DateTimeImmutable(), new DateTimeImmutable('+1 minute')));

        $refused = self::refused(fn (): mixed => $this->upsert($run));
        self::assertSame([ChatImportException::RUN_BUSY, 120], [$refused->reason, $refused->retryAfterSeconds]);

        // A killed worker's lease ends.
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_import SET lease_until = ? WHERE uuid = ?', ['2000-01-01 00:00:00', $run]);
        self::assertSame('general', $this->upsert($run)->name);
    }

    public function testALateChunkAfterASealIsRefused(): void
    {
        $ana                  = $this->user('Ana');
        $run                  = $this->begin($ana);
        $view                 = $this->upsert($run);
        $this->runner->before = function () use ($view): void {
            $this->sealBehindTheLease($view->channelUuid);
        };
        $refused = self::refused(fn (): mixed => $this->racing->importMessages($run, $view->channelKey, [self::text('1', $ana, 'Late', 1)]));
        self::assertSame(ChatImportException::CHANNEL_SEALED, $refused->reason);
        self::assertSame(0, $this->em->getRepository(ChatMessage::class)->count([]));
    }

    public function testASealOrDiscardAfterAnotherSealIsRefused(): void
    {
        $run  = $this->begin();
        $view = $this->upsert($run);
        foreach (['sealChannel', 'discardChannel'] as $call) {
            $this->runner->before = function () use ($view): void {
                $this->sealBehindTheLease($view->channelUuid);
            };
            $refused = self::refused(fn (): mixed => $this->racing->{$call}($run, $view->channelKey));
            self::assertSame(ChatImportException::CHANNEL_SEALED, $refused->reason);
            $this->em->getConnection()->executeStatement("UPDATE nowo_chat_import_channel SET state = 'importing'");
            $this->em->getConnection()->executeStatement("UPDATE nowo_chat_channel SET import_state = 'importing'");
            $this->em->clear();
        }
    }

    public function testAGuestErasedWhileAChunkReadsItIsNotWrittenToNorRenamedBack(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', 'g1', 'First', 1)]);
        // The chunk's manager already holds the guest (as a worker that read it before the erasure committed) …
        $held = $this->em->getRepository(ChatGuestAuthor::class)->findOneBy(['externalId' => 'g1']);
        self::assertInstanceOf(ChatGuestAuthor::class, $held);
        // … and the erasure commits in another request (spec 011 race: guest erasure vs an import chunk; audit ZMP-L5).
        $this->runner->before = function () use ($held): void {
            $this->em->getConnection()->executeStatement("UPDATE nowo_chat_guest_author SET erased_at = ?, display_name = '' WHERE id = ?", ['2026-01-01 00:00:00', $held->getId()]);
        };

        $chunk = $this->racing->importMessages($run, $view->channelKey, [self::text('2', 'g1', 'After the erasure', 2)]);

        self::assertSame([0, 1], [$chunk->imported, $chunk->count('skippedInvalid')]);
        self::assertSame('unknown_guest', $chunk->skipped[0]['reason'] ?? null);
        self::assertSame('', $this->em->getConnection()->fetchOne('SELECT display_name FROM nowo_chat_guest_author WHERE id = ?', [$held->getId()]), 'the name is not written back');
        self::assertSame(0, $this->em->getRepository(ChatMessage::class)->count(['body' => 'After the erasure']));
    }

    public function testAnErasureLocksTheGuestAndIsIdempotent(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $this->importer()->importMessages($run, $view->channelKey, [self::text('1', 'g1', 'First', 1)]);
        $guest = $this->em->getRepository(ChatGuestAuthor::class)->findOneBy(['externalId' => 'g1']);
        self::assertInstanceOf(ChatGuestAuthor::class, $guest);
        $privacy = $this->get(ChatPersonalData::class);

        self::assertTrue($privacy->eraseGuest($guest->getUuid()));
        self::assertTrue($privacy->eraseGuest($guest->getUuid()), 'a second erasure finds nothing left to erase');
        $this->em->clear();
        self::assertSame(1, $this->em->getRepository(ChatMessage::class)->count(['body' => '']));
    }

    public function testASecondRunCannotImportAChannelAnotherRunIsImporting(): void
    {
        $first = $this->begin(null, 'job-1');
        $view  = $this->upsert($first);
        $other = $this->begin(null, 'job-2');

        $refused = self::refused(fn (): mixed => $this->upsert($other));
        self::assertSame(ChatImportException::CHANNEL_BUSY, $refused->reason);

        // Once the first run sealed it, the second one imports a delta.
        $this->importer()->sealChannel($first, $view->channelKey);
        self::assertSame($view->channelUuid, $this->upsert($other)->channelUuid);
    }

    public function testThePolicyIsAskedOnEveryCall(): void
    {
        $ana  = $this->user('Ana');
        $run  = $this->begin($ana);
        $view = $this->upsert($run);
        $this->importer()->importMessages($run, $view->channelKey, []);
        $this->importer()->status($run);
        self::assertSame([['Ana', self::SCOPE, 'other_chat']], array_unique(array_map(static fn (array $call): array => $call, $this->importPolicy()->calls), SORT_REGULAR));
        self::assertCount(4, $this->importPolicy()->calls);
        $this->importPolicy()->allowed = false;
        foreach ([fn (): mixed => $this->importer()->sealChannel($run, $view->channelKey), fn (): mixed => $this->begin($ana, 'job-2')] as $call) {
            self::assertSame(ChatImportException::IMPORT_FORBIDDEN, self::refused($call)->reason);
        }
    }

    /**
     * Another request seals the channel (committed) while this one holds the run's lease.
     */
    private function sealBehindTheLease(string $channelUuid): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement("UPDATE nowo_chat_import_channel SET state = 'sealed' WHERE channel_id = (SELECT id FROM nowo_chat_channel WHERE uuid = ?)", [$channelUuid]);
        $connection->executeStatement('UPDATE nowo_chat_channel SET import_state = NULL WHERE uuid = ?', [$channelUuid]);
    }

    /**
     * @param callable(): mixed $call
     */
    private static function refused(callable $call): ChatImportException
    {
        try {
            $call();
        } catch (ChatImportException $refused) {
            return $refused;
        } catch (Throwable $other) {
            self::fail('Unexpected ' . $other::class . ': ' . $other->getMessage());
        }
        self::fail('Expected a refusal');
    }

    private static function runnerOf(ChatImporter $importer): TransactionRunnerInterface
    {
        $runner = (new ReflectionProperty(ChatImporter::class, 'transactions'))->getValue($importer);
        self::assertInstanceOf(TransactionRunnerInterface::class, $runner);

        return $runner;
    }

    /**
     * The same service built again from its own constructor arguments, some replaced.
     *
     * @template T of object
     *
     * @param T $service
     * @param array<string, mixed> $replace Constructor arguments by name
     *
     * @return T
     */
    private static function rebuilt(object $service, array $replace): object
    {
        $class = new ReflectionClass($service);
        $args  = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name        = $parameter->getName();
            $args[$name] = $replace[$name] ?? $class->getProperty($name)->getValue($service);
        }

        return $class->newInstanceArgs($args);
    }
}
