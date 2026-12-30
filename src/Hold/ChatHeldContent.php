<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Entity\ChatGuestAuthor;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Model\ChatHeldCounts;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatGuestAuthorRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;

use function array_map;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.51 (spec 028): the host's read of the kept previous texts and files. Stateless.
 *
 * @internal Use ChatHeldContentInterface
 */
final readonly class ChatHeldContent implements ChatHeldContentInterface
{
    /**
     * @param ChatMessageHeldRepository $texts The kept texts
     * @param ChatAttachmentRepository $files The attachment rows
     * @param ChatGuestAuthorRepository $guests The imported guest authors
     */
    public function __construct(
        private ChatMessageHeldRepository $texts,
        private ChatAttachmentRepository $files,
        private ChatGuestAuthorRepository $guests,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function previousTexts(string $messageUuid): array
    {
        return array_map(static fn (ChatMessageHeld $row): array => ['text' => $row->getBody(), 'editedAt' => $row->getEditedAt()], $this->texts->previousOf($messageUuid));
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
