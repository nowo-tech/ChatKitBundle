<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientPrincipalResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.28: a host that keeps `client_api.writes` off: people are listed, and opening a conversation is a 404 that writes
 * nothing, whatever the token's scopes.
 */
final class ChatClientApiDirectReadOnlyTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['realtime_events' => 'ids', 'client_api' => ['principal_resolver' => TestClientPrincipalResolver::class, 'contacts' => true]]]];
    }

    public function testWithoutTheWritesOnlyTheListIsOffered(): void
    {
        $luis = $this->user('Luis');
        $this->tokens()->grant('ana', $this->user('Ana'), [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $features = $this->ok('GET', '/api/chat/v1/me', 'ana', null)['features'];
        self::assertSame([true, false], [$features['contacts'], $features['openDirect']]);
        self::assertCount(1, $this->ok('GET', '/api/chat/v1/contacts', 'ana', null)['contacts']);

        $body = json_encode(['userUuid' => $luis->getChatPublicId()], JSON_THROW_ON_ERROR);
        self::assertError($this->call('POST', '/api/chat/v1/direct', 'ana', null, $body, ['Idempotency-Key' => 'k-1']), 404, 'not_found');
        self::assertSame(0, $this->em->getRepository(ChatConversation::class)->count([]));
    }
}
