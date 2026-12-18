<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Entity\ChatChannelRule;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;
use WeakReference;

use function array_key_exists;
use function in_array;

/**
 * 2.23.1: the per-request identity map of ChatKit-owned channel rows and their rules, so the lists (sidebar, Explore,
 * conversation list, channelRefsFor()) and the per-channel checks they run (ChatOwnedChannels::row(), membershipOf(),
 * memberCount(), members(), ChatChannels::get()) read each channel and its rules once per request, in batches:
 *
 * - prime() keeps the rows a list query already loaded (no query); primeKeys() loads the missing keys in one query
 *   (ChatChannelRepository::findManyByKeys());
 * - byKey() / byUuid() answer from the map; a miss loads the row and keeps it, "not found" included, so a repeated
 *   miss does not query again;
 * - rulesOf() answers from the map; a miss loads the rules of that row and of every other row of the map whose rules
 *   are not loaded yet in one query (ChatChannelRuleRepository::rulesOfMany()).
 *
 * Only channel rows and rules are kept, never a decision for a viewer (membership is still computed per viewer by
 * ChatOwnedChannels, from these rules and the host's answers of the request).
 *
 * Lifetime: the current main request only. Without a main request (console, Messenger) nothing is kept and every call
 * reads the database as before; when the main request changes (FrankenPHP worker with the kernel reset off) the map
 * starts empty; reset() empties it (`kernel.reset`, the request boundary listener, and ChatChannelRequestMemo::reset(),
 * which ChatChannelManager calls under every row lock and after every committed change: create, rename, description,
 * visibility, archive / unarchive, join, leave, rule add / remove / role). A row the current entity manager no longer
 * manages (a manager replaced after a rollback, or cleared) empties the map too, so a read after it is fresh.
 *
 * @internal
 */
final class ChatChannelRowMap implements ResetInterface
{
    /** @var WeakReference<Request>|null The main request the map belongs to */
    private ?WeakReference $request = null;

    /** @var array<string, ChannelRow|null> key => row (null: no such channel) */
    private array $byKey = [];

    /** @var array<string, ChannelRow|null> uuid => row (null: no such channel) */
    private array $byUuid = [];

    /** @var array<int, ChannelRow> id => row */
    private array $rows = [];

    /** @var array<int, list<ChatChannelRule>> channel id => rules */
    private array $rules = [];

    /**
     * @param ChatChannelRepository $channels Channel rows
     * @param ChatChannelRuleRepository $ruleRows Membership rules
     * @param RequestStack|null $requests The request stack; null keeps nothing
     */
    public function __construct(
        private readonly ChatChannelRepository $channels,
        private readonly ChatChannelRuleRepository $ruleRows,
        private readonly ?RequestStack $requests = null,
    ) {
    }

    /**
     * Keeps rows a list query already loaded (no query).
     *
     * @param iterable<ChannelRow> $rows The rows
     */
    public function prime(iterable $rows): void
    {
        if (!$this->active()) {
            return;
        }
        foreach ($rows as $row) {
            $this->keep($row);
        }
    }

    /**
     * Loads the rows of the keys the map does not know yet, in one query; keys without a channel are kept as "not
     * found".
     *
     * @param list<string> $keys Channel keys
     */
    public function primeKeys(array $keys): void
    {
        if (!$this->active()) {
            return;
        }
        $missing = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $this->byKey) && !in_array($key, $missing, true)) {
                $missing[] = $key;
            }
        }
        if ($missing === []) {
            return;
        }
        $found = $this->channels->findManyByKeys($missing);
        foreach ($missing as $key) {
            if (isset($found[$key])) {
                $this->keep($found[$key]);
            } else {
                $this->byKey[$key] = null;
            }
        }
    }

    /**
     * The channel of a key (ChatChannelRepository::findOneByKey()).
     *
     * @param string $key The channel key
     */
    public function byKey(string $key): ?ChannelRow
    {
        if (!$this->active()) {
            return $this->channels->findOneByKey($key);
        }
        if (array_key_exists($key, $this->byKey) && $this->fresh($this->byKey[$key])) {
            return $this->byKey[$key];
        }
        $row = $this->channels->findOneByKey($key);
        if ($row instanceof ChannelRow) {
            $this->keep($row);
        } else {
            $this->byKey[$key] = null;
        }

        return $row;
    }

    /**
     * The channel of a public uuid (ChatChannelRepository::findOneByChannelUuid()).
     *
     * @param string $uuid The channel uuid
     */
    public function byUuid(string $uuid): ?ChannelRow
    {
        if (!$this->active()) {
            return $this->channels->findOneByChannelUuid($uuid);
        }
        if (array_key_exists($uuid, $this->byUuid) && $this->fresh($this->byUuid[$uuid])) {
            return $this->byUuid[$uuid];
        }
        $row = $this->channels->findOneByChannelUuid($uuid);
        if ($row instanceof ChannelRow) {
            $this->keep($row);
        } else {
            $this->byUuid[$uuid] = null;
        }

        return $row;
    }

    /**
     * Every rule of the channel, oldest first (ChatChannelRuleRepository::rulesOf()). A miss loads the rules of every
     * row of the map whose rules are not loaded yet, in one query.
     *
     * @param ChannelRow $channel The channel
     *
     * @return list<ChatChannelRule>
     */
    public function rulesOf(ChannelRow $channel): array
    {
        $id = $channel->getId();
        if ($id === null || !$this->active() || !$this->fresh($channel)) {
            return $this->ruleRows->rulesOf($channel);
        }
        if (($this->rows[$id] ?? null) !== $channel) {
            $this->keep($channel);
        }
        if (!isset($this->rules[$id])) {
            $pending = [];
            foreach ($this->rows as $rowId => $row) {
                if (!isset($this->rules[$rowId])) {
                    $pending[] = $rowId;
                }
            }
            $loaded = $this->ruleRows->rulesOfMany($pending);
            foreach ($pending as $rowId) {
                $this->rules[$rowId] = $loaded[$rowId] ?? [];
            }
        }

        return $this->rules[$id];
    }

    /**
     * Empties the map (`kernel.reset`, the request boundaries, and after every write of a channel or its rules).
     */
    public function reset(): void
    {
        $this->request = null;
        $this->byKey   = [];
        $this->byUuid  = [];
        $this->rows    = [];
        $this->rules   = [];
    }

    /**
     * Whether rows are kept now: only within a main request, and only the one the map was filled in.
     */
    private function active(): bool
    {
        $request = $this->requests?->getMainRequest();
        if (!$request instanceof Request) {
            return false;
        }
        if ($this->request?->get() !== $request) {
            $this->reset();
            $this->request = WeakReference::create($request);
        }

        return true;
    }

    /**
     * Whether a kept answer may be used: "not found", or a row the current manager still manages. A row it no longer
     * manages empties the whole map (every kept row and rule belongs to the replaced manager).
     */
    private function fresh(?ChannelRow $row): bool
    {
        if (!$row instanceof ChannelRow || $this->channels->manages($row)) {
            return true;
        }
        $request = $this->request;
        $this->reset();
        $this->request = $request;

        return false;
    }

    private function keep(ChannelRow $row): void
    {
        $id = $row->getId();
        if ($id === null) {
            return;
        }
        if (($this->rows[$id] ?? null) !== $row) {
            unset($this->rules[$id]);
        }
        $this->rows[$id]               = $row;
        $this->byKey[$row->getKey()]   = $row;
        $this->byUuid[$row->getUuid()] = $row;
    }
}
