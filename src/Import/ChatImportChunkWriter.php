<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Import;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitRows;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatImport;
use Nowo\ChatKitBundle\Entity\ChatImportChannel;
use Nowo\ChatKitBundle\Entity\ChatImportRef;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Enum\ChatImportNativeMode;
use Nowo\ChatKitBundle\History\ChatSortKeys;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\Import\ChatImportChunkView;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Repository\ChatChannelRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatGuestAuthorRepository;
use Nowo\ChatKitBundle\Repository\ChatImportRefRepository;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatMentions;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Nowo\ChatKitBundle\Support\ChatEmojiCatalog;
use Nowo\ChatKitBundle\Support\ChatRetention;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;

use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_values;
use function count;
use function ksort;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function spl_object_id;
use function str_replace;
use function strlen;
use function trim;

/**
 * 2.25 (spec 011): writes one importMessages() chunk in one unit of work, under the channel's row lock then the
 * conversation's (spec 010's order). The mappings, the rows they point at and the guest authors of the chunk are
 * read in one batch each, so the statements read per chunk do not grow with its size (2.23.1 discipline); the inserts
 * are one per new row.
 *
 * The body goes through the send pipeline's pure steps (ChatMarkdownRenderer::clean() and render(), the length cap) with
 * the import rules on top: reserved card and reference tokens become plain text, a mention stays one only for the
 * message's `mentionable` people in the scope, and nothing else of `send` runs — no participant row, read cursor,
 * mention row, realtime publish, push, digest, unfurl, auto-reply or message event (Q-I-9, Q-I-14). The Links tab rows
 * are written (no link is fetched).
 *
 * Stateless: every collaborator is a service and every call reads what it needs.
 */
