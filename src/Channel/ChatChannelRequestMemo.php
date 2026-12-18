<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Channel;

use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

use function array_key_exists;

/**
 * 2.19 (spec 010, REQ-RUNTIME-003): the per-request memo of ChatKit-owned channels (the viewer's scopes and group refs,
 * asked by the listing, the voter and the recipients of one request). Answers live on the current main request only,
 * never in this service: a FrankenPHP worker without a kernel reset never carries them to the next request; without a
 * request (console, Messenger) nothing is memoised.
 *
 * 2.23.1: reset() also empties ChatChannelRowMap (the channel rows and rules of the request): ChatChannelManager resets
 * the memo under every row lock and after every committed change, so a later read in the same request is fresh.
 */
final class ChatChannelRequestMemo implements ResetInterface
{
    private const string ATTRIBUTE = '_nowo_chat_channels';

    /**
     * @param RequestStack|null $requests The request stack; null memoises nothing
     * @param ChatChannelRowMap|null $rows 2.23.1: the identity map of channel rows and rules, emptied with the memo
     */
    public function __construct(
        private readonly ?RequestStack $requests = null,
        private readonly ?ChatChannelRowMap $rows = null,
    ) {
    }

    /**
     * The memoised answer, computed on a miss.
     *
     * @template T
     *
     * @param string $key Memo key
     * @param Closure(): T $compute Computes the answer
     *
     * @return T
     */
    public function remember(string $key, Closure $compute): mixed
    {
        $request = $this->requests?->getMainRequest();
        if (!$request instanceof Request) {
            return $compute();
        }
        /** @var array<string, mixed> $memo */
        $memo = $request->attributes->get(self::ATTRIBUTE, []);
        if (array_key_exists($key, $memo)) {
            /* @var T */
            return $memo[$key];
        }
        $answer = $compute();
        // 2.23.1: read again after computing, so answers remembered by a nested call are kept.
        /** @var array<string, mixed> $memo */
        $memo       = $request->attributes->get(self::ATTRIBUTE, []);
        $memo[$key] = $answer;
        $request->attributes->set(self::ATTRIBUTE, $memo);

        return $answer;
    }

    /**
     * Drops the request's answers and, 2.23.1, its channel rows and rules (after a change in the same request).
     */
    public function reset(): void
    {
        $this->requests?->getMainRequest()?->attributes->remove(self::ATTRIBUTE);
        $this->rows?->reset();
    }
}
