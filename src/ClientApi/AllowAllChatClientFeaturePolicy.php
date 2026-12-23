<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Nowo\ChatKitBundle\Contract\ChatClientFeaturePolicyInterface;
use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;

/**
 * 2.38 (spec 023): the default client feature policy: every feature and every conversation kind (the client API as
 * before 2.38). Stateless.
 */
final readonly class AllowAllChatClientFeaturePolicy implements ChatClientFeaturePolicyInterface
{
    /**
     * Every feature and every kind.
     *
     * @param ChatClientPrincipal $principal The caller (unused)
     * @param string|null $contextKey The request's context (unused)
     *
     * @return ChatClientFeatures ChatClientFeatures::all()
     */
    public function featuresFor(ChatClientPrincipal $principal, ?string $contextKey): ChatClientFeatures
    {
        return ChatClientFeatures::all();
    }
}
