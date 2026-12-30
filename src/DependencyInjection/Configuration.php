<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\DependencyInjection;

use Nowo\ChatKitBundle\Attachment\ChatAttachmentOptions;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentTypes;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Doctrine\TablePrefixListener;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Model\ChatCardText;
use Nowo\ChatKitBundle\Model\ChatChannelKey;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatSidebarAction;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Search\ChatSearchIndex;
use Nowo\ChatKitBundle\Sidebar\ChatSidebar;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function strlen;

/**
 * Configuration tree for `nowo_chat_kit` (REQ-CFG-001: `default_profile` + `profiles`).
 *
 * Each profile is a complete, named chat setup. The default profile's `user_class` is mapped to
 * ChatUserInterface through `doctrine.orm.resolve_target_entities`.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class Configuration implements ConfigurationInterface
{
    public const ALIAS = 'nowo_chat_kit';

    public const DEFAULT_PROFILE = 'default';

    /** 2.0: the build error for the `page_layout` key removed in 2.0 (deprecated since 1.5). */
    public const string PAGE_LAYOUT_REMOVED = 'nowo_chat_kit: "profiles.<name>.page_layout" was deprecated in 1.5 and removed in 2.0, with the 1.x page template page_legacy.html.twig and the Twig global nowo_chat_kit_page_layout. Use "web_ui.layout_template" (a layout rendering the UiKit canonical blocks; null = nowo_ui_kit.layouts.admin) instead; see UPGRADING.md, "To 2.0.0".';

    /** 1.24: `web_ui.channels_url`: a path (one leading slash, no backslash) or an absolute http(s) URL, without spaces or control characters. */
    public const string CHANNELS_URL_PATTERN = '~^(?:/(?![/\\\\])|https?://[^/\\\\\s\x00-\x1F\x7F]+(?:/|\z))[^\s\\\\\x00-\x1F\x7F]*\z~';

    /** Default template of the full-page chat (`web_ui.templates.page`). */
    public const string PAGE_TEMPLATE = '@NowoChatKitBundle/page.html.twig';

    /** 1.17: dock reactions to a modal overlay (`dock.overlay`). */
    public const array DOCK_OVERLAY_MODES = ['hide', 'inert', 'none'];

    /** 1.35: items of the message menu, in their default order (`message_menu.order`). */
    public const array MESSAGE_MENU_ITEMS = ['reply', 'thread', 'quote', 'forward', 'copy_text', 'copy_link', 'save', 'mark_unread', 'pin', 'info', 'edit', 'delete'];

    /** 2.6 (spec 259): a host slot in `message_menu.order`. */
    public const string MENU_SLOT_PATTERN = '/^slot:[a-z][a-z0-9_-]{0,31}\z/';

    /** 1.35: default quick reactions of the message menu. */
    public const array DEFAULT_QUICK_REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

    /** Dock icon → Symfony UX Icons name (Tabler set), used with `icon_set: ux_icon`. */
    public const array DEFAULT_ICONS = [
        'chat'        => 'tabler:message-circle',
        'compose'     => 'tabler:edit',
        'chevronUp'   => 'tabler:chevron-up',
        'chevronDown' => 'tabler:chevron-down',
        'tuck'        => 'tabler:arrow-bar-to-right',
        'close'       => 'tabler:x',
        'send'        => 'tabler:send',
        // 2.7 (spec 259): attachments.
        'paperclip' => 'tabler:paperclip',
        'file'      => 'tabler:file',
        'download'  => 'tabler:download',
        'back'      => 'tabler:arrow-left',
        'arrowDown' => 'tabler:arrow-down',
        'search'    => 'tabler:search',
        'hash'      => 'tabler:hash',
        'lifebuoy'  => 'tabler:lifebuoy',
        'retry'     => 'tabler:refresh',
        'buzz'      => 'tabler:bolt',
        'smile'     => 'tabler:mood-smile',
        'bookmark'  => 'tabler:bookmark',
        'check'     => 'tabler:check',
        'edit'      => 'tabler:pencil',
        'trash'     => 'tabler:trash',
        'ban'       => 'tabler:ban',
        'link'      => 'tabler:link',
        'external'  => 'tabler:external-link',
        'archive'   => 'tabler:archive',
        'unarchive' => 'tabler:arrow-back-up',
        'pin'       => 'tabler:pin',
        'format'    => 'tabler:typography',
        'quick'     => 'tabler:message-bolt',
        'bold'      => 'tabler:bold',
        'italic'    => 'tabler:italic',
        'strike'    => 'tabler:strikethrough',
        'code'      => 'tabler:code',
        'quote'     => 'tabler:quote',
        'list'      => 'tabler:list',
        'help'      => 'tabler:help',
        'auto'      => 'tabler:clock-play',
        // 1.19: the Links panel button; the provider icons (`provider_<key>`) come from `links.providers`.
        'links' => 'tabler:link',
        'video' => 'tabler:video',
        // 1.24: mute / unmute a conversation.
        'bell'    => 'tabler:bell',
        'bellOff' => 'tabler:bell-off',
        // 1.25: sidebar rows of private channels and the "add" actions.
        'lock' => 'tabler:lock',
        'plus' => 'tabler:plus',
        // 2.6 (spec 259): typed cards (vault items, one-time secrets).
        'key' => 'tabler:key',
        // 2.26 (CK-SLACK-SIDEBAR): the filter buttons.
        'filter' => 'tabler:filter',
    ];

    /**
     * 1.12: the suggested custom statuses of the status menu. `quick`: one-click buttons; `more`: the "More statuses"
     * drop-down, in groups. Labels are translation keys of the NowoChatKitBundle domain (a plain text works too);
     * `clear_after` is one of ChatUserSettings::CLEAR_AFTER.
     *
     * @var array{quick: list<array{emoji: string, label: string, clear_after: string}>, more: list<array{label: string, statuses: list<array{emoji: string, label: string, clear_after: string}>}>}
     */
    public const array DEFAULT_STATUS_PRESETS = [
        'quick' => [
            ['emoji' => '🍕', 'label' => 'chat.status_preset_lunch', 'clear_after' => '1h'],
            ['emoji' => '📅', 'label' => 'chat.status_preset_meeting', 'clear_after' => '1h'],
            ['emoji' => '🏠', 'label' => 'chat.status_preset_home', 'clear_after' => 'today'],
            ['emoji' => '🤒', 'label' => 'chat.status_preset_sick', 'clear_after' => 'today'],
            ['emoji' => '🌴', 'label' => 'chat.status_preset_holiday', 'clear_after' => 'week'],
        ],
        'more' => [
            [
                'label'    => 'chat.status_group_work',
                'statuses' => [
                    ['emoji' => '🎧', 'label' => 'chat.status_preset_focus', 'clear_after' => '2h'],
                    ['emoji' => '📞', 'label' => 'chat.status_preset_call', 'clear_after' => '1h'],
                    ['emoji' => '🎤', 'label' => 'chat.status_preset_presenting', 'clear_after' => '1h'],
                    ['emoji' => '🔍', 'label' => 'chat.status_preset_reviewing', 'clear_after' => '1h'],
                    ['emoji' => '🚆', 'label' => 'chat.status_preset_commuting', 'clear_after' => '1h'],
                    ['emoji' => '💻', 'label' => 'chat.status_preset_remote', 'clear_after' => 'today'],
                    ['emoji' => '🏢', 'label' => 'chat.status_preset_office', 'clear_after' => 'today'],
                    ['emoji' => '📚', 'label' => 'chat.status_preset_training', 'clear_after' => 'today'],
                    ['emoji' => '🛟', 'label' => 'chat.status_preset_support', 'clear_after' => 'today'],
                    ['emoji' => '✈️', 'label' => 'chat.status_preset_trip', 'clear_after' => 'week'],
                ],
            ],
            [
                'label'    => 'chat.status_group_personal',
                'statuses' => [
                    ['emoji' => '☕', 'label' => 'chat.status_preset_coffee', 'clear_after' => '30m'],
                    ['emoji' => '⏳', 'label' => 'chat.status_preset_back_soon', 'clear_after' => '30m'],
                    ['emoji' => '🩺', 'label' => 'chat.status_preset_doctor', 'clear_after' => '2h'],
                    ['emoji' => '🌙', 'label' => 'chat.status_preset_offline', 'clear_after' => 'today'],
                    ['emoji' => '🤒', 'label' => 'chat.status_preset_sick', 'clear_after' => 'today'],
                    ['emoji' => '🌴', 'label' => 'chat.status_preset_holiday', 'clear_after' => 'week'],
                    ['emoji' => '🍼', 'label' => 'chat.status_preset_parental', 'clear_after' => 'week'],
                ],
            ],
        ],
    ];

    /**
     * 1.19: known link providers (`links.providers`): label, hostnames (subdomains match too), the UX icon of the dock
     * icon `provider_<key>` and the built-in icon used when the application has no SVG for it.
     *
     * @var array<string, array{label: string, hosts: list<string>, icon: string|null, fallback_icon: string}>
     */
    public const array DEFAULT_LINK_PROVIDERS = [
        'teams' => ['label' => 'Microsoft Teams', 'hosts' => ['teams.microsoft.com', 'teams.live.com'], 'icon' => 'tabler:brand-teams', 'fallback_icon' => 'video'],
        'meet'  => ['label' => 'Google Meet', 'hosts' => ['meet.google.com'], 'icon' => 'tabler:brand-google', 'fallback_icon' => 'video'],
        'zoom'  => ['label' => 'Zoom', 'hosts' => ['zoom.us', 'zoom.com'], 'icon' => 'tabler:brand-zoom', 'fallback_icon' => 'video'],
        'jitsi' => ['label' => 'Jitsi Meet', 'hosts' => ['meet.jit.si', '8x8.vc'], 'icon' => 'tabler:video', 'fallback_icon' => 'video'],
        'webex' => ['label' => 'Webex', 'hosts' => ['webex.com'], 'icon' => 'tabler:video', 'fallback_icon' => 'video'],
    ];

    /** 2.4: `realtime_events` values (Q-BD-13). */
    public const array REALTIME_EVENTS = ['full', 'ids'];

    /** 2.20: an `origins.labels` value (a translation key). */
    public const string ORIGIN_LABEL_KEY_PATTERN = '/^[A-Za-z0-9_.-]{1,120}$/D';

    /** 2.11: `push_payload` values. */
    public const array PUSH_PAYLOADS = ['full', 'ids'];

    /** 2.11: `presence_cache_pool`: a service id (no `@`, no spaces). */
    public const string SERVICE_ID_PATTERN = '/^[A-Za-z0-9_.\\\\-]{1,255}$/D';

    /** 2.4: `client_api.prefix`: empty, or a path of lowercase segments without a trailing slash (`/api`). */
    public const string CLIENT_API_PREFIX_PATTERN = '#^(/[a-z0-9][a-z0-9._-]*)*$#D';

    /** 2.4: `client_api.context_header`: an HTTP header name. */
    public const string HEADER_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D';

    /** 1.32: `runtime.<setting>.source` values (nowo-tech/runtime-setting-contract `RuntimeSettingSource`). */
    public const array RUNTIME_SOURCES = ['env', 'db', 'db_then_env'];

    /** 1.32: default id of the retention runtime setting. */
    public const string RUNTIME_RETENTION_KEY = 'chat.retention_days';

    /** 2.14: `runtime_settings.source` (REQ-RUNTIME-004). */
    public const array RUNTIME_SETTINGS_SOURCES = ['config', 'instance_settings'];

    /** 2.14: an entry of `runtime_settings.allowed_hosts` (a lower-case host name or IPv4 literal). */
    public const string ALLOWED_HOST_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    /**
     * 1.32: a runtime setting id, as RuntimeSettingId accepts it (checked again by the contract): `namespace.key`
     * (namespace not `env`) or an environment variable name. Lengths are checked separately.
     */
    public const string RUNTIME_KEY_PATTERN = '/^(?:(?!env\.)[a-z][a-z0-9_]{0,63}\.[a-z0-9_]{1,128}(?:\.[a-z0-9_]+)*|[A-Z][A-Z0-9_]{0,127})$/D';

    /** Support ticket topics offered by default (labels and replies in the bundle catalogue). */
    public const array DEFAULT_SUPPORT_TOPICS = [
        ['key' => 'incident', 'icon' => 'tabler:bug', 'emoji' => '🐞'],
        ['key' => 'billing', 'icon' => 'tabler:receipt', 'emoji' => '💳'],
        ['key' => 'how_to', 'icon' => 'tabler:help-circle', 'emoji' => '❓'],
        ['key' => 'account', 'icon' => 'tabler:key', 'emoji' => '🔐'],
        ['key' => 'other', 'icon' => 'tabler:dots', 'emoji' => '💬'],
    ];

    /**
     * Builds the `nowo_chat_kit` tree.
     *
     * @return TreeBuilder The tree with `default_profile` and the `profiles` prototype
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ALIAS);

        $treeBuilder->getRootNode()
            ->beforeNormalization()
                // An omitted `profiles` still gets one fully defaulted profile (prototype defaults apply).
                ->ifTrue(static fn (mixed $v): bool => is_array($v) && !isset($v['profiles']))
                ->then(static fn (array $v): array => $v + ['profiles' => [$v['default_profile'] ?? self::DEFAULT_PROFILE => []]])
            ->end()
            ->children()
                ->arrayNode('runtime_settings')
                    ->info('2.14 (REQ-RUNTIME-004): where the runtime settings (retention, support windows, automatic-reply and digest windows, draft attachment TTL, push and channels links; see docs/CONFIGURATION.md) come from. Env-only.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('source')
                            ->info('config = the bundle configuration and env, the 2.13 behaviour; instance_settings = the "chat_kit" section of nowo-tech/instance-settings-bundle over the bundle configuration. A host can also alias Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface to its own provider.')
                            ->values(self::RUNTIME_SETTINGS_SOURCES)
                            ->defaultValue('config')
                        ->end()
                        ->arrayNode('allowed_hosts')
                            ->info('Hosts an https push_url, push_icon or web_ui.channels_url that does not come from this configuration (Instance Settings, a host provider) may name. Empty (default): only same-site paths are accepted from those sources.')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(static fn (mixed $host): bool => !is_string($host) || preg_match(self::ALLOWED_HOST_PATTERN, $host) !== 1)
                                    ->thenInvalid('runtime_settings.allowed_hosts entries must be host names (lower case, no scheme, port or path), got %s.')
                                ->end()
                            ->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('default_profile')
                    ->info('Profile used when no explicit profile is requested. Must exist under "profiles".')
                    ->defaultValue(self::DEFAULT_PROFILE)
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('profiles')
                    ->info('Named chat profiles (complete settings block per variant).')
                    ->useAttributeAsKey('name')
                    ->requiresAtLeastOneElement()
                    ->arrayPrototype()
                        // 2.0: `page_layout` (deprecated since 1.5) is gone; a clear build error instead of "unrecognized option".
                        ->beforeNormalization()
                            ->ifTrue(static fn (mixed $profile): bool => is_array($profile) && array_key_exists('page_layout', $profile))
                            ->then(static function (): never {
                                throw new InvalidConfigurationException(self::PAGE_LAYOUT_REMOVED);
                            })
                        ->end()
                        ->children()
                            ->booleanNode('enabled')
                                ->info('Render the floating chat dock for this profile.')
                                ->defaultTrue()
                            ->end()
                            ->scalarNode('user_class')
                                ->info('Application user entity implementing Nowo\\ChatKitBundle\\Model\\ChatUserInterface (required with Doctrine unless doctrine.user_reference is "id").')
                                ->defaultNull()
                            ->end()
                            ->integerNode('retention_days')
                                ->info('Messages older than this are purged by nowo:chat:purge (minimum 30).')
                                ->defaultValue(365)
                                ->min(30)
                            ->end()
                            ->arrayNode('runtime')
                                ->info('1.32: settings read at run time through nowo-tech/runtime-setting-contract (optional dependency). Omitted: nothing changes.')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->arrayNode('retention_days')
                                        ->info('Read retention_days from a runtime setting on every purge. A string is the setting id (source db_then_env). Needs the contract and its resolver (NowoRuntimeSettingBundle).')
                                        ->beforeNormalization()
                                            ->ifString()
                                            ->then(static fn (string $key): array => ['key' => $key, 'source' => 'db_then_env'])
                                        ->end()
                                        ->children()
                                            ->enumNode('source')
                                                ->info('env: the configured retention_days only; db: the runtime setting only (unset: the purge fails); db_then_env: the runtime setting, else retention_days.')
                                                ->values(self::RUNTIME_SOURCES)
                                                ->defaultValue('db_then_env')
                                            ->end()
                                            ->scalarNode('key')
                                                ->info('Setting id: "namespace.key" (lowercase) or an environment variable name.')
                                                ->defaultValue(self::RUNTIME_RETENTION_KEY)
                                                ->cannotBeEmpty()
                                                ->validate()
                                                    ->ifTrue(static fn (mixed $key): bool => !is_string($key) || preg_match(self::RUNTIME_KEY_PATTERN, $key) !== 1)
                                                    ->thenInvalid('Invalid runtime setting key %s: use "namespace.key" (lowercase) or an environment variable name.')
                                                ->end()
                                            ->end()
                                            ->enumNode('on_error')
                                                ->info('Only fail_closed: the purge deletes data, so an invalid or unreadable value stops it (never a fallback).')
                                                ->values(['fail_closed'])
                                                ->defaultValue('fail_closed')
                                            ->end()
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                            ->booleanNode('realtime')
                                ->info('Push messages, typing, presence and receipts live (needs a ChatRealtimeTransportInterface; Mercure by default).')
                                ->defaultTrue()
                            ->end()
                            ->enumNode('realtime_events')
                                ->info('2.4 (Q-BD-13): what the hub events carry. "full": the presented message and names (the 2.3 behaviour). "ids": ids only — new and changed messages as `conversationUuid`, `messageUuid`, `messageId`, `deleted` (+ `threadRootUuid`), `read` / `typing` without the display name, `status` without its text; every client (the dock too) fetches through the API. Required with client_api.context_policy.')
                                ->values(self::REALTIME_EVENTS)
                                ->defaultValue('full')
                            ->end()
                            ->booleanNode('defer_side_effects_to_commit')
                                ->info('2.20 (CK-MCP-ORIGIN): when your code wraps a ChatKit write in its own transaction, hold ChatKit\'s events, realtime publishes, Web Push and digest until that transaction commits, and drop them when it rolls back. Outside a transaction nothing changes. Needs doctrine/dbal 4. Opt-in in 2.x; the default becomes true in 3.0.')
                                ->defaultFalse()
                            ->end()
                            ->arrayNode('origins')
                                ->info('2.20 (CK-MCP-ORIGIN): the "via agent" badge of messages written with an origin (ChatMessagingWithOriginInterface).')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->arrayNode('labels')
                                        ->info('Origin slug => translation key (domain NowoChatKitBundle) of its badge label, e.g. {mcp: chat.origin.agent}. An origin without an entry shows chat.origin.agent.')
                                        ->useAttributeAsKey('origin')
                                        // A slug may hold "-": keep it (the default turns it into "_").
                                        ->normalizeKeys(false)
                                        ->scalarPrototype()
                                            ->cannotBeEmpty()
                                            ->validate()
                                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(self::ORIGIN_LABEL_KEY_PATTERN, $v) !== 1)
                                                ->thenInvalid('An origin label must be a translation key (letters, digits, "_", "-" and ".", at most 120 characters), %s given.')
                                            ->end()
                                        ->end()
                                        ->validate()
                                            ->ifTrue(static function (mixed $labels): bool {
                                                foreach (is_array($labels) ? array_keys($labels) : [] as $origin) {
                                                    if (!ChatMessageOrigin::isValid((string) $origin)) {
                                                        return true;
                                                    }
                                                }

                                                return false;
                                            })
                                            ->thenInvalid('Every origin of origins.labels must match ' . ChatMessageOrigin::PATTERN . ' (lower case, 32 characters at most), %s given.')
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                            ->booleanNode('push')
                                ->info('Offer Web Push for new messages (needs a ChatPushSenderInterface implementation).')
                                ->defaultFalse()
                            ->end()
                            ->scalarNode('push_url')
                                ->info('URL a Web Push notification opens; {uuid} is the conversation id.')
                                ->defaultValue('/?chat={uuid}')
                                ->cannotBeEmpty()
                            ->end()
                            ->scalarNode('push_icon')
                                ->info('Icon URL for Web Push notifications.')
                                ->defaultNull()
                            ->end()
                            ->booleanNode('push_preview')
                                ->info('Put the first 140 characters of the message in the Web Push body (shown on lock screens). Off: a generic "New message".')
                                ->defaultFalse()
                            ->end()
                            ->enumNode('push_payload')
                                ->info('2.11: what a Web Push payload carries. "full": title, body, tag, url, icon (push_preview decides the body). "ids": {v: 1, kind: "chat.message", id: <message uuid>, url, tag} only; the receiver fetches the preview (ChatNotificationPreviewsInterface).')
                                ->values(self::PUSH_PAYLOADS)
                                ->defaultValue('full')
                            ->end()
                            ->booleanNode('push_desktop_dedupe')
                                ->info('2.11: skip the Web Push of a person whose desktop client can show chat notifications now (its heartbeat POST <prefix>/chat/v1/presence/desktop), asked with the conversation\'s context from ChatConversationContextInterface (none by default: then only a heartbeat without a context counts).')
                                ->defaultFalse()
                            ->end()
                            ->scalarNode('presence_cache_pool')
                                ->info('2.11: service id of the PSR-6 cache pool of the desktop heartbeats (shared by every worker, Messenger consumer and replica, e.g. a Redis pool). null: cache_pool.')
                                ->defaultNull()
                                ->validate()
                                    ->ifTrue(static fn (mixed $value): bool => $value !== null && (!is_string($value) || preg_match(self::SERVICE_ID_PATTERN, $value) !== 1))
                                    ->thenInvalid('presence_cache_pool must be a service id such as cache.redis_presence.')
                                ->end()
                            ->end()
                            ->arrayNode('doctrine')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->scalarNode('table_name_prefix')
                                        ->info('Replaces the "nowo_chat_" part of every table, index and unique-constraint name of the bundle (e.g. "chat_" gives chat_message and idx_chat_message_created).')
                                        ->defaultValue(TablePrefixListener::DEFAULT_TABLE_NAME_PREFIX)
                                        ->validate()
                                            ->ifTrue(static fn (mixed $prefix): bool => !is_string($prefix) || preg_match(TablePrefixListener::PREFIX_PATTERN, $prefix) !== 1)
                                            ->thenInvalid('table_name_prefix must start with a lowercase letter and contain only lowercase letters, digits and underscores.')
                                        ->end()
                                    ->end()
                                    ->scalarNode('table_prefix')
                                        ->info('Prepended to every table, index and unique-constraint name after table_name_prefix is applied (e.g. "app_" gives app_nowo_chat_message and app_idx_nowo_chat_message_created). Empty: none.')
                                        ->defaultValue('')
                                        ->validate()
                                            ->ifTrue(static fn (mixed $prefix): bool => !is_string($prefix) || ($prefix !== '' && preg_match(TablePrefixListener::PREFIX_PATTERN, $prefix) !== 1))
                                            ->thenInvalid('table_prefix must be empty or start with a lowercase letter and contain only lowercase letters, digits and underscores.')
                                        ->end()
                                    ->end()
                                    ->enumNode('user_reference')
                                        ->info('1.24: "relation" (default) = Doctrine relations and foreign keys to user_class (resolve_target_entities); "id" = the user columns hold the user id as a string, without foreign keys, and users are loaded through ChatDirectoryInterface (user_class optional; generate a migration when you switch); 1.27 "string" = id mode with string references: every chat user implements ChatUserReferenceInterface, the directory ChatUserReferenceDirectoryInterface, and the user columns must be binary NO PAD on MySQL / MariaDB (see UPGRADING).')
                                        ->values([ChatUserReferences::RELATION, ChatUserReferences::ID, ChatUserReferences::STRING])
                                        ->defaultValue(ChatUserReferences::RELATION)
                                    ->end()
                                    ->scalarNode('entity_manager')
                                        ->info('1.27: the Doctrine entity manager that maps the chat entities, the source of the bundle\'s private entity manager (default: "default").')
                                        ->defaultValue('default')
                                        ->cannotBeEmpty()
                                    ->end()
                                    ->booleanNode('private_entity_manager')
                                        ->info('2.0: no effect. The bundle always reads and writes its rows through a private entity manager created on the connection, mapping and events of entity_manager, so a chat write never flushes, clears or closes the application\'s manager. false fails the build; true is accepted until 3.0 (deprecated).')
                                        ->defaultNull()
                                        ->setDeprecated('nowo-tech/chat-kit-bundle', '2.0', 'The "%path%.%node%" option has no effect since 2.0 (the private entity manager is the only mode); remove it.')
                                    ->end()
                                ->end()
                            ->end()
                            ->arrayNode('digest')
                                ->info('Email of the conversations still unread a while after a message (needs Messenger and a ChatDigestSenderInterface).')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->booleanNode('enabled')->defaultFalse()->end()
                                    ->integerNode('delay_minutes')->defaultValue(15)->min(1)->end()
                                    ->integerNode('interval_minutes')
                                        ->info('At most one email per user in this window.')
                                        ->defaultValue(60)->min(1)
                                    ->end()
                                ->end()
                            ->end()
                            ->arrayNode('web_ui')
                                ->info('UiKit page contract (REQ-UI-003) of the full-page chat (/chat).')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->scalarNode('layout_template')
                                        ->info('Layout the chat page extends; null (default) = nowo_ui_kit.layouts.admin. It must render the UiKit canonical blocks.')
                                        ->defaultNull()
                                    ->end()
                                    ->booleanNode('assets')
                                        ->info('1.21: false = the chat page leaves out the nowo-chat.css and nowo-chat.js tags (the host bundles them).')
                                        ->defaultTrue()
                                    ->end()
                                    ->scalarNode('channels_url')
                                        ->info('1.24: host page to browse or create channels; when set, the dock\'s "New message" picker links to it. A path ("/chat/channels") or an absolute http(s) URL; null (default) = no link.')
                                        ->defaultNull()
                                        ->validate()
                                            ->ifTrue(static fn (mixed $url): bool => $url !== null && (!is_string($url) || preg_match(self::CHANNELS_URL_PATTERN, $url) !== 1))
                                            ->thenInvalid('web_ui.channels_url must be a path starting with a single "/" or an absolute http(s) URL, got %s.')
                                        ->end()
                                    ->end()
                                    ->booleanNode('message_context_menu')
                                        ->info('1.33: right-click, Shift+F10, the ContextMenu key or a long press on a message opens the items of its "More actions" kebab (UiKit 2.54 context menu). null (default) = follow UiKit\'s theme flag nowo_ui_kit.theme.context_menus (the host loads the runtime through its scripts partial); true = always on (the dock loads UiKit\'s js/nowo-ui-context-menu.js itself unless the page has it); false = always off.')
                                        ->defaultNull()
                                    ->end()
                                    ->arrayNode('page')
                                        ->addDefaultsIfNotSet()
                                        ->children()
                                            ->booleanNode('full_height')
                                                ->info('1.21: true = the chat page fills the host content area (class nowo-chat-page--fill).')
                                                ->defaultFalse()
                                            ->end()
                                            ->booleanNode('open_recent')
                                                ->info('1.25: true = /chat (no conversation in the address) opens the most recent conversation beside the list on wide screens; false (default) = "Pick a conversation". Needs JavaScript.')
                                                ->defaultFalse()
                                            ->end()
                                            ->arrayNode('empty_state')
                                                ->info('2.26: an empty state instead of a blank area — the thread column of the full-page chat while no conversation is open, and the conversation list while there is none. Off (default): "Pick a conversation" and the 2.25 list text.')
                                                ->addDefaultsIfNotSet()
                                                ->children()
                                                    ->booleanNode('enabled')->defaultFalse()->end()
                                                    ->scalarNode('image')
                                                        ->info('Picture above the title: a path ("/images/chat-empty.svg") or an absolute http(s) URL; null (default) = none. Decorative (empty alt).')
                                                        ->defaultNull()
                                                        ->validate()
                                                            ->ifTrue(static fn (mixed $url): bool => $url !== null && (!is_string($url) || preg_match(self::CHANNELS_URL_PATTERN, $url) !== 1))
                                                            ->thenInvalid('web_ui.page.empty_state.image must be a path starting with a single "/" or an absolute http(s) URL, got %s.')
                                                        ->end()
                                                    ->end()
                                                    ->scalarNode('title')
                                                        ->info('Translation key of the title (NowoChatKitBundle domain, or a plain text).')
                                                        ->defaultValue('chat.empty_state_title')
                                                        ->cannotBeEmpty()
                                                    ->end()
                                                    ->scalarNode('line')
                                                        ->info('Translation key of the line under the title; null = no line.')
                                                        ->defaultValue('chat.empty_state_line')
                                                    ->end()
                                                    ->arrayNode('actions')
                                                        ->info('Built-in actions offered under the line (' . implode(', ', ChatSidebarAction::BUILT_IN_KINDS) . '), each only to a viewer the bundle would offer it to. new_group has no effect until group conversations exist (logged at container build).')
                                                        ->enumPrototype()->values(ChatSidebarAction::BUILT_IN_KINDS)->end()
                                                        ->defaultValue([])
                                                    ->end()
                                                ->end()
                                            ->end()
                                        ->end()
                                    ->end()
                                    ->arrayNode('list')
                                        ->info('2.26: the conversation list header and filter.')
                                        ->addDefaultsIfNotSet()
                                        ->children()
                                            ->booleanNode('header_channel_actions')
                                                ->info('2.26: false = the list header leaves out its *Explore channels* / *Create channel* buttons (a host section carries the built-in actions instead; ?browse=channels and ?new=channel still open the dialogs). true (default) = as 2.25.')
                                                ->defaultTrue()
                                            ->end()
                                            ->enumNode('filter_control')
                                                ->info('2.26: chips (default, as 2.25) or select — one labelled select (All, Unread, Mentions, Projects, Support, Closed), an icon-only clear button while a filter is set and the search with its own label; on phones (<= 768px) the select goes into a bottom sheet ("Filters (n)").')
                                                ->values(['chips', 'select'])
                                                ->defaultValue('chips')
                                            ->end()
                                            ->scalarNode('filter_label')
                                                ->info('2.26: translation key (or plain text) of the select\'s label with filter_control: select.')
                                                ->defaultValue('chat.filter_show')
                                                ->cannotBeEmpty()
                                            ->end()
                                            ->scalarNode('filter_icon')
                                                ->info('2.26: dock icon name of the phone "Filters" button and of the Explore filter toggle.')
                                                ->defaultValue('filter')
                                                ->cannotBeEmpty()
                                            ->end()
                                            ->scalarNode('clear_icon')
                                                ->info('2.26: dock icon name of the icon-only clear buttons.')
                                                ->defaultValue('close')
                                                ->cannotBeEmpty()
                                            ->end()
                                        ->end()
                                    ->end()
                                    ->arrayNode('sidebar')
                                        ->info('2.26: the grouped sidebar (1.25).')
                                        ->addDefaultsIfNotSet()
                                        ->children()
                                            ->enumNode('state_storage')
                                                ->info('2.26: where the folded sections and the Recent / Unread choice live: device (default, the browser\'s localStorage, as 2.25) or person (stored with the person\'s chat preferences, GET/PATCH …/api/sidebar[/state]; localStorage only as the first-paint cache).')
                                                ->values([ChatSidebar::STATE_DEVICE, ChatSidebar::STATE_PERSON])
                                                ->defaultValue(ChatSidebar::STATE_DEVICE)
                                            ->end()
                                            ->booleanNode('section_counts')
                                                ->info('2.26: true = each section header shows the number of unread conversations among its rows (muted ones left out) and a mention marker, folded or not; false (default) = the 2.25 badge on folded headers only.')
                                                ->defaultFalse()
                                            ->end()
                                            ->arrayNode('conversations_actions')
                                                ->info('2.26: built-in actions of the bundle\'s "Direct messages and groups" section (' . implode(', ', ChatSidebarAction::BUILT_IN_KINDS) . '), e.g. [new_message, create_channel]; [] (default) = none. new_group has no effect until group conversations exist (logged at container build).')
                                                ->enumPrototype()->values(ChatSidebarAction::BUILT_IN_KINDS)->end()
                                                ->defaultValue([])
                                            ->end()
                                        ->end()
                                    ->end()
                                    ->arrayNode('explore')
                                        ->info('2.26: the *Explore channels* dialog.')
                                        ->addDefaultsIfNotSet()
                                        ->children()
                                            ->booleanNode('filter_bar')
                                                ->info('2.26: true = a wide dialog with a filter bar — the search with its own label, an Account select when the person may explore more than one scope (labels from ChatChannelScopeLabelInterface), Include archived, icon-only filter / clear — and pages of 25; false (default) = the 2.21 dialog.')
                                                ->defaultFalse()
                                            ->end()
                                        ->end()
                                    ->end()
                                    ->arrayNode('dock')
                                        ->info('1.25: the floating dock\'s conversation list.')
                                        ->addDefaultsIfNotSet()
                                        ->children()
                                            ->booleanNode('sidebar_sections')
                                                ->info('1.25: true = the dock lists conversations in the grouped sidebar of the full-page chat (Recent / Unread, the host sections of ChatSidebarSectionProviderInterface, Direct messages and groups); false (default) = the 1.24 list.')
                                                ->defaultFalse()
                                            ->end()
                                            ->booleanNode('dialog_runtime')
                                                ->info('1.26: true = the dock loads UiKit\'s remote-dialog runtime (js/nowo-ui-dialog.js, UiKit asset package) itself, so the sidebar actions (Browse / Create channel…) open as dialogs on every page; skipped when the page already has it. false (default) = the host layout loads it (UiKit document layout or its `scripts` partial).')
                                                ->defaultFalse()
                                            ->end()
                                        ->end()
                                    ->end()
                                    ->arrayNode('templates')
                                        ->addDefaultsIfNotSet()
                                        ->children()
                                            ->scalarNode('page')
                                                ->info('Template of the chat page (a host template that extends @!NowoChatKitBundle/page.html.twig and overrides one block).')
                                                ->defaultValue(self::PAGE_TEMPLATE)
                                                ->cannotBeEmpty()
                                            ->end()
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                            ->scalarNode('cache_pool')
                                ->info('PSR-6 pool for presence and recipient lists (shared between workers, e.g. Redis).')
                                ->defaultValue('cache.app')
                                ->cannotBeEmpty()
                            ->end()
                            ->arrayNode('reactions')
                                ->info('Emojis offered as message reactions.')
                                ->scalarPrototype()->end()
                                ->defaultValue(['👍', '❤️', '😂', '😮', '😢', '🎉'])
                            ->end()
                            ->booleanNode('reaction_skin_tones')
                                ->info('2.50 (CK-REACTION-TONES): also accept an accepted emoji whose base takes a skin tone followed by exactly one Fitzpatrick modifier (U+1F3FB–U+1F3FF, the base without VS16); the dock picker offers the tones. Applies to the web, client API, MCP and import reactions. Off: only the list, as before.')
                                ->defaultFalse()
                            ->end()
                            ->enumNode('icon_set')
                                ->info('ux_icon: Symfony UX Icons with the "icons" map (default); svg_inline: the built-in SVG only.')
                                ->values(['ux_icon', 'svg_inline'])
                                ->defaultValue('ux_icon')
                            ->end()
                            ->arrayNode('icons')
                                ->info('UX Icons name per dock icon (merged over the Tabler defaults). An icon UX Icons cannot render falls back to the built-in SVG.')
                                ->useAttributeAsKey('name')
                                ->scalarPrototype()->end()
                                ->defaultValue(self::DEFAULT_ICONS)
                            ->end()
                            ->integerNode('presence_ttl')
                                ->info('Seconds a heartbeat keeps a user online.')
                                ->defaultValue(90)
                                ->min(30)
                            ->end()
                            ->integerNode('auto_reply_interval_hours')
                                ->info('At most one automatic reply per conversation and person in this many hours (1.11).')
                                ->defaultValue(4)
                                ->min(1)
                            ->end()
                            ->integerNode('max_pins')
                                ->info('Pinned messages per conversation (1.10).')
                                ->defaultValue(20)
                                ->min(1)
                            ->end()
                            ->integerNode('auto_away_minutes')
                                ->info('Minutes without keyboard or pointer input (in every tab) before an available user shows as away. 0 = never.')
                                ->defaultValue(10)
                                ->min(0)
                            ->end()
                            ->arrayNode('dock')
                                ->info('1.17: how the floating dock reacts while the page shows a modal overlay (nowo:overlay-open / -close events, html[data-nowo-overlay]).')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->enumNode('overlay')
                                        ->info('hide: invisible and inert; inert: painted but inert; none: 1.16 behaviour.')
                                        ->values(self::DOCK_OVERLAY_MODES)
                                        ->defaultValue('hide')
                                    ->end()
                                    ->booleanNode('watch_aria_modal')
                                        ->info('Also suppress the dock while a modal <dialog> or a visible [aria-modal="true"] element is open outside it (MutationObserver).')
                                        ->defaultFalse()
                                    ->end()
                                    ->booleanNode('secret_handoff')
                                        ->info('2.7 (D-20261126-11): the secret warning of nowo-chat:before-send may offer "Send as a secret", handing the draft to the host in the browser (nowo-chat:secret-handoff) when the host also answers the nowo-chat:secret-handoff-probe event. false: as in 2.6.')
                                        ->defaultFalse()
                                    ->end()
                                ->end()
                            ->end()
                            ->append($this->attachmentsNode())
                            ->append($this->linksNode())
                            ->append($this->unfurlsNode())
                            ->append($this->clientApiNode())
                            ->append($this->searchNode())
                            ->append($this->searchKitNode())
                            ->append($this->messageMenuNode())
                            ->append($this->statusPresetsNode())
                            ->append($this->supportNode())
                            ->append($this->botsNode())
                            ->append($this->channelsNode())
                            ->append($this->importNode())
                            ->arrayNode('limits')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->integerNode('send_per_minute')->defaultValue(30)->min(1)->end()
                                    ->integerNode('actions_per_minute')->defaultValue(240)->min(1)->end()
                                    ->integerNode('typing_per_minute')->defaultValue(30)->min(1)->end()
                                    ->integerNode('reads_per_minute')->defaultValue(600)->min(1)->end()
                                    ->integerNode('references_per_minute')
                                        ->info('#reference searches (command menu and picker) per user and minute.')
                                        ->defaultValue(120)->min(1)
                                    ->end()
                                    ->integerNode('buzz_interval_seconds')
                                        ->info('Minimum seconds between two buzzes in the same conversation.')
                                        ->defaultValue(15)->min(1)
                                    ->end()
                                    ->integerNode('buzz_per_minute')->defaultValue(10)->min(1)->end()
                                    ->integerNode('searches_per_minute')
                                        ->info('1.37: message searches per user and minute: the page and the API share one budget (2.31: and every client API token of the person, GET search/messages), the SearchKit palette has its own of the same size (one token per palette call since 1.38).')
                                        ->defaultValue(30)->min(3)
                                    ->end()
                                    ->integerNode('mention_all_per_hour')
                                        ->info('1.24: @channel / @here mentions per writer and hour, when the channel provider allows them (ChatChannelMentionPolicyInterface); over the limit the message is sent without the group mention.')
                                        ->defaultValue(6)->min(1)
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        // 2.25 (spec 011): the import writes ChatKit-owned channels only.
                        ->validate()
                            ->ifTrue(static fn (array $profile): bool => $profile['import']['enabled'] === true && $profile['channels']['enabled'] !== true)
                            ->thenInvalid('import.enabled needs channels.enabled (imported history goes into ChatKit-owned channels).')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => !array_key_exists($config['default_profile'], $config['profiles']))
                ->thenInvalid('nowo_chat_kit.default_profile must reference a key defined under nowo_chat_kit.profiles.')
            ->end();

        return $treeBuilder;
    }

    /**
     * `attachments` (2.7, spec 259 block B): files in messages through nowo-tech/storage-kit-bundle ^2.2, with a
     * mandatory host scan. Off by default; on needs a scanner, StorageKit and symfony/messenger (the build fails without).
     */
    private function attachmentsNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('attachments'))->getRootNode();
        $node
            ->info('2.7: file attachments (StorageKit, mandatory scan, quarantine until clean, signed downloads). See docs/USAGE.md, "Attachments".')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->scalarNode('scanner')
                    ->info('Service id of a Nowo\\ChatKitBundle\\Contract\\ChatAttachmentScannerInterface. Required with enabled (fail-closed scan).')
                    ->defaultNull()
                ->end()
                ->scalarNode('policy')
                    ->info('FR-010: service id of a Nowo\\ChatKitBundle\\Contract\\ChatAttachmentPolicyInterface (may this person attach here; deny unless it allows). null: whoever may write may attach.')
                    ->defaultNull()
                ->end()
                ->scalarNode('scope_resolver')
                    ->info('Service id of a Nowo\\ChatKitBundle\\Contract\\ChatAttachmentScopeResolverInterface (bucket scope and owner of a conversation). null: the instance bucket.')
                    ->defaultNull()
                ->end()
                ->scalarNode('storage')
                    ->info('2.12: service id of a Nowo\\ChatKitBundle\\Contract\\ChatAttachmentStorageInterface (the host keeps the bytes in its own storage; StorageKit is then not needed). null: StorageKit. The scan stays mandatory either way.')
                    ->defaultNull()
                ->end()
                ->arrayNode('previews')
                    ->info('2.12: previews of clean files in messages (signed per reader, framed in a sandbox). See docs/USAGE.md, "Attachment previews".')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('provider')
                            ->info('Service id of a Nowo\\ChatKitBundle\\Contract\\ChatAttachmentPreviewProviderInterface (the host draws PDF pages, images, tables, text). null: built-in image thumbnails only.')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('builtin_images')->info('Images without a host preview show inline from the signed original (lazy, with a lightbox). false: a file card.')->defaultTrue()->end()
                        ->integerNode('url_ttl_seconds')->info('Lifetime of a signed preview URL (bound to the reader and the file).')->defaultValue(120)->min(30)->max(600)->end()
                    ->end()
                ->end()
                ->booleanNode('files_tab')->info('2.12: the "Files and links" tab of a conversation (and its client API routes).')->defaultTrue()->end()
                ->integerNode('max_bytes')
                    ->info('Largest file (bytes); also capped by PHP upload_max_filesize / post_max_size and StorageKit upload.files.max_bytes. Per instance: %env(int:…)%.')
                    ->defaultValue(ChatAttachmentOptions::DEFAULT_MAX_BYTES)->min(1)->max(ChatAttachmentOptions::CEILING)
                ->end()
                ->integerNode('max_per_message')->defaultValue(10)->min(1)->max(20)->end()
                ->integerNode('max_pending_per_user')->info('Drafts (uploaded, not sent) per person.')->defaultValue(20)->min(1)->max(200)->end()
                ->integerNode('pending_ttl_hours')->info('Unsent drafts are removed by nowo:chat:attachments:sweep after this.')->defaultValue(24)->min(1)->max(720)->end()
                ->arrayNode('types')
                    ->info('Groups of allowed files: ' . implode(', ', ChatAttachmentTypes::GROUPS) . ' (archive is opt-in; SVG / HTML pages / executables are never in a group).')
                    ->scalarPrototype()
                        ->validate()
                            ->ifNotInArray(ChatAttachmentTypes::GROUPS)
                            ->thenInvalid('Unknown attachment type group %s.')
                        ->end()
                    ->end()
                    ->defaultValue(ChatAttachmentTypes::DEFAULT_GROUPS)
                ->end()
                ->arrayNode('extra_types')
                    ->info('Extra extensions (kind "other", always a download): extension => media type; the sniffed type must equal it.')
                    ->useAttributeAsKey('extension')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('scan')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('timeout_seconds')->info('What the scanner is asked to answer within (it runs in a Messenger worker).')->defaultValue(60)->min(1)->max(600)->end()
                        ->integerNode('lease_seconds')->info('How long one worker owns a file\'s scan; must exceed timeout_seconds.')->defaultValue(300)->min(30)->max(3600)->end()
                        ->integerNode('max_attempts')->info('Scan attempts before the file is "failed" (never served).')->defaultValue(5)->min(1)->max(20)->end()
                        ->enumNode('unscannable')->info('block (default, Q-259-12) or allow files the engine cannot inspect.')->values(['block', 'allow'])->defaultValue('block')->end()
                        ->integerNode('alert_after_seconds')->info('Waiting time that makes the sweep dispatch ChatAttachmentScanOverdueEvent (QB-259-2: 5 minutes).')->defaultValue(300)->min(60)->end()
                    ->end()
                ->end()
                ->arrayNode('download')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('url_ttl_seconds')->info('Lifetime of a signed download URL.')->defaultValue(300)->min(30)->max(3600)->end()
                        ->booleanNode('bind_session')->info('Web URLs also need the signed-in reader\'s session (Q-259-5 A).')->defaultTrue()->end()
                        ->integerNode('storage_ttl_seconds')->info('Lifetime of the bucket URL StorageKit pre-signs behind a download.')->defaultValue(60)->min(10)->max(300)->end()
                    ->end()
                ->end()
                ->booleanNode('audit_downloads')->info('Dispatch ChatAttachmentDownloadedEvent on every download.')->defaultFalse()->end()
                ->arrayNode('limits')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('uploads_per_minute')->defaultValue(20)->min(1)->end()
                        ->integerNode('upload_bytes_per_hour')->defaultValue(524_288_000)->min(1_048_576)->end()
                        ->integerNode('downloads_per_minute')->defaultValue(600)->min(1)->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['enabled'] === true && !is_string($config['scanner']))
                ->thenInvalid('attachments.enabled needs attachments.scanner: the scan is mandatory (fail-closed). See docs/USAGE.md, "Attachments".')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['scan']['lease_seconds'] <= $config['scan']['timeout_seconds'])
                ->thenInvalid('attachments.scan.lease_seconds must be larger than attachments.scan.timeout_seconds.')
            ->end();

        return $node;
    }

    /**
     * `bots` (2.16, Beacon spec 275): the bot identities that may post typed cards through ChatBotCardsInterface, each
     * with the card types it may post (bot-only: no person may share them).
     */
    private function botsNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('bots'))->getRootNode();
        $node
            ->info('2.16: bots that post typed cards (ChatBotCardsInterface), by key: a display name, an optional same-origin avatar path and the card types each may post. Those types are bot-only (no person may share them). See docs/USAGE.md, "Bot cards".')
            ->useAttributeAsKey('key')
            ->validate()
                ->ifTrue(static fn (array $bots): bool => array_filter(array_keys($bots), static fn (int|string $key): bool => preg_match(ChatCardText::KEY_PATTERN, (string) $key) !== 1) !== [])
                ->thenInvalid('nowo_chat_kit.bots: a bot key is lowercase letters, digits, "_" or "-", starting with a letter, at most 32 characters.')
            ->end()
            ->arrayPrototype()
                ->children()
                    ->scalarNode('name')->info('Display name, shown with the "Bot" badge (a ChatBotIdentityProviderInterface may rename it per conversation).')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('avatar_url')
                        ->info('Same-origin path of the avatar image (starting with one "/"); null shows the initial.')
                        ->defaultNull()
                        ->validate()
                            ->ifTrue(static fn (mixed $url): bool => $url !== null && (!is_string($url) || !ChatCardText::isPath($url)))
                            ->thenInvalid('nowo_chat_kit.bots.*.avatar_url must be a same-origin path (starting with one "/").')
                        ->end()
                    ->end()
                    ->arrayNode('card_types')
                        ->info('Card types (ChatCardProviderInterface::key()) the bot may post; people may never share them.')
                        ->isRequired()
                        ->requiresAtLeastOneElement()
                        ->scalarPrototype()
                            ->validate()
                                ->ifTrue(static fn (mixed $type): bool => !is_string($type) || preg_match(ChatCardText::KEY_PATTERN, $type) !== 1)
                                ->thenInvalid('nowo_chat_kit.bots.*.card_types: a card type key is lowercase letters, digits, "_" or "-", starting with a letter, at most 32 characters.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    /**
     * `unfurls` (2.12, spec 008): Open Graph cards of external links, fetched by the host (ChatKit never fetches a URL).
     * Off by default; on needs a fetcher and symfony/messenger (the fetch runs in a worker after the commit).
     */
    private function unfurlsNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('unfurls'))->getRootNode();
        $node
            ->info('2.12: link unfurls (Open Graph cards of external links) through the host\'s fetcher and its outbound URL guard. See docs/USAGE.md, "Link unfurls".')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->scalarNode('fetcher')
                    ->info('Service id of a Nowo\\ChatKitBundle\\Contract\\ChatLinkUnfurlFetcherInterface. Required with enabled.')
                    ->defaultNull()
                ->end()
                ->integerNode('max_per_message')->info('Links of one message that get a card (the first ones).')->defaultValue(3)->min(1)->max(5)->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['enabled'] === true && !is_string($config['fetcher']))
                ->thenInvalid('unfurls.enabled needs unfurls.fetcher: ChatKit never fetches a URL itself. See docs/USAGE.md, "Link unfurls".')
            ->end();

        return $node;
    }

    /**
     * `client_api` (2.4): the versioned, stateless client API for native clients (`<prefix>/chat/v1`). Off until a
     * principal resolver is configured.
     */
    private function clientApiNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('client_api'))->getRootNode();
        $node
            ->info('2.4: the client API v1 for native clients (Bearer tokens of the host). Off while principal_resolver is null. See docs/API.md.')
            ->addDefaultsIfNotSet()
            ->children()
                ->scalarNode('principal_resolver')
                    ->info('Service id of a Nowo\\ChatKitBundle\\Contract\\ChatClientPrincipalResolverInterface (the host\'s token lookup). null: the API is off (no route).')
                    ->defaultNull()
                ->end()
                ->scalarNode('context_policy')
                    ->info('Service id of a Nowo\\ChatKitBundle\\Contract\\ChatClientContextPolicyInterface: the tenant named per request in the context header, checked on every request. null: the token\'s own context only.')
                    ->defaultNull()
                ->end()
                ->scalarNode('feature_policy')
                    ->info('2.38: service id of a Nowo\\ChatKitBundle\\Contract\\ChatClientFeaturePolicyInterface: the client API features and conversation kinds a person may use in a context (asked once per request; a feature it does not allow answers 403 feature_unavailable, a kind it does not allow is left out of the lists; a policy that throws refuses the request). null: every feature and every kind (AllowAllChatClientFeaturePolicy). See docs/API.md, "Client feature policy".')
                    ->defaultNull()
                ->end()
                ->scalarNode('web_context_resolver')
                    ->info('2.24: service id of a Nowo\\ChatKitBundle\\Contract\\ChatWebContextResolverInterface: the context the signed-in person chose in the host\'s header narrows the web chat lists (sidebar rows, conversation list, Explore, channelRefsFor()) with context_policy. null: no filter. Needs context_policy.')
                    ->defaultNull()
                ->end()
                ->scalarNode('token_revoker')
                    ->info('2.4.1: service id of a Nowo\\ChatKitBundle\\Contract\\ChatClientTokenRevokerInterface: POST <prefix>/chat/v1/logout revokes the presented token (only it). null: logout still answers 204, but only the client forgets the token (me.features.serverLogout false).')
                    ->defaultNull()
                ->end()
                ->booleanNode('writes')
                    ->info('2.5: the write routes (send, thread reply, reactions, edit and delete of one\'s own message) for tokens holding chat:write. false: they answer 404 and me.features.send is false, whatever scopes a token holds.')
                    ->defaultFalse()
                ->end()
                ->enumNode('contacts')
                    ->info('2.28: GET contacts (search people) and POST direct (open a direct conversation; also needs writes). null: on with a context_policy, off without one. In a context both also need a service aliased to Nowo\\ChatKitBundle\\Contract\\ChatContextDirectoryInterface. Off: they answer 404, me.features.contacts and openDirect are false.')
                    ->values([null, true, false])
                    ->defaultNull()
                ->end()
                ->booleanNode('card_actions')
                    ->info('2.30: the card action routes of the client API (run a post or select action of a typed card, the options of a select). Off by default: turn it on once every ChatCardActionHandlerInterface works without the web session (ChatCardScope::$api is true and $contextKey names the request\'s context; null without a context policy and a token not bound to one: a tenant-scoped handler must then refuse). Off, or without client_api.writes, or for a token without chat:write: they answer 404, me.features.cardActions is false and the client API lists no post or select action.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('host_entries')
                    ->info('2.35: GET <prefix>/chat/v1/conversations/{uuid}/host-entries lists the host\'s composer actions and message menu slots (ChatComposerActionProviderInterface, ChatMessageMenuSlotProviderInterface) with the host page each one opens. Off by default: turn it on once every such provider answers without the web session (ChatComposerScope::$api is true and $contextKey names the request\'s context; null without a context policy and a token not bound to one: a tenant-scoped provider must then offer nothing). Off: the route answers 404 and me.features.hostEntries is false. The 2.6 composerActions of GET conversations/{uuid} do not depend on it.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('link_previews')
                    ->info('2.35: GET <prefix>/chat/v1/link-previews asks the host\'s ChatLinkPreviewProviderInterface about up to 10 URLs a client names (the composer\'s links while writing). Off by default: turn it on once the provider answers without the web session (it gets the person and the URLs only: no context, no organisation open in a browser). A provider that throws there answers no previews (logged). Off: the route answers 404 and me.features.linkPreviews is false. The dock and the 2.4 message previews do not depend on it.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('support')
                    ->info('2.36: the person\'s own support tickets through the client API (GET support/topics, GET support/tickets, POST support, POST support/{uuid}/topic, /resume, /status: open support, choose the draft\'s topic, continue or reopen one\'s own ticket). Off by default: turn it on once the support topic provider (ChatSupportTopicProviderInterface), the directory resolving a topic\'s default assignee and your listeners of the ticket events (SupportTicketCreatedEvent, SupportTicketAssignedEvent, SupportTicketStatusChangedEvent, SupportTicketReopenedEvent, ChatSupportStatusChangedEvent) work without the web session. Off: the routes answer 404 and me.features.support is false. The agents\' inbox is not part of it.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('support_agents')
                    ->info('2.37: the support agents\' inbox through the client API (GET support/inbox, GET support/inbox/{uuid}, GET support/agents, POST support/inbox/{uuid}/status, /assign, /topic: the inbox, an agent\'s status, assignment and topic changes of other people\'s tickets). Needs client_api.support. Off by default: the widest power of the client API. Turn it on once your listeners of the ticket events work without the web session (they get a ChatSupportScope with api: true), and grant the token scope chat:support only to tokens approved for answering support. Off: the routes answer 404 and me.features.supportInbox is false.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('agent_tickets_need_support')
                    ->info('2.37: other people\'s support conversations (tickets and intake drafts) need the token scope chat:support on every client API route (lists, search, mentions, a conversation and its messages, threads, files, reactions, sends and edits, forwards). Off by default in 2.x (the web\'s rule: a support agent\'s chat:read token reads every ticket, chat:write posts in them); on, a support agent\'s token without chat:support is a requester like any other: other people\'s tickets are left out of its lists and counts and their uuids answer the audited 404, the person\'s own tickets stay reachable. Needs realtime_events: ids (the build fails with full: the realtime topic is the person\'s, whatever the token\'s scopes). Recommended on; the default becomes true in 3.0.')
                    ->defaultFalse()
                ->end()
                ->scalarNode('prefix')
                    ->info('Path the API is mounted under (the API answers at <prefix>/chat/v1). Exposed as %nowo_chat_kit.client_api.v1_path_prefix% for security.yaml.')
                    ->defaultValue('/api')
                    ->validate()
                        ->ifTrue(static fn (mixed $value): bool => !is_string($value) || preg_match(self::CLIENT_API_PREFIX_PATTERN, $value) !== 1)
                        ->thenInvalid('client_api.prefix must be empty or a path such as /api, without a trailing slash.')
                    ->end()
                ->end()
                ->scalarNode('context_header')
                    ->info('Request header naming the tenant (Beacon: X-Beacon-Context).')
                    ->defaultValue('X-Chat-Context')
                    ->validate()
                        ->ifTrue(static fn (mixed $value): bool => !is_string($value) || preg_match(self::HEADER_NAME_PATTERN, $value) !== 1)
                        ->thenInvalid('client_api.context_header must be an HTTP header name such as X-Chat-Context.')
                    ->end()
                ->end()
                ->arrayNode('limits')
                    ->info('Budgets of the client API, on top of the person\'s own budgets shared with the web UI (limits.reads_per_minute, limits.actions_per_minute).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('per_ip_per_minute')->defaultValue(300)->min(1)->info('Requests per client IP (IPv6: per /64) and minute, checked before the token.')->end()
                        ->integerNode('per_token_per_minute')->defaultValue(60)->min(1)->info('Requests per token and minute.')->end()
                        ->integerNode('writes_per_token_per_minute')->defaultValue(30)->min(1)->info('2.5: write requests per token and minute (on top of per_token_per_minute and the person\'s send and action budgets).')->end()
                        ->integerNode('previews_per_person_per_minute')->defaultValue(60)->min(1)->info('2.11: notification previews per person and minute (instead of the person\'s read budget).')->end()
                        ->integerNode('presence_per_token_per_minute')->defaultValue(5)->min(1)->info('2.11: desktop heartbeats with notifications true per token and minute (one a minute is expected; false is never counted).')->end()
                        ->integerNode('contacts_per_person_per_minute')->defaultValue(60)->min(1)->info('2.28: searches of people (GET contacts) per person and minute, instead of the person\'s read budget: each one may ask the access policy about 101 people.')->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['context_policy'] !== null && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.context_policy needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['feature_policy'] !== null && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.feature_policy needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['web_context_resolver'] !== null && $config['context_policy'] === null)
                ->thenInvalid('client_api.web_context_resolver needs client_api.context_policy (it places each conversation in a context).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['token_revoker'] !== null && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.token_revoker needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['writes'] === true && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.writes needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['contacts'] === true && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.contacts needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['card_actions'] === true && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.card_actions needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['host_entries'] === true && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.host_entries needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['link_previews'] === true && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.link_previews needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['support'] === true && $config['principal_resolver'] === null)
                ->thenInvalid('client_api.support needs client_api.principal_resolver (the API is off without it).')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['support_agents'] === true && $config['support'] !== true)
                ->thenInvalid('client_api.support_agents needs client_api.support (the agents\' inbox comes with the requesters\' routes).')
            ->end();

        return $node;
    }

    /**
     * `status_presets` (1.12): the suggested custom statuses — `quick` buttons and the `more` drop-down (groups).
     */
    private function statusPresetsNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('status_presets'))->getRootNode();
        $node
            ->info('Suggested custom statuses of the status menu: "quick" one-click buttons and the "more" drop-down (groups). A list you set replaces the default one.')
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('quick')
                    ->info('One-click buttons: emoji, label (translation key of the NowoChatKitBundle domain, or a text) and clear_after.')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('emoji')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->enumNode('clear_after')->values(ChatUserSettings::CLEAR_AFTER)->defaultValue('never')->end()
                        ->end()
                    ->end()
                    ->defaultValue(self::DEFAULT_STATUS_PRESETS['quick'])
                ->end()
                ->arrayNode('more')
                    ->info('Groups of the "More statuses" drop-down: label (translation key or text) and statuses (like "quick"). An empty list hides the drop-down.')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->arrayNode('statuses')
                                ->requiresAtLeastOneElement()
                                ->arrayPrototype()
                                    ->children()
                                        ->scalarNode('emoji')->isRequired()->cannotBeEmpty()->end()
                                        ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                                        ->enumNode('clear_after')->values(ChatUserSettings::CLEAR_AFTER)->defaultValue('never')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                    ->defaultValue(self::DEFAULT_STATUS_PRESETS['more'])
                ->end()
            ->end();

        return $node;
    }

    /**
     * `links` (1.19): pinned links per conversation, link cards in messages and the Links panel.
     */
    /**
     * 1.35 (Beacon, owner decision D-20261118-02): the richer message menu. Items that add stored data (save, message
     * info) are off by default; the others only use what the viewer already sees.
     */
    private function messageMenuNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('message_menu'))->getRootNode();
        $node
            ->info('1.35: the message menu (kebab and context menu): quick reactions, copy text, quote, mark unread, save for later, message info; 1.36: forward, threads, edit history. Every item is checked again on the server.')
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('quick_reactions')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('emojis')
                            ->info('Row of emoji at the top of the menu; [] hides the row. Each must be one of `reactions`, or of the picker catalog when `picker` is on.')
                            ->scalarPrototype()->end()
                            ->defaultValue(self::DEFAULT_QUICK_REACTIONS)
                        ->end()
                        ->booleanNode('picker')
                            ->info('"More…" opens the emoji picker; the server then accepts `reactions` plus the picker catalog (ChatEmojiCatalog), nothing else.')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('copy_text')
                    ->info('"Copy text": the plain text the viewer sees (Markdown stripped, mentions as names). Client side.')
                    ->defaultTrue()
                ->end()
                ->arrayNode('quote')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('"Quote": the message as a multi-line quote in the composer (mentions as plain names: nobody is notified).')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('max_length')
                            ->info('Characters of the quoted text, cut with "…".')
                            ->defaultValue(1000)
                            ->min(20)
                            ->max(4000)
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('mark_unread')
                    ->info('"Mark unread from here": moves the viewer\'s read marker to just before the message (other people\'s read receipts never go back).')
                    ->defaultTrue()
                ->end()
                ->arrayNode('save')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('"Save for later": per-user saved messages, the "Saved" list (GET /chat/saved and the dock). Stores data: off by default.')
                            ->defaultFalse()
                        ->end()
                        ->integerNode('max_per_user')
                            ->info('Saved messages per user; 0 = unlimited.')
                            ->defaultValue(500)
                            ->min(0)
                        ->end()
                        ->booleanNode('dock_entry')
                            ->info('A "Saved" button in the dock header (when save is enabled).')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('message_info')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('"Message info": who read the message (and when, with read_times). Stores read times: off by default.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('read_times')
                            ->info('Store and show read times (only of users who share them: the reciprocal "Share read times" preference).')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('per_person_max_members')
                            ->info('Up to this many participants the info lists people; above it, counts only.')
                            ->defaultValue(20)
                            ->min(2)
                            ->max(500)
                        ->end()
                        ->booleanNode('own_messages_only')
                            ->info('Read info on the viewer\'s own messages only; moderators (support agents) see it on every message.')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('forward')
                    ->info('1.36: "Forward": copies a text message to other conversations (or a new direct conversation).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Offer "Forward". Off by default.')
                            ->defaultFalse()
                        ->end()
                        ->integerNode('max_targets')
                            ->info('Conversations one forward may go to.')
                            ->defaultValue(5)
                            ->min(1)
                            ->max(20)
                        ->end()
                        ->booleanNode('from_support')
                            ->info('Messages of support conversations may be forwarded out (off: never).')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('threads')
                    ->info('1.36: "Reply in thread": one-level threads under a message; replies stay out of the main timeline.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Offer threads. Stores thread read state: off by default.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('broadcast')
                            ->info('2.42: "Also send to #channel": a thread reply may also show in the timeline of its channel or direct conversation (one message, not a copy). Only while threads are on.')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('edit_history')
                    ->info('1.36: edit history: the previous texts of an edited message, for its author and moderators.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Keep the previous texts. Stores data: off by default.')
                            ->defaultFalse()
                        ->end()
                        ->integerNode('max_revisions')
                            ->info('Previous texts kept per message; older ones are dropped in the same write.')
                            ->defaultValue(20)
                            ->min(1)
                            ->max(200)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('order')
                    ->info('Order of the menu items (a subset hides the others). Known: ' . implode(', ', self::MESSAGE_MENU_ITEMS) . '. 2.6: `slot:<key>` places a host slot (ChatMessageMenuSlotProviderInterface); slots not listed come last.')
                    ->scalarPrototype()->end()
                    ->defaultValue(self::MESSAGE_MENU_ITEMS)
                    ->validate()
                        ->ifTrue(static fn (array $order): bool => array_filter($order, static fn (mixed $item): bool => !in_array($item, self::MESSAGE_MENU_ITEMS, true) && (!is_string($item) || preg_match(self::MENU_SLOT_PATTERN, $item) !== 1)) !== [] || count(array_unique($order)) !== count($order))
                        ->thenInvalid('message_menu.order takes each of ' . implode(', ', self::MESSAGE_MENU_ITEMS) . ' (or `slot:<key>`) at most once, got %s.')
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $menu): bool => array_filter($menu['quick_reactions']['emojis'], static fn (mixed $emoji): bool => !is_string($emoji) || $emoji === '' || strlen($emoji) > 32) !== [])
                ->thenInvalid('message_menu.quick_reactions.emojis takes non-empty emoji of at most 32 bytes, got %s.')
            ->end();

        return $node;
    }

    /**
     * `search` (1.37): message search, a database full-text search filtered per viewer.
     */
    private function searchNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('search'))->getRootNode();
        $node
            ->info('1.37: message search (the page /chat/search, GET /chat/api/search and a dock header link), filtered to the messages each viewer may read. Build the full-text index before turning it on (UPGRADING.md, nowo:chat:search-index).')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Offer message search; off, its routes answer 404 and the dock shows no search link.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('dock_entry')
                    ->info('A search link in the dock header (with search enabled).')
                    ->defaultTrue()
                ->end()
                ->booleanNode('conversation_entry')
                    ->info('1.40: a search button in each conversation header (with search enabled): a modal over the conversation (this conversation by default, or all of the viewer\'s), a link to /chat/search without JavaScript.')
                    ->defaultTrue()
                ->end()
                ->booleanNode('fulltext')
                    ->info('Use the database full-text index (MySQL / MariaDB FULLTEXT, PostgreSQL tsvector); false: LIKE only (no index needed, slow on big tables).')
                    ->defaultTrue()
                ->end()
                ->scalarNode('postgresql_config')
                    ->info('PostgreSQL text search configuration of the index and the query ("simple": no stemming, any language). Changing it needs the index built again.')
                    ->defaultValue(ChatSearchIndex::DEFAULT_POSTGRES_CONFIG)
                    ->validate()
                        ->ifTrue(static fn (mixed $config): bool => !is_string($config) || preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $config) !== 1)
                        ->thenInvalid('search.postgresql_config takes the name of a text search configuration (lower-case letters, digits and underscores), got %s.')
                    ->end()
                ->end()
                ->integerNode('mysql_min_token_length')
                    ->info('innodb_ft_min_token_size of the MySQL / MariaDB server: shorter words are matched with LIKE.')
                    ->defaultValue(3)->min(1)->max(84)
                ->end()
                ->integerNode('min_query_length')
                    ->info('Shortest search text, in characters.')
                    ->defaultValue(2)->min(1)->max(50)
                ->end()
                ->integerNode('max_query_length')
                    ->info('Longest search text, in characters (longer text answers 400 query_too_long).')
                    ->defaultValue(200)->min(10)->max(500)
                ->end()
                ->integerNode('page_size')
                    ->info('Results per page.')
                    ->defaultValue(20)->min(1)->max(ChatMessageSearch::MAX_PAGE_SIZE)
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $search): bool => $search['min_query_length'] > $search['max_query_length'])
                ->thenInvalid('search.min_query_length cannot be greater than search.max_query_length, got %s.')
            ->end();

        return $node;
    }

    /**
     * `channels` (2.19, spec 010): channels owned by ChatKit (create, settings, archive, leave, members) next to the
     * host's ChatChannelSourceInterface channels.
     */
    private function channelsNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('channels'))->getRootNode();
        $node
            ->info('Channels: 2.18.1 create_on_list; 2.19 (spec 010) channels owned by ChatKit. Off (default): nothing changes, the two new tables stay empty.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('create_on_list')
                    ->info('2.18.1 (env-only): true (default) = the conversation lists create the missing conversation row of every channel the viewer may read (ChatChannelOpeningEvent with origin "list"), so a channel shows before its first message; false = a list writes nothing and such a channel shows once someone opens it (2.18.0 behaviour).')
                    ->defaultTrue()
                ->end()
                ->booleanNode('enabled')
                    ->info('Let people create and manage ChatKit-owned channels (needs channels.policy).')
                    ->defaultFalse()
                ->end()
                ->scalarNode('key_prefix')
                    ->info('Conversation keys starting with it are ChatKit\'s, never the host source\'s. Beacon: "channel:" (keeps its keys on import).')
                    ->defaultValue('chatkit:')
                    ->validate()
                        ->ifTrue(static fn (mixed $prefix): bool => !is_string($prefix) || preg_match('/^[a-z0-9_.-]{1,32}:$/D', $prefix) !== 1)
                        ->thenInvalid('channels.key_prefix takes 1 to 32 characters of [a-z0-9_.-] followed by ":", got %s.')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (mixed $prefix): bool => $prefix === ChatChannelKey::SHELF)
                        ->thenInvalid('channels.key_prefix %s is the prefix ChatKit uses for its hidden conversations: choose another one.')
                    ->end()
                ->end()
                ->scalarNode('policy')
                    ->info('Service id of Nowo\\ChatKitBundle\\Contract\\ChatChannelPolicyInterface (required when enabled).')
                    ->defaultNull()
                ->end()
                ->scalarNode('group_source')
                    ->info('Service id of Nowo\\ChatKitBundle\\Contract\\ChatGroupSourceInterface (optional: without it only people are members).')
                    ->defaultNull()
                ->end()
                ->scalarNode('import_source')
                    ->info('Service id of Nowo\\ChatKitBundle\\Contract\\ChatChannelImportSourceInterface (nowo:chat:channels:import).')
                    ->defaultNull()
                ->end()
                ->scalarNode('discovery_source')
                    ->info('2.21: service id of Nowo\\ChatKitBundle\\Contract\\ChatChannelDiscoveryInterface (optional: the host\'s own channels listed in Explore channels, read only, after ChatKit\'s).')
                    ->defaultNull()
                ->end()
                ->integerNode('max_rules_per_request')
                    ->info('Most people and groups added in one request (create or add members).')
                    ->defaultValue(50)->min(1)->max(500)
                ->end()
                ->integerNode('trash_days')
                    ->info('2.40: days a deleted channel stays in the trash (its admins and the scope\'s moderators may restore it) before nowo:chat:purge deletes it for good, with its messages and files.')
                    ->defaultValue(30)->min(1)->max(365)
                ->end()
                ->arrayNode('undeletable_names')
                    ->info('2.40: names of channels that can never be deleted, in every scope (compared like look-alike names: "General" protects "general"). A ChatChannelDeletePolicyInterface on channels.policy can mark more.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $channels): bool => $channels['enabled'] === true && $channels['policy'] === null)
                ->thenInvalid('channels.enabled needs channels.policy (a service implementing Nowo\\ChatKitBundle\\Contract\\ChatChannelPolicyInterface).')
            ->end();

        return $node;
    }

    /**
     * `import` (2.25, spec 011): the host-side import facade of external chat history (ChatImportInterface).
     */
    private function importNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('import'))->getRootNode();
        $node
            ->info('2.25 (spec 011): import external chat history into ChatKit-owned channels through ChatImportInterface (host code only: no HTTP route, no MCP tool). Off (default): every call throws import_disabled. Needs channels.enabled.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Turn the import facade on (needs import.policy and channels.enabled).')
                    ->defaultFalse()
                ->end()
                ->scalarNode('policy')
                    ->info('Service id of Nowo\\ChatKitBundle\\Contract\\ChatImportPolicyInterface (required when enabled; asked on every call).')
                    ->defaultNull()
                ->end()
                ->integerNode('chunk_size')
                    ->info('Most messages per importMessages() call; a larger chunk is refused (chunk_too_large).')
                    ->defaultValue(200)->min(1)->max(1000)
                ->end()
                ->integerNode('chunk_bytes')
                    ->info('Most body bytes per importMessages() call; more is refused (chunk_too_large).')
                    ->defaultValue(2097152)->min(4096)->max(16777216)
                ->end()
                ->integerNode('max_guests')
                    ->info('Most guests per upsertGuests() call.')
                    ->defaultValue(500)->min(1)->max(2000)
                ->end()
                ->integerNode('lease_seconds')
                    ->info('How long one call holds its run (a killed worker frees it after this many seconds).')
                    ->defaultValue(120)->min(10)->max(3600)
                ->end()
                ->scalarNode('replace_policy')
                    ->info('2.45: service id of Nowo\\ChatKitBundle\\Contract\\ChatHistoryReplacePolicyInterface; without it every `replace` import is refused (replace_forbidden).')
                    ->defaultNull()
                ->end()
                ->integerNode('merge_batch')
                    ->info('2.45 (Q-MG-16): most top-level messages (with their replies) one merge / replace step moves.')
                    ->defaultValue(500)->min(1)->max(5000)
                ->end()
                ->integerNode('step_budget_ms')
                    ->info('2.45 (Q-MG-16): how long one sealChannel() / advanceChannel() call runs steps (capped at half of import.lease_seconds).')
                    ->defaultValue(20000)->min(100)->max(1800000)
                ->end()
                ->integerNode('abandon_after_hours')
                    ->info('2.50 (CK-IMPORT-SWEEP): nowo:chat:import:sweep finishes a running run with no call for this many hours (its unsealed channels discarded).')
                    ->defaultValue(24)->min(1)->max(8760)
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $import): bool => $import['enabled'] === true && $import['policy'] === null)
                ->thenInvalid('import.enabled needs import.policy (a service implementing Nowo\\ChatKitBundle\\Contract\\ChatImportPolicyInterface).')
            ->end()
            ->end();

        return $node;
    }

    /**
     * `search_kit` (1.37): the optional SearchKit provider of the Ctrl/⌘+K palette.
     */
    private function searchKitNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('search_kit'))->getRootNode();
        $node
            ->info('1.37: groups of the SearchKit palette and results page (nowo-tech/search-kit-bundle ^1.10): "Messages" (1.37, needs search.enabled) and "Conversations" (1.38), with the permission rules of ChatKit\'s own pages. Both need SearchKit\'s recents revalidated or off.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Register the SearchKit groups (only when SearchKit is installed).')
                    ->defaultFalse()
                ->end()
                ->integerNode('priority')
                    ->info('Tag priority of the "Messages" group (higher groups first).')
                    ->defaultValue(30)
                ->end()
                ->arrayNode('messages')
                    ->info('1.38: the "Messages" group (group key `messages`).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Register the group (with search_kit.enabled; it answers only while search.enabled is on).')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('max_candidates')
                            ->info('Messages read and checked per search (SearchKit\'s candidate window): bounds the per-row checks, the visible total and the deepest results page.')
                            ->min(1)
                            ->max(1000)
                            ->defaultValue(100)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('channels')
                    ->info('1.38: the "Conversations" group (group key `chat_channels`): direct conversations, channels and support tickets the viewer can open, found by their name.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Register the group (with search_kit.enabled).')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('priority')
                            ->info('Tag priority of the group (higher groups first).')
                            ->defaultValue(35)
                        ->end()
                        ->integerNode('max_candidates')
                            ->info('Conversations read and checked per search (SearchKit\'s candidate window).')
                            ->min(1)
                            ->max(1000)
                            ->defaultValue(100)
                        ->end()
                        ->integerNode('direct_scan')
                            ->info('The viewer\'s newest direct conversations in which the other person\'s name is matched (the names come from the directory, not from ChatKit\'s tables); older ones are not found, and a full scan marks the total as not exact.')
                            ->min(1)
                            ->max(5000)
                            ->defaultValue(200)
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    private function linksNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('links'))->getRootNode();
        $node
            ->info('Links (1.19): pinned links under the conversation header, link cards in messages and the Links panel. Nothing is ever fetched from a link (no server-side preview).')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Offer the pinned links, the "Attach link" action and the Links panel; off, the links API answers 404 and nothing is indexed.')
                    ->defaultTrue()
                ->end()
                ->integerNode('max_pinned')
                    ->info('Pinned links per conversation.')
                    ->defaultValue(20)->min(1)->max(200)
                ->end()
                ->booleanNode('allow_http')
                    ->info('Also accept http: links (https: only by default).')
                    ->defaultFalse()
                ->end()
                ->enumNode('channel_managers')
                    ->info('Who manages the pinned links of a channel: members (every member) or admins (whom ChatLinkPolicyInterface allows; else ChatPinPolicyInterface; else nobody). Both people of a direct conversation always do; in tickets, the agents.')
                    ->values(['members', 'admins'])
                    ->defaultValue('members')
                ->end()
                ->arrayNode('providers')
                    ->info('Known providers (icon and label), matched on the hostname only (the host or a subdomain of it). A map you set replaces the default one.')
                    ->useAttributeAsKey('key')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->arrayNode('hosts')
                                ->isRequired()
                                ->requiresAtLeastOneElement()
                                ->scalarPrototype()
                                    ->validate()
                                        ->ifTrue(static fn (mixed $host): bool => !is_string($host) || preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host) !== 1)
                                        ->thenInvalid('A link provider host must be a lowercase hostname such as "teams.microsoft.com".')
                                    ->end()
                                ->end()
                            ->end()
                            ->scalarNode('icon')
                                ->info('UX Icons name of the provider (icon_set: ux_icon); null: the built-in fallback icon.')
                                ->defaultNull()
                            ->end()
                            ->scalarNode('fallback_icon')
                                ->info('Built-in dock icon when the application has no SVG for the provider (video, link …).')
                                ->defaultValue('video')
                                ->cannotBeEmpty()
                            ->end()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $providers): bool => array_filter(array_keys($providers), static fn (int|string $key): bool => $key === 'other' || preg_match('/^[a-z0-9_]{1,32}$/', (string) $key) !== 1) !== [])
                        ->thenInvalid('A link provider key may only contain 1–32 lowercase letters, digits and "_" ("other" is the filter of links without a provider).')
                    ->end()
                    ->defaultValue(self::DEFAULT_LINK_PROVIDERS)
                ->end()
            ->end();

        return $node;
    }

    /**
     * `support`: ticket numbering, the resume / read-only thresholds and the topics.
     */
    private function supportNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('support'))->getRootNode();
        $node
            ->info('Support tickets: numbering, when to ask "continue or new", when a resolved ticket turns read-only, and the topics.')
            ->addDefaultsIfNotSet()
            ->children()
                ->scalarNode('ticket_prefix')
                    ->info('Prefix of the readable ticket number (SUP-000123).')
                    ->defaultValue('SUP-')
                ->end()
                ->integerNode('ticket_digits')
                    ->info('Digits of the ticket number (zero-padded).')
                    ->defaultValue(6)->min(1)->max(12)
                ->end()
                ->integerNode('resume_after_days')
                    ->info('A user opening support whose last ticket has had no message for this many days (or is resolved) is asked "continue it or open a new one?".')
                    ->defaultValue(7)->min(1)
                ->end()
                ->integerNode('close_after_days')
                    ->info('Days after which a resolved ticket turns read-only (closed tickets are read-only at once). 0: resolved tickets never turn read-only.')
                    ->defaultValue(30)->min(0)
                ->end()
                ->booleanNode('emojis')
                    ->info('Decorative emojis (aria-hidden) before the ticket status, the topic and the assistant\'s lines; false shows text only.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('translation_domain')
                    ->info('Translation domain of the topic labels and replies below.')
                    ->defaultValue('NowoChatKitBundle')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('topics')
                    ->info('Topics offered when a ticket opens, in order. label / reply default to support.topic.<key> / support.topic_reply.<key>; reply "" posts no automatic reply.')
                    ->defaultValue(array_map(static fn (array $topic): array => $topic + ['label' => null, 'reply' => null, 'assignee' => null], self::DEFAULT_SUPPORT_TOPICS))
                    ->requiresAtLeastOneElement()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('key')
                                ->isRequired()
                                ->validate()
                                    ->ifTrue(static fn (mixed $key): bool => !is_string($key) || preg_match('/^[a-z0-9_-]{1,64}$/', $key) !== 1)
                                    ->thenInvalid('A support topic key may only contain 1–64 lowercase letters, digits, "_" and "-".')
                                ->end()
                            ->end()
                            ->scalarNode('label')->defaultNull()->end()
                            ->scalarNode('reply')->defaultNull()->end()
                            ->scalarNode('icon')->defaultNull()->end()
                            ->scalarNode('emoji')
                                ->info('Decorative emoji before the topic label (null: the built-in one of incident, billing, how_to, account and other; "": none).')
                                ->defaultNull()
                            ->end()
                            ->scalarNode('assignee')
                                ->info('Public id of the agent new tickets of this topic are assigned to.')
                                ->defaultNull()
                            ->end()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $topics): bool => count(array_unique(array_column($topics, 'key'))) !== count($topics))
                        ->thenInvalid('Support topic keys must be unique.')
                    ->end()
                ->end()
            ->end();

        return $node;
    }
}
