<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

/**
 * 2.51 (spec 028): the host's port for a legal hold (optional; without an implementation nothing is ever held and every
 * purge, delete and edit works as in 2.50). Alias your service to this interface.
 *
 * ChatKit asks it inside the unit of work that is about to delete, after its row locks, once per batch, and never keeps
 * an answer. A hold committed before the unit of work starts is honoured; one committed while the unit runs applies from
 * the next unit on. The implementation only reads; it may run on the same database connection. An exception, or an answer that is not a list of strings, keeps everything that was asked
 * (fail closed) and is logged as one warning with ids only.
 *
 * Nothing a chat user can see tells that a hold exists.
 */
interface ChatPurgeHoldInterface
{
    /**
     * The conversations of the batch the host keeps (retention purge, channel trash, deleteConversation(),
     * purgeChannel(), pinned links and read times).
     *
     * @param list<array{conversation: string, scope: string, channel: string|null}> $conversations The conversation's
     *                                                                                              uuid; the scope key and the uuid of the channel ChatKit owns, or '' and null for any other
     *                                                                                              conversation. The history snapshot of an imported channel is described as its channel
     *
     * @return list<string> The conversation uuids to keep (compared byte for byte; others are ignored)
     */
    public function heldConversations(array $conversations): array;

    /**
     * The authors whose messages the host keeps, wherever they were written (a hold on a person).
     *
     * @param list<string> $authorKeys User references (ChatUserReferences::key(): the user id, or the string reference)
     *
     * @return list<string> The author keys to keep (compared byte for byte; others are ignored)
     */
    public function heldAuthors(array $authorKeys): array;

    /**
     * Whether the text and the files of a message that a person deletes or edits stay stored, hidden from everybody.
     * `nowo:chat:purge` asks again for what is kept, and clears it once the answer is false.
     *
     * @param string $conversationUuid The conversation (of a history snapshot: its channel's conversation)
     * @param string $authorKey The author's user reference; '' for a message without one (a bot, an imported guest)
     */
    public function keepsDeletedBody(string $conversationUuid, string $authorKey): bool;
}
