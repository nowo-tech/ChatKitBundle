<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ChatKitBundle\Repository\ChatMessageUnfurlRepository;

/**
 * 2.12 (spec 008): the cached Open Graph card of one external link of a message, as the host's
 * ChatLinkUnfurlFetcherInterface answered it (`ready`), a link without a card (`none`), or a card the author removed
 * (`removed`, kept so the link is never fetched again for that message). Written and read by ChatLinkUnfurls through
 * DBAL (no accessors: it is never loaded as an entity); the table exists with the mapping whatever `unfurls.enabled` says (an empty table costs nothing). Never read
 * without its message (only messages that are not deleted, in conversations the reader may open).
 */
#[ORM\Entity(repositoryClass: ChatMessageUnfurlRepository::class)]
#[ORM\Table(name: 'nowo_chat_message_unfurl')]
#[ORM\UniqueConstraint(name: 'uniq_nowo_chat_message_unfurl', columns: ['message_id', 'url_hash'])]
class ChatMessageUnfurl
{
    public const string READY   = 'ready';
    public const string NONE    = 'none';
    public const string REMOVED = 'removed';

    /** 2.12 (audit ZEU-I5): the URL of the message-level *Remove preview* marker (no link is empty). */
    public const string MESSAGE_MARKER = '';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param ChatMessage $message The message
     * @param string $url The normalized link
     * @param string $urlHash SHA-256 of the link (the unique key)
     * @param string $state `ready`, `none` or `removed`
     * @param string|null $title Plain-text title (≤ 200)
     * @param string|null $description Plain-text description (≤ 300)
     * @param string|null $siteName Plain-text site name (≤ 80)
     * @param string|null $imageUrl Root-relative URL of the host's proxied image
     * @param int|null $imageWidth Image width
     * @param int|null $imageHeight Image height
     * @param DateTimeImmutable $fetchedAt When the host answered
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: ChatMessage::class)]
        #[ORM\JoinColumn(name: 'message_id', nullable: false, onDelete: 'CASCADE')]
        private ChatMessage $message,
        #[ORM\Column(length: 2048)]
        private string $url,
        #[ORM\Column(name: 'url_hash', length: 64)]
        private string $urlHash,
        #[ORM\Column(length: 8)]
        private string $state,
        #[ORM\Column(length: 200, nullable: true)]
        private ?string $title,
        #[ORM\Column(length: 300, nullable: true)]
        private ?string $description,
        #[ORM\Column(name: 'site_name', length: 80, nullable: true)]
        private ?string $siteName,
        #[ORM\Column(name: 'image_url', length: 2048, nullable: true)]
        private ?string $imageUrl,
        #[ORM\Column(name: 'image_width', type: 'smallint', nullable: true)]
        private ?int $imageWidth,
        #[ORM\Column(name: 'image_height', type: 'smallint', nullable: true)]
        private ?int $imageHeight,
        #[ORM\Column(name: 'fetched_at')]
        private DateTimeImmutable $fetchedAt,
    ) {
    }
}
