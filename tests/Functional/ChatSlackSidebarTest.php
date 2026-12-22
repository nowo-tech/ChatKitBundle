<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Controller\ChatSidebarController;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatSidebarAction;
use Nowo\ChatKitBundle\Model\ChatSidebarItem;
use Nowo\ChatKitBundle\Model\ChatSidebarSection;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageMentionRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Sidebar\ChatSidebar;
use Nowo\ChatKitBundle\Sidebar\ChatSidebarBuiltIns;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestSidebarProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestWebContextResolver;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function array_column;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_replace_recursive;
use function array_values;
use function assert;
use function count;
use function json_decode;
use function json_encode;
use function range;
use function sprintf;
use function str_contains;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.26 (CK-SLACK-SIDEBAR): built-in sidebar actions (deny by default), the person's folded sections stored with their
 * preferences (`state_storage: person`, PATCH …/api/sidebar/state), section counts, the dock configuration of the new
 * options, the client API's `me.preferences.sidebar`, the personal data export / erase, and the query budget.
 */
final class ChatSlackSidebarTest extends ChannelTestCase
{
    use ClientApiCalls;

    private KernelBrowser $client;

    /** The viewer of the last measureSidebar(). */
    private ?TestUser $ana = null;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::channelsConfig(), self::clientApiConfig(['client_api' => ['web_context_resolver' => TestWebContextResolver::class]]), ['profiles' => ['default' => ['web_ui' => [
            'list'    => ['header_channel_actions' => false, 'filter_control' => 'select'],
            'sidebar' => ['state_storage' => 'person', 'section_counts' => true, 'conversations_actions' => ['new_message', 'new_group', 'create_channel']],
            'page'    => ['empty_state' => ['enabled' => true, 'image' => '/img/empty.svg', 'actions' => ['explore_channels', 'create_channel', 'new_message']]],
            'explore' => ['filter_bar' => true],
        ]]]]);
    }

    protected function sidebarProviders(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testTheBuiltInActionModel(): void
    {
        $action = ChatSidebarAction::builtIn('explore_channels');
        self::assertSame(['explore_channels', '', 'explore_channels', null, null], [$action->key, $action->label, $action->builtIn, $action->url, $action->dialogUrl]);
        $named = ChatSidebarAction::builtIn('create_channel', 'New room', 'tabler:plus', 'rooms-new');
        self::assertSame(['rooms-new', 'New room', 'tabler:plus'], [$named->key, $named->label, $named->icon]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be one of explore_channels, create_channel, new_message, new_group');
        ChatSidebarAction::builtIn('delete_everything');
    }

    public function testBuiltInActionsAreOfferedOnlyWhereTheBundleWouldAllowThem(): void
    {
        $ana                        = $this->user('Ana');
        $viewer                     = $this->user('Viewer Vic');
        $this->provider()->sections = [new ChatSidebarSection('channels', 'Channels', 0, true, false, [], [
            ChatSidebarAction::builtIn('explore_channels'),
            ChatSidebarAction::builtIn('create_channel', ' Create a room ', 'tabler:x'),
            ChatSidebarAction::builtIn('new_group'),
            ChatSidebarAction::builtIn('new_message', null, 'bad icon!'),
            new ChatSidebarAction('browse', 'Browse', null, '/rooms'),
        ])];

        $this->client->loginUser($ana);
        $actions = $this->answer()['sections'][0]['actions'];
        // new_group is never offered while the bundle has no group conversations (no button, no dialog).
        self::assertSame(['explore_channels', 'create_channel', 'new_message', 'browse'], array_column($actions, 'key'));
        self::assertSame(['key' => 'explore_channels', 'label' => 'Explore channels', 'url' => null, 'dialogUrl' => null, 'dialogSize' => 'wide', 'icon' => 'search', 'builtIn' => 'explore_channels'], $actions[0]);
        self::assertSame(['Create a room', 'md', 'plus', 'create_channel'], [$actions[1]['label'], $actions[1]['dialogSize'], $actions[1]['icon'], $actions[1]['builtIn']]);
        self::assertStringStartsWith('<svg', $actions[1]['iconSvg'], 'the host\'s UX icon');
        self::assertSame('compose', $actions[2]['icon'], 'an invalid icon name falls back to the kind\'s');
        self::assertArrayNotHasKey('builtIn', $actions[3]);
        self::assertStringNotContainsString('new_group', (string) $this->client->getResponse()->getContent());

        // A person the policy refuses to let create a channel is never offered Create channel / New group.
        $this->client->loginUser($viewer);
        self::assertSame(['explore_channels', 'new_message', 'browse'], array_column($this->answer()['sections'][0]['actions'], 'key'));

        // 2.24: in a web context with no scope of the person, nothing can be created there either.
        $this->get(TestWebContextResolver::class)->key = 'personal';
        $this->client->loginUser($ana);
        self::assertSame(['explore_channels', 'new_message', 'browse'], array_column($this->answer()['sections'][0]['actions'], 'key'));
        $this->get(TestWebContextResolver::class)->key = 'org:acme';
        self::assertSame(['explore_channels', 'create_channel', 'new_message', 'browse'], array_column($this->answer()['sections'][0]['actions'], 'key'));

        // Without the service (a hand-built sidebar) no built-in action is shown.
        $plain = new ChatSidebar([$this->provider()], ...$this->deps());
        self::assertSame(['browse'], array_column($plain->view($ana, 'http://localhost')[0]['actions'], 'key'));
    }

    public function testBuiltInActionsWithChannelsOff(): void
    {
        $ana      = $this->user('Ana');
        $builtIns = new ChatSidebarBuiltIns();
        self::assertSame(['new_message'], $builtIns->offered($ana));
        self::assertSame([], $builtIns->rows($ana, []));
        self::assertSame([['key' => 'new_message', 'label' => 'chat.sidebar_action_new_message', 'url' => null, 'dialogUrl' => null, 'dialogSize' => 'md', 'icon' => 'compose', 'builtIn' => 'new_message']], $builtIns->rows($ana, ['explore_channels', 'new_message', 'new_message']));
    }

    public function testAPrivateChannelIsNeverListedNorCountedForANonMemberModerator(): void
    {
        $ana    = $this->user('Ana');
        $bea    = $this->user('Bea');
        $mod    = $this->user('Mod Max');
        $secret = $this->createChannel($ana, 'Secret', ChatChannelVisibility::Private, [$bea->getChatPublicId() => ChatChannelRole::Member]);
        $open   = $this->createChannel($ana, 'Open', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member, $mod->getChatPublicId() => ChatChannelRole::Member]);
        $chat   = $this->get(ChatService::class);
        $chat->send($ana, $secret->getConversation(), 'hello @[Bea](' . $bea->getChatPublicId() . ')');
        $chat->send($ana, $open->getConversation(), 'hi all');
        $quiet = $this->createChannel($ana, 'Quiet', ChatChannelVisibility::Public, [$bea->getChatPublicId() => ChatChannelRole::Member, $mod->getChatPublicId() => ChatChannelRole::Member]);
        $chat->send($ana, $quiet->getConversation(), 'shh');
        $chat->mute($bea, $quiet->getConversation(), new DateTimeImmutable('+1 day'));

        $this->provider()->build = static fn (): iterable => [new ChatSidebarSection('channels', 'Channels', items: [
            new ChatSidebarItem('secret', 'Secret', 'private', $secret->getConversation()->getUuid()),
            new ChatSidebarItem('open', 'Open', 'channel', $open->getConversation()->getUuid()),
            new ChatSidebarItem('quiet', 'Quiet', 'channel', $quiet->getConversation()->getUuid()),
        ])];

        $this->client->loginUser($bea);
        $section = $this->answer()['sections'][0];
        self::assertSame(['secret', 'open', 'quiet'], array_column($section['items'], 'key'));
        self::assertSame(['unread' => 2, 'mentions' => 1], $section['counts'], 'the muted channel is not counted');
        // The list rows carry the unread mentions (the Mentions filter).
        $this->client->request(Request::METHOD_GET, '/chat/api/conversations');
        /** @var array{conversations: list<array{uuid: string, mentions: int}>} $list */
        $list     = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $mentions = array_column($list['conversations'], 'mentions', 'uuid');
        self::assertSame(1, $mentions[$secret->getConversation()->getUuid()]);
        self::assertSame(0, $mentions[$open->getConversation()->getUuid()]);

        // The scope's moderator (a member of the two public ones) is no member of the private channel: never listed,
        // never counted, never named.
        $this->client->loginUser($mod);
        $body = $this->answer();
        self::assertSame(['open', 'quiet'], array_column($body['sections'][0]['items'], 'key'));
        self::assertSame(['unread' => 2, 'mentions' => 0], $body['sections'][0]['counts']);
        self::assertStringNotContainsString('Secret', (string) $this->client->getResponse()->getContent());
    }

    public function testThePersonsFoldedSectionsAreStoredWithTheirPreferences(): void
    {
        $ana                        = $this->user('Ana');
        $this->provider()->sections = [new ChatSidebarSection('channels', 'Channels'), new ChatSidebarSection('fixed', 'Fixed', collapsible: false)];
        $config                     = $this->login($ana);
        self::assertSame(['stateStorage' => 'person', 'state' => ['collapsed' => [], 'mode' => 'recent'], 'stateEndpoint' => '/chat/api/sidebar/state', 'sectionCounts' => true], array_intersect_key($config['sidebar'], array_fill_keys(['stateStorage', 'state', 'stateEndpoint', 'sectionCounts'], true)));
        self::assertSame(['collapsed' => [], 'mode' => 'recent'], $this->answer()['state']);
        $csrf = $config['csrf'];
        self::assertIsString($csrf);

        $ok = $this->patch($csrf, ['collapsed' => ['channels' => true, 'conversations' => true], 'mode' => 'unread']);
        self::assertSame(['collapsed' => ['channels' => true, 'conversations' => true], 'mode' => 'unread'], $ok['state']);
        // A later write replaces only its keys.
        self::assertSame(['collapsed' => ['channels' => false, 'conversations' => true], 'mode' => 'unread'], $this->patch($csrf, ['collapsed' => ['channels' => false]])['state']);
        self::assertSame(['collapsed' => ['channels' => false, 'conversations' => true], 'mode' => 'recent'], $this->patch($csrf, ['mode' => 'recent'])['state']);
        self::assertSame(['collapsed' => ['channels' => false, 'conversations' => true], 'mode' => 'recent'], $this->answer()['state']);
        self::assertSame(['collapsed' => ['channels' => false, 'conversations' => true], 'mode' => 'recent'], $this->login($ana)['sidebar']['state']);

        // Refused: no CSRF header, a key of no section the viewer may fold, a fixed section, a non-boolean, an unknown
        // mode, a body that is no object, more than 20 keys.
        $this->client->request(Request::METHOD_PATCH, '/chat/api/sidebar/state', server: ['CONTENT_TYPE' => 'application/json'], content: '{"mode":"unread"}');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        foreach ([['collapsed' => ['nope' => true]], ['collapsed' => ['fixed' => true]], ['collapsed' => ['channels' => 1]], ['mode' => 'all'], ['collapsed' => 'channels'], ['mode' => 3]] as $body) {
            $this->patch($csrf, $body, 422);
        }
        $this->client->request(Request::METHOD_PATCH, '/chat/api/sidebar/state', server: ['HTTP_X_CSRF_TOKEN' => $csrf, 'CONTENT_TYPE' => 'application/json'], content: '[1');
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->request(Request::METHOD_PATCH, '/chat/api/sidebar/state', server: ['HTTP_X_CSRF_TOKEN' => $csrf, 'CONTENT_TYPE' => 'application/json'], content: '"x"');
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->request(Request::METHOD_PATCH, '/chat/api/sidebar/state', server: ['HTTP_X_CSRF_TOKEN' => $csrf, 'CONTENT_TYPE' => 'application/json'], content: str_repeat(' ', ChatSidebarController::MAX_STATE_BODY_BYTES + 1));
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $many = [];
        foreach (range(1, 21) as $i) {
            $many['s' . $i] = new ChatSidebarSection('s' . $i, 'S' . $i);
        }
        $this->provider()->sections = array_values($many);
        $this->patch($csrf, ['collapsed' => array_map(static fn (): bool => true, $many)], 422);
        $twenty = ['conversations' => true];
        foreach (range(1, 19) as $i) {
            $twenty['s' . $i] = true;
        }
        self::assertCount(ChatUserSettings::SIDEBAR_STATE_MAX_KEYS, $this->patch($csrf, ['collapsed' => $twenty])['state']['collapsed'], 'twenty keys fit');
        $state = $this->get(ChatUserSettingsRepository::class);
        $state->reset();
        self::assertCount(ChatUserSettings::SIDEBAR_STATE_MAX_KEYS, $state->forUser($this->fresh($ana))->getSidebarState()['collapsed'], 'the sections gone ("channels") are dropped, at most 20 kept');

        // The GDPR export carries it; the erasure deletes it with the settings row.
        $data = $this->get(ChatPersonalData::class);
        self::assertCount(ChatUserSettings::SIDEBAR_STATE_MAX_KEYS, $data->export($this->fresh($ana))['settings']['sidebar_state']['collapsed']);
        $data->erase($this->fresh($ana));
        $state->reset();
        $this->em->clear();
        self::assertNull($this->get(ChatUserSettingsRepository::class)->findOneBy([]), 'the settings row is gone');
        self::assertSame(['collapsed' => [], 'mode' => 'recent'], $data->export($this->fresh($ana))['settings']['sidebar_state']);

        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_PATCH, '/chat/api/sidebar/state');
        self::assertSame(401, $this->client->getResponse()->getStatusCode(), 'signed in only');
    }

    public function testTheClientApiAnswersThePersonsSidebarState(): void
    {
        $ana = $this->user('Ana');
        $this->tokens()->grant('tok-ana', $ana);
        $settings = $this->get(ChatUserSettingsRepository::class);
        $mine     = $settings->forUser($ana);
        $mine->setSidebarState(['channels' => true], 'unread');
        $settings->save($mine);

        $me = $this->ok('GET', '/api/chat/v1/me', 'tok-ana');
        self::assertSame(['sidebar' => ['collapsed' => ['channels' => true], 'mode' => 'unread']], $me['preferences']);
    }

    public function testTheDockConfigurationOfTheNewOptions(): void
    {
        $ana    = $this->user('Ana');
        $config = $this->login($ana);
        self::assertSame(['headerChannelActions' => false, 'filterControl' => 'select', 'filterLabel' => 'Show', 'filterIcon' => 'filter', 'clearIcon' => 'close'], $config['list']);
        self::assertSame(['new_message', 'create_channel'], array_column($config['sidebar']['conversationsActions'], 'builtIn'), 'new_group is configured but never offered');
        self::assertSame(['image' => '/img/empty.svg', 'title' => 'Start a conversation', 'line' => 'Pick a conversation in the list, or start a new one.'], array_intersect_key($config['emptyState'], array_fill_keys(['image', 'title', 'line'], true)));
        self::assertSame(['explore_channels', 'create_channel', 'new_message'], array_column($config['emptyState']['actions'], 'builtIn'));
        self::assertTrue($config['channels']['exploreFilterBar']);

        $viewer = $this->login($this->user('Viewer Vic'));
        self::assertSame(['new_message'], array_column($viewer['sidebar']['conversationsActions'], 'builtIn'), 'never an action the bundle would refuse');
        self::assertSame(['explore_channels', 'new_message'], array_column($viewer['emptyState']['actions'], 'builtIn'));
    }

    /**
     * 2.26.1 (ZNM-I2): the dock's Create channel entry and the Create dialog's scopes follow the web context like the
     * built-in actions, so a dialog opened in one context never preselects a scope of another.
     */
    public function testTheCreatableScopesFollowTheWebContext(): void
    {
        $ana                                = $this->user('Ana');
        $this->policy()->extraScopes['Ana'] = ['org:beta'];
        $this->policy()->contexts           = ['org:beta' => 'org:beta'];
        $scopes                             = function (): array {
            $this->client->request(Request::METHOD_GET, '/chat/api/channels/scopes');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());

            return array_column(json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['scopes'], 'key');
        };

        self::assertTrue($this->login($ana)['channels']['canCreate']);
        self::assertSame(['org:acme', 'org:beta'], $scopes(), 'without a context every scope');

        $this->get(TestWebContextResolver::class)->key = 'org:beta';
        self::assertTrue($this->login($ana)['channels']['canCreate']);
        self::assertSame(['org:beta'], $scopes());

        $this->get(TestWebContextResolver::class)->key = 'personal';
        self::assertFalse($this->login($ana)['channels']['canCreate'], 'no creatable scope in this context');
        self::assertSame([], $scopes());
    }

    public function testTheExploreFilters(): void
    {
        $ana                                = $this->user('Ana');
        $bea                                = $this->user('Bea');
        $this->policy()->extraScopes['Ana'] = ['org:beta'];
        $this->policy()->extraScopes['Bea'] = ['org:beta'];
        $this->policy()->labels             = ['org:acme' => ' Acme Inc. '];
        $this->policy()->default            = 'org:acme';
        $this->createChannel($bea, 'Acme public');
        $this->manager()->create($bea, new ChatChannelDraft('Beta public', null, ChatChannelVisibility::Public, 'org:beta'), ChatChannelOrigin::Web);
        $this->manager()->create($bea, new ChatChannelDraft('Beta secret', null, ChatChannelVisibility::Private, 'org:beta'), ChatChannelOrigin::Web);
        $old = $this->createChannel($bea, 'Acme old', ChatChannelVisibility::Public, [$ana->getChatPublicId() => ChatChannelRole::Member]);
        $this->manager()->archive($bea, $old, true, ChatChannelOrigin::Web);

        $this->client->loginUser($ana);
        $names = fn (string $query): array => array_column($this->explore($query)['channels'], 'name');
        self::assertSame(['Acme old', 'Acme public', 'Beta public'], $names(''), '2.25: the archived member channel is listed, the private one never');
        self::assertSame(['Acme public', 'Beta public'], $names('?archived=0'));
        self::assertSame(['Acme old', 'Acme public', 'Beta public'], $names('?archived=1'));
        self::assertSame(['Beta public'], $names('?scope=org:beta'));
        self::assertSame(['Acme public'], $names('?scope=org:acme&archived=0'));
        self::assertSame([], $names('?scope=org:secret'), 'a scope the person may not explore lists nothing');

        $first = $this->explore('?facets=1&limit=25');
        self::assertSame([['key' => 'org:acme', 'label' => 'Acme Inc.'], ['key' => 'org:beta', 'label' => 'org:beta']], $first['scopes'], 'labels from the policy, the key without one');
        self::assertArrayNotHasKey('scopes', $this->explore('?limit=25'));
        self::assertStringNotContainsString('Beta secret', (string) $this->client->getResponse()->getContent());
        $this->policy()->labelFails = true;
        self::assertSame(['org:acme', 'org:beta'], array_column($this->explore('?facets=1')['scopes'], 'label'), 'a failing label port shows the keys');

        // 2.24: the web context still narrows the scopes.
        $this->get(TestWebContextResolver::class)->key = 'org:acme';
        self::assertSame(['org:acme'], array_column($this->explore('?facets=1')['scopes'], 'key'));
    }

    /**
     * An Explore page of the filter bar runs the same SQL for a page of 1 and of 25 channels.
     */
    public function testAnExplorePageIsConstantInThePageSize(): void
    {
        $ana = $this->user('Ana');
        $bea = $this->user('Bea');
        for ($i = 0; $i < 25; ++$i) {
            $this->createChannel($bea, sprintf('Room %02d', $i), ChatChannelVisibility::Public, $i % 2 === 0 ? [$ana->getChatPublicId() => ChatChannelRole::Member] : []);
        }
        $this->em->clear();
        $this->client->loginUser($ana);
        $this->client->request(Request::METHOD_GET, '/page');
        $counter = $this->get(QueryCounter::class);
        $counts  = [];
        foreach ([1, 5, 25] as $limit) {
            $counter->clear();
            self::assertCount($limit, $this->explore(sprintf('?limit=%d&facets=1&archived=0&scope=org:acme', $limit))['channels']);
            $counts[$limit] = $counter->count();
        }
        self::assertSame($counts[1], $counts[5], (string) json_encode($counts));
        self::assertSame($counts[1], $counts[25], (string) json_encode($counts));
    }

    /**
     * The query budget: the sidebar does not grow with the channels (1, 5, 25) and the stored state adds one query at
     * most; the state write takes three at most.
     */
    public function testTheQueryBudget(): void
    {
        $counts = [];
        foreach ([1, 5, 25] as $channels) {
            $counts[$channels] = $this->measureSidebar($channels);
        }
        self::assertSame($counts[1], $counts[5], sprintf('1 and 5 channels: %d / %d queries', $counts[1], $counts[5]));
        self::assertSame($counts[1], $counts[25], sprintf('1 and 25 channels: %d / %d queries', $counts[1], $counts[25]));

        // Without the stored state (a hand-built sidebar with device storage) one query less at most.
        $ana     = $this->fresh($this->ana);
        $device  = new ChatSidebar([$this->provider()], ...[...$this->deps(), 'sectionCounts' => true]);
        $person  = new ChatSidebar([$this->provider()], ...[...$this->deps(), 'settings' => $this->get(ChatUserSettingsRepository::class), 'stateStorage' => 'person']);
        $counter = $this->get(QueryCounter::class);
        $this->em->clear();
        $counter->clear();
        $device->answer($ana, 'http://localhost');
        $plain = $counter->count();
        $this->em->clear();
        $this->get(ChatUserSettingsRepository::class)->reset();
        $counter->clear();
        $person->answer($ana, 'http://localhost');
        self::assertLessThanOrEqual($plain + 1, $counter->count(), 'the stored state costs one query');

        // The state write: the row's existence checked, then read locked and written — three statements; the person's
        // first write adds the insert of the defaults row before the locked unit (2.34, audit ZOW-M1). The test's
        // savepoints and the framework's refresh of the signed-in user are not the write's.
        $config = $this->login($this->ana);
        foreach ([4 => ['collapsed' => ['channels' => true]], 3 => ['collapsed' => ['conversations' => true], 'mode' => 'unread']] as $budget => $body) {
            $counter->clear();
            $this->patch((string) $config['csrf'], $body);
            $own = array_values(array_filter($counter->queries(), static fn (string $sql): bool => !str_contains($sql, 'SAVEPOINT') && !str_contains($sql, 'FROM test_user')));
            self::assertLessThanOrEqual($budget, count($own), (string) json_encode($own));
        }
    }

    /**
     * The SQL of one `GET …/api/sidebar` for a viewer with `$channels` channels in a host section.
     */
    private function measureSidebar(int $channels): int
    {
        $this->tearDown();
        $this->setUp();
        $ana       = $this->user('Ana');
        $bea       = $this->user('Bea');
        $this->ana = $ana;
        $rows      = [];
        for ($i = 0; $i < $channels; ++$i) {
            $channel = $this->createChannel($bea, sprintf('Channel %02d', $i), ChatChannelVisibility::Public, [$ana->getChatPublicId() => ChatChannelRole::Member]);
            $rows[]  = new ChatSidebarItem('c' . $i, 'C' . $i, 'channel', $channel->getConversation()->getUuid());
        }
        $this->provider()->build = static fn (): iterable => [new ChatSidebarSection('channels', 'Channels', items: $rows, actions: [ChatSidebarAction::builtIn('explore_channels'), ChatSidebarAction::builtIn('create_channel')])];
        $this->em->clear();
        $this->client->loginUser($ana);
        $this->client->request(Request::METHOD_GET, '/page');
        $counter = $this->get(QueryCounter::class);
        $counter->clear();
        $body = $this->answer();
        self::assertCount($channels, $body['sections'][0]['items']);
        self::assertSame(['explore_channels', 'create_channel'], array_column($body['sections'][0]['actions'], 'key'));

        return $counter->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        $this->client->request(Request::METHOD_GET, '/chat/api/sidebar');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function patch(string $csrf, array $body, int $status = 200): array
    {
        $this->client->request(Request::METHOD_PATCH, '/chat/api/sidebar/state', server: ['HTTP_X_CSRF_TOKEN' => $csrf, 'CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));
        self::assertSame($status, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        /** @var array<string, mixed> $answer */
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function explore(string $query): array
    {
        $this->client->request(Request::METHOD_GET, '/chat/api/channels' . $query);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function login(TestUser $user): array
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array<string, mixed> $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function deps(): array
    {
        return [
            'access'        => $this->get(ChatAccess::class),
            'conversations' => $this->get(ChatConversationRepository::class),
            'messages'      => $this->get(ChatMessageRepository::class),
            'mentions'      => $this->get(ChatMessageMentionRepository::class),
            'participants'  => $this->get(ChatParticipantRepository::class),
        ];
    }

    private function fresh(?TestUser $user): TestUser
    {
        assert($user instanceof TestUser);
        $managed = $this->em->find(TestUser::class, $user->getId());
        self::assertInstanceOf(TestUser::class, $managed);

        return $managed;
    }

    private function provider(): TestSidebarProvider
    {
        return $this->get(TestSidebarProvider::class);
    }
}
