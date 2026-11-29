<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Closure;
use Nowo\ChatKitBundle\Contract\ChatLinkUnfurlFetcherInterface;
use Nowo\ChatKitBundle\Model\ChatLinkUnfurl;
use Nowo\ChatKitBundle\Model\ChatLinkUnfurlRequest;
use RuntimeException;

use function str_contains;
use function str_repeat;

/**
 * 2.12: the test unfurl fetcher (it never goes to the network). `fail.example` throws, `none.example` has no card,
 * `evil.example` answers hostile values ChatKit must sanitize; anything else gets a card with a proxied image.
 */
final class TestUnfurlFetcher implements ChatLinkUnfurlFetcherInterface
{
    /** @var list<ChatLinkUnfurlRequest> */
    public array $requests = [];

    /** Runs during a fetch (a slow host: the message changes meanwhile). */
    public ?Closure $during = null;

    public function fetch(ChatLinkUnfurlRequest $request): ?ChatLinkUnfurl
    {
        $this->requests[] = $request;
        if ($this->during instanceof Closure) {
            ($this->during)($request);
        }
        if (str_contains($request->host, 'fail.example')) {
            throw new RuntimeException('guard refused');
        }
        if (str_contains($request->host, 'none.example')) {
            return null;
        }
        if (str_contains($request->host, 'evil.example')) {
            return new ChatLinkUnfurl("<script>x</script>\u{0000}\u{202E}Title\n\nmore", str_repeat('d', 400), 'Site', 'https://tracker.example/pixel.png', 99999, 10);
        }

        return new ChatLinkUnfurl('Article on ' . $request->host, 'A description', 'Example', '/proxy/img/' . $request->host . '.png', 1200, 630);
    }
}
