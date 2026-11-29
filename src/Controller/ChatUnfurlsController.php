<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Controller;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatCurrentUserPort;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

use function assert;
use function explode;
use function preg_match;

/**
 * 2.12 (spec 008, Beacon spec 259 FR-007): the dock's link unfurl routes (session; CSRF on the change). 404 while
 * `unfurls.enabled` is false.
 *
 * - `GET /api/conversations/{uuid}/unfurls?messages=<uuid,…>`: the cards of up to 50 messages of a conversation the
 *   caller may read (deleted messages left out).
 * - `DELETE /api/conversations/{uuid}/messages/{messageUuid}/unfurls`: *Remove preview* (the author only; 403
 *   `unfurl_forbidden` otherwise). Idempotent.
 */
#[Route('/api', name: 'nowo_chat_api_')]
final class ChatUnfurlsController extends AbstractController
{
    /**
     * @param ChatAccess $access Reachability of the signed-in person
     * @param RateLimiterFactoryInterface $readLimiter The person's read budget
     * @param RateLimiterFactoryInterface $actionLimiter The person's action budget
     * @param ChatLinkUnfurls|null $unfurls The unfurls; null while they are off
     * @param ChatCurrentUserPort|null $currentUser Who the signed-in user is in the chat
     */
    public function __construct(
        private readonly ChatAccess $access,
        #[Autowire(service: 'limiter.nowo_chat_read')]
        private readonly RateLimiterFactoryInterface $readLimiter,
        #[Autowire(service: 'limiter.nowo_chat_action')]
        private readonly RateLimiterFactoryInterface $actionLimiter,
        private readonly ?ChatLinkUnfurls $unfurls = null,
        private readonly ?ChatCurrentUserPort $currentUser = null,
    ) {
    }

    /**
     * The cards of messages of the conversation.
     *
     * @return JsonResponse `{unfurls: {messageUuid: [{url, title, description, siteName, image}]}}`
     */
    #[Route('/conversations/{uuid}/unfurls', name: 'unfurls', requirements: ['uuid' => ChatApiController::UUID], methods: ['GET'])]
    public function cards(string $uuid, Request $request): JsonResponse
    {
        $unfurls = $this->on();
        $user    = $this->user();
        $this->deny(!$this->readLimiter->create('nowo_chat_read_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        try {
            $cards = $unfurls->cardsFor($user, $uuid, self::uuids((string) $request->query->get('messages', '')));
        } catch (ChatNotFoundException $notFound) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND, $notFound);
        }

        return $this->json(['unfurls' => (object) $cards]);
    }

    /**
     * *Remove preview* of a message by its author.
     *
     * @return JsonResponse `{ok: true}`
     */
    #[Route('/conversations/{uuid}/messages/{messageUuid}/unfurls', name: 'unfurls_remove', requirements: ['uuid' => ChatApiController::UUID, 'messageUuid' => ChatApiController::UUID], methods: ['DELETE'])]
    public function remove(string $uuid, string $messageUuid, Request $request): JsonResponse
    {
        $unfurls = $this->on();
        $user    = $this->user();
        $this->deny(!$this->isCsrfTokenValid(ChatApiController::CSRF_ID, (string) $request->headers->get('X-CSRF-TOKEN', '')), 'invalid_csrf', Response::HTTP_FORBIDDEN);
        $this->deny(!$this->actionLimiter->create('nowo_chat_action_' . $user->getChatPublicId())->consume()->isAccepted(), 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        try {
            // @igor-ignore - a write of the unfurl rows (database), not a change of the service's state.
            $unfurls->remove($user, $uuid, $messageUuid);
        } catch (ChatNotFoundException $notFound) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND, $notFound);
        } catch (InvalidArgumentException $forbidden) {
            throw new ChatApiException('unfurl_forbidden', Response::HTTP_FORBIDDEN, $forbidden);
        }

        return $this->json(['ok' => true]);
    }

    /**
     * The message uuids of a comma-separated list (malformed ones left out).
     *
     * @return list<string>
     */
    public static function uuids(string $list): array
    {
        $uuids = [];
        foreach (explode(',', $list) as $uuid) {
            if (preg_match('/^' . ChatApiController::UUID . '\z/', $uuid) === 1) {
                $uuids[] = $uuid;
            }
        }

        return $uuids;
    }

    /**
     * Never cached.
     *
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $context
     */
    protected function json(mixed $data, int $status = 200, array $headers = [], array $context = []): JsonResponse
    {
        $response = new JsonResponse($data, $status, $headers);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function on(): ChatLinkUnfurls
    {
        return $this->unfurls ?? throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
    }

    private function user(): ChatUserInterface
    {
        $user = $this->getUser();
        $user = $this->currentUser instanceof ChatCurrentUserPort ? $this->currentUser->resolve($user) : $user;
        $this->deny(!$user instanceof ChatUserInterface || !$this->access->isReachable($user), 'unauthorized', Response::HTTP_UNAUTHORIZED);
        assert($user instanceof ChatUserInterface);

        return $user;
    }

    private function deny(bool $condition, string $error, int $status): void
    {
        if ($condition) {
            throw new ChatApiException($error, $status);
        }
    }
}
