<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use JsonException;
use Nowo\ChatKitBundle\Contract\ChatDesktopPresenceInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Event\ChatDesktopPresenceEvent;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatNotificationPreview;
use Nowo\ChatKitBundle\Notification\ChatNotificationPreviews;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_key_exists;
use function count;
use function is_array;
use function is_bool;
use function json_decode;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * 2.11 (client API v1): notification previews and the desktop heartbeat, under `<prefix>/chat/v1` like
 * ChatClientApiController (same guard, same 404 rules, `Cache-Control: no-store, private`, `X-Request-Id`).
 *
 * - `GET notifications/preview/{messageUuid}?level=none|sender|text`: the preview at the effective level (the requested
 *   one clamped to the host's maximum and the viewer's own preview choice); every refusal is the same audited 404.
 * - `POST presence/desktop {notifications}`: the desktop client's heartbeat (ChatDesktopPresenceInterface), per person
 *   and context; `false` always applies at once and spends no heartbeat budget.
 *
 * Stateless: nothing of a request is kept (FrankenPHP worker mode, kernel reset false).
 */
#[Route('/chat/v1', name: 'nowo_chat_api_v1_')]
final readonly class ChatClientNotificationsController
{
    /** Largest heartbeat body (bytes). */
    public const int MAX_BODY_BYTES = 256;

    /**
     * @param ChatClientApiGuard $guard The checks of every request
     * @param ChatClientVisibility $visibility Conversations the caller may see in the request's context
     * @param ChatMessageRepository $messages Messages by uuid
     * @param ChatNotificationPreviews $previews The previews
     * @param ChatDesktopPresenceInterface $presence The heartbeat store
     * @param EventDispatcherInterface|null $events Receives ChatDesktopPresenceEvent
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatClientVisibility $visibility,
        private ChatMessageRepository $messages,
        private ChatNotificationPreviews $previews,
        private ChatDesktopPresenceInterface $presence,
        private ?EventDispatcherInterface $events = null,
    ) {
    }

    /**
     * The notification preview of one message. Unknown `level` values are `none`.
     *
     * @param string $messageUuid The message
     * @param Request $request The request (query `level`)
     *
     * @return JsonResponse `{ok, level, messageUuid, conversationUuid, sender, place, text, attachments}`
     */
    #[Route('/notifications/preview/{messageUuid}', name: 'notification_preview', requirements: ['messageUuid' => ChatClientApiController::UUID], methods: ['GET'])]
    public function preview(string $messageUuid, Request $request): JsonResponse
    {
        $call    = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, ChatClientApiGuard::BUDGET_PREVIEW);
        $user    = $call->principal->user;
        $message = $this->messages->findOneByUuid($messageUuid);
        // One 404 for every refusal; visibility runs for every existing message (deleted ones too), the mute read always.
        $visible = $message instanceof ChatMessage && $this->visibility->isVisible($call, $message->getConversation());
        $preview = $this->previews->previewOf($user, $message, $visible, ChatPreviewLevel::fromQuery($request->query->all()['level'] ?? null), $call->contextKey);
        if (!$preview instanceof ChatNotificationPreview) {
            $this->guard->notFound($request, $call);
        }

        return $this->json(['ok' => true] + $preview->toArray());
    }

    /**
     * The desktop client's heartbeat. Body exactly `{notifications: <bool>}`.
     *
     * @param Request $request The request
     *
     * @return JsonResponse `{ok, notifications, ttlSeconds, intervalSeconds}`
     */
    #[Route('/presence/desktop', name: 'desktop_presence', methods: ['POST'])]
    public function desktopPresence(Request $request): JsonResponse
    {
        // The flag is read before the budgets only to pick one: `false` never spends the heartbeat budget.
        $notifications = $this->flag($request);
        $call          = $this->guard->authenticate($request, ChatClientPrincipal::SCOPE_READ, $notifications === false ? ChatClientApiGuard::BUDGET_PRESENCE_OFF : ChatClientApiGuard::BUDGET_PRESENCE);
        if ($notifications === null) {
            throw new ChatApiException('invalid_notifications', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $principal = $call->principal;
        $this->presence->record($principal->user, $principal->tokenId, $notifications, $call->contextKey);
        $this->events?->dispatch(new ChatDesktopPresenceEvent($principal->tokenId, $principal->user->getChatPublicId(), $notifications, $call->contextKey));

        return $this->json([
            'ok'              => true,
            'notifications'   => $notifications,
            'ttlSeconds'      => ChatDesktopPresenceInterface::TTL_SECONDS,
            'intervalSeconds' => ChatDesktopPresenceInterface::HEARTBEAT_SECONDS,
        ]);
    }

    /** The `notifications` flag of a body that is exactly `{notifications: <bool>}`; null otherwise. */
    private function flag(Request $request): ?bool
    {
        $content = $request->getContent();
        if (strlen($content) > self::MAX_BODY_BYTES) {
            return null;
        }
        try {
            $data = json_decode($content, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) && count($data) === 1 && array_key_exists('notifications', $data) && is_bool($data['notifications']) ? $data['notifications'] : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): JsonResponse
    {
        return new JsonResponse($data, Response::HTTP_OK, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
