<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientContextPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientPrincipalResolver;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestContextDirectory;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * 2.28 (audit ZOA-L2): `client_api.contacts` in every combination with a context policy and the ChatContextDirectoryInterface
 * alias. Unset, a host without a context policy offers nothing after an upgrade, and a host with one follows the alias.
 */
final class ChatClientApiContactsSwitchTest extends DatabaseTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        [$switch, $policy] = $this->providedData();
        $api               = ['principal_resolver' => TestClientPrincipalResolver::class, 'context_header' => 'X-Beacon-Context', 'writes' => true];
        if ($switch !== 'unset') {
            $api['contacts'] = $switch;
        }

        return ['profiles' => ['default' => ['realtime_events' => 'ids', 'client_api' => $api + ($policy === true ? ['context_policy' => TestClientContextPolicy::class] : [])]]];
    }

    protected function contextDirectory(): bool
    {
        return $this->providedData()[2] === true;
    }

    #[DataProvider('combinations')]
    public function testTheSwitchThePolicyAndThePort(bool|string|null $switch, bool $policy, bool $port, bool $offered): void
    {
        $this->listenToDenials();
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        if ($port) {
            $this->get(TestContextDirectory::class)->members = ['personal' => [$ana->getChatPublicId(), $luis->getChatPublicId()]];
        }
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $this->tokens()->grant('ana-read', $ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-read');
        $context = $policy ? 'personal' : null;

        $features = $this->ok('GET', '/api/chat/v1/me', 'ana', $context)['features'];
        self::assertSame([$offered, $offered], [$features['contacts'], $features['openDirect']]);
        $features = $this->ok('GET', '/api/chat/v1/me', 'ana-read', $context)['features'];
        self::assertSame([$offered, false], [$features['contacts'], $features['openDirect']]);

        $contacts = $this->call('GET', '/api/chat/v1/contacts', 'ana', $context);
        $body     = json_encode(['userUuid' => $luis->getChatPublicId()], JSON_THROW_ON_ERROR);
        $direct   = $this->call('POST', '/api/chat/v1/direct', 'ana', $context, $body, ['Idempotency-Key' => 'k-1']);
        if ($offered) {
            self::assertCount(1, self::decode($contacts)['contacts']);
            self::assertSame(201, $direct->getStatusCode(), (string) $direct->getContent());

            return;
        }
        self::assertError($contacts, 404, 'not_found');
        self::assertError($direct, 404, 'not_found');
        self::assertCount(2, $this->denied);
        self::assertSame(0, $this->em->getRepository(ChatConversation::class)->count([]));
    }

    /**
     * @return iterable<string, array{bool|string|null, bool, bool, bool}>
     */
    public static function combinations(): iterable
    {
        foreach (['unset' => 'unset', 'null' => null, 'on' => true, 'off' => false] as $name => $switch) {
            foreach ([false, true] as $policy) {
                foreach ([false, true] as $port) {
                    $offered = $policy ? $port && $switch !== false : $switch === true;
                    yield sprintf('%s, %s policy, %s port', $name, $policy ? 'with' : 'no', $port ? 'with' : 'no') => [$switch, $policy, $port, $offered];
                }
            }
        }
    }
}
