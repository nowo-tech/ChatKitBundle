<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Service;

use Closure;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Entity\ChatIdempotencyKey;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatIdempotencyKeyRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;

use function array_filter;
use function array_map;
use function array_values;
use function hash;
use function in_array;
use function is_string;
use function json_encode;
use function preg_match;
use function strlen;
use function strncasecmp;
use function usort;

use const JSON_THROW_ON_ERROR;

/**
 * 1.36 (REQ-RUNTIME-003 rule 7): `Idempotency-Key` for writes a client may send again after a lost answer (forward,
 * thread reply; optional on send). The key is claimed in the write's own unit of work, before anything else: a second
 * request with the same key waits for the first one and, once it committed, writes nothing and answers what the first
 * one created; the same key with another request is refused (`idempotency_mismatch`). Keys are kept a day
 * (`nowo:chat:purge`). Stateless.
 */
final readonly class ChatIdempotency
{
    /** The request header. */
    public const string HEADER = 'Idempotency-Key';

    /** 2.5: prefix of the keys the client API stores (scoped to token and conversation); the dock refuses it (ZCG-I5). */
    public const string CLIENT_PREFIX = 'client:';

    /** Hours a key is kept. */
    public const int TTL_HOURS = 24;

    /**
     * @param ChatIdempotencyKeyRepository $keys The keys
     * @param ChatMessageRepository $messages What a replay answers
     * @param ClockInterface $clock Claim times
     */
    public function __construct(
        private ChatIdempotencyKeyRepository $keys,
        private ChatMessageRepository $messages,
        private ClockInterface $clock = new Clock(),
    ) {
    }

    /**
     * Whether a header value is a usable key: 1 to 80 characters among letters, digits and `_ . : -`.
     *
     * @param mixed $key The header value
     */
    public static function isValidKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[A-Za-z0-9_.:-]{1,' . ChatIdempotencyKey::MAX_KEY_LENGTH . '}$/', $key) === 1;
    }

    /**
     * 2.6 (audit ZCG-v-I1): whether a key is in the client API's namespace (`client:`, any letter case). The check is
     * case-insensitive because `idempotency_key` has no binary collation: under the MySQL / MariaDB default collations
     * `CLIENT:<hex>` folds onto a stored client key at the unique index.
     *
     * @param string $key The key
     */
    public static function isClientKey(string $key): bool
    {
        return strncasecmp($key, self::CLIENT_PREFIX, strlen(self::CLIENT_PREFIX)) === 0;
    }

    /**
     * The hash of a request (what the key promises not to repeat).
     *
     * @param array<array-key, mixed> $request Route, ids and body of the request
     */
    public static function hash(array $request): string
    {
        return hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
    }

    /**
     * Runs a write under a key. `$write` gets the claim (pass it as the unit's first statement) and the completion (its
     * last statement, with the new messages) and returns them.
     *
     * @param ChatUserInterface $user The user who sent the key
     * @param string $key A valid key ({@see self::isValidKey()})
     * @param string $requestHash {@see self::hash()} of the request
     * @param Closure(Closure(): bool, Closure(list<ChatMessage>): void): list<ChatMessage> $write The write
     *
     * @throws InvalidArgumentException `idempotency_mismatch` when the key was used for another request
     *
     * @return array{list<ChatMessage>, bool} The messages, and whether they were created by an earlier request
     */
    public function run(ChatUserInterface $user, string $key, string $requestHash, Closure $write): array
    {
        $replay = $this->replay($user, $key, $requestHash);
        if ($replay !== null) {
            return [$replay, true];
        }
        try {
            return [$write(
                fn (): bool => $this->keys->claim($user, $key, $requestHash, $this->clock->now()),
                fn (array $messages) => $this->keys->complete($user, $key, array_values(array_map(static fn (ChatMessage $message): string => $message->getUuid(), $messages))),
            ), false];
        } catch (ChatIdempotencyConflict $conflict) {
            // The other request committed: its answer (read now, after this unit was rolled back).
            return [$this->replay($user, $key, $requestHash, true) ?? throw $conflict, true];
        }
    }

    /**
     * 2.34 (client API, the person): run() for a write that creates no message. `$write` gets the claim (the unit's
     * first statement) and the completion (its last statement), which records a short list of strings — an id, a count,
     * or nothing — and returns that list. A replay (the key's earlier request committed, or commits while this one waits
     * for it) writes nothing and returns what that request recorded.
     *
     * @param ChatUserInterface $user The user who sent the key
     * @param string $key A valid key ({@see self::isValidKey()})
     * @param string $requestHash {@see self::hash()} of the request
     * @param Closure(Closure(): bool, Closure(list<string>): void): list<string> $write The write
     *
     * @throws InvalidArgumentException `idempotency_mismatch` when the key was used for another request
     *
     * @return array{list<string>, bool} What the write recorded, and whether an earlier request wrote it
     */
    public function runRecorded(ChatUserInterface $user, string $key, string $requestHash, Closure $write): array
    {
        $recorded = $this->recorded($user, $key, $requestHash);
        if ($recorded !== null) {
            return [$recorded, true];
        }
        try {
            return [$write(
                fn (): bool => $this->keys->claim($user, $key, $requestHash, $this->clock->now()),
                fn (array $values) => $this->keys->complete($user, $key, array_values($values)),
            ), false];
        } catch (ChatIdempotencyConflict $conflict) {
            // The other request committed: what it recorded (read now, after this unit was rolled back).
            return [$this->recorded($user, $key, $requestHash, true) ?? throw $conflict, true];
        }
    }

    /**
     * 2.16 (audit ZJK-2): whether an earlier request with this key and request already ran (its unit of work committed).
     *
     * @param ChatUserInterface $user The user who sent the key
     * @param string $key A valid key ({@see self::isValidKey()})
     * @param string $requestHash {@see self::hash()} of the request
     *
     * @throws InvalidArgumentException `idempotency_mismatch` when the key was used for another request
     */
    public function hasRun(ChatUserInterface $user, string $key, string $requestHash): bool
    {
        return $this->replay($user, $key, $requestHash) !== null;
    }

    /**
     * 2.34: what an earlier request with the key recorded (runRecorded()).
     *
     * @throws InvalidArgumentException `idempotency_mismatch` when the key was used for another request
     *
     * @return list<string>|null The values; null when the key is new
     */
    private function recorded(ChatUserInterface $user, string $key, string $requestHash, bool $lock = false): ?array
    {
        $row = $this->keys->findOneFor($user, $key, $lock);
        if (!$row instanceof ChatIdempotencyKey) {
            return null;
        }
        if ($row->getRequestHash() !== $requestHash) {
            throw new InvalidArgumentException('idempotency_mismatch');
        }

        return $row->getResult() ?? [];
    }

    /**
     * What an earlier request with the key created.
     *
     * @throws InvalidArgumentException `idempotency_mismatch` when the key was used for another request
     *
     * @return list<ChatMessage>|null The messages that still exist (in the order created); null when the key is new
     */
    private function replay(ChatUserInterface $user, string $key, string $requestHash, bool $lock = false): ?array
    {
        $row = $this->keys->findOneFor($user, $key, $lock);
        if (!$row instanceof ChatIdempotencyKey) {
            return null;
        }
        if ($row->getRequestHash() !== $requestHash) {
            throw new InvalidArgumentException('idempotency_mismatch');
        }
        $uuids = $row->getResult() ?? [];
        if ($uuids === []) {
            return [];
        }
        /** @var list<ChatMessage> $found */
        $found = $this->messages->findBy(['uuid' => $uuids]);
        $found = array_values(array_filter($found, static fn (ChatMessage $message): bool => in_array($message->getUuid(), $uuids, true) && !$message->getConversation()->isShelf()));
        usort($found, static fn (ChatMessage $a, ChatMessage $b): int => $a->getId() <=> $b->getId());

        return $found;
    }
}
