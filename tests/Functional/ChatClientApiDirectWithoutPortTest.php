<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function array_map;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.28: a host with contexts and no ChatContextDirectoryInterface (every host that upgrades): the two routes answer 404
 * and their features are false in every context (fail closed), never the host's whole directory.
 */
final class ChatClientApiDirectWithoutPortTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['client_api' => ['writes' => true]]);
    }

    public function testBothRoutesAreClosedInAContext(): void
    {
        $this->listenToDenials();
        $ana                           = $this->user('Ana');
        $luis                          = $this->user('Luis');
        $this->contexts()->acmeMembers = [$ana->getChatPublicId() => true];
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $this->tokens()->grant('bound', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], 'org:acme');
        $body = json_encode(['userUuid' => $luis->getChatPublicId()], JSON_THROW_ON_ERROR);

        foreach ([['ana', 'personal'], ['ana', 'org:acme'], ['bound', null]] as [$token, $context]) {
            $features = $this->ok('GET', '/api/chat/v1/me', $token, $context)['features'];
            self::assertSame([true, false, false], [$features['send'], $features['contacts'], $features['openDirect']]);
            self::assertError($this->call('GET', '/api/chat/v1/contacts', $token, $context), 404, 'not_found');
            self::assertError($this->call('POST', '/api/chat/v1/direct', $token, $context, $body, ['Idempotency-Key' => 'k-1']), 404, 'not_found');
        }
        self::assertSame(array_fill(0, 6, 'not_found'), array_map(static fn ($event): string => $event->reason, $this->denied));
        self::assertSame(0, $this->em->getRepository(ChatConversation::class)->count([]));
    }
}
