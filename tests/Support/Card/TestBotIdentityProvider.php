<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Card;

use Nowo\ChatKitBundle\Contract\ChatBotIdentityProviderInterface;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;

/**
 * 2.16 (Beacon spec 275): renames the `alerts` bot in channels when the store names a tenant.
 */
final class TestBotIdentityProvider implements ChatBotIdentityProviderInterface
{
    public function __construct(private readonly TestAlertStore $store)
    {
    }

    public function identity(string $botKey, string $conversationUuid, ?string $channelKey): ?ChatBotIdentity
    {
        return $this->store->tenantName === null || $channelKey === null ? null : new ChatBotIdentity($botKey, $this->store->tenantName, '/tenant/bot.png');
    }
}
