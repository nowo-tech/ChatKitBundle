<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Sidebar\ChatSidebar;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_map;
use function array_slice;
use function assert;
use function json_encode;
use function ksort;

use const JSON_THROW_ON_ERROR;

/**
 * 2.34: the sidebar state through the client API (`web_ui.sidebar.state_storage: person`): the dock's keys and modes,
 * merged into the stored state, the same row the dock reads; another person's state never changes.
 */
final class ChatClientApiPersonSidebarTest extends DatabaseTestCase
{
    use ClientApiCalls;

    /** @var list<ChatClientApiWriteEvent> */
    private array $events = [];

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true],
            'web_ui'     => ['sidebar' => ['state_storage' => 'person']],
        ]);
    }

    protected function sidebarProviders(): bool
    {
        return true;
    }

    public function testTheSidebarStateIsTheDocks(): void
    {
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $this->tokens()->grant('ana', $ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE], null, 'tok-ana');
        $this->tokens()->grant('luis', $luis, [ChatClientPrincipal::SCOPE_READ], null, 'tok-luis');
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatClientApiWriteEvent::class, function (ChatClientApiWriteEvent $event): void {
            $this->events[] = $event;
        });
        self::assertTrue($this->ok('GET', '/api/chat/v1/me', 'ana')['features']['sidebarState']);
        self::assertSame(['collapsed' => [], 'mode' => 'recent'], $this->ok('GET', '/api/chat/v1/person', 'ana')['sidebar']);
        // 2.38 (spec 023): the keys the sidebar write accepts for this person now (the bundle's and the host's foldable ones).
        $keys = $this->ok('GET', '/api/chat/v1/person', 'ana')['options']['sidebarKeys'];
        self::assertSame($this->get(ChatSidebar::class)->foldableKeys($ana), $keys);
        self::assertSame(['recent', 'conversations'], array_slice($keys, 0, 2));

        $first = self::decode($this->patch('k1', ['collapsed' => ['recent' => true], 'mode' => 'unread']));
        self::assertSame(['sidebar' => ['collapsed' => ['recent' => true], 'mode' => 'unread'], 'replayed' => false], $first);
        // Merged: a second device's fold keeps the first one.
        $second = self::decode($this->patch('k2', ['collapsed' => ['conversations' => false]]));
        // The keys and values are the contract, not their order (the stored JSON may come back in another order).
        self::assertSame(['conversations' => false, 'recent' => true], self::sorted($second['sidebar']['collapsed']));
        self::assertSame('unread', $second['sidebar']['mode']);
        self::assertTrue(self::decode($this->patch('k1', ['collapsed' => ['recent' => true], 'mode' => 'unread']))['replayed']);
        self::assertSame(['conversations' => false, 'recent' => true], self::sorted($this->get(ChatUserSettingsRepository::class)->forUser($ana)->getSidebarState()['collapsed']), 'the replay undid nothing');

        foreach ([['collapsed' => ['nope' => true]], ['collapsed' => ['recent' => 'yes']], ['mode' => 'alphabetical'], ['collapsed' => [true]]] as $i => $invalid) {
            self::assertError($this->patch('bad-' . $i, $invalid), 422, 'invalid_sidebar_state');
        }
        self::assertError($this->patch('f', ['order' => ['a']]), 422, 'unsupported_field');
        self::assertSame(['collapsed' => [], 'mode' => 'recent'], $this->ok('GET', '/api/chat/v1/person', 'luis')['sidebar']);
        self::assertSame([ChatClientApiWriteEvent::SIDEBAR, ChatClientApiWriteEvent::SIDEBAR, ChatClientApiWriteEvent::SIDEBAR], array_map(static fn (ChatClientApiWriteEvent $event): string => $event->action, $this->events));
    }

    /**
     * @return array<array-key, mixed> The folds by key
     */
    private static function sorted(mixed $folds): array
    {
        self::assertIsArray($folds);
        ksort($folds);

        return $folds;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patch(string $key, array $body): Response
    {
        return $this->call('PATCH', '/api/chat/v1/person/sidebar', 'ana', 'personal', json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }
}