final readonly class ChatImportChunkWriter
{
    /** Distinct emoji kept per message. */
    public const int MAX_EMOJI = 50;

    /** Mapped reactors kept per emoji. */
    public const int MAX_REACTORS = 500;

    /** The card token of a link (`!link[title](url)`) becomes an ordinary link. */
    private const string CARD_TOKEN = '~!link(\[[^\]\n]{0,300}\]\(https?://[^\s<>"\'`)]+\))~i';

    /**
     * @param EntityManagerInterface $entityManager ChatKit's entity manager
     * @param TransactionRunnerInterface $transactions ChatKit's runner
     * @param ChatOwnedChannels $owned Scopes and reachability of the mentioned people
     * @param ChatChannelRepository $channels The channel row lock
     * @param ChatConversationRepository $conversations The conversation row lock
     * @param ChatImportRefRepository $refs The mappings
     * @param ChatGuestAuthorRepository $guests The guest authors
     * @param ChatMarkdownRenderer $markdown The sanitiser of `send`
     * @param ChatLinks|null $links The Links tab index (null: links off)
     * @param RetentionPolicyProviderInterface|null $retention The host's retention, asked on every chunk
     * @param list<string> $reactions The accepted reactions
     * @param int $retentionDays The configured `retention_days`
     * @param int $chunkSize `import.chunk_size`
     * @param int $chunkBytes `import.chunk_bytes`
     * @param ClockInterface $clock The clock
     * @param LoggerInterface $logger Retention corrections
     * @param bool $skinTones 2.50 (CK-REACTION-TONES): `reaction_skin_tones`, the same rule as `react`
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TransactionRunnerInterface $transactions,
        private ChatOwnedChannels $owned,
        private ChatChannelRepository $channels,
        private ChatConversationRepository $conversations,
        private ChatImportRefRepository $refs,
        private ChatGuestAuthorRepository $guests,
        private ChatMarkdownRenderer $markdown,
        private ?ChatLinks $links = null,
        private ?RetentionPolicyProviderInterface $retention = null,
        private array $reactions = [],
        private int $retentionDays = 365,
        private int $chunkSize = 200,
        private int $chunkBytes = 2097152,
        private ClockInterface $clock = new Clock(),
        private LoggerInterface $logger = new NullLogger(),
        private bool $skinTones = false,
    ) {
    }

    /**
     * Refuses a chunk over the limits (before anything else).
     *
     * @param list<ChatImportMessage> $messages The chunk
     *
     * @throws ChatImportException `chunk_too_large`
     */
    public function assertSize(array $messages): void
    {
        $bytes = 0;
        foreach ($messages as $message) {
            $bytes += strlen($message->body);
        }
        if (count($messages) > $this->chunkSize || $bytes > $this->chunkBytes) {
            throw new ChatImportException(ChatImportException::CHUNK_TOO_LARGE);
        }
    }

    /**
     * Writes the chunk in one unit of work (the caller retries once on a duplicate key).
     *
     * @param ChatImport $run The run
     * @param ChatImportChannel $runChannel The run's channel row (importing)
     * @param list<ChatImportMessage> $messages The chunk
     *
     * @throws ChatImportException `channel_sealed` when the channel was sealed or discarded meanwhile
     */
    public function write(ChatImport $run, ChatImportChannel $runChannel, array $messages): ChatImportChunkView
    {
        $now      = $this->clock->now();
        $cutoff   = $now->sub(new DateInterval('P' . (new ChatRetention($this->retentionDays, $this->retention, $this->logger))->days() . 'D'));
        $prepared = [];
        foreach ($messages as $message) {
            $prepared[] = $this->prepare($message, $run->getScopeKey());
        }

        // @igor-ignore - The runner calls the closure once, now, and keeps nothing (stateless, per call).
        [$view, $rows] = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, fn (): array => $this->unit($run, $runChannel, $messages, $prepared, $now, $cutoff));
        $this->release($rows);

        return $view;
    }

    /**
     * Worker mode: the rows the chunk wrote or read leave ChatKit's manager (with the reactions and links that point at
     * them), so a long import job does not grow; nothing else the manager holds is touched.
     *
     * @param list<object> $rows The chunk's rows
     */
    private function release(array $rows): void
    {
        $messages = [];
        foreach ($rows as $row) {
            if ($row instanceof ChatMessage) {
                $messages[spl_object_id($row)] = true;
            }
        }
        $map = $this->entityManager->getUnitOfWork()->getIdentityMap();
        foreach ([ChatReaction::class, ChatMessageLink::class] as $class) {
            foreach ($map[$class] ?? [] as $entity) {
                if (($entity instanceof ChatReaction || $entity instanceof ChatMessageLink) && isset($messages[spl_object_id($entity->getMessage())])) {
                    $this->entityManager->detach($entity);
                }
            }
        }
        foreach ($rows as $row) {
            if ($this->entityManager->contains($row)) {
                $this->entityManager->detach($row);
            }
        }
    }

    /**
     * @param list<ChatImportMessage> $messages
     * @param list<array{body: string, html: string, truncated: bool, mentions: int, plain: int}|null> $prepared
     *
     * @return array{ChatImportChunkView, list<object>} The view and the rows to release after the commit
     */
    private function unit(ChatImport $run, ChatImportChannel $runChannel, array $messages, array $prepared, DateTimeImmutable $now, DateTimeImmutable $cutoff): array
    {
        $runChannel = ChatKitWrites::attach($this->entityManager, $runChannel);
        $channel    = ChatKitWrites::attach($this->entityManager, $runChannel->getChannel());
        // 2.45 (D4, D5): a `merge` writes into its hidden staging channel (the target stays live and is never locked by a
        // chunk); a `replace` into the hidden target. Both write history rows; the target's own rows count as held.
        $mode    = $runChannel->getNativeMode();
        $history = $mode !== ChatImportNativeMode::Refuse->value;
        $held    = [];
        $write   = $channel;
        if ($mode === ChatImportNativeMode::Merge->value) {
            $staging = $runChannel->getShadowChannelId() === null ? null : $this->channels->find($runChannel->getShadowChannelId());
            if (!$staging instanceof ChatChannel) {
                throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
            }
            $write  = $staging;
            $held[] = (int) $channel->getConversation()->getId();
        }
        $this->channels->lock($write);
        $conversation = $write->getConversation();
        $this->conversations->lockActivity($conversation);
        // Read again under the lock: a seal or a discard that committed meanwhile ends the import of this channel.
        $this->entityManager->refresh($runChannel);
        $this->entityManager->refresh($write);
        if (!$runChannel->isImporting() || !$write->isImporting()) {
            throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
        }
        $phase = $runChannel->getPhase();
        if ($phase === ChatImportChannel::CLEARING) {
            throw new ChatImportException(ChatImportException::CHANNEL_CLEARING);
        }
        if ($phase !== null && $phase !== ChatImportChannel::IMPORTING) {
            throw new ChatImportException(ChatImportException::CHANNEL_SEALED);
        }
        $scope          = $run->getScopeKey();
        $source         = $run->getSource();
        $conversationId = (int) $conversation->getId();
        $here           = [$conversationId => true];
        foreach ($held as $id) {
            $here[$id] = true;
        }

        // One batch each: the mappings of every external id the chunk names, the rows they point at, the guests.
        $wanted = [];
        $guests = [];
        foreach ($messages as $message) {
            $wanted[] = $message->externalId;
            if ($message->threadParentExternalId !== null) {
                $wanted[] = $message->threadParentExternalId;
            }
            if ($message->author->guestExternalId !== null) {
                $guests[] = $message->author->guestExternalId;
            }
        }
        // 2.39 (spec 024): one lookup over this conversation and the channels the key pointed at before; a message mapped
        // in one of those is not written again.
        $mapped    = [];
        $other     = [];
        $elsewhere = [];
        foreach ($this->refs->targetsIn($scope, ChatImportRef::MESSAGE, [$conversationId, ...$held, ...$this->previousConversations($scope, $channel)], $wanted) as $external => $containers) {
            foreach ($containers as $container => $target) {
                if (isset($here[$container])) {
                    $mapped[(string) $external] = $target;
                } else {
                    $other[(string) $external][] = $target;
                }
            }
        }
        $rows = $this->messagesById([...array_values($mapped), ...array_merge(...array_values($other))]);
        foreach ($other as $external => $targets) {
            foreach ($targets as $target) {
                // Audit ZPE-L3: held elsewhere means a real message there; an empty placeholder root there (its parent
                // never arrived) does not hold it, so the message is written here.
                if (isset($rows[$target]) && !$rows[$target]->isImportPlaceholder()) {
                    $elsewhere[$external] = true;
                }
            }
        }
        /** @var array<string, ChatMessage> $byExternal */
        $byExternal = [];
        foreach ($mapped as $external => $id) {
            if (isset($rows[$id])) {
                $byExternal[$external] = $rows[$id];
            }
        }
        $guestRows = $guests === [] ? [] : $this->guests->findByExternalIds($scope, $source, $guests);
        // Audit ZMP-L5: locked and read again, so a guest erased meanwhile is not written to (nor renamed back).
        $this->guests->lockRows(array_values($guestRows));

        $counts     = [];
        $skipped    = [];
        $imported   = 0;
        $duplicates = 0;
        $foreign    = 0;
        $newRefs    = [];
        $pending    = [];
        $people     = [];
        $last       = null;
        $newest     = $runChannel->getNewestCreatedAt();
        $toMark     = [];
        foreach ($messages as $index => $message) {
            $existing = $byExternal[$message->externalId] ?? null;
            if ($existing instanceof ChatMessage ? !$existing->isImportPlaceholder() : isset($mapped[$message->externalId])) {
                // Held already (or purged by retention since, or twice in the chunk): a re-run changes nothing, except
                // 2.42 (spec 027, B2): a reply the source "also sent to the channel" is marked (false to true only).
                // 2.45 (C5): never on a history row.
                if (!$history && $message->broadcast && $existing instanceof ChatMessage && $existing->getThreadRoot() instanceof ChatMessage && !$existing->isThreadBroadcast()) {
                    $toMark[(int) $existing->getId()] = $existing;
                }
                ++$duplicates;

                continue;
            }
            if (isset($elsewhere[$message->externalId])) {
                // Imported into another channel of the scope already: never moved nor copied. Audit ZPE-L3: a placeholder
                // root here (a reply of this channel answers it) stays a placeholder: the root is not copied in.
                ++$foreign;

                continue;
            }
            $body = $prepared[$index];
            if ($body === null) {
                $this->skip($skipped, $counts, $message->externalId, 'invalid_body', 'skippedInvalid');

                continue;
            }
            if (!ChatImportRules::inTimeRange($message->createdAt, $now) || ($message->editedAt instanceof DateTimeImmutable && !ChatImportRules::inTimeRange($message->editedAt, $now))) {
                $this->skip($skipped, $counts, $message->externalId, 'invalid_timestamp', 'skippedInvalid');

                continue;
            }
            if ($message->createdAt < $cutoff) {
                // Q-I-10: older than the retention cutoff on its original time: never imported.
                $this->skip($skipped, $counts, $message->externalId, 'retention', 'skippedRetention');

                continue;
            }
            $guest = null;
            if ($message->author->guestExternalId !== null) {
                $guest = $this->guest($guestRows, $scope, $source, $message->author->guestExternalId, $message->author->guestDisplayName, $now, $counts);
                if (!$guest instanceof ChatGuestAuthor) {
                    $this->skip($skipped, $counts, $message->externalId, 'unknown_guest', 'skippedInvalid');

                    continue;
                }
            }
            $author = $message->author->user;
            if ($author instanceof ChatUserInterface && !$this->inScope($people, $author, $scope)) {
                // Audit ZRW-L5: the mark is for an account that is not reachable (a disabled one); a reachable person
                // outside the scope stays out.
                if (!$message->author->isAuthorOnlyIn($scope) || $this->owned->isReachable($author)) {
                    // Audit ZMP-L2: an author outside the run's scope (or unreachable) is never written into its channel.
                    $this->skip($skipped, $counts, $message->externalId, 'unknown_author', 'skippedInvalid');

                    continue;
                }
                // 2.50 (T013): the host admitted this account, in this call, as an author only in the run's scope: it
                // authors this message and nothing else (its reactions, pins and mentions still follow the scope rule).
                $this->add($counts, 'authorOnly');
            }
            if ($existing instanceof ChatMessage) {
                // Q-I-7: the parent arrived: the placeholder is filled in place (its id, thread and replies stay).
                $existing->fillImported($author, $guest, $body['body'], $body['html'], $message->createdAt, $message->editedAt);
                // 2.45 (D3): the placeholder takes its parent's original time.
                $existing->placeAt(ChatSortKeys::imported($message->createdAt, $now));
                $row = $existing;
                $this->add($counts, 'placeholdersFilled');
            } else {
                $row = ChatMessage::imported($conversation, $author, $guest, $body['body'], $body['html'], $message->createdAt, $source, $now);
                $row->importedEdit($message->editedAt);
                // 2.45 (D3): placed by its original time (never in the future).
                $row->placeAt(ChatSortKeys::imported($message->createdAt, $now));
                if ($history) {
                    $row->markHistory();
                }
                $this->entityManager->persist($row);
                $byExternal[$message->externalId] = $row;
                $newRefs[$message->externalId]    = $row;
            }
            $parent = $message->threadParentExternalId;
            if ($parent !== null && $parent !== $message->externalId && !$existing instanceof ChatMessage) {
                $root = $byExternal[$parent] ?? null;
                if (!$root instanceof ChatMessage) {
                    // Q-I-7: the parent is later in the export, or not in it: a placeholder root takes the reply now.
                    // Audit ZMP-L6: authored by no one until the parent arrives (never the replier's).
                    $root = ChatMessage::importPlaceholder($conversation, $message->createdAt->modify('-1 second'), $source, $now);
                    $root->placeAt(ChatSortKeys::imported($root->getCreatedAt(), $now));
                    if ($history) {
                        $root->markHistory();
                    }
                    $this->entityManager->persist($root);
                    $byExternal[$parent] = $root;
                    $newRefs[$parent]    = $root;
                    $this->add($counts, 'placeholders');
                }
                // 2.42 (spec 027): the source's "also sent to the channel" reply (ignored on a top-level message).
                // 2.45 (C5): a history reply is never "also sent to the channel".
                $broadcast = $message->broadcast && !$history;
                $row->replyIn($root, $broadcast);
                $this->add($counts, 'replies');
                $this->add($counts, 'broadcastCreated', $broadcast ? 1 : 0);
            } else {
                $this->add($counts, 'messages');
                if ($newest instanceof DateTimeImmutable && $message->createdAt < $newest) {
                    // Stored (it is history), but the host's feed is not in time order.
                    $this->add($counts, 'outOfOrder');
                }
                if (!$newest instanceof DateTimeImmutable || $message->createdAt > $newest) {
                    $newest = $message->createdAt;
                }
            }
            if ($message->pinned) {
                if ($message->pinnedBy instanceof ChatUserInterface && !$this->inScope($people, $message->pinnedBy, $scope)) {
                    // Audit ZMP-L2: a pinner outside the run's scope: the pin is dropped and counted.
                    $this->add($counts, 'pinsDropped');
                } else {
                    $row->pin($message->pinnedBy, $message->createdAt);
                    $this->add($counts, 'pins');
                }
            }
            $pending = [...$pending, ...$this->reactions($row, $message, $scope, $people, $counts)];
            foreach ($message->files as $file) {
                // 2.25.0: files are not stored yet (spec 011 phase 2); the message is kept.
                $this->skip($skipped, $counts, $file->externalId, 'files_not_supported', 'filesRefused');
            }
            $this->add($counts, 'truncated', $body['truncated'] ? 1 : 0);
            $this->add($counts, 'mentions', $body['mentions']);
            $this->add($counts, 'mentionsPlain', $body['plain']);
            // New rows, or a placeholder filled in place (an empty body, so no link rows): nothing to replace.
            $this->links?->index($row, true);
            $last = $message->externalId;
            ++$imported;
        }
        // The ids of the new rows, then their mappings (the unique key is the last line against a racing run).
        $this->entityManager->flush();
        // 2.42 (spec 027, B2): the existing replies to mark, after the chunk's inserts (the house rule: no locking read
        // before an insert in the same unit; audit ZPN-8), each locked by id in ascending order, read again under the
        // lock, then marked false to true only: a tombstone, an erased row or one marked meanwhile is left as it is.
        if ($toMark !== []) {
            ksort($toMark);
            foreach ($toMark as $existing) {
                $this->entityManager->refresh($existing, LockMode::PESSIMISTIC_WRITE);
                $this->add($counts, 'broadcastMarked', $existing->markImportedBroadcast() ? 1 : 0);
            }
            $this->entityManager->flush();
        }
        // Audit ZMP-M1: each reaction through its own savepoint, once its message has an id. A schema whose emoji column
        // folds emoji (MySQL / MariaDB `_unicode_ci`, before the UPGRADING ALTER) refuses a person's second emoji: it is
        // dropped and counted instead of failing the chunk.
        foreach ($pending as [$row, $user, $emoji, $at]) {
            $refused = ChatKitRows::insert($this->entityManager, new ChatReaction($row, $user, $emoji, $at));
            $this->add($counts, $refused instanceof UniqueConstraintViolationException ? 'reactionsDropped' : 'reactions');
        }
        $released = [...array_values($byExternal), ...array_values($rows), ...array_values($guestRows)];
        // 2.51: a thread root the retention took is a placeholder again; its source id names that one from now on.
        $this->refs->deleteMessages($scope, $conversationId, array_values(array_map(strval(...), array_keys(array_intersect_key($newRefs, $mapped)))));
        foreach ($newRefs as $external => $row) {
            $ref = new ChatImportRef($run, $scope, ChatImportRef::MESSAGE, $conversationId, (string) $external, (int) $row->getId(), $now);
            $this->entityManager->persist($ref);
            $released[] = $ref;
        }
        $this->add($counts, 'duplicatesElsewhere', $foreign);
        $runChannel->count($counts);
        $runChannel->advance($last, $newest);

        return [new ChatImportChunkView($imported, $duplicates, array_slice($skipped, 0, ChatImportChunkView::MAX_LISTED), $counts, $foreign), $released];
    }

    /**
     * 2.39 (spec 024): the conversation ids of the channels the channel's key pointed at before (none when the key never
     * moved; two queries, plus one when it did).
     *
     * @return list<int>
     */
    private function previousConversations(string $scope, ChatChannel $channel): array
    {
        $ref = $this->refs->channelRef($scope, ['targetId' => (int) $channel->getId()]);
        $ids = [];
        foreach ($ref instanceof ChatImportRef ? $this->refs->previousChannels($scope, $ref->getExternalId()) : [] as $id) {
            if ($id !== (int) $channel->getId()) {
                $ids[] = $id;
            }
        }
        $conversations = [];
        foreach ($ids === [] ? [] : $this->channels->findBy(['id' => $ids]) as $row) {
            $conversations[] = (int) $row->getConversation()->getId();
        }

        return $conversations;
    }

    /**
     * The body as the import stores it, rendered outside the unit of work; null for a body that is not valid UTF-8.
     *
     * @return array{body: string, html: string, truncated: bool, mentions: int, plain: int}|null
     */
    private function prepare(ChatImportMessage $message, string $scope): ?array
    {
        if (preg_match('//u', $message->body) !== 1) {
            return null;
        }
        $body = trim(str_replace(["\r\n", "\r"], "\n", ChatMarkdownRenderer::clean($message->body)));
        // Reserved tokens: an imported body never shares a card or a #reference (plain text instead).
        $body = (string) preg_replace(self::CARD_TOKEN, '$1', $body);
        $body = (string) preg_replace_callback(ChatReferences::TOKEN, static fn (array $match): string => '#' . $match[1], $body);
        // Q-I-9: a mention stays one only for a mentionable person (in the scope, reachable); others become `@name`.
        $allowed = [];
        foreach ($message->mentionable as $user) {
            if ($this->owned->inScope($user, $scope) && $this->owned->isReachable($user)) {
                $allowed[$user->getChatPublicId()] = true;
            }
        }
        $kept  = 0;
        $plain = 0;
        $body  = (string) preg_replace_callback(ChatMentions::TOKEN, static function (array $match) use ($allowed, &$kept, &$plain): string {
            if (isset($allowed[$match[2]]) && $kept < ChatMentions::MAX_MENTIONS) {
                ++$kept;

                return $match[0];
            }
            ++$plain;

            return '@' . $match[1];
        }, $body);
        [$body, $truncated] = ChatImportRules::shorten($body);

        return ['body' => $body, 'html' => $body === '' ? '' : $this->markdown->render($body), 'truncated' => $truncated, 'mentions' => $kept, 'plain' => $plain];
    }

    /**
     * The guest of an external id: known, or created / renamed inline with a display name; null when unknown.
     *
     * @param array<string, ChatGuestAuthor> $guests The chunk's guests (updated)
     * @param array<string, int> $counts
     */
    private function guest(array &$guests, string $scope, string $source, string $externalId, ?string $displayName, DateTimeImmutable $now, array &$counts): ?ChatGuestAuthor
    {
        $guest = $guests[$externalId] ?? null;
        if ($guest instanceof ChatGuestAuthor && $guest->isErased()) {
            return null;
        }
        if ($guest instanceof ChatGuestAuthor) {
            if ($displayName !== null) {
                $guest->rename($displayName, $now);
            }

            return $guest;
        }
        if ($displayName === null) {
            return null;
        }
        $guest = new ChatGuestAuthor($scope, $source, $externalId, $displayName, $now);
        $this->entityManager->persist($guest);
        $guests[$externalId] = $guest;
        $this->add($counts, 'guests');

        return $guest;
    }

    /**
     * Reactions of mapped people with accepted emoji (Q-I-8): others are dropped and counted. The same emoji in two
     * entries (a source's skin-tone variants mapped to one emoji) is one emoji, and each person counts once per emoji
     * (audit ZMP-L1). Reactors outside the run's scope are dropped (audit ZMP-L2). A new or filled row has none yet;
     * the rows are inserted after the flush.
     *
     * @param array<string, bool> $people The chunk's scope answers by user reference (updated)
     * @param array<string, int> $counts
     *
     * @return list<array{ChatMessage, ChatUserInterface, string, DateTimeImmutable}> The reactions to insert
     */
    private function reactions(ChatMessage $row, ChatImportMessage $message, string $scope, array &$people, array &$counts): array
    {
        $emoji   = [];
        $seen    = [];
        $pending = [];
        foreach ($message->reactions as $reaction) {
            $this->add($counts, 'reactorsDropped', $reaction->unmappedCount);
            if (!ChatEmojiCatalog::isAccepted($reaction->emoji, $this->reactions, $this->skinTones) || (!isset($emoji[$reaction->emoji]) && count($emoji) >= self::MAX_EMOJI)) {
                $this->add($counts, 'reactionsDropped');

                continue;
            }
            $emoji[$reaction->emoji] ??= 0;
            foreach ($reaction->users as $user) {
                $key = $reaction->emoji . "\0" . ChatUserReferences::key($user);
                if (isset($seen[$key])) {
                    continue;
                }
                if ($emoji[$reaction->emoji] >= self::MAX_REACTORS || !$this->inScope($people, $user, $scope)) {
                    $this->add($counts, 'reactorsDropped');

                    continue;
                }
                $seen[$key] = true;
                ++$emoji[$reaction->emoji];
                $pending[] = [$row, $user, $reaction->emoji, $message->createdAt];
            }
        }

        return $pending;
    }

    /**
     * Whether a person of the source is in the run's scope and reachable (the members rule), asked once per chunk.
     *
     * @param array<string, bool> $people The chunk's answers by user reference (updated)
     */
    private function inScope(array &$people, ChatUserInterface $user, string $scope): bool
    {
        $key = (string) ChatUserReferences::key($user);

        return $people[$key] ??= $this->owned->inScope($user, $scope) && $this->owned->isReachable($user);
    }

    /**
     * The messages of some ids (one query; none for an empty list).
     *
     * @param list<int> $ids
     *
     * @return array<int, ChatMessage>
     */
    private function messagesById(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var list<ChatMessage> $rows */
        $rows = $this->entityManager->createQueryBuilder()->select('m', 'c')->from(ChatMessage::class, 'm')->innerJoin('m.conversation', 'c')
            ->where('m.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();
        $found = [];
        foreach ($rows as $row) {
            // 2.51 (spec 028): a hidden message is as gone as a purged one.
            if (!$row->getConversation()->isShelf()) {
                $found[(int) $row->getId()] = $row;
            }
        }

        return $found;
    }

    /**
     * @param list<array{externalId: string, reason: string}> $skipped
     * @param array<string, int> $counts
     */
    private function skip(array &$skipped, array &$counts, string $externalId, string $reason, string $count): void
    {
        $skipped[] = ['externalId' => $externalId, 'reason' => $reason];
        $this->add($counts, $count);
    }

    /**
     * @param array<string, int> $counts
     */
    private function add(array &$counts, string $name, int $amount = 1): void
    {
        if ($amount > 0) {
            $counts[$name] = ($counts[$name] ?? 0) + $amount;
        }
    }
}
