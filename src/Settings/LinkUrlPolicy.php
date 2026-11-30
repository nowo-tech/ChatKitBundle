<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use function filter_var;
use function in_array;
use function parse_url;
use function preg_match;
use function strtolower;
use function trim;

use const FILTER_FLAG_GLOBAL_RANGE;
use const FILTER_VALIDATE_IP;

/**
 * Env-only guard of the links that may come from the database (2.14, REQ-RUNTIME-004 rule 8): `push_url`,
 * `push_icon` and `web_ui.channels_url` read from Instance Settings (or any source other than the bundle
 * configuration). The configured values stay trusted, as in 2.13.
 *
 * ChatKit never fetches these URLs: they are links a browser opens (the notification click, the notification icon,
 * the "browse channels" link). So the guard is the one of an outbound link, not of a server-side request: an admin
 * who can edit settings must not be able to point people at a host of their choice or at script. A stored link is
 * used only when it is
 * - a path on the same site: one leading `/`, not `//` and no backslash (no protocol-relative or host-changing form);
 * - or an `https` URL without user info, on the default port, whose host is listed in the env-only
 *   `runtime_settings.allowed_hosts` (exact match, lower case) and is not a private, loopback, link-local or reserved
 *   IP literal.
 *
 * Every other form (`http:`, `javascript:`, `data:`, any other scheme, control characters, spaces, over-long values)
 * is refused. There is no DNS check and no redirect handling because the bundle makes no request to the URL; the
 * allow-list is the host control. Stateless (worker-safe).
 */
final readonly class LinkUrlPolicy
{
    /** A path on the same site: a single leading slash, then no whitespace, backslash or control character. */
    private const string PATH_PATTERN = '~^/(?![/\\\\])[^\s\\\\\x00-\x1F\x7F]*\z~';

    /** @var list<string> */
    private array $allowedHosts;

    /**
     * @param list<string> $allowedHosts `runtime_settings.allowed_hosts` (env-only)
     */
    public function __construct(array $allowedHosts = [])
    {
        $hosts = [];
        foreach ($allowedHosts as $host) {
            $host = strtolower(trim($host));
            if ($host !== '') {
                $hosts[] = $host;
            }
        }
        $this->allowedHosts = $hosts;
    }

    /**
     * Whether a link that does not come from the bundle configuration may be used.
     */
    public function accepts(string $url): bool
    {
        if (ChatKitConfig::safeLink($url) !== $url) {
            return false;
        }
        if (preg_match(self::PATH_PATTERN, $url) === 1) {
            return true;
        }
        if (preg_match('~[\s\\\\]~', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? 443) !== 443) {
            return false;
        }
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if ($host === '' || !in_array($host, $this->allowedHosts, true)) {
            return false;
        }

        return filter_var($host, FILTER_VALIDATE_IP) === false || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
