<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Hold;

use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Entity\ChatMessageHeld;
use Nowo\ChatKitBundle\Repository\ChatAttachmentRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageHeldRepository;

use function array_map;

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
     */
    public function __construct(
        private ChatMessageHeldRepository $texts,
        private ChatAttachmentRepository $files,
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
}
