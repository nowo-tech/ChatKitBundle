<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Controller;

use JsonException;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Http\ChatApiException;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Port\ChatCurrentUserPort;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Sidebar\ChatSidebar;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

use function array_flip;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function json_decode;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * 1.25: the host sections of the chat sidebar (ChatSidebarSectionProviderInterface) for the signed-in user. Same rules
 * as the rest of the chat API: signed in (401), the read budget (429), never cached. A conversation row the viewer may
 * not read is left out (ChatSidebar).
 *
 * 2.26: `PATCH …/api/sidebar/state` stores the viewer's folded sections and Recent / Unread choice with their chat
 * preferences (`web_ui.sidebar.state_storage: person`; 404 otherwise): CSRF header, the action budget, only the keys of
 * the sections that viewer may fold now, at most 20.
 */
#[Route('/api', name: 'nowo_chat_api_')]
final class ChatSidebarController extends AbstractController
{
    /** 2.26: largest state body (bytes). */
    public const int MAX_STATE_BODY_BYTES = 4096;

    /**
     * Builds the controller.
     *
     * @param ChatSidebar $sidebar The host sections
     * @param ChatAccess $access Reachability of the user
     * @param RateLimiterFactoryInterface $readLimiter Budget of the reads
     * @param ChatCurrentUserPort|null $currentUser The signed-in user's chat participant; null: the security user when it implements ChatUserInterface
     * @param RateLimiterFactoryInterface|null $actionLimiter 2.26: budget of the state writes (the chat's actions)
     * @param ChatUserSettingsRepository|null $settings 2.26: where the state is stored
     */
    public function __construct(
        private readonly ChatSidebar $sidebar,
        private readonly ChatAccess $access,
        #[Autowire(service: 'limiter.nowo_chat_read')]
        private readonly RateLimiterFactoryInterface $readLimiter,
        private readonly ?ChatCurrentUserPort $currentUser = null,
        #[Autowire(service: 'limiter.nowo_chat_action')]
        private readonly ?RateLimiterFactoryInterface $actionLimiter = null,
        private readonly ?ChatUserSettingsRepository $settings = null,
    ) {
    }

    /**
     * The viewer's host sections, ordered by position (`{sections: []}` without a provider).
     *
     * 2.24: with a ChatWebContextResolverInterface context, conversation rows outside it are left out; `hiddenUnread`
     * counts those with unread messages (not muted), null without a context.
     *
     * @param Request $request The request (its origin bounds the dialog URLs)
     *
     * @return JsonResponse `{sections: list<{key, label, position, collapsible, collapsedByDefault, items, actions}>, hiddenUnread: int|null}`
     */
    #[Route('/sidebar', name: 'sidebar', methods: ['GET'])]
    public function sections(Request $request): JsonResponse
    {
        $user = $this->viewer();
        if (!$this->readLimiter->create('nowo_chat_read_' . $user->getChatPublicId())->consume()->isAccepted()) {
            throw new ChatApiException('rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $response = new JsonResponse($this->sidebar->answer($user, $request->getSchemeAndHttpHost()));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * 2.26: stores the viewer's sidebar state (`state_storage: person`). The body `{collapsed?: {key: bool}, mode?:
     * "recent"|"unread"}` is merged into the stored state: the keys sent replace theirs, the stored keys of sections
     * the viewer no longer has are dropped. Every key sent must be one of a section the viewer may fold now (the
     * bundle's `recent` / `conversations` and the collapsible host sections), at most 20.
     *
     * @param Request $request The request (CSRF header `X-CSRF-TOKEN`, JSON body)
     *
     * @return JsonResponse `{state: {collapsed, mode}}`; 404 with device storage, 403 `invalid_csrf`, 429 `rate_limited`,
     *                      422 `invalid_sidebar_state`
     */
    #[Route('/sidebar/state', name: 'sidebar_state', methods: ['PATCH'])]
    public function state(Request $request): JsonResponse
    {
        $user = $this->viewer();
        if (!$this->sidebar->storesStateForPerson() || !$this->settings instanceof ChatUserSettingsRepository) {
            throw new ChatApiException('not_found', Response::HTTP_NOT_FOUND);
        }
        if (!$this->isCsrfTokenValid(ChatApiController::CSRF_ID, (string) $request->headers->get('X-CSRF-TOKEN', ''))) {
            throw new ChatApiException('invalid_csrf', Response::HTTP_FORBIDDEN);
        }
        if ($this->actionLimiter instanceof RateLimiterFactoryInterface && !$this->actionLimiter->create('nowo_chat_action_' . $user->getChatPublicId())->consume()->isAccepted()) {
            throw new ChatApiException('rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $invalid = new ChatApiException('invalid_sidebar_state', Response::HTTP_UNPROCESSABLE_ENTITY);
        $body    = $this->body($request) ?? throw $invalid;
        $sent    = $body['collapsed'] ?? [];
        $mode    = $body['mode'] ?? null;
        if (!is_array($sent) || count($sent) > ChatUserSettings::SIDEBAR_STATE_MAX_KEYS || ($mode !== null && (!is_string($mode) || !in_array($mode, ChatUserSettings::SIDEBAR_MODES, true)))) {
            throw $invalid;
        }
        $known = $sent === [] ? [] : array_flip($this->sidebar->foldableKeys($user));
        foreach ($sent as $key => $folded) {
            if (!isset($known[(string) $key]) || !is_bool($folded)) {
                throw $invalid;
            }
        }
        $preferences = $this->settings->forUser($user);
        $stored      = $preferences->getSidebarState();
        $merged      = [];
        foreach ($sent as $key => $folded) {
            $merged[(string) $key] = $folded;
        }
        if ($sent !== []) {
            foreach ($stored['collapsed'] as $key => $folded) {
                if (isset($known[$key]) && !isset($merged[$key])) {
                    $merged[$key] = $folded;
                }
            }
        } else {
            $merged = $stored['collapsed'];
        }
        // Every key was checked against the viewer's sections and every value is a boolean: the entity accepts them.
        /** @var array<string, bool> $kept */
        $kept = array_slice($merged, 0, ChatUserSettings::SIDEBAR_STATE_MAX_KEYS, true);
        // @igor-ignore - the caller's own settings row (a Doctrine entity), not a shared worker service.
        $preferences->setSidebarState($kept, is_string($mode) ? $mode : $stored['mode']);
        $this->settings->save($preferences);
        $response = new JsonResponse(['state' => $preferences->getSidebarState()]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * The signed-in, reachable chat user (401 otherwise).
     */
    private function viewer(): ChatUserInterface
    {
        $user = $this->getUser();
        $user = $this->currentUser instanceof ChatCurrentUserPort ? $this->currentUser->resolve($user) : $user;
        if (!$user instanceof ChatUserInterface || !$this->access->isReachable($user)) {
            throw new ChatApiException('unauthorized', Response::HTTP_UNAUTHORIZED);
        }

        return $user;
    }

    /**
     * The JSON object of the body, or null when it is too large or not an object.
     *
     * @return array<mixed>|null
     */
    private function body(Request $request): ?array
    {
        $content = $request->getContent();
        if (strlen($content) > self::MAX_STATE_BODY_BYTES) {
            return null;
        }
        try {
            $decoded = json_decode($content === '' ? '{}' : $content, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
