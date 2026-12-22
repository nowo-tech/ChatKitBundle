<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\ClientApi\ChatClientLinksController;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Event\ChatClientApiWriteEvent;
use Nowo\ChatKitBundle\Event\ChatLinkAddedEvent;
use Nowo\ChatKitBundle\Event\ChatLinkRemovedEvent;
use Nowo\ChatKitBundle\Event\ChatLinkUpdatedEvent;
use Nowo\ChatKitBundle\Link\ChatLinks;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestLinkPreviewProvider;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_keys;
use function array_map;
use function assert;
use function count;
use function implode;
use function json_encode;
use function rawurlencode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.35 (spec 020): links and composer through the client API — the pinned links with the dock's rules (who manages
 * them, validation, the limit, events and the `links` signal), keys and replays, the request's context, the host's link
 * previews (the dock's URL rule, no remote fetch) and the host's composer actions and menu entries.
 */
final class ChatClientApiLinksTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    private const string TEAMS = 'https://teams.microsoft.com/l/meetup-join/19%3ameeting_abc%40thread.v2/0';

    private TestUser $ana;

    private TestUser $luis;

    private ChatConversation $dm;

    /** @var list<ChatClientApiWriteEvent> */
    private array $writes = [];

    /** @var list<object> */
    private array $linkEvents = [];

    protected function cardProviders(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig([
            'client_api' => ['writes' => true, 'host_entries' => true, 'link_previews' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->dm   = $this->get(ChatService::class)->openDirect($this->ana, $this->luis);
        $this->tokens()->grant('ana', $this->ana, self::RW, null, 'tok-ana');
        $this->tokens()->grant('ana-read', $this->ana, [ChatClientPrincipal::SCOPE_READ], null, 'tok-ana-read');
        $this->tokens()->grant('luis', $this->luis, self::RW, null, 'tok-luis');
        $this->contexts()->acmeMembers = [$this->ana->getChatPublicId() => true];
        $dispatcher                    = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatClientApiWriteEvent::class, function (ChatClientApiWriteEvent $event): void {
            $this->writes[] = $event;
        });
        foreach ([ChatLinkAddedEvent::class, ChatLinkUpdatedEvent::class, ChatLinkRemovedEvent::class] as $class) {
            $dispatcher->addListener($class, function (object $event): void {
                $this->linkEvents[] = $event;
            });
        }
    }

    public function testMeAdvertisesLinksAndComposer(): void
    {
        $me = $this->ok('GET', self::API . '/me', 'ana');
        foreach (['pinnedLinks', 'pinnedLinkWrite', 'linkPreviews', 'hostEntries'] as $flag) {
            self::assertTrue($me['features'][$flag], $flag);
        }
        self::assertSame([20, 2048, 120, 10, 500], [$me['limits']['pinnedLinksMax'], $me['limits']['linkUrlMaxLength'], $me['limits']['linkTitleMaxLength'], $me['limits']['linkPreviewsMax'], $me['limits']['linkPreviewUrlMaxLength']]);
        $read = $this->ok('GET', self::API . '/me', 'ana-read')['features'];
        self::assertTrue($read['pinnedLinks']);
        self::assertFalse($read['pinnedLinkWrite'], 'a token without chat:write cannot change them');
        self::assertTrue($read['hostEntries']);
    }

    public function testPinnedLinksFollowTheDocksRules(): void
    {
        $base = self::API . '/conversations/' . $this->dm->getUuid() . '/pinned-links';
        self::assertSame(['links' => [], 'canManage' => true, 'max' => 20], $this->ok('GET', $base, 'ana'));
        self::assertSame(['links' => [], 'canManage' => false, 'max' => 20], $this->ok('GET', $base, 'ana-read'));

        $realtime            = $this->get(RecordingRealtime::class);
        $realtime->published = [];
        $added               = $this->write('POST', $base, 'ana', 'l1', ['url' => self::TEAMS, 'title' => ' Daily stand-up ']);
        self::assertSame(Response::HTTP_CREATED, $added->getStatusCode(), (string) $added->getContent());
        $body = self::decode($added);
        $link = $body['link'];
        self::assertSame([self::TEAMS, 'Daily stand-up', 'teams.microsoft.com', 'teams', 'Ana', null], [$link['url'], $link['title'], $link['host'], $link['provider']['key'], $link['createdBy']['name'], $link['updatedAt']]);
        self::assertSame([$link['uuid']], array_column($body['links'], 'uuid'));
        self::assertSame([true, 20, false], [$body['canManage'], $body['max'], $body['replayed']]);
        self::assertSame(['links'], $realtime->types(), 'open docks and clients reload the links bar');
        self::assertInstanceOf(ChatLinkAddedEvent::class, $this->linkEvent(0));
        self::assertSame([[ChatClientApiWriteEvent::PINNED_LINK_ADD, $this->dm->getUuid(), null, false]], $this->writeEvents());

        // The same key and body: a replay (200), nothing written, the link of the first request.
        $replay = $this->write('POST', $base, 'ana', 'l1', ['url' => self::TEAMS, 'title' => ' Daily stand-up ']);
        self::assertSame(200, $replay->getStatusCode());
        self::assertSame([$link['uuid'], true], [self::decode($replay)['link']['uuid'], self::decode($replay)['replayed']]);
        self::assertCount(1, $this->get(ChatLinks::class)->pinned($this->dm));
        self::assertCount(1, $this->linkEvents, 'a replay dispatches no dock event');
        self::assertError($this->write('POST', $base, 'ana', 'l1', ['url' => 'https://example.com/other']), 422, 'idempotency_mismatch');

        // Luis (the other person of the direct conversation) manages them too; a title is optional.
        $changed = self::decode($this->write('PATCH', $base . '/' . $link['uuid'], 'luis', 'e1', ['url' => 'https://example.com/board', 'title' => null]));
        self::assertSame([null, 'example.com', null, false], [$changed['link']['title'], $changed['link']['label'], $changed['link']['provider'], $changed['replayed']]);
        self::assertNotNull($changed['link']['updatedAt']);
        $updated = $this->linkEvent(1);
        self::assertInstanceOf(ChatLinkUpdatedEvent::class, $updated);
        self::assertSame([self::TEAMS, 'Daily stand-up'], [$updated->previousUrl, $updated->previousTitle]);
        // The same values under a new key: nothing changes, no dock event; the key is still recorded.
        self::assertFalse(self::decode($this->write('PATCH', $base . '/' . $link['uuid'], 'luis', 'e2', ['url' => 'https://example.com/board']))['replayed']);
        self::assertCount(2, $this->linkEvents, 'no change, no event');
        self::assertTrue(self::decode($this->write('PATCH', $base . '/' . $link['uuid'], 'luis', 'e2', ['url' => 'https://example.com/board']))['replayed']);

        // Removal, its replay, and a removal of a link that is gone.
        $removed = self::decode($this->write('DELETE', $base . '/' . $link['uuid'], 'ana', 'd1', null));
        self::assertSame(['links' => [], 'canManage' => true, 'max' => 20, 'replayed' => false], $removed);
        self::assertInstanceOf(ChatLinkRemovedEvent::class, $this->linkEvent(2));
        self::assertSame(['links' => [], 'canManage' => true, 'max' => 20, 'replayed' => true], self::decode($this->write('DELETE', $base . '/' . $link['uuid'], 'ana', 'd1', null)));
        $denied = count($this->denied);
        self::assertError($this->write('DELETE', $base . '/' . $link['uuid'], 'ana', 'd2', null), 404, 'not_found');
        self::assertError($this->write('PATCH', $base . '/' . $link['uuid'], 'ana', 'e3', ['url' => self::TEAMS]), 404, 'not_found');
        self::assertCount($denied + 2, $this->denied, 'audited 404s');
        self::assertCount(3, $this->linkEvents);
        // A replay of the add whose link was removed since answers link null.
        self::assertNull(self::decode($this->write('POST', $base, 'ana', 'l1', ['url' => self::TEAMS, 'title' => ' Daily stand-up ']))['link']);
        self::assertSame([ChatClientApiWriteEvent::PINNED_LINK_ADD, ChatClientApiWriteEvent::PINNED_LINK_ADD, ChatClientApiWriteEvent::PINNED_LINK_EDIT, ChatClientApiWriteEvent::PINNED_LINK_EDIT, ChatClientApiWriteEvent::PINNED_LINK_EDIT, ChatClientApiWriteEvent::PINNED_LINK_REMOVE, ChatClientApiWriteEvent::PINNED_LINK_REMOVE, ChatClientApiWriteEvent::PINNED_LINK_ADD], array_column($this->writeEvents(), 0));
    }

    public function testPinnedLinkWritesAreValidated(): void
    {
        $base = self::API . '/conversations/' . $this->dm->getUuid() . '/pinned-links';
        foreach (['javascript:alert(1)', 'data:text/html,x', 'http://example.com/', 'https://u:p@example.com/', ''] as $index => $bad) {
            self::assertError($this->write('POST', $base, 'ana', 'u' . $index, ['url' => $bad]), 422, 'invalid_link_url');
        }
        self::assertError($this->write('POST', $base, 'ana', 'v1', ['title' => 'x']), 422, 'invalid_link_url');
        self::assertError($this->write('POST', $base, 'ana', 'v2', ['url' => ['x']]), 422, 'invalid_link_url');
        self::assertError($this->write('POST', $base, 'ana', 'v3', ['url' => self::TEAMS, 'title' => str_repeat('x', 121)]), 422, 'invalid_link_title');
        self::assertError($this->write('POST', $base, 'ana', 'v4', ['url' => self::TEAMS, 'title' => 7]), 422, 'invalid_link_title');
        self::assertError($this->write('POST', $base, 'ana', 'v5', ['url' => self::TEAMS, 'pinned' => true]), 422, 'unsupported_field');
        self::assertError($this->call('POST', $base, 'ana', 'personal', '[1]', ['Idempotency-Key' => 'v6']), 400, 'invalid_json');
        self::assertError($this->call('POST', $base, 'ana', 'personal', '{"url":', ['Idempotency-Key' => 'v7']), 400, 'invalid_json');
        self::assertError($this->call('POST', $base, 'ana', 'personal', '{"url":"' . self::TEAMS . '"}'), 400, 'idempotency_key_required');
        self::assertError($this->call('POST', $base, 'ana', 'personal', '{"url":"' . self::TEAMS . '"}', ['Idempotency-Key' => 'bad key']), 400, 'idempotency_key_invalid');
        self::assertError($this->call('POST', $base, 'ana-read', 'personal', '{"url":"' . self::TEAMS . '"}', ['Idempotency-Key' => 'v8']), 403, 'insufficient_scope');
        self::assertError($this->write('PATCH', $base . '/00000000-0000-7000-8000-000000000000', 'ana', 'v9', ['url' => self::TEAMS]), 404, 'not_found');
        self::assertSame([], $this->get(ChatLinks::class)->pinned($this->dm), 'nothing was pinned');
        self::assertSame([], $this->writes);

        // The limit (links.max_pinned, 20 by default), as the dock.
        $links = $this->get(ChatLinks::class);
        for ($i = 0; $i < 20; ++$i) {
            $links->add($this->ana, $this->dm, 'https://example.com/' . $i, null);
        }
        self::assertError($this->write('POST', $base, 'ana', 'cap', ['url' => self::TEAMS]), 422, 'too_many_links');
        self::assertCount(20, $links->pinned($this->dm));
    }

    public function testPinnedLinksFollowTheContextAndTheChannelsWriteRule(): void
    {
        $chat   = $this->get(ChatService::class);
        $acme   = $chat->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $bea    = $this->user('Bea');
        $reader = $this->user('Reader Rui');
        $this->tokens()->grant('bea', $bea, self::RW, null, 'tok-bea');
        $this->tokens()->grant('reader', $reader, self::RW, null, 'tok-reader');
        $this->contexts()->acmeMembers[$reader->getChatPublicId()] = true;
        $acmeBase                                                  = self::API . '/conversations/' . $acme->getUuid() . '/pinned-links';
        $dmBase                                                    = self::API . '/conversations/' . $this->dm->getUuid() . '/pinned-links';

        // The Acme channel is outside the personal context; Bea is not in the direct conversation: one audited 404.
        $denied = count($this->denied);
        self::assertError($this->call('GET', $acmeBase, 'ana'), 404, 'not_found');
        self::assertError($this->write('POST', $acmeBase, 'ana', 'p1', ['url' => self::TEAMS]), 404, 'not_found');
        self::assertError($this->call('GET', $dmBase, 'bea'), 404, 'not_found');
        self::assertError($this->write('POST', $dmBase, 'bea', 'p2', ['url' => self::TEAMS]), 404, 'not_found');
        self::assertCount($denied + 4, $this->denied);

        // In the Acme context Ana pins a link; the key of the personal context does not replay there.
        $added = $this->call('POST', $acmeBase, 'ana', 'org:acme', json_encode(['url' => self::TEAMS], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'p1']);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getContent());
        $link = self::decode($added)['link'];

        // A member who may read but not write the channel sees the links, cannot change them (the dock's 403).
        $seen = $this->ok('GET', $acmeBase, 'reader', 'org:acme');
        self::assertSame([[$link['uuid']], false], [array_column($seen['links'], 'uuid'), $seen['canManage']]);
        self::assertError($this->call('POST', $acmeBase, 'reader', 'org:acme', json_encode(['url' => self::TEAMS], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'r1']), 403, 'links_forbidden');
        self::assertError($this->call('DELETE', $acmeBase . '/' . $link['uuid'], 'reader', 'org:acme', null, ['Idempotency-Key' => 'r2']), 403, 'links_forbidden');

        // A link of another conversation is not one of this conversation's.
        self::assertError($this->write('PATCH', $dmBase . '/' . $link['uuid'], 'ana', 'x1', ['url' => self::TEAMS]), 404, 'not_found');
        self::assertError($this->write('DELETE', $dmBase . '/' . $link['uuid'], 'ana', 'x2', null), 404, 'not_found');
        self::assertCount(1, $this->get(ChatLinks::class)->pinned($acme));
    }

    public function testLinkPreviewsAskOnlyTheHostsProvider(): void
    {
        $provider        = $this->get(TestLinkPreviewProvider::class);
        $provider->calls = [];
        $urls            = ['/projects/acme/7', 'https://example.test/projects/acme/8', 'https://other.test/x', '//evil.test/projects/acme/9', '/\\evil.test/projects/acme/9', 'javascript:alert(1)', '/projects/acme/' . str_repeat('x', 500), '/projects/acme/7'];
        $previews        = $this->ok('GET', self::API . '/link-previews?' . self::query('url', $urls), 'ana-read')['previews'];
        self::assertSame(['/projects/acme/7', 'https://example.test/projects/acme/8'], array_keys($previews), 'the dock\'s URL rule; nothing the provider was not asked');
        self::assertSame(['title' => 'Acme · 7', 'subtitle' => 'Issue', 'badge' => 'open'], $previews['/projects/acme/7']);
        self::assertSame([3], $provider->calls, 'one call with the three valid distinct URLs');

        // `url[]` works too; no URL answers an empty object without asking the provider.
        self::assertSame(['/projects/acme/1'], array_keys($this->ok('GET', self::API . '/link-previews?' . self::query('url[]', ['/projects/acme/1']), 'ana')['previews']));
        $empty = $this->call('GET', self::API . '/link-previews', 'ana');
        self::assertSame('{"previews":{}}', (string) $empty->getContent());
        self::assertSame([3, 1], $provider->calls);

        // More than 10 distinct values: refused (the dock cuts silently).
        $many = array_map(static fn (int $i): string => '/projects/acme/' . $i, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]);
        self::assertError($this->call('GET', self::API . '/link-previews?' . self::query('url', $many), 'ana'), 400, 'too_many_urls');

        // 2.35: invalid UTF-8 never reaches the provider (nor a JSON key).
        self::assertSame('{"previews":{}}', (string) $this->call('GET', self::API . '/link-previews?url=' . '/projects/acme/%FF', 'ana')->getContent());

        // A provider that throws (one that needs the web session) answers no previews, not a 500.
        $provider->fail = true;
        self::assertSame('{"previews":{}}', (string) $this->call('GET', self::API . '/link-previews?url=' . rawurlencode('/projects/acme/7'), 'ana')->getContent());
        $provider->fail = false;

        // The provider decides per viewer: a stranger sees nothing.
        $stranger = $this->user('Stranger Sam');
        $this->tokens()->grant('stranger', $stranger, self::RW, null, 'tok-stranger');
        self::assertSame('{"previews":{}}', (string) $this->call('GET', self::API . '/link-previews?url=' . rawurlencode('/projects/acme/7'), 'stranger')->getContent());
    }

    public function testHostEntriesListWhatTheDockOffers(): void
    {
        $uuid    = $this->dm->getUuid();
        $entries = $this->ok('GET', self::API . '/conversations/' . $uuid . '/host-entries', 'ana');
        self::assertSame([
            ['key' => 'secret', 'label' => 'One-time secret', 'icon' => 'lock', 'slash' => 'secret', 'path' => '/host/secret?conversation=' . $uuid],
            ['key' => 'vault', 'label' => 'Share a vault item', 'icon' => 'key', 'slash' => null, 'path' => '/host/vault?x=1&conversation=' . $uuid],
        ], $entries['composerActions']);
        self::assertSame(['card_info', 'report'], array_column($entries['menuSlots'], 'key'), 'selection entries are left out');
        self::assertSame(['card', ['vault_item'], false, '/host/card?conversation=' . $uuid], [$entries['menuSlots'][0]['target'], $entries['menuSlots'][0]['cardTypes'], $entries['menuSlots'][0]['ownOnly'], $entries['menuSlots'][0]['path']]);
        self::assertTrue($entries['menuSlots'][1]['ownOnly']);

        // Without chat:write: no composer action, the menu entries stay.
        $read = $this->ok('GET', self::API . '/conversations/' . $uuid . '/host-entries', 'ana-read');
        self::assertSame([[], ['card_info', 'report']], [$read['composerActions'], array_column($read['menuSlots'], 'key')]);

        // A channel outside the context: the audited 404; a read-only member gets no composer action.
        $acme   = $this->get(ChatService::class)->openChannel($this->ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $denied = count($this->denied);
        self::assertError($this->call('GET', self::API . '/conversations/' . $acme->getUuid() . '/host-entries', 'ana'), 404, 'not_found');
        self::assertCount($denied + 1, $this->denied);
        $reader = $this->user('Reader Rui');
        $this->tokens()->grant('reader', $reader, self::RW, null, 'tok-reader');
        $this->contexts()->acmeMembers[$reader->getChatPublicId()] = true;
        $readOnly                                                  = $this->ok('GET', self::API . '/conversations/' . $acme->getUuid() . '/host-entries', 'reader', 'org:acme');
        self::assertSame([], $readOnly['composerActions']);
        self::assertCount(2, $readOnly['menuSlots']);
    }

    public function testThePathKeepsTheHostsQueryAndRefusesOtherOrigins(): void
    {
        self::assertSame('/host/a?x=1&conversation=c', ChatClientLinksController::dialogPath('/host/a?x=1&conversation=old#frag', ['conversation' => 'c']));
        self::assertSame('/host/a?conversation=a%20b', ChatClientLinksController::dialogPath('/host/a', ['conversation' => 'a b']));
        // The host's names are kept as written (no PHP renaming of `a.b`, no `flag=`), as the dock's URLSearchParams.
        self::assertSame('/host/a?a.b=1&flag&x%20y=2&conversation=c', ChatClientLinksController::dialogPath('/host/a?a.b=1&conversation=x&flag&x%20y=2', ['conversation' => 'c']));
        foreach (['https://evil.test/x', '//evil.test/x', 'x/y', ''] as $bad) {
            self::assertNull(ChatClientLinksController::dialogPath($bad, ['conversation' => 'c']), $bad);
        }
    }

    /** The dock event at that position (none: null). */
    private function linkEvent(int $index): ?object
    {
        return $this->linkEvents[$index] ?? null;
    }

    /**
     * @return list<array{string, string, string|null, bool}>
     */
    private function writeEvents(): array
    {
        return array_map(static fn (ChatClientApiWriteEvent $event): array => [$event->action, $event->conversationUuid, $event->messageUuid, $event->replayed], $this->writes);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function write(string $method, string $uri, string $token, string $key, ?array $body): Response
    {
        return $this->call($method, $uri, $token, 'personal', $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    /**
     * @param list<string> $values
     */
    private static function query(string $name, array $values): string
    {
        return implode('&', array_map(static fn (string $value): string => rawurlencode($name) . '=' . rawurlencode($value), $values));
    }
}
