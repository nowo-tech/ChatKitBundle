<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Database;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Database\Support\LoadDatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientContextPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientPrincipalResolver;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

use function assert;
use function is_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.13 (audit ZEY-I3, REQ-RUNTIME-003): the client API's mute against a second session that holds the conversation's row
 * lock, on a real database (MySQL 8.4, MariaDB 11.4, PostgreSQL 16; DBAL 3 and 4 in CI). After the one-second lock wait
 * the request answers `409 CONFLICT_001` with `Retry-After` in the client API envelope and writes nothing; once the lock is
 * released the same request mutes, and the next request finds a healthy connection.
 */
final class ClientApiMuteLockTest extends LoadDatabaseTestCase
{
    protected function createKernel(): TestKernel
    {
        return new TestKernel(['profiles' => ['default' => [
            'client_api'      => ['principal_resolver' => TestClientPrincipalResolver::class, 'context_policy' => TestClientContextPolicy::class, 'context_header' => 'X-Beacon-Context', 'writes' => true],
            'realtime_events' => 'ids',
        ]]]);
    }

    public function testAHeldConversationLockAnswers409AndWritesNothing(): void
    {
        $ana          = $this->user('Ana');
        $luis         = $this->user('Luis');
        $conversation = $this->get(ChatService::class)->openDirect($ana, $luis);
        $this->get(TestClientPrincipalResolver::class)->grant('ana-rw', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana-rw');
        $url = '/api/chat/v1/conversations/' . $conversation->getUuid() . '/mute';

        $other = $this->otherSession();
        self::assertSame('OK', $other->execute('START TRANSACTION'));
        self::assertSame('OK', $other->execute('SELECT id FROM nowo_chat_conversation WHERE id = ' . $conversation->getId() . ' FOR UPDATE'));
        $this->shortLockWait();

        $failed = $this->mute($url);
        self::assertSame(409, $failed->getStatusCode(), (string) $failed->getContent());
        self::assertSame('CONFLICT_001', $failed->headers->get('X-Conflict-Code'));
        self::assertNotNull($failed->headers->get('Retry-After'));
        $body = json_decode((string) $failed->getContent(), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($body));
        self::assertFalse($body['ok']);
        self::assertSame('CONFLICT_001', $body['code']);
        self::assertSame($failed->headers->get('X-Request-Id'), $body['request_id']);
        $this->assertHealthy();
        self::assertNull($this->mutedUntil($conversation->getId()), 'nothing written');

        self::assertSame('OK', $other->execute('COMMIT'));
        $muted = $this->mute($url);
        self::assertSame(200, $muted->getStatusCode(), (string) $muted->getContent());
        self::assertNotNull($this->mutedUntil($conversation->getId()));
        $this->assertHealthy();
    }

    private function mute(string $url): Response
    {
        $kernel = $this->kernel->getContainer()->get('http_kernel');
        assert($kernel instanceof HttpKernelInterface && $kernel instanceof TerminableInterface);
        $request = Request::create($url, 'POST', [], [], [], [
            'REMOTE_ADDR'           => '203.0.113.9',
            'HTTP_AUTHORIZATION'    => 'Bearer ana-rw',
            'HTTP_X_BEACON_CONTEXT' => 'personal',
            'CONTENT_TYPE'          => 'application/json',
        ], '{"minutes":60}');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    private function mutedUntil(?int $conversationId): ?DateTimeImmutable
    {
        $value = $this->connection()->fetchOne('SELECT muted_until FROM nowo_chat_participant WHERE conversation_id = ? AND muted_until IS NOT NULL', [$conversationId]);

        return $value === false || $value === null ? null : new DateTimeImmutable((string) $value);
    }
}
