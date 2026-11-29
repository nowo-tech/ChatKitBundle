<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

use function bin2hex;
use function is_string;
use function preg_match;
use function random_bytes;
use function str_starts_with;

/**
 * 2.11: the request id of a client API v1 request. Every answer of a `nowo_chat_api_v1_*` route carries it in the
 * `X-Request-Id` header, and every error body as `request_id` (ChatApiExceptionListener), so a client can quote it in a
 * support ticket and the host can find the request in its logs.
 *
 * An incoming `X-Request-Id` (set by the host's proxy) is kept when it is 8–128 characters of `[A-Za-z0-9._-]`;
 * otherwise a new random id (32 hex characters) is made. A client can pick its own id, so ids are correlation hints, not
 * unique keys: the host's proxy should set or overwrite the header. Kept in the request attributes only (FrankenPHP
 * worker mode).
 */
final class ChatClientRequestId
{
    /** The response header (and the incoming header that is kept when valid). */
    public const string HEADER = 'X-Request-Id';

    /** The request attribute holding the id. */
    public const string ATTRIBUTE = '_nowo_chat_request_id';

    /** Route names of the client API v1. */
    public const string ROUTE_PREFIX = 'nowo_chat_api_v1_';

    /** Accepted incoming ids. */
    public const string PATTERN = '/^[A-Za-z0-9._-]{8,128}$/D';

    /**
     * The request id of the request, made on first use.
     *
     * @param Request $request The request
     *
     * @return string The id
     */
    public static function of(Request $request): string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);
        if (is_string($id)) {
            return $id;
        }
        $incoming = $request->headers->get(self::HEADER);
        $id       = is_string($incoming) && preg_match(self::PATTERN, $incoming) === 1 ? $incoming : bin2hex(random_bytes(16));
        $request->attributes->set(self::ATTRIBUTE, $id);

        return $id;
    }

    /**
     * Whether the request is a client API v1 request (by its route name).
     *
     * @param Request $request The request
     *
     * @return bool True for a `nowo_chat_api_v1_*` route
     */
    public static function isClientApi(Request $request): bool
    {
        $route = $request->attributes->get('_route');

        return is_string($route) && str_starts_with($route, self::ROUTE_PREFIX);
    }

    /**
     * Adds `X-Request-Id` to every answer of the client API v1 (errors included).
     *
     * @param ResponseEvent $event The kernel response event
     */
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (self::isClientApi($request)) {
            $event->getResponse()->headers->set(self::HEADER, self::of($request));
        }
    }
}
