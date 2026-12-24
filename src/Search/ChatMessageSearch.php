<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Search;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Query\QueryBuilder;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface;
use Nowo\ChatKitBundle\Controller\ChatApiController;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Support\ChatRetention;
use Nowo\ChatKitBundle\Support\InvalidRetentionConfigurationException;
use Nowo\ChatKitBundle\Support\RetentionUnavailableException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;

use function array_chunk;
use function array_keys;
use function count;
use function in_array;
use function max;
use function mb_strlen;
use function min;
use function preg_match;
use function sort;
use function sprintf;
use function usort;

/**
 * 1.37 (spec 002, owner decision 2026-11-18): message search for one viewer. The database finds the candidates with the
 * permission filter, the retention window and the text match in one statement ({@see ChatMessageSearchSql}); every
 * candidate is then checked again for the viewer (`ChatAccess::canView()`) and against the text the viewer sees (a
 * `#reference` the viewer may not open never matches its hidden title). Rows that fail are skipped without shortening
 * the page (at most {@see self::MAX_ROUNDS} reads). Unknown and forbidden filter values and cursors give the same empty
 * page. Nothing is kept between calls (FrankenPHP worker mode); the query text is never logged.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class ChatMessageSearch
{
    /** Reads of candidates per page at most (each reads one page plus one row). */
    public const int MAX_ROUNDS = 5;

    /**
     * 2.31 (audit ZOS-L1): the most direct conversations and own tickets one client API search narrows in SQL (the
     * newest first; older ones are not searched through the client API).
     */
    public const int MAX_OWN_CONVERSATIONS = 2000;

    /** Largest page size accepted from a caller. */
    public const int MAX_PAGE_SIZE = 50;

    /** Longest plain text compared (a message is at most ChatMessage::MAX_LENGTH characters before #references grow). */
    private const int PLAIN_LENGTH = 100_000;

    /**
     * @param ChatMessageSearchSql $sql The SQL of the search
     * @param ChatAccess $access Reachability, support agents, channels and the final per-row check
     * @param ChatChannelPort $channels The channels the viewer belongs to (`channelsFor()`)
     * @param ChatDirectoryInterface $directory Resolves the author filter (a public id)
     * @param ChatMessageRepository $messages Loads the matching messages
     * @param ChatPresenter $presenter Conversation titles as the viewer's list shows them
     * @param ChatReferences $references The `#references` the viewer may open
     * @param ChatMarkdownRenderer $markdown Plain text of a message
     * @param ChatUserReferences $refs User references in SQL
     * @param bool $enabled `search.enabled`
     * @param int $minQueryLength `search.min_query_length`
     * @param int $maxQueryLength `search.max_query_length`
     * @param int $pageSize `search.page_size`
     * @param int $retentionDays The configured `retention_days` (the purge's window)
     * @param RetentionPolicyProviderInterface|null $retention The host's retention, asked on every search
     * @param ClockInterface $clock The clock of the retention window
     * @param LoggerInterface|null $logger Receives a warning when the retention cannot be read (never the query text)
     * @param ChatKitConfigProviderInterface|null $runtimeSettings 2.15: the length bounds and the page size asked on every query; null keeps the values above
     * @param ChatConversationRepository|null $conversations 2.31: the conversations searchWithin() narrows before the SQL (channels, the conversation filter); null: per row only
     */
    public function __construct(
        private ChatMessageSearchSql $sql,
        private ChatAccess $access,
        private ChatChannelPort $channels,
        private ChatDirectoryInterface $directory,
        private ChatMessageRepository $messages,
        private ChatPresenter $presenter,
        private ChatReferences $references,
        private ChatMarkdownRenderer $markdown,
        private ChatUserReferences $refs = new ChatUserReferences(),
        private bool $enabled = false,
        private int $minQueryLength = 2,
        private int $maxQueryLength = 200,
        private int $pageSize = 20,
        private int $retentionDays = 365,
        private ?RetentionPolicyProviderInterface $retention = null,
        private ClockInterface $clock = new Clock(),
        private ?LoggerInterface $logger = null,
        private ?ChatKitConfigProviderInterface $runtimeSettings = null,
        private ?ChatConversationRepository $conversations = null,
    ) {
    }

    /**
     * Whether search is on (`search.enabled`).
     *
     * @return bool True when enabled
     */
    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Builds a query with this configuration's length bounds.
     *
     * @param string $text The raw text
     * @param string|null $conversation Uuid of one conversation
     * @param string|null $author Public id of the author, or `me`
     * @param DateTimeImmutable|null $after Created at or after
     * @param DateTimeImmutable|null $before Created before
     * @param bool $hasLink Only messages with a link
     * @param string|null $cursor The previous page's `next`
     * @param list<string>|null $conversationUuids 2.20 (CK-MCP-ORIGIN): only these conversations (null: every one the
     *                                             viewer may read, []: none); it narrows what the viewer may read, never
     *                                             widens it
     *
     * @throws ChatSearchQueryException When the text is too short or too long, or (2.20) the list is too long
     *
     * @return ChatMessageSearchQuery The query
     */
    public function query(string $text, ?string $conversation = null, ?string $author = null, ?DateTimeImmutable $after = null, ?DateTimeImmutable $before = null, bool $hasLink = false, ?string $cursor = null, ?array $conversationUuids = null): ChatMessageSearchQuery
    {
        $config = $this->runtimeSettings?->current();

        return ChatMessageSearchQuery::create($text, $config?->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH) ?? $this->minQueryLength, $config?->limit(ChatKitSettings::SEARCH_MAX_QUERY_LENGTH) ?? $this->maxQueryLength, $conversation, $author, $after, $before, $hasLink, $cursor, $conversationUuids);
    }

    /**
     * One page of results for the viewer, newest first.
     *
     * @param ChatUserInterface $viewer The signed-in participant
     * @param ChatMessageSearchQuery $query Text, filters and cursor
     * @param int|null $limit Rows of the page (null: `search.page_size`; at most {@see self::MAX_PAGE_SIZE})
     *
     * @return ChatMessageSearchPage The page (empty when search is off, the viewer is unreachable, or a filter or the
     *                               cursor is unknown or not readable by the viewer)
     */
    public function search(ChatUserInterface $viewer, ChatMessageSearchQuery $query, ?int $limit = null): ChatMessageSearchPage
    {
        if (!$this->enabled || $query->words === [] || !$this->access->isReachable($viewer)) {
            return ChatMessageSearchPage::empty();
        }
        if ($query->conversation !== null && preg_match('/^' . ChatApiController::UUID . '$/D', $query->conversation) !== 1) {
            return ChatMessageSearchPage::empty();
        }
        $scope  = $this->scope($viewer);
        $cursor = null;
        if ($query->cursor !== null) {
            $cursor = preg_match('/^' . ChatApiController::UUID . '$/D', $query->cursor) === 1 ? $this->sql->readableId($scope, $query->cursor) : null;
            if ($cursor === null) {
                return ChatMessageSearchPage::empty();
            }
        }

        return $this->run($viewer, $scope, $query, $cursor, $limit, null)->page;
    }

    /**
     * 2.31 (client API, CK-CLIENT-SEARCH): search() for a client API call — the same scope, SQL, per-row checks, text
     * check, rounds and hits — narrowed by `$inScope` (the client API's rule: ChatVoter::VIEW for the token's person,
     * then the host's context policy) and paged by message id instead of uuid. A row `$inScope` refuses is skipped like
     * any row a per-row check drops: it never becomes a hit, so the page is a subset of what search() answers the same
     * person. `$query->cursor` is ignored; `$beforeId` is the previous page's {@see ChatMessageSearchRun::$nextId}.
     *
     * Typed cards are rendered with the client API's scope and the request's context only (audit ZCI-L3: no web-scope
     * render on the API path): the text check and the excerpt use the text the client shows.
     *
     * @param ChatUserInterface $viewer The token's person
     * @param ChatMessageSearchQuery $query Text and filters (its uuid cursor is not read)
     * @param Closure(ChatConversation): bool $inScope Whether a conversation the viewer may read is in the call's scope
     * @param string|null $contextKey The request's context (cards are rendered in it, with `api: true`)
     * @param int|null $beforeId Only messages with a smaller id (keyset), or null for the first page
     * @param int|null $limit Rows of the page (null: `search.page_size`; at most {@see self::MAX_PAGE_SIZE})
     *
     * @return ChatMessageSearchRun The page and the id the next page starts before
     */
    public function searchWithin(ChatUserInterface $viewer, ChatMessageSearchQuery $query, Closure $inScope, ?string $contextKey = null, ?int $beforeId = null, ?int $limit = null): ChatMessageSearchRun
    {
        $none = new ChatMessageSearchRun(ChatMessageSearchPage::empty(), null);
        if (!$this->enabled || $query->words === [] || !$this->access->isReachable($viewer)) {
            return $none;
        }
        if ($query->conversation !== null && !$this->conversationInScope($viewer, $query->conversation, $inScope)) {
            // Before any read: a conversation of another context answers as an unknown one, whatever it holds.
            return $none;
        }

        return $this->run($viewer, $this->narrowed($this->scope($viewer), $inScope), $query, $beforeId, $limit, $inScope, $contextKey);
    }

    /**
     * 2.31: whether the conversation filter names a conversation the viewer may read and the narrowing keeps (exact uuid).
     *
     * @param Closure(ChatConversation): bool $inScope
     */
    private function conversationInScope(ChatUserInterface $viewer, string $uuid, Closure $inScope): bool
    {
        if (preg_match('/^' . ChatApiController::UUID . '$/D', $uuid) !== 1) {
            return false;
        }
        // Without the repository (never in the container) the rows are narrowed one by one.
        $conversation = $this->conversations?->findOneByUuid($uuid);

        return !$this->conversations instanceof ChatConversationRepository
            || ($conversation instanceof ChatConversation && $conversation->getUuid() === $uuid && $this->access->canView($conversation, $viewer) && $inScope($conversation));
    }

    /**
     * 2.31: the scope with only the channels, direct conversations and own tickets the narrowing keeps, so the SQL never
     * reads them in another context (no read, no round, no cursor move for them). A channel without a conversation holds
     * no message and is left out. A support agent's tickets are narrowed per row.
     *
     * @param Closure(ChatConversation): bool $inScope
     */
    private function narrowed(ChatSearchScope $scope, Closure $inScope): ChatSearchScope
    {
        if (!$this->conversations instanceof ChatConversationRepository) {
            return $scope; // without the repository (never in the container) the rows are narrowed one by one
        }
        $keys = [];
        foreach ($scope->channelKeys === [] ? [] : $this->conversations->findChannels($scope->channelKeys) as $key => $conversation) {
            if ($inScope($conversation)) {
                $keys[] = $key;
            }
        }

        return new ChatSearchScope($scope->viewer, $scope->supportAgent, $keys, $this->ownInScope($scope, $inScope, $this->conversations));
    }

    /**
     * 2.31 (audit ZOS-L1): the viewer's direct conversations and own tickets the narrowing keeps, as an SQL allow-list,
     * so no message of another context is read: no cursor past one of them, no timing that grows with them. A support
     * agent's access to every ticket is not listed (those rows are narrowed one by one). At most
     * {@see self::MAX_OWN_CONVERSATIONS}, the newest first: older ones are not searched through the client API.
     *
     * @param Closure(ChatConversation): bool $inScope
     *
     * @return list<int> Conversation ids
     */
    private function ownInScope(ChatSearchScope $scope, Closure $inScope, ChatConversationRepository $conversations): array
    {
        $kept = [];
        foreach (array_chunk($this->sql->ownConversationIds($scope, self::MAX_OWN_CONVERSATIONS), 500) as $chunk) {
            foreach ($conversations->findBy(['id' => $chunk]) as $conversation) {
                if ($inScope($conversation)) {
                    $kept[] = (int) $conversation->getId();
                }
            }
        }
        sort($kept);

        return $kept;
    }

    /**
     * The checks of the filters, then the rounds ({@see self::collect()}).
     *
     * @param Closure(ChatConversation): bool|null $inScope 2.31: the client API's narrowing (null: none)
     */
    private function run(ChatUserInterface $viewer, ChatSearchScope $scope, ChatMessageSearchQuery $query, ?int $cursor, ?int $limit, ?Closure $inScope, ?string $contextKey = null): ChatMessageSearchRun
    {
        $limit = max(1, min(self::MAX_PAGE_SIZE, $limit ?? $this->runtimeSettings?->current()->limit(ChatKitSettings::SEARCH_PAGE_SIZE) ?? $this->pageSize));
        $none  = new ChatMessageSearchRun(ChatMessageSearchPage::empty(), null);
        // A malformed conversation filter never gets here: search() and searchWithin() answer it first.
        $author = null;
        if ($query->author !== null) {
            $author = $this->author($viewer, $query->author);
            if ($author === null) {
                return $none;
            }
        }
        $cutoff = $this->cutoff();
        if (!$cutoff instanceof DateTimeImmutable) {
            return $none;
        }

        return $this->collect($viewer, $scope, $query, $author, $cutoff, $cursor, $limit, $inScope, $contextKey);
    }

    /**
     * Reads candidates round by round until the page is full, the candidates end, or {@see self::MAX_ROUNDS} reads.
     *
     * The database matches the viewer-neutral search text (audit VA2-1), which holds no hidden text (no reference title,
     * link URL or mention id), so no row is ever found through hidden text; the text check below also keeps the
     * viewer's own visible words authoritative (and drops rows whose search text is out of step). A full page always
     * carries the last hit as its cursor and a list whose candidates end first has none (audit VA-1); reads that stop
     * at {@see self::MAX_ROUNDS} (five reads of candidates the per-row checks dropped) go on from the last readable row
     * read.
     */
    private function collect(ChatUserInterface $viewer, ChatSearchScope $scope, ChatMessageSearchQuery $query, int|string|null $author, DateTimeImmutable $cutoff, ?int $cursor, int $limit, ?Closure $inScope, ?string $contextKey): ChatMessageSearchRun
    {
        $hits        = [];
        $lastScanned = null;
        $lastId      = null;
        $agent       = $this->access->isSupportAgent($viewer);
        /** @var array<string, string> $titles */
        $titles = [];
        /** @var array<int, bool> $inScopeOf 2.31: the narrowing's answer per conversation id, for this call only */
        $inScopeOf = [];
        for ($round = 0; $round < self::MAX_ROUNDS; ++$round) {
            $ids  = $this->sql->candidateIds($scope, $query, $author, $cutoff, $cursor, $limit);
            $rows = $this->load($ids);
            // 2.31 (audit ZCI-L3): a client API call renders cards with the API scope and the request's context only.
            $this->references->prime($viewer, $rows, $contextKey, $inScope instanceof Closure);
            foreach ($rows as $message) {
                $cursor       = (int) $message->getId();
                $conversation = $message->getConversation();
                // 2.20: and the host's allowed conversations, compared byte for byte (the SQL `IN` may fold).
                if (!$this->access->canView($conversation, $viewer) || ($query->conversationUuids !== null && !in_array($conversation->getUuid(), $query->conversationUuids, true))) {
                    // Defence in depth (the SQL already filters, 1.38 the direct pair too): never hand out the uuid of a
                    // row the viewer cannot read (a look-alike pair under a folding collation, house rule LQ).
                    continue; // @codeCoverageIgnore
                }
                $lastScanned = $message->getUuid();
                $lastId      = $cursor;
                // 2.31: the client API's narrowing (its context), asked once per conversation of this call.
                if ($inScope instanceof Closure && !($inScopeOf[(int) $conversation->getId()] ??= $inScope($conversation))) {
                    continue;
                }
                // 2.31 (audit ZCI-L3): for a client API call, the text the client shows (cards with the API scope and the
                // request's context). The database matched the viewer-neutral search text, which holds no card title, so
                // the words are outside any card in both texts: the check keeps no row the web check would drop.
                $text = $this->references->plainText($this->markdown, $message->getBody(), $viewer, self::PLAIN_LENGTH, null, $message->getConversation(), $contextKey, $inScope instanceof Closure, $message->getBotKey());
                if (!ChatSearchText::containsAll($query->words, $text)) {
                    continue;
                }
                $hits[] = $this->hit($message, $viewer, $text, $query->words, $agent, $titles);
                if (count($hits) === $limit) {
                    return new ChatMessageSearchRun(new ChatMessageSearchPage($hits, $hits[$limit - 1]->messageUuid), $cursor);
                }
            }
            if (count($ids) < $limit) {
                return new ChatMessageSearchRun(new ChatMessageSearchPage($hits, null), null);
            }
        }

        // The reads stopped before the end: the next page goes on from the last row read, even when this one shows nothing.
        return new ChatMessageSearchRun(new ChatMessageSearchPage($hits, $lastScanned), $lastId);
    }

    /**
     * 1.37 (SearchKit recents): one message as a result row for the viewer, re-checked now with every rule of the
     * search (readable conversation, not deleted, a kind people write, inside the retention window); null for an
     * unknown, removed or unreadable message alike.
     *
     * @param ChatUserInterface $viewer The signed-in participant
     * @param string $conversationUuid The conversation the reference names
     * @param string $messageUuid The message
     *
     * @return ChatMessageSearchHit|null The row (excerpt from the start of the text)
     */
    public function find(ChatUserInterface $viewer, string $conversationUuid, string $messageUuid): ?ChatMessageSearchHit
    {
        $uuid = '/^' . ChatApiController::UUID . '$/D';
        if (!$this->enabled || preg_match($uuid, $conversationUuid) !== 1 || preg_match($uuid, $messageUuid) !== 1 || !$this->access->isReachable($viewer)) {
            return null;
        }
        $id     = $this->sql->readableId($this->scope($viewer), $messageUuid);
        $cutoff = $this->cutoff();
        if ($id === null || !$cutoff instanceof DateTimeImmutable) {
            return null;
        }
        $message = $this->load([$id])[0] ?? null;
        if (!$message instanceof ChatMessage || $message->getConversation()->getUuid() !== $conversationUuid || $message->isDeleted()
            || !in_array($message->getKind(), ChatMessageSearchSql::KINDS, true) || $message->getCreatedAt() < $cutoff
            || ($message->getThreadRoot() instanceof ChatMessage && $message->getThreadRoot()->getCreatedAt() < $cutoff)
            || !$this->access->canView($message->getConversation(), $viewer)) {
            return null;
        }
        $this->references->prime($viewer, [$message]);
        $titles = [];

        return $this->hit($message, $viewer, $this->references->plainText($this->markdown, $message->getBody(), $viewer, self::PLAIN_LENGTH, null, $message->getConversation(), botKey: $message->getBotKey()), [], $this->access->isSupportAgent($viewer), $titles);
    }

    /**
     * 1.38 (SearchKit message group, ChatMessageSearchDefinition): the DBAL query of the messages the viewer may read now
     * — the same permission filter, kinds, deleted rows and retention window as search() — newest first, without a limit
     * or a text condition (matchWords() adds it). Null (no rows) when search is off, the viewer is unreachable, the author
     * filter is unknown or not exact, or the retention cannot be read (a query that matches nothing).
     *
     * @param ChatUserInterface $viewer The signed-in participant
     * @param string|null $author Public id of the author, `me`, or null for any author
     *
     * @return QueryBuilder The query (alias `m`, column `id`); one that matches nothing when nothing is readable
     */
    public function readableQuery(ChatUserInterface $viewer, ?string $author = null): QueryBuilder
    {
        if (!$this->enabled || !$this->access->isReachable($viewer)) {
            return $this->sql->none();
        }
        $value = null;
        if ($author !== null) {
            $value = $this->author($viewer, $author);
            if ($value === null) {
                return $this->sql->none();
            }
        }
        $cutoff = $this->cutoff();

        return ($cutoff instanceof DateTimeImmutable ? $this->sql->readable($this->scope($viewer), $value, $cutoff) : null) ?? $this->sql->none();
    }

    /**
     * 1.38: a query of readableQuery()'s shape that matches nothing (no viewer: no rows, no hint).
     *
     * @return QueryBuilder The query
     */
    public function noRows(): QueryBuilder
    {
        return $this->sql->none();
    }

    /**
     * 1.38: adds the text condition of the words to a readableQuery() (the viewer-neutral search text, full text or an
     * escaped LIKE).
     *
     * @param QueryBuilder $qb A query of readableQuery()
     * @param list<string> $words The query words
     *
     * @return bool False when no word can use the full-text index (the caller answers no rows)
     */
    public function matchWords(QueryBuilder $qb, array $words): bool
    {
        return $this->sql->matchWords($qb, $words);
    }

    /**
     * 1.38: the per-row checks of search() on candidate ids, in their order: the messages are loaded in one query (their
     * `#references` primed for the viewer in one resolve per type), and a row is kept only while the viewer may read its
     * conversation (`ChatAccess::canView()`) and the text the viewer sees holds every word.
     *
     * @param ChatUserInterface $viewer The signed-in participant
     * @param list<int> $ids Candidate ids (from readableQuery())
     * @param list<string> $words The query words (empty: no text check, for recents)
     *
     * @return list<int> The ids kept
     */
    public function visibleIds(ChatUserInterface $viewer, array $ids, array $words): array
    {
        $rows = $this->load($ids);
        $this->references->prime($viewer, $rows);
        $kept = [];
        foreach ($rows as $message) {
            if ($this->access->canView($message->getConversation(), $viewer)
                && ChatSearchText::containsAll($words, $this->references->plainText($this->markdown, $message->getBody(), $viewer, self::PLAIN_LENGTH, null, $message->getConversation(), botKey: $message->getBotKey()))) {
                $kept[] = (int) $message->getId();
            }
        }

        return $kept;
    }

    /**
     * 1.38: the result rows of messages visibleIds() kept in this call (SearchKit's prepareItems(): the shown rows only),
     * keyed by id: read from ChatKit's entity manager, which already holds them (no query), the other people of their
     * direct conversations in one directory call, with the plain text, excerpt and conversation title for the viewer.
     * A message that is not loaded any more or not readable is left out.
     *
     * @param ChatUserInterface $viewer The signed-in participant
     * @param list<int> $ids Message ids visibleIds() kept
     * @param list<string> $words The query words (marked in the excerpt)
     *
     * @return array<int, ChatMessageSearchHit> id => row
     */
    public function hitsOf(ChatUserInterface $viewer, array $ids, array $words): array
    {
        $messages = [];
        $peers    = [];
        foreach ($ids as $id) {
            $message = $this->messages->find($id);
            if ($message instanceof ChatMessage && $this->access->canView($message->getConversation(), $viewer)) {
                $messages[$id] = $message;
                $peer          = $message->getConversation()->peerKeyOf($viewer);
                if ($peer !== null) {
                    $peers[] = $peer;
                }
            }
        }
        $people = $this->access->usersByIds($peers);
        $agent  = $this->access->isSupportAgent($viewer);
        $titles = [];
        $hits   = [];
        foreach ($messages as $id => $message) {
            $hits[$id] = $this->hit($message, $viewer, $this->references->plainText($this->markdown, $message->getBody(), $viewer, self::PLAIN_LENGTH, null, $message->getConversation(), botKey: $message->getBotKey()), $words, $agent, $titles, $people);
        }

        return $hits;
    }

    /**
     * A result row from what the viewer may see.
     *
     * @param list<string> $words The query words (marked in the excerpt)
     * @param array<string, string> $titles Conversation titles already built for this page (uuid => title)
     * @param array<int|string, ChatUserInterface>|null $people 1.38: the other people of direct conversations, already
     *                                                          loaded (key => user); null: ChatAccess::directPeer()
     */
    private function hit(ChatMessage $message, ChatUserInterface $viewer, string $text, array $words, bool $agent, array &$titles, ?array $people = null): ChatMessageSearchHit
    {
        $conversation = $message->getConversation();
        $key          = $conversation->getUuid();
        $peer         = $people === null ? $this->access->directPeer($conversation, $viewer) : ($people[(string) $conversation->peerKeyOf($viewer)] ?? null);
        $titles[$key] ??= (string) $this->presenter->conversation($conversation, $viewer, $peer, $conversation->isChannel() ? $this->access->channel((string) $conversation->getChannelKey()) : null, false, 0, null, $agent)['title'];
        $snippet = ChatSearchText::snippet($text, $words);
        $writer  = $message->getAuthor();

        return new ChatMessageSearchHit(
            $message->getUuid(),
            $message->getThreadRoot()?->getUuid(),
            $key,
            $conversation->getKind(),
            $titles[$key],
            // 2.16: a bot card's writer is its bot (no public id).
            $message->getBot()['name'] ?? $writer?->getChatDisplayName(),
            $writer?->getChatPublicId(),
            $message->getCreatedAt(),
            $snippet,
            ChatSearchText::segments($snippet, $words),
            // The badge follows the message view: written by an agent, or its current text edited by one.
            $message->getOrigin() ?? $message->getEditedOrigin(),
            $message->isThreadBroadcast(),
        );
    }

    /**
     * What the viewer may read now.
     */
    private function scope(ChatUserInterface $viewer): ChatSearchScope
    {
        $keys = [];
        foreach ($this->channels->channelsFor($viewer) as $channel) {
            $key = $channel->key;
            if (ChatChannelKey::isValid($key) && !in_array($key, $keys, true) && $this->access->canUseChannel($viewer, $key)) {
                $keys[] = $key;
            }
        }
        $key = ChatUserReferences::key($viewer);

        return new ChatSearchScope($key === null ? null : $this->refs->sqlValue($key), $this->searchesEveryTicket($viewer), $keys);
    }

    /**
     * Which support tickets a support agent searches: every ticket, as the agent's inbox and the conversation page
     * allow (ChatAccess::canView()); owner decision 2026-11-19. The one place to change if that rule ever changes.
     */
    private function searchesEveryTicket(ChatUserInterface $viewer): bool
    {
        return $this->access->isSupportAgent($viewer);
    }

    /**
     * The SQL value of the author filter; null when the author is unknown (no rows).
     */
    private function author(ChatUserInterface $viewer, string $author): int|string|null
    {
        if ($author === ChatMessageSearchQuery::ME) {
            $user = $viewer;
        } else {
            $user = mb_strlen($author) <= ChatMessageSearchQuery::MAX_FILTER_LENGTH ? $this->directory->findByPublicId($author) : null;
            if ($user instanceof ChatUserInterface && $user->getChatPublicId() !== $author) {
                // A directory that folds case or accents must not hand back a look-alike (house rule LQ).
                $user = null;
            }
        }
        $key = $user instanceof ChatUserInterface ? ChatUserReferences::key($user) : null;

        return $key === null ? null : $this->refs->sqlValue($key);
    }

    /**
     * The start of the retention window, the purge's own (null when it cannot be read: no rows, fail closed).
     */
    private function cutoff(): ?DateTimeImmutable
    {
        try {
            $days = (new ChatRetention($this->retentionDays, $this->retention, $this->logger ?? new NullLogger()))->days();
        } catch (InvalidRetentionConfigurationException|RetentionUnavailableException $exception) {
            $this->logger?->warning('Chat search answered no rows: the retention window cannot be read.', ['exception' => $exception::class]);

            return null;
        }

        return $this->clock->now()->modify(sprintf('-%d days', $days));
    }

    /**
     * The messages of the ids (conversation, author and thread root fetched), newest first.
     *
     * @param list<int> $ids
     *
     * @return list<ChatMessage>
     */
    private function load(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $qb = $this->messages->createQueryBuilder('m')
            ->addSelect('c', 'r')
            ->innerJoin('m.conversation', 'c')
            ->leftJoin('m.threadRoot', 'r')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $ids);
        $this->refs->join($qb, 'm.author', 'author');
        /** @var list<ChatMessage> $rows */
        $rows = $qb->getQuery()->getResult();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->getId()] = $row;
        }
        $keys = array_keys($byId);
        usort($keys, static fn (int $a, int $b): int => $b <=> $a);
        $sorted = [];
        foreach ($keys as $id) {
            $sorted[] = $byId[$id];
        }

        return $sorted;
    }
}
