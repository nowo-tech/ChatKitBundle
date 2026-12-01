<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

/**
 * 2.15.2 (Beacon Desktop request): `me.features.threadAttachments` is false while thread replies are off, even with
 * attachments on (and writes on).
 */
final class ChatClientApiThreadAttachmentsFlagTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function attachments(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api'   => ['writes' => true],
            'attachments'  => ['enabled' => true, 'scanner' => TestScanner::class],
            'message_menu' => ['threads' => ['enabled' => false]],
        ]);
    }

    public function testNoThreadsMeansNoThreadAttachments(): void
    {
        $this->tokens()->grant('ana', $this->user('Ana'), [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $features = self::decode($this->call('GET', '/api/chat/v1/me', 'ana', 'personal'))['features'];
        self::assertTrue($features['attachments']);
        self::assertFalse($features['threadReply']);
        self::assertFalse($features['threadAttachments']);
    }
}
