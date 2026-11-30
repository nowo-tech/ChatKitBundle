<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\Settings\LinkUrlPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.14 (REQ-RUNTIME-004 rule 8, G5): a link that does not come from the configuration is a same-site path or an https
 * URL on an env-only allowed host; every other form is refused.
 */
#[CoversClass(LinkUrlPolicy::class)]
final class LinkUrlPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function urls(): iterable
    {
        yield 'path' => ['/?chat={uuid}', true];
        yield 'path with query' => ['/inbox/{uuid}?from=push#top', true];
        yield 'root' => ['/', true];
        yield 'allowed host' => ['https://app.example.com/chat/{uuid}', true];
        yield 'allowed host, upper case' => ['HTTPS://APP.EXAMPLE.COM/icon.png', true];
        yield 'allowed host, explicit 443' => ['https://app.example.com:443/icon.png', true];
        yield 'allowed public IP literal' => ['https://8.8.8.8/icon.png', true];
        yield 'protocol-relative' => ['//evil.example/{uuid}', false];
        yield 'backslash host change' => ['/\\evil.example', false];
        yield 'backslash in a URL' => ['https://app.example.com\\@evil.example/', false];
        yield 'host not allowed' => ['https://evil.example/{uuid}', false];
        yield 'subdomain of an allowed host' => ['https://x.app.example.com/', false];
        yield 'http' => ['http://app.example.com/chat', false];
        yield 'user info' => ['https://user:pass@app.example.com/', false];
        yield 'user info hiding the host' => ['https://app.example.com@evil.example/', false];
        yield 'other port' => ['https://app.example.com:8443/', false];
        yield 'private IP literal, listed' => ['https://10.0.0.5/icon.png', false];
        yield 'loopback IP literal, listed' => ['https://127.0.0.1/icon.png', false];
        yield 'link-local IP literal, listed' => ['https://169.254.169.254/latest', false];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'data' => ['data:image/svg+xml,<svg onload=alert(1)>', false];
        yield 'custom scheme' => ['beacon://chat/{uuid}', false];
        yield 'relative without slash' => ['chat?c={uuid}', false];
        yield 'space' => ['/chat {uuid}', false];
        yield 'control character' => ["/chat\r\n{uuid}", false];
        yield 'too long' => ['/' . str_repeat('a', 2048), false];
        yield 'no host' => ['https:///path', false];
        yield 'not a URL' => ['https://', false];
    }

    #[DataProvider('urls')]
    public function testOnlySameSitePathsAndAllowedHttpsHostsPass(string $url, bool $accepted): void
    {
        $policy = new LinkUrlPolicy(['app.example.com', ' 8.8.8.8 ', '10.0.0.5', '127.0.0.1', '169.254.169.254', '']);

        self::assertSame($accepted, $policy->accepts($url), $url);
    }

    public function testWithoutAllowedHostsOnlyPathsPass(): void
    {
        $policy = new LinkUrlPolicy();

        self::assertTrue($policy->accepts('/?chat={uuid}'));
        self::assertFalse($policy->accepts('https://app.example.com/chat'));
    }
}
