<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatClientFeatures;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;

/**
 * 2.38 (spec 023, optional): which client API features and conversation kinds a person may use in a context. Asked once
 * per client API request (after the token, the account, the scopes and the context were checked) and kept for that
 * request only. The default (AllowAllChatClientFeaturePolicy, or no `client_api.feature_policy`) allows everything.
 *
 * The answer narrows the client API only; it never widens it (a switch that is off, a scope the token lacks or the web's
 * access rules still apply). A route whose feature is not allowed answers `403 feature_unavailable`; a conversation of a
 * kind that is not allowed is left out of every list, and a route naming it answers `403 feature_unavailable`. It does
 * not change the web UI, the PHP ports or the console.
 *
 * Fail closed: when this method throws, the request is refused (`403 feature_unavailable`, audit reason
 * `feature_policy_failed`) and the exception is logged. Answer from current data (a permission removed a second ago is
 * refused now); the person has no web session here: do not read a security token (it is null on the client API).
 */
interface ChatClientFeaturePolicyInterface
{
    /**
     * The features and conversation kinds the person may use in the context now.
     *
     * @param ChatClientPrincipal $principal The caller (the person, the token's id and scopes)
     * @param string|null $contextKey The request's context (already checked by the context policy); null: none
     *
     * @return ChatClientFeatures The allowed features and kinds (ChatClientFeatures::all(): no restriction)
     */
    public function featuresFor(ChatClientPrincipal $principal, ?string $contextKey): ChatClientFeatures;
}
