<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Entity\ChatMessageUnfurl;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageUnfurlRepository;
use Nowo\ChatKitBundle\Transaction\ChatKitWrites;
use Nowo\TransactionContract\TransactionRunnerInterface;

use function in_array;
use function json_encode;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 2.51 (spec 028): puts aside the link previews (unfurls) a hold keeps, before they are dropped: with their message, by
 * *Remove preview*, or because an edit removed their link. Stateless.
 *
 * @internal
 */
final readonly class ChatHeldPreviews
{
    /**
     * @param EntityManagerInterface $entityManager ChatKit's private entity manager
     * @param TransactionRunnerInterface $transactions ChatKit's runner
     * @param ChatPurgeHolds $holds Asks the host
     * @param ChatConversationRepository $conversations The conversation row lock
     * @param ChatMessageUnfurlRepository $previews The previews
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TransactionRunnerInterface $transactions,
        private ChatPurgeHolds $holds,
        private ChatConversationRepository $conversations,
        private ChatMessageUnfurlRepository $previews,
    ) {
    }

    /**
     * Drops previews of a live message. With a hold service: in one unit of work, under the conversation's lock, after the
     * ones a hold keeps were put aside (a failure drops nothing). Without one: just `$drop`.
     *
     * @param list<string>|null $stay The links whose preview stays; null: every preview is dropped
     * @param Closure(): int $drop Deletes or empties the rows
     *
     * @return int What `$drop` answered
     */
    public function drop(ChatMessage $message, ?array $stay, DateTimeImmutable $now, Closure $drop): int
    {
        if (!$this->holds->active()) {
            return $drop();
        }

        // @igor-ignore - The runner calls the closure once, now, and keeps nothing (stateless, per call).
        return ChatKitWrites::runRecovering($this->transactions, $this->entityManager, function () use ($message, $stay, $now, $drop): int {
            $message = ChatKitWrites::attach($this->entityManager, $message);
            $this->conversations->lockActivity($message->getConversation());
            $this->entityManager->getRepository(ChatMessage::class)->lockIds([(int) $message->getId()]);
            // A message deleted meanwhile put its previews aside in its own unit.
            if ($this->previews->messageIsLive((int) $message->getId())) {
                $rows = $this->ready((int) $message->getId(), $stay);
                if ($rows !== [] && $this->holds->keepsDeleted((int) $message->getConversation()->getId(), (string) $message->getAuthorReference()) !== false) {
                    $this->persist($message, $rows, $message->getAuthorReference(), $now);
                }
            }

            return $drop();
        });
    }

    /**
     * Inside the caller's unit, once the host said "keep": puts every preview of a message aside.
     *
     * @param int $messageId The message that loses its previews
     * @param ChatMessage $to The message they are kept with (another one when a history restore drops a duplicate)
     */
    public function keep(int $messageId, ChatMessage $to, ?string $author, DateTimeImmutable $now): void
    {
        $this->persist($to, $this->ready($messageId, null), $author === '' ? null : $author, $now);
    }

    /**
     * @param list<string>|null $stay
     *
     * @return list<array<string, int|string|null>> The previews with content, without their row keys
     */
    private function ready(int $messageId, ?array $stay): array
    {
        $ready = [];
        foreach ($this->previews->forMessages([$messageId])[$messageId] ?? [] as $row) {
            if ($row['state'] === ChatMessageUnfurl::READY && ($stay === null || !in_array($row['url'], $stay, true))) {
                unset($row['message_id'], $row['state']);
                $ready[] = $row;
            }
        }

        return $ready;
    }

    /**
     * @param list<array<string, int|string|null>> $rows
     */
    private function persist(ChatMessage $message, array $rows, ?string $author, DateTimeImmutable $now): void
    {
        foreach ($rows as $row) {
            $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->entityManager->persist(new ChatMessageHeld($message, ChatMessageHeld::PREVIEW, $json, null, $author, $now));
        }
    }
}
