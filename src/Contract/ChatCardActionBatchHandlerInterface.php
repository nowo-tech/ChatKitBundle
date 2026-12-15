<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatCardScope;

/**
 * 2.18 (audit ZJS-L1): an optional batch form of ChatCardActionHandlerInterface::isAllowed() for rendering. A handler
 * that implements it is asked once per card type and batch of cards (ChatCards::RENDER_BATCH ids) when a page of
 * messages is rendered, instead of once per action and card. The card action routes (options and run) still call
 * isAllowed() for the one action they serve, so both answers must agree.
 *
 * - **Deny by default.** Only the action keys listed for an id are kept; an id or action left out, an unknown id or
 *   action, a value that is not a list of strings, or an exception refuses (the exception is logged once per render,
 *   by class name only).
 * - Keep no per-request state (FrankenPHP worker mode): answer from `$scope` and the arguments only.
 */
interface ChatCardActionBatchHandlerInterface extends ChatCardActionHandlerInterface
{
    /**
     * The `post` / `select` actions the person may run, for several cards of this handler's type at once.
     *
     * @param ChatCardScope $scope The person and the conversation
     * @param array<array-key, list<string>> $actions Card id (opaque, matched byte for byte) => the action keys
     *                                                rendered on that card (never empty). 2.18.1 (audit ZKA-I1): PHP
     *                                                turns a decimal card id such as `"42"` into the int key `42`; cast
     *                                                the key with `(string)` before comparing it with your own ids
     *
     * @return array<array-key, mixed> Card id => list of the allowed action keys (a subset of what was asked); an int key
     *                                 answers for the same decimal id
     */
    public function allowedActions(ChatCardScope $scope, array $actions): array;
}
