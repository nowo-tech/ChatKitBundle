<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatContact;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.28 (client API v1, optional): the people of one context of the host application (an organization, for example). In a
 * client API request with a context it is the only source of people for `GET contacts` and the gate of a new
 * conversation in `POST direct`. Without it both routes answer 404 in a context (fail closed) and
 * `me.features.contacts` / `openDirect` are false. Alias this interface to your service to turn them on.
 *
 * Both methods are asked per request: answer from current data (a membership removed a second ago no longer counts).
 * ChatClientContextPolicyInterface::includes() must accept, in the same context, the direct conversations this port lets
 * people open: otherwise a conversation is created and then not shown there.
 */
interface ChatContextDirectoryInterface
{
    /**
     * People of the context the actor may start a direct conversation with, best matches first. ChatKit filters them again
     * with ChatAccessPolicyInterface and never adds anybody. `source` and `via` are shown to the actor: they must not name
     * anything of another context.
     *
     * @param ChatUserInterface $actor The person searching
     * @param string $contextKey The context of the request (already allowed for the actor)
     * @param string|null $query Search text (at most 80 characters); null for the default list
     * @param int $limit Maximum number of contacts. ChatKit asks for more than it shows (101 at most), to tell the client
     *                   whether more people match: honour it, or `truncated` may be false although more people match
     *
     * @return list<ChatContact> The contacts
     */
    public function contactsForContext(ChatUserInterface $actor, string $contextKey, ?string $query, int $limit): array;

    /**
     * Whether the actor may start a NEW direct conversation with the person in the context: both belong to it now.
     * Asked before anything is created, and never for a pair that already has a conversation.
     *
     * @param ChatUserInterface $actor The person opening the conversation
     * @param ChatUserInterface $other The other person (ChatAccessPolicyInterface::canMessage() already accepted the pair)
     * @param string $contextKey The context of the request (already allowed for the actor)
     *
     * @return bool False answers the same 404 as an unknown person
     */
    public function canOpenDirectInContext(ChatUserInterface $actor, ChatUserInterface $other, string $contextKey): bool;
}
