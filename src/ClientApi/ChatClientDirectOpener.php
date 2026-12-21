<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatIdempotencyKey;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatIdempotencyKeyRepository;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatIdempotencyConflict;
use Nowo\ChatKitBundle\Service\ChatService;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpFoundation\Response;

use function hash;

/**
 * 2.28 (client API v1): opens a direct conversation under an `Idempotency-Key`. The key is claimed, and the conversation
 * found or created, in one unit of work; the key keeps the conversation and whether that request created it, so a
 * replay answers as the first time. The caller checks access first, on a replay too. Stateless.
 *
 * @internal
 */
final readonly class ChatClientDirectOpener
{
    /** What a key keeps next to the conversation's uuid. */
    private const string CREATED  = 'created';
    private const string EXISTING = 'existing';

    /**
     * @param ChatIdempotencyKeyRepository $keys The keys
     * @param ChatService $chat Finds or creates the conversation
     * @param ClockInterface $clock Claim times
     */
    public function __construct(
        private ChatIdempotencyKeyRepository $keys,
        private ChatService $chat,
        private ClockInterface $clock = new Clock(),
    ) {
    }

    /**
     * Opens the conversation of the pair, or answers what an earlier request with the key opened.
     *
     * @param ChatUserInterface $user The caller
     * @param ChatUserInterface $other The other person (access already checked)
     * @param ChatConversation|null $existing The pair's conversation when the access check found one (none is created then)
     * @param string $tokenId The token's id (the key is scoped to it)
     * @param string $key A valid `Idempotency-Key`
     *
     * @throws ChatApiException 422 `idempotency_mismatch` when the token used the key for another person
     *
     * @return array{uuid: string, created: bool, replayed: bool} The conversation, whether the (first) request created it, and
     *                                                            whether this one is a replay
     */
    public function open(ChatUserInterface $user, ChatUserInterface $other, ?ChatConversation $existing, string $tokenId, string $key): array
    {
        // `direct` is no conversation uuid: the key of a write in a conversation is never this one.
        $stored = ChatIdempotency::CLIENT_PREFIX . hash('sha256', $tokenId . "\ndirect\n" . $key);
        $hash   = ChatIdempotency::hash(['client:direct', $other->getChatPublicId()]);
        $replay = $this->replay($user, $stored, $hash);
        if ($replay !== null) {
            return $replay;
        }
        try {
            [$conversation, $created] = $this->chat->openDirectWith(
                $user,
                $other,
                fn (): bool => $this->keys->claim($user, $stored, $hash, $this->clock->now()),
                fn (ChatConversation $opened, bool $new) => $this->keys->complete($user, $stored, [$opened->getUuid(), $new ? self::CREATED : self::EXISTING]),
                $existing,
            );
        } catch (ChatIdempotencyConflict $conflict) {
            // The same request committed first: its answer (a locking read, after this unit was rolled back).
            return $this->replay($user, $stored, $hash, true) ?? throw $conflict;
        }

        return ['uuid' => $conversation->getUuid(), 'created' => $created, 'replayed' => false];
    }

    /**
     * @return array{uuid: string, created: bool, replayed: bool}|null Null when the key is new
     */
    private function replay(ChatUserInterface $user, string $key, string $hash, bool $lock = false): ?array
    {
        $row = $this->keys->findOneFor($user, $key, $lock);
        if (!$row instanceof ChatIdempotencyKey) {
            return null;
        }
        if ($row->getRequestHash() !== $hash) {
            throw new ChatApiException('idempotency_mismatch', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        [$uuid, $how] = ($row->getResult() ?? []) + ['', ''];

        return ['uuid' => $uuid, 'created' => $how === self::CREATED, 'replayed' => true];
    }
}
