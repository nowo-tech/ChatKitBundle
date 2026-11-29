<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Unfurl;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatLinkUnfurlFetcherInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageLink;
use Nowo\ChatKitBundle\Entity\ChatMessageUnfurl;
use Nowo\ChatKitBundle\Event\ChatMessageDeletedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageEditedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageSentEvent;
use Nowo\ChatKitBundle\Link\ChatLinkUrls;
use Nowo\ChatKitBundle\Model\ChatLinkUnfurl;
use Nowo\ChatKitBundle\Model\ChatLinkUnfurlRequest;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Realtime\ChatNotifier;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageUnfurlRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Unfurl\Message\UnfurlChatMessageLinks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

use function array_keys;
use function array_slice;
use function array_unique;
use function array_values;
use function in_array;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-007): link unfurls. Registered with `unfurls.enabled` (a fetcher and Messenger).
 *
 * - After a send or an edit commits (ChatMessageSentEvent / ChatMessageEditedEvent), {@see UnfurlChatMessageLinks} is
 *   queued. The handler asks the host's fetcher for the first `unfurls.max_per_message` links of the message (link cards
 *   left out) that have no cached row, **outside any transaction or lock**, keeps the sanitized answer
 *   ({@see ChatUnfurlText}) per message and link, and tells open clients with `message_updated`. ChatKit never fetches a
 *   URL itself; a fetcher that fails is "no card" for that link. A message whose card was removed is never fetched again.
 * - {@see self::cardsFor()}: the ready cards of messages of one conversation the reader may read (deleted messages left
 *   out), in one query.
 * - {@see self::remove()}: *Remove preview* by the message's author (idempotent): every card of the message becomes
 *   `removed` and links not fetched yet get a `removed` row, so a racing worker writes nothing.
 * - A deleted message loses its cards.
 *
 * Stateless (FrankenPHP worker mode).
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class ChatLinkUnfurls
{
    /** Messages per {@see self::cardsFor()} call at most. */
    public const int MAX_MESSAGES = 50;

    /**
     * @param ChatMessageRepository $messages Messages by id and uuid
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatMessageUnfurlRepository $rows The cached cards
     * @param ChatLinkUrls $urls The links of a message text
     * @param ChatLinkUnfurlFetcherInterface $fetcher The host's fetcher
     * @param ChatVoter $voter Read access
     * @param ChatAccess $access Reachability
     * @param int $maxPerMessage `unfurls.max_per_message`
     * @param MessageBusInterface|null $bus Queues the fetches; null: none are queued
     * @param ChatNotifier|null $notifier `message_updated` after new cards or a removal
     * @param ClockInterface $clock Fetch times
     * @param LoggerInterface|null $logger Logs fetcher failures (class names only, never the URL)
     */
    public function __construct(
        private ChatMessageRepository $messages,
        private ChatConversationRepository $conversations,
        private ChatMessageUnfurlRepository $rows,
        private ChatLinkUrls $urls,
        private ChatLinkUnfurlFetcherInterface $fetcher,
        private ChatVoter $voter,
        private ChatAccess $access,
        private int $maxPerMessage = 3,
        private ?MessageBusInterface $bus = null,
        private ?ChatNotifier $notifier = null,
        private ClockInterface $clock = new Clock(),
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** A sent message: its links are fetched in a worker. */
    public function onSent(ChatMessageSentEvent $event): void
    {
        $this->queue($event->messageId());
    }

    /** An edited message: links new to it are fetched in a worker. */
    public function onEdited(ChatMessageEditedEvent $event): void
    {
        $this->queue($event->messageId());
    }

    /**
     * A deleted message loses its cards. The statement runs in a savepoint (a host transaction around the delete is
     * never aborted); a failure is logged, and the cards are never served anyway (deleted messages are left out).
     */
    public function onDeleted(ChatMessageDeletedEvent $event): void
    {
        try {
            // @igor-ignore - a delete of unfurl rows (database), not a change of the service's state.
            $this->rows->removeForMessages([$event->messageId()]);
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: the link cards of a deleted message could not be removed; they are never served.', ['message' => $event->messageId(), 'exception' => $exception::class]);
        }
    }

    /** Messenger entry point. */
    public function __invoke(UnfurlChatMessageLinks $message): void
    {
        $this->unfurl($message->messageId);
    }

    /**
     * Fetches the cards of one message's links that have none yet, and drops the cards of links its text no longer
     * holds (audit ZEU-M1: an edit that removes a link removes its card; the cards never exceed `max_per_message`).
     * A message deleted or erased while the host fetched keeps no row (audit ZEU-L1).
     *
     * @return int Cards written (ready ones)
     */
    public function unfurl(int $messageId): int
    {
        $message = $this->messages->find($messageId);
        if (!$message instanceof ChatMessage || !$this->unfurlable($message)) {
            return 0;
        }
        $known = [];
        foreach ($this->rows->forMessages([$messageId])[$messageId] ?? [] as $row) {
            if ($row['state'] === ChatMessageUnfurl::REMOVED) {
                // The author removed the previews: nothing is fetched again.
                return 0;
            }
            $known[] = $row['url'];
        }
        $links = $this->links($message);
        // @igor-ignore - a delete of unfurl rows (database), not a change of the service's state.
        $changed  = $this->rows->removeStale($messageId, $links) > 0;
        $written  = 0;
        $inserted = false;
        foreach ($links as $url) {
            if (in_array($url, $known, true)) {
                continue;
            }
            $card = $this->fetch(new ChatLinkUnfurlRequest($url, $this->urls->host($url), $message->getConversation()->getUuid(), $message->getUuid(), $message->getAuthor()?->getChatPublicId()));
            // A key another worker or a removal took first writes nothing.
            $stored   = $this->rows->insert($messageId, $url, $card === null ? ChatMessageUnfurl::NONE : ChatMessageUnfurl::READY, $card ?? [], $this->clock->now());
            $inserted = $inserted || $stored;
            $written += $stored && $card !== null ? 1 : 0;
        }
        if ($inserted && !$this->rows->messageIsLive($messageId)) {
            // Deleted or erased while the host fetched: its delete already ran, so these rows go now.
            // @igor-ignore - a delete of unfurl rows (database), not a change of the service's state.
            $this->rows->removeForMessages([$messageId]);

            return 0;
        }
        if ($written > 0 || $changed) {
            $this->notifier?->messageUpdated($message);
        }

        return $written;
    }

    /**
     * The ready cards of these messages of a conversation the reader may read now; messages of other conversations,
     * deleted ones and unknown uuids are left out.
     *
     * @param list<string> $messageUuids At most {@see self::MAX_MESSAGES} are looked at
     *
     * @throws ChatNotFoundException When the conversation is unknown or not readable
     *
     * @return array<string, list<array{url: string, title: string, description: string|null, siteName: string|null, image: array{url: string, width: int|null, height: int|null}|null}>> message uuid => cards
     */
    public function cardsFor(ChatUserInterface $viewer, string $conversationUuid, array $messageUuids): array
    {
        $conversation = $this->readable($viewer, $conversationUuid);

        return $this->cardsOf($conversation, $messageUuids);
    }

    /**
     * {@see self::cardsFor()} for a conversation the caller already checked (the client API adds its context policy).
     *
     * @param list<string> $messageUuids
     *
     * @return array<string, list<array{url: string, title: string, description: string|null, siteName: string|null, image: array{url: string, width: int|null, height: int|null}|null}>>
     */
    public function cardsOf(ChatConversation $conversation, array $messageUuids): array
    {
        $messageUuids = array_slice(array_values(array_unique($messageUuids)), 0, self::MAX_MESSAGES);
        if ($messageUuids === []) {
            return [];
        }
        $byId  = [];
        $links = [];
        foreach ($this->messages->findBy(['conversation' => $conversation, 'uuid' => $messageUuids]) as $message) {
            if (in_array($message->getUuid(), $messageUuids, true) && !$message->isDeleted()) {
                $byId[(int) $message->getId()]  = $message->getUuid();
                $links[(int) $message->getId()] = $this->links($message);
            }
        }
        $cards = [];
        foreach ($this->rows->forMessages(array_keys($byId)) as $messageId => $rows) {
            foreach ($rows as $row) {
                // Only the links the text holds now (audit ZEU-M1: a card never outlives its link, even before the worker ran).
                if ($row['state'] !== ChatMessageUnfurl::READY || $row['title'] === null || !in_array($row['url'], $links[$messageId] ?? [], true)) {
                    continue;
                }
                $image                      = $row['image_url'] === null ? null : ['url' => $row['image_url'], 'width' => $row['image_width'], 'height' => $row['image_height']];
                $cards[$byId[$messageId]][] = ['url' => $row['url'], 'title' => $row['title'], 'description' => $row['description'], 'siteName' => $row['site_name'], 'image' => $image];
            }
        }

        return $cards;
    }

    /**
     * *Remove preview*: the author drops the cards of their message (idempotent).
     *
     * @throws ChatNotFoundException When the conversation or the message is unknown, deleted or not readable
     * @throws InvalidArgumentException `unfurl_forbidden` when the actor is not the author
     */
    public function remove(ChatUserInterface $actor, string $conversationUuid, string $messageUuid): void
    {
        $message = $this->messages->findOneInConversation($this->readable($actor, $conversationUuid), $messageUuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid || $message->isDeleted()) {
            throw new ChatNotFoundException('message', $messageUuid);
        }
        if (!$message->isAuthoredBy($actor)) {
            throw new InvalidArgumentException('unfurl_forbidden');
        }
        $id  = (int) $message->getId();
        $now = $this->clock->now();
        // Markers first (a racing worker's insert then finds the key taken), then every existing card turned off. The
        // message-level marker keeps links added by a later edit from being fetched (audit ZEU-I5).
        foreach ([ChatMessageUnfurl::MESSAGE_MARKER, ...$this->links($message)] as $url) {
            $this->rows->insert($id, $url, ChatMessageUnfurl::REMOVED, [], $now);
        }
        if ($this->rows->markRemoved($id) > 0) {
            $this->notifier?->messageUpdated($message);
        }
    }

    /**
     * The links of a message that may get a card: the first `max_per_message` plain links (link cards are already cards).
     *
     * @return list<string>
     */
    private function links(ChatMessage $message): array
    {
        $links = [];
        foreach ($this->urls->extract($message->getBody()) as $link) {
            if ($link['kind'] === ChatMessageLink::KIND_LINK) {
                $links[] = $link['url'];
            }
        }

        return array_slice($links, 0, $this->maxPerMessage);
    }

    /**
     * The host's answer, sanitized; null for none (a failure included).
     *
     * @return array{title: string, description: string|null, site_name: string|null, image_url: string|null, image_width: int|null, image_height: int|null}|null
     */
    private function fetch(ChatLinkUnfurlRequest $request): ?array
    {
        try {
            $unfurl = $this->fetcher->fetch($request);
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: the link unfurl fetcher failed; the link gets no card.', ['fetcher' => $this->fetcher::class, 'exception' => $exception::class]);

            return null;
        }

        return $unfurl instanceof ChatLinkUnfurl ? ChatUnfurlText::card($unfurl) : null;
    }

    private function queue(int $messageId): void
    {
        try {
            $this->bus?->dispatch(new UnfurlChatMessageLinks($messageId));
        } catch (Throwable $exception) {
            $this->logger?->warning('ChatKit: a link unfurl could not be queued; the message gets no card.', ['exception' => $exception::class]);
        }
    }

    /** A text message of a person, not deleted. */
    private function unfurlable(ChatMessage $message): bool
    {
        return !$message->isDeleted() && $message->getKind() === ChatMessage::KIND_TEXT && !$message->isBot();
    }

    /** The conversation whose uuid is exactly `$uuid`, when the person may read it now. */
    private function readable(ChatUserInterface $user, string $uuid): ChatConversation
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$this->access->isReachable($user) || !$this->voter->decide(ChatVoter::VIEW, $conversation, $user)) {
            throw new ChatNotFoundException('conversation', $uuid);
        }

        return $conversation;
    }
}
