<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\History\ChatSortKeys;

/**
 * 2.45 (D2, risk 5): every new message gets its timeline position when it is persisted, whatever wrote it (a send, a
 * system or channel line, a bot card or line, a buzz, a pin line, an automatic reply, a forward): ChatSortKeys::stamp()
 * in the writer's unit, under the conversation's row lock, before the insert. A row that has a key already (an imported
 * row: D3) keeps it.
 *
 * An entity listener (ChatMessage's `#[EntityListeners]`), so it runs on every manager that maps the entity (the
 * private one included); stateless (worker mode).
 *
 * @internal
 */
final class ChatMessageSortKeyListener
{
    /**
     * Stamps the message being persisted.
     *
     * @param ChatMessage $message The new message
     * @param PrePersistEventArgs $event The event (its manager runs the statement)
     */
    public function prePersist(ChatMessage $message, PrePersistEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        if ($manager instanceof EntityManagerInterface) {
            ChatSortKeys::stamp($manager, $message);
        }
    }
}
