<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\WebUrl;

use Nowo\ChatKitBundle\Contract\ChatWebUrlResolverInterface;
use Nowo\ChatKitBundle\Model\ChatWebUrlTarget;

/**
 * Default (2.18): no web URLs; the client API answers `webUrl: null`.
 */
final class NullChatWebUrlResolver implements ChatWebUrlResolverInterface
{
    /**
     * No URL.
     *
     * @param ChatWebUrlTarget $target Ignored
     *
     * @return string|null Always null
     */
    public function urlFor(ChatWebUrlTarget $target): ?string
    {
        return null;
    }
}
