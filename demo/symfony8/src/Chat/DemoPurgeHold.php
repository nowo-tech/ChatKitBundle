<?php

declare(strict_types=1);

namespace App\Chat;

use Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * ChatKit 2.51 (spec 028): a legal hold over the whole demo, off by default (`DEMO_LEGAL_HOLD=1` turns it on). A real
 * application reads its own holds here, for one conversation or one person.
 */
final readonly class DemoPurgeHold implements ChatPurgeHoldInterface
{
    public function __construct(
        #[Autowire('%env(bool:DEMO_LEGAL_HOLD)%')]
        private bool $enabled,
    ) {
    }

    public function heldConversations(array $conversations): array
    {
        return $this->enabled ? array_column($conversations, 'conversation') : [];
    }

    public function heldAuthors(array $authorKeys): array
    {
        return $this->enabled ? $authorKeys : [];
    }

    public function keepsDeletedBody(string $conversationUuid, string $authorKey): bool
    {
        return $this->enabled;
    }
}
