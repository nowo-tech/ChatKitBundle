<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Link;

use Closure;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Event\ChatLinkAddedEvent;
use Nowo\ChatKitBundle\Event\ChatLinkRemovedEvent;
use Nowo\ChatKitBundle\Event\ChatLinkUpdatedEvent;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Repository\ChatConversationLinkRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageLinkRepository;
use Nowo\ChatKitBundle\Service\ChatIdempotencyConflict;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function count;
use function mb_strtolower;
use function str_contains;

use const DATE_ATOM;

/**
 * 1.19: links of conversations — the pinned links (add, change, remove, with events and the `links` broadcast) and the
 * link index of the messages behind the "Links" panel. Authorization is the caller's job (ChatAccess::canManageLinks()
 * for changes, the conversation voter for reading); this service validates (ChatLinkUrls), enforces the per-conversation
 * limit and keeps the data consistent.
 */
final readonly class ChatLinks
{
    private TransactionRunnerInterface $transactions;

    /**
     * Builds the service.
     *
     * @param EntityManagerInterface $entityManager Persists the links
     * @param ChatLinkUrls $urls URL rules and providers
     * @param ChatConversationLinkRepository $pinned Pinned links
     * @param ChatMessageLinkRepository $index Link index of the messages
     * @param ChatNotifier $notifier Broadcasts `links` after a change of the pinned links
     * @param ClockInterface $clock Clock of the creation and change times
     * @param EventDispatcherInterface|null $events Receives ChatLinkAddedEvent, ChatLinkUpdatedEvent and ChatLinkRemovedEvent; null dispatches none
     * @param int $maxPinned Pinned links per conversation (`links.max_pinned`)
     * @param bool $enabled Whether the links feature is on (`links.enabled`); off, nothing is indexed and the API answers 404
     * @param bool $channelMembers Whether every channel member manages the pinned links (`links.channel_managers: members`)
     * @param ChatKitConfigProviderInterface|null $runtimeSettings 2.15: `links.max_pinned` asked on every use; null keeps $maxPinned
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ChatLinkUrls $urls,
        private ChatConversationLinkRepository $pinned,
        private ChatMessageLinkRepository $index,
        private ChatNotifier $notifier,
        private ClockInterface $clock = new Clock(),
        private ?EventDispatcherInterface $events = null,
        private int $maxPinned = 20,
        private bool $enabled = true,
        private bool $channelMembers = true,
        ?TransactionRunnerInterface $transactions = null,
        private ?ChatKitConfigProviderInterface $runtimeSettings = null,
    ) {
        $this->transactions = $transactions ?? new ChatKitTransactionRunner($entityManager);
    }

    /**
     * Whether the links feature is on.
     *
     * @return bool True when enabled
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Pinned links allowed per conversation.
     *
     * @return int The limit
     */
    public function maxPinned(): int
    {
        return $this->runtimeSettings?->current()->limit(ChatKitSettings::LINKS_MAX_PINNED) ?? $this->maxPinned;
    }

    /**
     * Whether every channel member manages the pinned links (else only whom the application allows).
     *
     * @return bool True for `channel_managers: members`
     */
    public function channelMembersManage(): bool
    {
        return $this->channelMembers;
    }

    /**
     * The URL rules and providers.
     *
     * @return ChatLinkUrls The rules
     */
    public function urls(): ChatLinkUrls
    {
        return $this->urls;
    }

    /**
     * The pinned links of a conversation, oldest first.
     *
     * @param ChatConversation $conversation The conversation
     *
     * @return list<ChatConversationLink>
     */
    public function pinned(ChatConversation $conversation): array
    {
        return $this->pinned->forConversation($conversation);
    }

    /**
     * Pins a link to the conversation, dispatches ChatLinkAddedEvent and broadcasts `links`.
     *
     * @param ChatUserInterface $by Who adds it
     * @param ChatConversation $conversation The conversation
     * @param string $url The link as typed
     * @param string|null $title Optional title
     * @param (Closure(): bool)|null $before 2.35: an `Idempotency-Key`'s claim, first statement of the unit; false aborts it (ChatIdempotencyConflict)
     * @param (Closure(list<string>): void)|null $after 2.35: the key's completion, last statement of the unit (the link's uuid)
     *
     * @throws InvalidArgumentException `invalid_link_url`, `invalid_link_title` or `too_many_links`
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     *
     * @return ChatConversationLink The new link
     */
    public function add(ChatUserInterface $by, ChatConversation $conversation, string $url, ?string $title, ?Closure $before = null, ?Closure $after = null): ChatConversationLink
    {
        $url   = $this->urls->normalize($url);
        $title = $this->urls->title($title);
        $host  = $this->urls->host($url);
        $now   = $this->clock->now();
        $max   = $this->maxPinned();
        // The usual refusal before any write (1.30: nothing to roll back, the manager untouched).
        if ($this->pinned->countFor($conversation) >= $max) {
            throw new InvalidArgumentException('too_many_links');
        }
        // Audit FZ-L2: the limit holds under concurrent adds — the conversation row is locked (SELECT … FOR UPDATE where
        // the platform has it) and the count is checked again after the insert, inside one unit of work (1.30: run
        // through the transaction runner; a refusal there rolls it back and discards the manager's pending changes).
        $link = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($by, $conversation, $url, $host, $title, $now, $max, $before, $after): ChatConversationLink {
            if ($before instanceof Closure && $before() !== true) {
                throw new ChatIdempotencyConflict();
            }
            // The row to lock must be managed: the same instance normally, loaded again after a failed earlier write of
            // this request (the runner detached the chat rows).
            $conversation = ChatKitWrites::attach($this->entityManager, $conversation);
            $this->entityManager->lock($conversation, LockMode::PESSIMISTIC_WRITE);
            if ($this->pinned->countFor($conversation) >= $max) {
                throw new InvalidArgumentException('too_many_links');
            }
            $link = new ChatConversationLink($conversation, $by, $url, $host, $title, $now);
            $this->entityManager->persist($link);
            $this->entityManager->flush();
            if ($this->pinned->countFor($conversation) > $max) {
                throw new InvalidArgumentException('too_many_links');
            }
            if ($after instanceof Closure) {
                $after([$link->getUuid()]);
            }

            return $link;
        });
        $this->events?->dispatch(new ChatLinkAddedEvent($link, $by));
        $this->notifier->linksChanged($link->getConversation());

        return $link;
    }

    /**
     * Changes a pinned link; dispatches ChatLinkUpdatedEvent and broadcasts `links` when something changed.
     *
     * 2.35: with `$before` / `$after` (a keyed client API write) the unit claims the key first, locks the conversation
     * row and reads the link again under the lock (removed meanwhile: `not_found`, nothing written), and completes the
     * key last; the key is claimed and completed also when nothing changes.
     *
     * @param ChatUserInterface $by Who changes it
     * @param ChatConversationLink $link The pinned link
     * @param string $url The link as typed
     * @param string|null $title Optional title
     * @param (Closure(): bool)|null $before 2.35: an `Idempotency-Key`'s claim, first statement of the unit
     * @param (Closure(list<string>): void)|null $after 2.35: the key's completion, last statement of the unit
     *
     * @throws InvalidArgumentException `invalid_link_url`, `invalid_link_title` or (keyed) `not_found`
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     */
    public function update(ChatUserInterface $by, ChatConversationLink $link, string $url, ?string $title, ?Closure $before = null, ?Closure $after = null): void
    {
        $url   = $this->urls->normalize($url);
        $title = $this->urls->title($title);
        if ($before instanceof Closure || $after instanceof Closure) {
            $this->updateKeyed($by, $link, $url, $title, $before, $after);

            return;
        }
        if ($url === $link->getUrl() && $title === $link->getTitle()) {
            return;
        }
        $previousUrl   = $link->getUrl();
        $previousTitle = $link->getTitle();
        $host          = $this->urls->host($url);
        $now           = $this->clock->now();
        $link          = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($link, $url, $host, $title, $now): ChatConversationLink {
            $link = ChatKitWrites::attach($this->entityManager, $link);
            $link->change($url, $host, $title, $now);

            return $link;
        });
        $this->events?->dispatch(new ChatLinkUpdatedEvent($link, $by, $previousUrl, $previousTitle));
        $this->notifier->linksChanged($link->getConversation());
    }

    /**
     * Removes a pinned link, dispatches ChatLinkRemovedEvent and broadcasts `links`.
     *
     * 2.35: with `$before` / `$after` (a keyed client API write) the unit claims the key first, locks the conversation
     * row and reads the link again under the lock (removed meanwhile: `not_found`, nothing written, no event).
     *
     * @param ChatUserInterface $by Who removes it
     * @param ChatConversationLink $link The pinned link
     * @param (Closure(): bool)|null $before 2.35: an `Idempotency-Key`'s claim, first statement of the unit
     * @param (Closure(list<string>): void)|null $after 2.35: the key's completion, last statement of the unit
     *
     * @throws InvalidArgumentException (keyed) `not_found`
     * @throws ChatIdempotencyConflict When `$before` refused the unit; nothing is written
     */
    public function remove(ChatUserInterface $by, ChatConversationLink $link, ?Closure $before = null, ?Closure $after = null): void
    {
        if ($before instanceof Closure || $after instanceof Closure) {
            $uuid  = $link->getUuid();
            $event = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($by, $link, $uuid, $before, $after): ChatLinkRemovedEvent {
                $current = $this->lockedLink($link, $before);
                $event   = new ChatLinkRemovedEvent($current->getConversation(), $current->getUuid(), $current->getUrl(), $current->getTitle(), $by);
                $this->entityManager->remove($current);
                if ($after instanceof Closure) {
                    $after([$uuid]);
                }

                return $event;
            });
            $this->events?->dispatch($event);
            $this->notifier->linksChanged($event->conversation);

            return;
        }
        $event = new ChatLinkRemovedEvent($link->getConversation(), $link->getUuid(), $link->getUrl(), $link->getTitle(), $by);
        ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($link): void {
            $this->entityManager->remove(ChatKitWrites::attach($this->entityManager, $link));
        });
        $this->events?->dispatch($event);
        $this->notifier->linksChanged($event->conversation);
    }

    /**
     * 2.35: a keyed change of a pinned link (see update()).
     *
     * @param (Closure(): bool)|null $before
     * @param (Closure(list<string>): void)|null $after
     */
    private function updateKeyed(ChatUserInterface $by, ChatConversationLink $link, string $url, ?string $title, ?Closure $before, ?Closure $after): void
    {
        $host = $this->urls->host($url);
        $now  = $this->clock->now();
        $uuid = $link->getUuid();
        /** @var array{ChatConversationLink, string, string|null, bool} $result */
        $result = ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($link, $url, $host, $title, $now, $uuid, $before, $after): array {
            $current       = $this->lockedLink($link, $before);
            $previousUrl   = $current->getUrl();
            $previousTitle = $current->getTitle();
            $changed       = $url !== $previousUrl || $title !== $previousTitle;
            if ($changed) {
                $current->change($url, $host, $title, $now);
            }
            if ($after instanceof Closure) {
                $after([$uuid]);
            }

            return [$current, $previousUrl, $previousTitle, $changed];
        });
        [$current, $previousUrl, $previousTitle, $changed] = $result;
        if ($changed) {
            $this->events?->dispatch(new ChatLinkUpdatedEvent($current, $by, $previousUrl, $previousTitle));
            $this->notifier->linksChanged($current->getConversation());
        }
    }

    /**
     * 2.35: inside a keyed unit — the key's claim first, then the conversation row locked, then the pinned link read
     * again under the lock (`not_found` when it was removed meanwhile).
     *
     * @param (Closure(): bool)|null $before
     */
    private function lockedLink(ChatConversationLink $link, ?Closure $before): ChatConversationLink
    {
        if ($before instanceof Closure && $before() !== true) {
            throw new ChatIdempotencyConflict();
        }
        $uuid         = $link->getUuid();
        $conversation = ChatKitWrites::attach($this->entityManager, $link->getConversation());
        $this->entityManager->lock($conversation, LockMode::PESSIMISTIC_WRITE);
        $current = $this->pinned->findOneInConversation($conversation, $uuid);
        if (!$current instanceof ChatConversationLink) {
            throw new InvalidArgumentException('not_found');
        }
        // The row as stored now (another request may have changed it since this one read it).
        $this->entityManager->refresh($current);

        return $current;
    }

    /**
     * Validates the link cards of a message text and writes them back normalised.
     *
     * @param string $body The message text
     *
     * @throws InvalidArgumentException `invalid_link` when a card holds a link that is not accepted
     *
     * @return string The text with normalised cards
     */
    public function normalizeCards(string $body): string
    {
        return $this->urls->normalizeCards($body);
    }

    /**
     * Puts the message's links in the index (replacing its earlier rows); nothing for a deleted message, a line or a
     * bot message, or with the feature off. Persists without flushing: the caller flushes.
     *
     * @param ChatMessage $message The sent or edited message
     * @param bool $fresh 2.25: the message is not stored yet (an import chunk), so it has no earlier rows to replace; the
     *                    delete is skipped, which also keeps the links of the chunk's other new messages (a pre-assigned
     *                    sequence id would otherwise forget them before the flush)
     *
     * @return int Links indexed
     */
    public function index(ChatMessage $message, bool $fresh = false): int
    {
        if (!$this->enabled) {
            return 0;
        }
        if (!$fresh && $message->getId() !== null) {
            // @igor-ignore - a DQL delete through the repository, not worker state.
            $this->index->removeForMessageIds([$message->getId()]);
        }
        if ($message->isDeleted() || $message->getKind() !== ChatMessage::KIND_TEXT) {
            return 0;
        }
        $links = $this->urls->extract($message->getBody());
        foreach ($links as $link) {
            $host = $this->urls->host($link['url']);
            $this->entityManager->persist(new ChatMessageLink(
                $message,
                $link['url'],
                $host,
                $link['title'],
                $link['kind'],
                $this->urls->provider($host)?->key,
                $message->getCreatedAt(),
            ));
        }

        return count($links);
    }

    /**
     * Removes the message's rows from the index (a deleted message).
     *
     * @param ChatMessage $message The message
     */
    public function forget(ChatMessage $message): void
    {
        if ($message->getId() !== null) {
            // @igor-ignore - a DQL delete through the repository, not worker state.
            $this->index->removeForMessageIds([$message->getId()]);
        }
    }

    /**
     * One page of the links shared in the conversation's messages, newest first.
     *
     * @param ChatConversation $conversation The conversation
     * @param string|null $query Text to find in the title or the URL
     * @param string|null $provider Provider key, `other`, or null for all
     * @param int|null $before Only rows older than this cursor
     * @param int $limit Maximum rows
     *
     * @return list<ChatMessageLink>
     */
    public function shared(ChatConversation $conversation, ?string $query, ?string $provider, ?int $before, int $limit): array
    {
        return $this->index->page($conversation, $query, $provider, $before, $limit);
    }

    /**
     * The JSON view of a pinned link.
     *
     * @param ChatConversationLink $link The link
     *
     * @return array{uuid: string, url: string, title: string|null, label: string, host: string, provider: array{key: string, label: string, icon: string, fallbackIcon: string}|null, createdBy: array{uuid: string, name: string}|null, createdAt: string, updatedAt: string|null}
     */
    public function presentPinned(ChatConversationLink $link): array
    {
        $author = $link->getCreatedBy();

        return [
            'uuid'      => $link->getUuid(),
            'url'       => $link->getUrl(),
            'title'     => $link->getTitle(),
            'label'     => $this->urls->label($link->getTitle(), $link->getHost()),
            'host'      => $link->getHost(),
            'provider'  => $this->urls->providerView($link->getHost()),
            'createdBy' => $author instanceof ChatUserInterface ? ['uuid' => $author->getChatPublicId(), 'name' => $author->getChatDisplayName()] : null,
            'createdAt' => $link->getCreatedAt()->format(DATE_ATOM),
            'updatedAt' => $link->getUpdatedAt()?->format(DATE_ATOM),
        ];
    }

    /**
     * The JSON view of a link shared in a message.
     *
     * @param ChatMessageLink $link The index row
     *
     * @return array{id: int, url: string, title: string|null, label: string, host: string, provider: array{key: string, label: string, icon: string, fallbackIcon: string}|null, kind: string, messageId: int, messageUuid: string, author: array{uuid: string, name: string}|null, createdAt: string}
     */
    public function presentShared(ChatMessageLink $link): array
    {
        $message = $link->getMessage();
        $author  = $message->getAuthor();

        return [
            'id'          => (int) $link->getId(),
            'url'         => $link->getUrl(),
            'title'       => $link->getTitle(),
            'label'       => $this->urls->label($link->getTitle(), $link->getHost()),
            'host'        => $link->getHost(),
            'provider'    => $this->urls->providerView($link->getHost()),
            'kind'        => $link->getKind(),
            'messageId'   => (int) $message->getId(),
            'messageUuid' => $message->getUuid(),
            'author'      => $author instanceof ChatUserInterface ? ['uuid' => $author->getChatPublicId(), 'name' => $author->getChatDisplayName()] : null,
            'createdAt'   => $link->getCreatedAt()->format(DATE_ATOM),
        ];
    }

    /**
     * Whether a link matches the panel's search and provider filter (for the pinned links, filtered in memory).
     *
     * @param ChatConversationLink $link The pinned link
     * @param string|null $query Text to find in the title or the URL
     * @param string|null $provider Provider key, `other`, or null for all
     *
     * @return bool True when it matches
     */
    public function matches(ChatConversationLink $link, ?string $query, ?string $provider): bool
    {
        $key = $this->urls->provider($link->getHost())?->key;
        if ($provider === ChatMessageLinkRepository::OTHER ? $key !== null : ($provider !== null && $provider !== '' && $key !== $provider)) {
            return false;
        }

        return $query === null || $query === ''
            || str_contains(mb_strtolower($link->getUrl()), mb_strtolower($query))
            || str_contains(mb_strtolower((string) $link->getTitle()), mb_strtolower($query));
    }
}
