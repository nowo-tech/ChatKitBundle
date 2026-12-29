<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Nowo\ChatKitBundle\Contract\ChatChannelDiscoveryInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelScopeLabelInterface;
use Nowo\ChatKitBundle\Entity\ChatChannel as ChannelRow;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatDiscoveredChannel;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_fill_keys;
use function array_filter;
use function array_slice;
use function array_values;
use function base64_decode;
use function base64_encode;
use function count;
use function explode;
use function get_debug_type;
use function is_string;
use function max;
use function mb_substr;
use function min;
use function preg_match;
use function rtrim;
use function sort;
use function str_contains;
use function strcmp;
use function strlen;
use function strtr;
use function trim;
use function usort;

/**
 * 2.21 (spec 010, *Explore channels*): the one list behind the web page / dialog, the client API's `GET channels` and
 * the MCP facade's explore(). It answers:
 *
 * - the public, unarchived ChatKit-owned channels of the person's explorable scopes (2.22: explorableScopesOf(), in the
 *   request's client context when one is given), plus the channels the person is a member of now, whatever their
 *   scope — private and archived ones included (`joined: true`,
 *   `canJoin: false`). A private channel is never listed to someone who is not a member, moderators included (Q-A-10);
 * - ordered by the name skeleton (`name_key`, byte order) then id, `limit` 1–50 per page, with an opaque cursor;
 * - `q` matched on the skeleton of the name and of the description (case, accents, separators and homoglyphs folded:
 *   `design` finds `Dеsign` with a Cyrillic `е`);
 * - then, when the host has a ChatChannelDiscoveryInterface, its channels scope by scope (read only).
 *
 * 2.26 (CK-SLACK-SIDEBAR, item 6): `scope` narrows the page to one of the explorable scopes (another scope lists
 * nothing of ChatKit's but the person's member channels of that scope), `archived: false` leaves the archived member
 * channels out (null keeps 2.25: they are listed), and `facets` adds `scopes` (key and label, ChatChannelScopeLabelInterface)
 * to the first page — never a private channel, never a scope the person may not explore.
 *
 * A page may hold fewer rows than `limit` (at most {@see self::SCAN_MAX} channels are read per request by default): follow
 * `nextCursor` until it is null. Stateless (worker mode): membership and scopes are asked again on every call.
 */
