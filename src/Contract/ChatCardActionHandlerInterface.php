<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatCardActionOption;
use Nowo\ChatKitBundle\Model\ChatCardActionResult;
use Nowo\ChatKitBundle\Model\ChatCardScope;

/**
 * 2.16 (Beacon spec 275): runs the `post` and `select` actions (ChatCardAction::post() / select()) of one card type.
 * Tag `nowo_chat_kit.card_action_handler` (autoconfigured); one handler per card type.
 *
 * The dock sends the action to ChatKit's route (`POST …/messages/{messageUuid}/cards/{type}/{id}/actions/{action}`,
 * CSRF header, `Idempotency-Key`). Before the handler runs, ChatKit checks, in this order: the signed-in person may read
 * the conversation (404 otherwise), the message is of that conversation and holds the card `#[…](type:id)` (404), the
 * card as rendered for this person right now offers this action with this kind (403 `card_action_forbidden`), then
 * isAllowed() (403, **deny by default**: false or an exception refuses), and for a `select` the value is one of the
 * options() given to this person right now (422 `card_action_invalid_value`). Then handle() runs, and every reader's card
 * is rendered again (ChatCardUpdatesInterface::changed()).
 *
 * - **Double submit.** The same `Idempotency-Key` again (a retry, a double click) answers the first result without a
 *   second handle() call; two concurrent requests with the key run it once. Requests with different keys (two people,
 *   two tabs) both run: make handle() idempotent — set a state ("resolved", "assigned to Ana"), never toggle it.
 * - **Transactions.** handle() runs inside ChatKit's unit of work (the key is claimed there) and commits its own work on
 *   the host's connection. If it throws, nothing of ChatKit's is kept and the person reads `card_action_failed` (the
 *   exception is logged by class name only).
 * - Every method gets the person's ChatCardScope (scalars: public id, conversation, channel key). Keep no per-request
 *   state (FrankenPHP worker mode).
 */
interface ChatCardActionHandlerInterface
{
    /** Service tag of card action handlers. */
    public const string TAG = 'nowo_chat_kit.card_action_handler';

    /**
     * The card type this handler acts for (ChatCardProviderInterface::key()).
     */
    public function cardType(): string;

    /**
     * Whether the person may run the action on this card (deny by default). Asked on every options and action request.
     *
     * @param ChatCardScope $scope The person and the conversation
     * @param string $id The card id (opaque, matched byte for byte)
     * @param string $action The action key
     */
    public function isAllowed(ChatCardScope $scope, string $id, string $action): bool;

    /**
     * The options of a `select` action for this person (Beacon: the members who may be assigned the issue), at most 100
     * kept. Asked when the drop-down opens and again when a value is posted (the value must still be one of them).
     *
     * @param ChatCardScope $scope The person and the conversation
     * @param string $id The card id
     * @param string $action The action key
     *
     * @return iterable<ChatCardActionOption>
     */
    public function options(ChatCardScope $scope, string $id, string $action): iterable;

    /**
     * Runs the action (commit your own transaction). `$value` is null for `post`, one of options() for `select`.
     *
     * @param ChatCardScope $scope The person and the conversation
     * @param string $id The card id
     * @param string $action The action key
     * @param string|null $value The chosen option value (`select`); null for `post`
     */
    public function handle(ChatCardScope $scope, string $id, string $action, ?string $value): ChatCardActionResult;
}
