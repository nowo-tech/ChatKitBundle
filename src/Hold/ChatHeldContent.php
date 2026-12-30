<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Entity\ChatConversationLink;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Entity\ChatReaction;
use Nowo\ChatKitBundle\Model\ChatHeldCounts;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationLinkRepository;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatGuestAuthorRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRevisionRepository;
use Nowo\ChatKitBundle\Repository\ChatReactionRepository;

use function array_map;
use function array_reverse;
use function array_values;
use function json_decode;
use function max;
use function min;

use const JSON_THROW_ON_ERROR;

/**
 * 2.51 (spec 028): the host's read of what a hold keeps. Stateless.
 *
 * @internal Use ChatHeldContentInterface
 */
final readonly class ChatHeldContent implements ChatHeldContentInterface
{
    /**
     * @param ChatMessageHeldRepository $texts The kept texts
     * @param ChatAttachmentRepository $files The attachment rows
     * @param ChatGuestAuthorRepository $guests The imported guest authors
     * @param ChatConversationRepository $conversations Finds the hidden conversation of a conversation
     * @param ChatMessageRepository $messages The messages
     * @param ChatMessageRevisionRepository $revisions The previous texts of `message_menu.edit_history`
     * @param ChatReactionRepository $reactions The reactions
     * @param ChatConversationLinkRepository $links The pinned links
     */
    public function __construct(
        private ChatMessageHeldRepository $texts,
        private ChatAttachmentRepository $files,
        private ChatGuestAuthorRepository $guests,
        private ChatConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ChatMessageRevisionRepository $revisions,
        private ChatReactionRepository $reactions,
        private ChatConversationLinkRepository $links,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function previousTexts(string $messageUuid): array
    {
        $texts   = array_map(static fn (ChatMessageHeld $row): array => ['text' => $row->getBody(), 'editedAt' => $row->getEditedAt()], $this->texts->previousOf($messageUuid));
        $message = $this->messages->findOneBy(['uuid' => $messageUuid]);
        if ($message instanceof ChatMessage && $message->getUuid() === $messageUuid && $message->getConversation()->isShelf()) {
            // Hidden: nobody sees its edit history any more.
            foreach (array_reverse($this->revisions->forMessage($message)) as $revision) {
                $texts[] = ['text' => $revision->getBody(), 'editedAt' => $revision->getEditedAt()];
            }
        }

        return $texts;
    }

    /**
     * {@inheritDoc}
     */
    public function heldBody(string $messageUuid): ?string
    {
        return $this->texts->bodyOf($messageUuid);
    }

    /**
     * {@inheritDoc}
     */
    public function expiredMessages(string $conversationUuid, int $limit = 100, ?string $after = null): array
    {
        $shelf = $this->shelf($conversationUuid);
        $last  = $shelf === null || $after === null ? null : $this->messages->findOneBy(['conversation' => $shelf, 'uuid' => $after]);
        if ($shelf === null || ($after !== null && $last?->getUuid() !== $after)) {
            return [];
        }
        /** @var list<ChatMessage> $messages */
        $messages = $this->messages->createQueryBuilder('m')->where('IDENTITY(m.conversation) = :shelf AND m.id > :after')
            ->setParameter('shelf', $shelf)->setParameter('after', $last?->getId() ?? 0)
            ->orderBy('m.id', 'ASC')->setMaxResults(min(500, max(1, $limit)))->getQuery()->getResult();
        $reactions = [];
        /** @var ChatReaction $reaction */
        foreach ($messages === [] ? [] : $this->reactions->findBy(['message' => $messages], ['id' => 'ASC']) as $reaction) {
            $reactions[(int) $reaction->getMessage()->getId()][] = ['emoji' => $reaction->getEmoji(), 'author' => (string) ChatUserReferences::key($reaction->getUser())];
        }

        return array_map(static fn (ChatMessage $message): array => [
            'uuid'       => $message->getUuid(),
            'kind'       => $message->getKind(),
            'author'     => $message->getAuthorReference(),
            'guest'      => $message->getGuestAuthor()?->getUuid(),
            'text'       => $message->getBody(),
            'sentAt'     => $message->getCreatedAt(),
            'editedAt'   => $message->getEditedAt(),
            'deletedAt'  => $message->getDeletedAt(),
            'threadRoot' => $message->getThreadRoot()?->getUuid(),
            'reactions'  => $reactions[(int) $message->getId()] ?? [],
        ], $messages);
    }

    /**
     * {@inheritDoc}
     */
    public function expiredLinks(string $conversationUuid): array
    {
        $shelf = $this->shelf($conversationUuid);

        return array_values(array_map(static fn (ChatConversationLink $link): array => [
            'uuid'      => $link->getUuid(),
            'url'       => $link->getUrl(),
            'title'     => $link->getTitle(),
            'author'    => ChatUserReferences::reference($link->getCreatedBy()),
            'createdAt' => $link->getCreatedAt(),
            'updatedAt' => $link->getUpdatedAt(),
        ], $shelf === null ? [] : $this->links->findBy(['conversation' => $shelf], ['id' => 'ASC'])));
    }

    private function shelf(string $conversationUuid): ?int
    {
        return $this->conversations->shelvesOf([$conversationUuid])[$conversationUuid] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function files(string $messageUuid): array
    {
        return array_map(static fn (array $row): array => [
            'uuid'       => $row['uuid'],
            'name'       => $row['name'],
            'mediaType'  => $row['media_type'],
            'sizeBytes'  => $row['size_bytes'],
            'sha256'     => $row['sha256'],
            'storageKey' => $row['storage_uuid'],
        ], $this->files->heldOf($messageUuid));
    }

    /**
     * {@inheritDoc}
     */
    public function linkPreviews(string $messageUuid): array
    {
        return array_map(static function (ChatMessageHeld $row): array {
            /** @var array{url: string, title: string|null, description: string|null, site_name: string|null, image_url: string|null, image_width: int|null, image_height: int|null} $preview */
            $preview = json_decode($row->getBody(), true, 8, JSON_THROW_ON_ERROR);

            return [
                'url'         => $preview['url'],
                'title'       => (string) $preview['title'],
                'description' => $preview['description'],
                'siteName'    => $preview['site_name'],
                'image'       => $preview['image_url'] === null ? null : ['url' => $preview['image_url'], 'width' => $preview['image_width'], 'height' => $preview['image_height']],
                'removedAt'   => $row->getHeldAt(),
            ];
        }, $this->texts->previewsOf($messageUuid));
    }

    /**
     * {@inheritDoc}
     */
    public function countsForAuthor(string $authorKey): ChatHeldCounts
    {
        return new ChatHeldCounts($this->texts->countMessagesOf($authorKey), $this->files->countHeldOf($authorKey));
    }

    /**
     * {@inheritDoc}
     */
    public function countsForGuest(string $guestUuid): ?ChatHeldCounts
    {
        $guest = $this->guests->findOneByUuid($guestUuid);

        return $guest instanceof ChatGuestAuthor ? new ChatHeldCounts($this->texts->countMessagesOfGuest((int) $guest->getId()), $this->files->countHeldOfGuest((int) $guest->getId())) : null;
    }
}
