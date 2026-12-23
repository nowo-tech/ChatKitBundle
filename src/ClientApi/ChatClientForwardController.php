<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use InvalidArgumentException;
use JsonException;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatForwarder;
use Nowo\ChatKitBundle\Service\ChatForwardRefused;
use Nowo\ChatKitBundle\Service\ChatIdempotency;
use Nowo\ChatKitBundle\Service\ChatReferences;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_filter;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function hash;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function mb_scrub;
use function mb_strtolower;
use function mb_substr;
use function str_contains;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * 2.33 (client API v1, forward): the dock's "Forward" under `<prefix>/chat/v1` like ChatClientApiController (same guard,
 * budgets, audited 404s, `Cache-Control: no-store, private`):
 *
 * - `GET forward-targets?q=` (`chat:read`): where the caller may forward to now, in the request's context;
 * - `POST conversations/{uuid}/messages/{messageUuid}/forward` (`chat:write`, `Idempotency-Key`): the forward.
 *
 * One authorisation path with the dock: ChatForwarder's own checks (ChatVoter::FORWARD on the source, mayForwardInto /
 * mayForwardTo, ChatMessageForwardingEvent, ChatForwardPolicyInterface), all or nothing in one unit of work. The request's
 * context is enforced on both sides first: the source conversation and every target conversation through
 * ChatClientVisibility, every person through ChatClientPeople::writable() (the `POST direct` rule). Anything unknown,
 * foreign or out of the context is the audited 404. Files and typed cards are never forwarded (the dock's rules).
 * Stateless (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientForwardController
{
    /** Rows of the picker (the dock's). */
    public const int TARGETS_MAX = 30;

    /** Longest `q` of the picker (characters), as the dock. */
    public const int QUERY_MAX = 80;

    /** Largest body of a forward (bytes), as every client write. */
    private const int MAX_BODY_BYTES = 49_152;

    /** The fields of a forward's body. */
    private const array FIELDS = ['targets', 'comment'];

    /** The forwarder's refusals as the client API answers them (422; `not_found` is 404). */
    private const array ERRORS = [
        'invalid_targets'                => 'invalid_targets',
        'empty'                          => 'empty_text',
        'too_long'                       => 'text_too_long',
        'invalid_link'                   => 'invalid_link',
        'idempotency_mismatch'           => 'idempotency_mismatch',
        ChatReferences::CARD_NOT_ALLOWED => ChatReferences::CARD_NOT_ALLOWED,
        ChatReferences::INVALID_CARDS    => ChatReferences::INVALID_CARDS,
        ChatForwarder::HAS_ATTACHMENTS   => ChatForwarder::HAS_ATTACHMENTS,
    ];

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatConversationRepository $conversations Conversations by uuid
     * @param ChatMessageRepository $messages Messages by uuid
     * @param ChatVoter $voter The dock's rule of the source (FORWARD)
     * @param ChatAccess $access The peer of a direct conversation
     * @param ChatClientApiController $api Message rows, conversation titles, the flag and the caller's conversations
     * @param ChatClientPeople $people People the caller may write to in the request's context
     * @param ChatForwarder|null $forwarder The dock's forwarder; null: both routes answer 404
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatVoter $voter,
        private ChatAccess $access,
        private ChatClientApiController $api,
        private ChatClientPeople $people,
        private ?ChatForwarder $forwarder = null,
    ) {
    }

    /**
     * Where the caller may forward to now, in the request's context, at most 30 rows: their most recent conversations
     * (visible in the context) where the dock allows a forward, then — with `q` and `me.features.contacts` here — people
     * for a direct conversation. `q` (at most 80 characters) filters by the title the caller sees. 404 while
     * `me.features.forward` is false. Read budget; with `q`, the contacts budget.
     *
     * @return JsonResponse `{targets: [{conversationUuid, contactUuid, kind, title, initials, avatarUrl}]}`
     */
    #[Route('/forward-targets', name: 'forward_targets', methods: ['GET'])]
    public function targets(Request $request): JsonResponse
    {
        $raw       = $request->query->all()['q'] ?? '';
        $query     = mb_strtolower(mb_substr(trim(mb_scrub(is_string($raw) ? $raw : '', 'UTF-8')), 0, self::QUERY_MAX));
        $call      = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, $query === '' ? ChatClientApiGuard::BUDGET_READ : ChatClientApiGuard::BUDGET_CONTACTS);
        $forwarder = $this->forwarder;
        if (!$forwarder instanceof ChatForwarder || !$this->api->offersForward($call)) {
            $this->guard->notFound($request, $call);
        }
        $user    = $call->principal->user;
        $targets = [];
        $direct  = [];
        foreach ($this->api->recentVisible($call) as $conversation) {
            if (count($targets) === self::TARGETS_MAX) {
                break;
            }
            // Audit ZOV-L3: the title filter first, then the host's rights (voter, channel membership, blocks) only for
            // the rows that match.
            $row = $this->api->forwardTarget($call, $conversation);
            if ($query !== '' && !str_contains(mb_strtolower($row['title']), $query)) {
                continue;
            }
            if (!$forwarder->mayForwardInto($user, $conversation)) {
                continue;
            }
            $peer = $conversation->isDirect() ? $this->access->directPeer($conversation, $user) : null;
            if ($peer instanceof ChatUserInterface) {
                $direct[$peer->getChatPublicId()] = true;
            }
            $targets[] = $row;
        }
        if ($query !== '' && count($targets) < self::TARGETS_MAX && $this->people->offered($call->contextKey)) {
            foreach ($this->people->search($call, $query, ChatClientPeople::CONTACTS_MAX)['contacts'] as $contact) {
                if (count($targets) === self::TARGETS_MAX) {
                    break;
                }
                if (isset($direct[$contact['uuid']]) || $contact['uuid'] === $user->getChatPublicId()) {
                    continue;
                }
                // The rule the forward applies to a person (POST direct's), then the dock's.
                $person = $this->people->writable($call, $contact['uuid'])[0] ?? null;
                if (!$person instanceof ChatUserInterface || !$forwarder->mayForwardTo($user, $person)) {
                    continue;
                }
                $direct[$contact['uuid']] = true;
                $targets[]                = ['conversationUuid' => null, 'contactUuid' => $contact['uuid'], 'kind' => 'direct', 'title' => $contact['name'], 'initials' => $contact['initials'], 'avatarUrl' => $contact['avatarUrl']];
            }
        }

        return $this->json(['targets' => $targets]);
    }

    /**
     * Forwards the message to one or more targets (`{targets: [{conversationUuid} | {contactUuid}], comment?}`), as the
     * dock: all or nothing in one unit of work; `403 forward_forbidden` with the `target` index (and the veto's `reason`)
     * when the dock refuses a target. The source and every target must be in the request's context (else the audited
     * 404). Needs `chat:write`, `client_api.writes`, `message_menu.forward` and an `Idempotency-Key`; spends the send
     * budget once per target.
     *
     * @return JsonResponse `{messages: [{conversation: {uuid, kind, title}, message}], replayed}`: 201 (200 for a replay)
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/forward', name: 'message_forward', requirements: ChatClientMessageToolsController::REQUIREMENTS, methods: ['POST'])]
    public function forward(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $call      = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_WRITE, ChatClientApiGuard::BUDGET_SEND);
        $forwarder = $this->forwarder;
        if (!$forwarder instanceof ChatForwarder || !$this->api->offersForward($call)) {
            $this->guard->notFound($request, $call);
        }
        $key              = $this->idempotencyKey($request);
        [$targets, $text] = $this->body($request, $forwarder->maxTargets());
        $user             = $call->principal->user;
        $source           = $this->source($request, $call, $uuid, $messageUuid);
        foreach ($targets as $target) {
            // The request's context on the target side: anything the caller may not see here is an unknown id.
            if (!$this->inContext($call, $target)) {
                $this->guard->notFound($request, $call);
            }
        }
        // The dock spends one send per target; authenticate() spent the first.
        $this->guard->spendSends($request, $call, count($targets) - 1);
        try {
            [$copies, $replayed] = $forwarder->forward($user, $source, $targets, $text, self::scopedKey($call, $source->getConversation(), $key), $call->contextKey, true);
        } catch (ChatForwardRefused $refused) {
            throw new ChatApiException('forward_forbidden', Response::HTTP_FORBIDDEN, $refused, '', ['target' => $refused->target] + ($refused->reason === '' ? [] : ['reason' => $refused->reason]));
        } catch (InvalidArgumentException $refused) {
            $code = $refused->getMessage();
            if ($code === 'not_found') {
                // A target the dock does not know, or the source deleted meanwhile (read again under the lock).
                throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND, $refused);
            }

            throw new ChatApiException(self::ERRORS[$code] ?? 'invalid_request', Response::HTTP_UNPROCESSABLE_ENTITY, $refused);
        }
        // Audit ZOV-I4: one write event per copy written (or replayed), whether or not the context shows it.
        foreach ($copies as $copy) {
            $this->guard->written($request, $call, ChatClientApiWriteEvent::FORWARD, $copy->getConversation()->getUuid(), $copy->getUuid(), $replayed);
        }
        // The answer holds the copies the caller may see here (a replay: the access was checked again above).
        $copies = array_values(array_filter($copies, fn (ChatMessage $copy): bool => $this->visibility->isVisible($call, $copy->getConversation())));
        $rows   = $this->api->presentMessagesFor($call, $copies);

        return $this->json([
            'messages' => array_map(fn (ChatMessage $copy, array $row): array => ['conversation' => $this->api->conversationRef($call, $copy->getConversation()), 'message' => $row], $copies, $rows),
            'replayed' => $replayed,
        ], $replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * Whether a target (already well formed) is one the caller may reach in the request's context: a conversation
     * visible here, or a person the caller may write to here (`me.features.contacts` and the `POST direct` rule).
     *
     * @param array{conversationUuid?: string, contactUuid?: string} $target
     */
    private function inContext(ChatClientCall $call, array $target): bool
    {
        if (isset($target['conversationUuid'])) {
            $conversation = $this->conversations->findOneByUuid($target['conversationUuid']);

            return $conversation instanceof ChatConversation && $conversation->getUuid() === $target['conversationUuid'] && $this->visibility->isVisible($call, $conversation);
        }

        return $this->people->offered($call->contextKey) && $this->people->writable($call, $target['contactUuid'] ?? null) !== null;
    }

    /**
     * The source: the message of exactly this uuid in a conversation the caller may see in the request's context, that
     * the dock lets the caller forward (ChatVoter::FORWARD); anything else the audited 404.
     */
    private function source(Request $request, ChatClientCall $call, string $uuid, string $messageUuid): ChatMessage
    {
        $conversation = $this->conversations->findOneByUuid($uuid);
        if (!$conversation instanceof ChatConversation || $conversation->getUuid() !== $uuid || !$this->visibility->isVisible($call, $conversation)) {
            // 2.38 (spec 023): 403 feature_unavailable when only the host's client feature policy leaves it out.
            $this->visibility->refuse($request, $call, $conversation, $uuid);
        }
        $message = $this->messages->findOneInConversation($conversation, $messageUuid);
        if (!$message instanceof ChatMessage || $message->getUuid() !== $messageUuid || !$this->voter->decide(ChatVoter::FORWARD, $message, $call->principal->user)) {
            $this->guard->notFound($request, $call);
        }

        return $message;
    }

    /**
     * The targets and the comment of the body: a JSON object of at most 48 KB (400 `invalid_json`), no other field (422
     * `unsupported_field`); `targets` a list of 1 to `$max` entries, each exactly `{conversationUuid: string}` or
     * `{contactUuid: string}` (422 `invalid_targets`); `comment` a string when given (422 `invalid_comment`; blank: none).
     *
     * @return array{list<array{conversationUuid?: string, contactUuid?: string}>, string|null}
     */
    private function body(Request $request, int $max): array
    {
        $content = $request->getContent();
        try {
            $data = strlen($content) > self::MAX_BODY_BYTES ? null : json_decode($content, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST, $invalid);
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ChatApiException('invalid_json', Response::HTTP_BAD_REQUEST);
        }
        foreach (array_keys($data) as $field) {
            if (!in_array($field, self::FIELDS, true)) {
                throw new ChatApiException('unsupported_field', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        $targets = $data['targets'] ?? null;
        if (!is_array($targets) || !array_is_list($targets) || $targets === [] || count($targets) > $max) {
            throw new ChatApiException('invalid_targets', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $valid = [];
        foreach ($targets as $target) {
            if (!is_array($target) || count($target) !== 1) {
                throw new ChatApiException('invalid_targets', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (is_string($target['conversationUuid'] ?? null)) {
                $valid[] = ['conversationUuid' => $target['conversationUuid']];
            } elseif (is_string($target['contactUuid'] ?? null)) {
                $valid[] = ['contactUuid' => $target['contactUuid']];
            } else {
                throw new ChatApiException('invalid_targets', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        $comment = $data['comment'] ?? null;
        if ($comment !== null && !is_string($comment)) {
            throw new ChatApiException('invalid_comment', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return [$valid, $comment === null || trim($comment) === '' ? null : $comment];
    }

    /**
     * The stored key: the client's key scoped to the token, the request's context and the source conversation, with the
     * client prefix the dock refuses.
     */
    private static function scopedKey(ChatClientCall $call, ChatConversation $conversation, string $key): string
    {
        return ChatIdempotency::CLIENT_PREFIX . hash('sha256', 'forward' . "\n" . $call->principal->tokenId . "\n" . ($call->contextKey ?? '') . "\n" . $conversation->getUuid() . "\n" . $key);
    }

    /** The required `Idempotency-Key` (400 when missing or malformed), as every client write. */
    private function idempotencyKey(Request $request): string
    {
        $key = $request->headers->get(ChatIdempotency::HEADER);
        if ($key === null) {
            throw new ChatApiException('idempotency_key_required', Response::HTTP_BAD_REQUEST);
        }
        if (!ChatIdempotency::isValidKey($key)) {
            throw new ChatApiException('idempotency_key_invalid', Response::HTTP_BAD_REQUEST);
        }

        return $key;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
