<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\ClientApi;

use Nowo\ChatKitBundle\Card\ChatCardActions;
use Nowo\ChatKitBundle\Card\ChatCards;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatCardActionKind;
use Nowo\ChatKitBundle\Model\ChatCard;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatReference;
use Nowo\ChatKitBundle\Service\ChatReferences;

use function array_filter;
use function array_values;
use function in_array;
use function is_array;
use function is_string;

/**
 * 2.30 (client API, CK-CLIENT-CARD-ACTIONS): typed cards as a client may act on them.
 *
 * - offered(): whether `post` / `select` actions are offered to the call (`me.features.cardActions`): the switch
 *   `client_api.card_actions`, a host handler, `client_api.writes` and a token holding `chat:write`. Then the web's rule
 *   applies (the host's handler decides per reader, as in the dock); otherwise every card the client API answers leaves
 *   them out (links stay).
 * - token(): one card of a message as the message body holds it for the reader, rendered now (ChatCards directly, never
 *   the request memo of ChatReferences: the card after an action is the new one).
 * - withoutHandledActions(): the `post` / `select` actions removed from a token body (not offered, or a type no handler
 *   runs).
 *
 * The caller has already found the message in a conversation the person may see in the request's context. Stateless
 * (FrankenPHP worker mode, kernel reset false).
 *
 * @internal
 */
final readonly class ChatClientCards
{
    /**
     * @param ChatClientApiGuard $guard Whether the write routes are on
     * @param ChatMessageTokens $tokens The token shape of a card
     * @param bool $switch `client_api.card_actions`
     * @param ChatCardActions|null $actions The card actions (the host's handlers)
     * @param ChatCards|null $cards Renders a card for the reader
     * @param ChatReferences|null $references The card tokens of a body and the bot-only rule
     */
    public function __construct(
        private ChatClientApiGuard $guard,
        private ChatMessageTokens $tokens,
        private bool $switch = false,
        private ?ChatCardActions $actions = null,
        private ?ChatCards $cards = null,
        private ?ChatReferences $references = null,
    ) {
    }

    /**
     * Whether the card action routes are open on this server (the switch and a host handler).
     */
    public function routesOpen(): bool
    {
        return $this->switch && $this->actions?->isEnabled() === true;
    }

    /**
     * The card actions service while the routes are open.
     */
    public function actions(): ?ChatCardActions
    {
        return $this->routesOpen() ? $this->actions : null;
    }

    /**
     * Whether typed cards are offered (`me.features.cards`): the card state route answers only then.
     */
    public function cardsEnabled(): bool
    {
        return $this->cards?->isEnabled() === true && $this->references instanceof ChatReferences;
    }

    /**
     * `me.features.cardActions`: the routes open, writes on and the token holding `chat:write`.
     *
     * @param ChatClientCall $call The call
     */
    public function offered(ChatClientCall $call): bool
    {
        return $this->routesOpen() && $this->guard->writes() && $call->principal->hasScope(ChatClientPrincipal::SCOPE_WRITE);
    }

    /**
     * The `reference` token of one card of the message for the reader, rendered now in the request's context, with the
     * actions the call may run. Null when the message does not show that card to the reader: deleted, a bot or system
     * line, a card the body does not hold outside code, a bot-only type outside its bot's message, or a card the reader
     * may not see (it answers exactly like one the message does not hold).
     *
     * @param ChatClientCall $call The call
     * @param ChatMessage $message A message of a conversation the caller may see in the request's context
     * @param string $type The card type
     * @param string $id The card id
     *
     * @return array<string, mixed>|null The token
     */
    public function token(ChatClientCall $call, ChatMessage $message, string $type, string $id): ?array
    {
        $cards      = $this->cards;
        $references = $this->references;
        if (!$cards instanceof ChatCards || !$references instanceof ChatReferences || $message->isDeleted() || $message->isBot() || $message->isSystem()
            || !$cards->isCardType($type) || !$references->isHonoured($type, $message->getBotKey())
            || !in_array(['type' => $type, 'id' => $id], $references->cardTokens($message->getBody()), true)) {
            return null;
        }
        $scope = ChatCards::scope($call->principal->user, $message->getConversation(), $call->contextKey, true);
        $card  = $cards->render($scope, $type, [$id])[$id] ?? null;
        // A card the caller may not see answers like one the message does not hold.
        if (!$card instanceof ChatCard) {
            return null;
        }
        $token = $this->tokens->card(new ChatReference($type, $id, $card->title, '', $card->subtitle, $card->badge, $card->tone, $card));

        return $this->withoutHandledActions($token, $this->offered($call));
    }

    /**
     * The token body (or any part of it) without the `post` / `select` actions the call may not run: all of them when
     * card actions are not offered, else those of a card type no handler runs.
     *
     * @param array<array-key, mixed> $tokens A token body, a block or a token
     * @param bool $offered offered() for the call
     *
     * @return array<array-key, mixed>
     */
    public function withoutHandledActions(array $tokens, bool $offered): array
    {
        if (($tokens['type'] ?? null) === 'reference' && is_array($tokens['card'] ?? null) && is_array($tokens['card']['actions'] ?? null)) {
            $type                      = is_string($tokens['refType'] ?? null) ? $tokens['refType'] : '';
            $runs                      = $offered && $this->actions?->handles($type) === true;
            $tokens['card']['actions'] = array_values(array_filter(
                $tokens['card']['actions'],
                static fn (mixed $action): bool => $runs || !is_array($action) || !is_string($action['kind'] ?? null) || ChatCardActionKind::tryFrom($action['kind'])?->isHandled() !== true,
            ));

            return $tokens;
        }
        foreach ($tokens as $key => $value) {
            if (is_array($value)) {
                $tokens[$key] = $this->withoutHandledActions($value, $offered);
            }
        }

        return $tokens;
    }
}