final readonly class ChatChannelExplorer
{
    /** Largest page. */
    public const int PAGE_MAX = 50;

    /** Channels read from the database for one page at most (the rest comes with the next cursor). */
    public const int SCAN_MAX = 500;

    /** Longest query kept (characters). */
    public const int QUERY_MAX_LENGTH = 100;

    /** 2.26: longest scope label (characters). */
    public const int LABEL_MAX_LENGTH = 80;

    /** Longest cursor accepted (characters). */
    private const int CURSOR_MAX_LENGTH = 2048;

    /**
     * @param ChatOwnedChannels $owned Scopes, membership and members
     * @param ChatChannelRepository $channels The channel rows
     * @param ChatChannelDiscoveryInterface|null $discovery The host's channels (`channels.discovery_source`)
     * @param int $batch Rows read per database round trip
     * @param int $scanMax Rows read for one page at most
     * @param LoggerInterface|null $logger 2.26: where a failing scope label is reported
     */
    public function __construct(
        private ChatOwnedChannels $owned,
        private ChatChannelRepository $channels,
        private ?ChatChannelDiscoveryInterface $discovery = null,
        private int $batch = 100,
        private int $scanMax = self::SCAN_MAX,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * A page of *Explore channels* for the person.
     *
     * @param ChatUserInterface $user Who explores
     * @param string|null $query What they typed; null or blank for every channel
     * @param string|null $cursor `nextCursor` of the previous page; null for the first
     * @param int $limit Rows per page (1–50)
     * @param string|null $clientContext The client API context of a bound token; null: every scope of the person
     * @param string|null $scope 2.26: one explorable scope only; null: every one
     * @param bool|null $archived 2.26: false leaves the archived channels out; null / true list them (2.25)
     * @param bool $facets 2.26: answer `scopes` (the explorable scopes with their labels) on the first page
     *
     * @throws ChatChannelActionException 404 while channels are off; 400 `invalid_cursor`
     *
     * @return array{channels: list<array<string, mixed>>, nextCursor: string|null, scopes?: list<array{key: string, label: string}>}
     */
    public function explore(ChatUserInterface $user, ?string $query = null, ?string $cursor = null, int $limit = self::PAGE_MAX, ?string $clientContext = null, ?string $scope = null, ?bool $archived = null, bool $facets = false): array
    {
        if (!$this->owned->enabled()) {
            throw ChatChannelActionException::notFound();
        }
        $limit    = min(self::PAGE_MAX, max(1, $limit));
        $query    = $query === null ? null : trim(mb_substr(trim($query), 0, self::QUERY_MAX_LENGTH));
        $query    = $query === '' ? null : $query;
        $position = $cursor === null || $cursor === '' ? ['o', '', 0] : $this->read($cursor);
        $all      = $this->scopes($user, $clientContext);
        $scopes   = $scope === null ? $all : array_values(array_filter($all, static fn (string $key): bool => $key === $scope));
        if ($position[0] === 'h') {
            $page = $this->hostPage($user, $scopes, $query, (int) $position[2], $position[1] === '' ? null : $position[1], $limit);
        } else {
            $page = $this->ownedPage($user, $scopes, $query, $position[2] === 0 ? null : [$position[1], $position[2]], $limit, $clientContext, $scope, $archived === false);
        }
        if ($facets && ($cursor === null || $cursor === '')) {
            $page['scopes'] = $this->labels($user, $all);
        }

        return $page;
    }

    /**
     * 2.26: the explorable scopes with their labels (ChatChannelScopeLabelInterface on the policy; the key otherwise).
     *
     * @param list<string> $scopes
     *
     * @return list<array{key: string, label: string}>
     */
    private function labels(ChatUserInterface $user, array $scopes): array
    {
        $policy = $scopes === [] ? null : $this->owned->policy();
        $labels = [];
        foreach ($scopes as $key) {
            $label = null;
            if ($policy instanceof ChatChannelScopeLabelInterface) {
                try {
                    $label = $policy->scopeLabel($user, $key);
                } catch (Throwable $failure) {
                    $this->logger?->warning('ChatKit: the channel scope label failed; the key is shown.', ['policy' => get_debug_type($policy), 'exception' => $failure::class]);
                }
            }
            $label    = $label === null ? '' : trim(mb_substr($label, 0, self::LABEL_MAX_LENGTH));
            $labels[] = ['key' => $key, 'label' => $label === '' ? $key : $label];
        }

        return $labels;
    }

    /**
     * The person's explorable scopes (2.22) in the client context, in byte order.
     *
     * @return list<string>
     */
    private function scopes(ChatUserInterface $user, ?string $clientContext): array
    {
        $scopes = array_values(array_filter($this->owned->explorableScopesOf($user), fn (string $scope): bool => $clientContext === null || $this->owned->policy()->contextOf($scope) === $clientContext));
        sort($scopes);

        return $scopes;
    }

    /**
     * ChatKit's own channels after a position, merged with the person's member channels (private and archived).
     *
     * @param list<string> $scopes
     * @param array{string, int}|null $after
     *
     * @return array{channels: list<array<string, mixed>>, nextCursor: string|null}
     */
    private function ownedPage(ChatUserInterface $user, array $scopes, ?string $query, ?array $after, int $limit, ?string $clientContext, ?string $scope = null, bool $withoutArchived = false): array
    {
        $needle  = $query === null ? null : ChatChannelName::skeleton($query);
        $members = array_values(array_filter($this->owned->rowsFor($user), fn (ChannelRow $row): bool => ($clientContext === null || $this->owned->policy()->contextOf($row->getScopeKey()) === $clientContext)
            && ($scope === null || $row->getScopeKey() === $scope) && (!$withoutArchived || !$row->isArchived())));
        usort($members, $this->compare(...));
        $found   = [];
        $scanned = 0;
        while (true) {
            $batch = $this->channels->findExplorable($scopes, $after, $this->batch);
            $full  = count($batch) === $this->batch;
            $upper = $full ? $this->position($batch[count($batch) - 1]) : null;
            $rows  = [];
            foreach ([...$batch, ...$members] as $row) {
                $at = $this->position($row);
                if (($after === null || $this->before($after, $at)) && ($upper === null || !$this->before($upper, $at))) {
                    $rows[(int) $row->getId()] = $row;
                }
            }
            $rows = array_values($rows);
            usort($rows, $this->compare(...));
            foreach ($rows as $index => $row) {
                if ($needle !== null && !$this->matches($row, $needle)) {
                    continue;
                }
                $found[] = $row;
                if (count($found) === $limit) {
                    $more = $index < count($rows) - 1 || $this->discovery instanceof ChatChannelDiscoveryInterface
                        || ($upper !== null && $this->anyAfter($scopes, $members, $upper));

                    return $this->answer($user, $found, $more ? $this->encode('o', $row->getNameKey(), (int) $row->getId()) : null);
                }
            }
            $scanned += count($batch);
            if ($upper === null) {
                break;
            }
            $after = $upper;
            if ($scanned >= $this->scanMax) {
                return $this->answer($user, $found, $this->encode('o', $upper[0], $upper[1]));
            }
        }
        if (!$this->discovery instanceof ChatChannelDiscoveryInterface || $scopes === []) {
            return $this->answer($user, $found, null);
        }
        if ($found === []) {
            return $this->hostPage($user, $scopes, $query, 0, null, $limit);
        }

        return $this->answer($user, $found, $this->encode('h', '', 0));
    }

    /**
     * Whether a listed channel comes after a position (a page that ends exactly at a batch boundary has no cursor when
     * nothing follows).
     *
     * @param list<string> $scopes
     * @param list<ChannelRow> $members
     * @param array{string, int} $position
     */
    private function anyAfter(array $scopes, array $members, array $position): bool
    {
        foreach ($members as $row) {
            if ($this->before($position, $this->position($row))) {
                return true;
            }
        }

        return $this->channels->findExplorable($scopes, $position, 1) !== [];
    }

    /**
     * A page of the host's channels of one scope (`channels.discovery_source`).
     *
     * @param list<string> $scopes
     *
     * @return array{channels: list<array<string, mixed>>, nextCursor: string|null}
     */
    private function hostPage(ChatUserInterface $user, array $scopes, ?string $query, int $scopeIndex, ?string $hostCursor, int $limit): array
    {
        $discovery = $this->discovery;
        if (!$discovery instanceof ChatChannelDiscoveryInterface || !isset($scopes[$scopeIndex])) {
            return ['channels' => [], 'nextCursor' => null];
        }
        $page = $discovery->discoverable($user, $scopes[$scopeIndex], $query, $hostCursor, $limit);
        $rows = [];
        foreach (array_slice($page['channels'], 0, $limit) as $channel) {
            // Only host keys: a ChatKit key (or an unusable one) is never shown from the host's answer.
            if ($channel instanceof ChatDiscoveredChannel && ChatChannelKey::isValid($channel->key) && !$this->owned->owns($channel->key)) {
                $rows[] = [
                    'key'                => $channel->key,
                    'name'               => $channel->name,
                    'description'        => $channel->description,
                    'membersCount'       => min(ChatOwnedChannels::MEMBERS_COUNT_CAP, max(0, $channel->membersCount)),
                    'membersCountCapped' => $channel->membersCount > ChatOwnedChannels::MEMBERS_COUNT_CAP,
                    'joined'             => $channel->joined,
                    'canJoin'            => false,
                    'uuid'               => null,
                    'conversationUuid'   => null,
                    'visibility'         => null,
                    'archived'           => false,
                ];
            }
        }
        $next = $page['nextCursor'];
        $next = is_string($next) && $next !== '' && strlen($next) <= 1024 ? $this->encode('h', $next, $scopeIndex) : (isset($scopes[$scopeIndex + 1]) ? $this->encode('h', '', $scopeIndex + 1) : null);

        return ['channels' => $rows, 'nextCursor' => $next];
    }

    /**
     * The rows of a page as the person sees them.
     *
     * @param list<ChannelRow> $rows
     *
     * @return array{channels: list<array<string, mixed>>, nextCursor: string|null}
     */
    private function answer(ChatUserInterface $user, array $rows, ?string $next): array
    {
        $channels = [];
        // Audit ZMI-I6: the explorable scopes and reachability are asked once per page (also outside a request, where
        // nothing is memoised); canJoin is the `channel.join` rule on them.
        $explorable = array_fill_keys($rows === [] ? [] : $this->owned->explorableScopesOf($user), true);
        // 2.23.1: the page's rows kept for the request, so their rules are read in one query (members, joined).
        $this->owned->prime($rows);
        $reachable = $rows !== [] && $this->owned->isReachable($user);
        foreach ($rows as $row) {
            $count      = $this->owned->memberCount($row);
            $joined     = $this->owned->isMember($user, $row);
            $channels[] = [
                'key'                => $row->getKey(),
                'name'               => $row->getName(),
                'description'        => $row->getDescription(),
                'membersCount'       => $count['count'],
                'membersCountCapped' => $count['capped'],
                'joined'             => $joined,
                'canJoin'            => !$joined && !$row->isPrivate() && !$row->isArchived() && isset($explorable[$row->getScopeKey()]) && $reachable
                    && $this->owned->owns($row->getKey()),
                'uuid'             => $row->getUuid(),
                'conversationUuid' => $row->getConversation()->getUuid(),
                'visibility'       => $row->getVisibility()->value,
                'archived'         => $row->isArchived(),
            ];
        }

        return ['channels' => $channels, 'nextCursor' => $next];
    }

    /** Whether the name or the description holds the query, compared on the look-alike skeleton. */
    private function matches(ChannelRow $row, string $needle): bool
    {
        $description = $row->getDescription();

        // 2.48: an imported direct conversation's name_key holds no name (DIRECT_NAME_KEY_PREFIX): its name is matched
        // (it is only ever listed to its members).
        $name = $row->isImportedDirect() ? ChatChannelName::skeleton($row->getName()) : $row->getNameKey();

        return $needle === '' || str_contains($name, $needle) || ($description !== null && str_contains(ChatChannelName::skeleton($description, false), $needle));
    }

    /**
     * @return array{string, int}
     */
    private function position(ChannelRow $row): array
    {
        return [$row->getNameKey(), (int) $row->getId()];
    }

    /**
     * Whether position `$a` comes strictly before `$b`.
     *
     * @param array{string, int} $a
     * @param array{string, int} $b
     */
    private function before(array $a, array $b): bool
    {
        $order = strcmp($a[0], $b[0]);

        return $order < 0 || ($order === 0 && $a[1] < $b[1]);
    }

    private function compare(ChannelRow $a, ChannelRow $b): int
    {
        return strcmp($a->getNameKey(), $b->getNameKey()) <=> 0 ?: (int) $a->getId() <=> (int) $b->getId();
    }

    /**
     * The opaque cursor: base64url of `x1`, the phase (`o` own channels, `h` host channels), a number (the id after
     * which own channels continue / the scope index of the host phase) and a text (the name skeleton / the host's
     * cursor).
     */
    private function encode(string $phase, string $text, int $number): string
    {
        return rtrim(strtr(base64_encode('x1' . "\n" . $phase . "\n" . $number . "\n" . $text), '+/', '-_'), '=');
    }

    /**
     * @throws ChatChannelActionException 400 `invalid_cursor`
     *
     * @return array{string, string, int} The phase, the text and the number
     */
    private function read(string $cursor): array
    {
        $decoded = strlen($cursor) <= self::CURSOR_MAX_LENGTH && preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) === 1 ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        $parts   = is_string($decoded) ? explode("\n", $decoded, 4) : [];
        if (count($parts) !== 4 || $parts[0] !== 'x1' || preg_match('/^(?:0|[1-9]\d{0,18})$/D', $parts[2]) !== 1
            || ($parts[1] !== 'o' || ($parts[2] === '0') !== ($parts[3] === '')) && $parts[1] !== 'h') {
            throw new ChatChannelActionException('invalid_cursor', 400);
        }

        return [$parts[1], $parts[3], (int) $parts[2]];
    }
}
