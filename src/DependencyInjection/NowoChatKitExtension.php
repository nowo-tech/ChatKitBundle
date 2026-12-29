<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\DependencyInjection;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentCleanup;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentDownloads;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentFileContext;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentObjects;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentOptions;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentPreviews;
use Nowo\ChatKitBundle\Attachment\ChatAttachments;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentScan;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentSigner;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentsSweepCommand;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentTypes;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentViews;
use Nowo\ChatKitBundle\Attachment\ChatSharedFiles;
use Nowo\ChatKitBundle\Attachment\Message\RemoveChatAttachmentObjects;
use Nowo\ChatKitBundle\Attachment\Message\ScanChatAttachment;
use Nowo\ChatKitBundle\Attachment\StorageKitChatAttachmentStorage;
use Nowo\ChatKitBundle\Channel\ChatChannelExplorer;
use Nowo\ChatKitBundle\Channel\ChatChannelImporter;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Channel\ChatChannelRequestMemo;
use Nowo\ChatKitBundle\Channel\ChatChannelResolver;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\ClientApi\AllowAllChatClientFeaturePolicy;
use Nowo\ChatKitBundle\ClientApi\ChatClientApiGuard;
use Nowo\ChatKitBundle\ClientApi\ChatClientApiRouteLoader;
use Nowo\ChatKitBundle\ClientApi\ChatClientFeatureGate;
use Nowo\ChatKitBundle\ClientApi\ChatWebContext;
use Nowo\ChatKitBundle\Contract\ChatAttachmentsInterface;
use Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface;
use Nowo\ChatKitBundle\Contract\ChatBotIdentityProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatCardActionHandlerInterface;
use Nowo\ChatKitBundle\Contract\ChatCardProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelSettingsLinksInterface;
use Nowo\ChatKitBundle\Contract\ChatComposerActionProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatMessageMenuSlotProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatReferenceProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatSharedFilesInterface;
use Nowo\ChatKitBundle\Contract\ChatSidebarSectionProviderInterface;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\AfterCommitEventsPass;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\PresenceCachePoolPass;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\PrivateEntityManagerPass;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\PrivateEntityManagerReferencesPass;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\UnavailableBuiltInActionsPass;
use Nowo\ChatKitBundle\Doctrine\ChatKitEntityManager;
use Nowo\ChatKitBundle\Doctrine\ChatKitManagerRegistry;
use Nowo\ChatKitBundle\Doctrine\ChatUserReferences;
use Nowo\ChatKitBundle\Doctrine\PrivateEntityManagerMiddleware;
use Nowo\ChatKitBundle\Doctrine\StringReferenceSchemaGuard;
use Nowo\ChatKitBundle\Doctrine\TablePrefixListener;
use Nowo\ChatKitBundle\Doctrine\UserReferenceListener;
use Nowo\ChatKitBundle\Event\ChatMessageDeletedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageEditedEvent;
use Nowo\ChatKitBundle\Event\ChatMessageSentEvent;
use Nowo\ChatKitBundle\Import\ChatImportChunkWriter;
use Nowo\ChatKitBundle\Import\ChatImporter;
use Nowo\ChatKitBundle\Import\ChatImportHistory;
use Nowo\ChatKitBundle\Import\ChatImportSweeper;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Model\ChatUserReferenceInterface;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Port\ChatChannelPort;
use Nowo\ChatKitBundle\RuntimeSetting\RuntimeSettingRetentionPolicyProvider;
use Nowo\ChatKitBundle\Search\ChatSearchSchemaListener;
use Nowo\ChatKitBundle\SearchKit\ChatConversationSearchDefinition;
use Nowo\ChatKitBundle\SearchKit\ChatConversationSearchProvider;
use Nowo\ChatKitBundle\SearchKit\ChatMessageSearchDefinition;
use Nowo\ChatKitBundle\SearchKit\ChatMessageSearchProvider;
use Nowo\ChatKitBundle\SearchKit\ChatSearchKitViewer;
use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Settings\ChatKitConfigRetentionPolicyProvider;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Settings\ChatKitSettingsSection;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\GuardedChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\InstanceSettingsChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\LinkUrlPolicy;
use Nowo\ChatKitBundle\Support\ChatEmojiCatalog;
use Nowo\ChatKitBundle\Support\ChatRetention;
use Nowo\ChatKitBundle\Transaction\ChatAfterCommit;
use Nowo\ChatKitBundle\Transaction\ChatAfterCommitEventDispatcher;
use Nowo\ChatKitBundle\Transaction\ChatKitTransactionRunner;
use Nowo\ChatKitBundle\Unfurl\ChatLinkUnfurls;
use Nowo\ChatKitBundle\Unfurl\Message\UnfurlChatMessageLinks;
use Nowo\ChatKitBundle\Worker\ChatRequestBoundaryListener;
use Nowo\RuntimeSettingContract\Bridge\Symfony\DependencyInjection\RuntimeSettingsConfiguration;
use Nowo\RuntimeSettingContract\Contract\Exception\InvalidRuntimeSettingId;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingDefinition;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingId;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingType;
use Nowo\RuntimeSettingContract\Contract\Validator\IntRange;
use Nowo\SearchKitBundle\Contract\SearchProviderInterface;
use Nowo\SearchKitBundle\Contract\SearchReferenceResolverInterface;
use Nowo\SearchKitBundle\Provider\Entity\EntitySearchDefinition;
use Nowo\SearchKitBundle\Provider\Entity\SearchItemContext;
use Nowo\StorageKitBundle\Context\FileContextInterface;
use Nowo\StorageKitBundle\Context\GenericFileContextInterface;
use Nowo\StorageKitBundle\Download\FileRangeDeliveryInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_column;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function class_exists;
use function explode;
use function in_array;
use function intdiv;
use function interface_exists;
use function is_a;
use function is_array;
use function is_string;
use function max;
use function min;
use function sprintf;
use function strval;

/**
 * Loads `nowo_chat_kit` configuration and registers the bundle asset package.
 *
 * Container parameters:
 * - `nowo_chat_kit.default_profile` (string)
 * - `nowo_chat_kit.profiles` (array<string, array<string, mixed>>)
 * - `nowo_chat_kit.{user_class,retention_days,realtime,push,push_url,push_icon,push_preview,cache_pool,reactions,presence_ttl,auto_away_minutes,status_presets,limits,dock,links}`
 *   and `nowo_chat_kit.links.{enabled,max_pinned,allow_http,channel_managers,providers}` (1.19)
 *   (default profile)
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class NowoChatKitExtension extends Extension implements PrependExtensionInterface
{
    /**
     * Public path created by `assets:install` for this bundle (REQ-ASSETS-004).
     */
    public const ASSET_BASE_PATH = '/bundles/nowochatkit';

    /** 2.20: the build error of `defer_side_effects_to_commit` without doctrine/dbal 4. */
    public const string AFTER_COMMIT_NEEDS_DBAL4 = 'nowo_chat_kit: "defer_side_effects_to_commit: true" needs doctrine/dbal 4 (ChatKit learns about your commits and rollbacks through a DBAL 4 middleware). Upgrade doctrine/dbal or leave the option off.';

    /**
     * 2.37 (audit ZOZ-v-L1): the build error of `client_api.agent_tickets_need_support` with `realtime_events: full` (both
     * are fixed at build time, so the pair is refused here rather than per request).
     */
    public const string AGENT_TICKETS_NEED_IDS_EVENTS = 'nowo_chat_kit: client_api.agent_tickets_need_support needs "realtime_events: ids". The realtime stream is the person\'s topic, whatever the token\'s scopes: with "full", a support agent\'s token without chat:support would still receive the bodies of new ticket messages through the hub. The web dock works with "ids". See docs/API.md, "Realtime".';

    /** 2.4 (audit ZBW-L2): the build error of a context policy with `realtime_events: full`. */
    public const string CONTEXTS_NEED_IDS_EVENTS = 'nowo_chat_kit: client_api.context_policy needs "realtime_events: ids". The realtime stream is per person, not per context: with "full", the message bodies of every context would reach the client through the hub. The web dock works with "ids". See docs/API.md, "Realtime".';

    /** 2.7: the build error of attachments without StorageKit 2.2. */
    public const string ATTACHMENTS_NEED_STORAGE_KIT = 'nowo_chat_kit: attachments.enabled needs nowo-tech/storage-kit-bundle ^2.2 (composer require nowo-tech/storage-kit-bundle:^2.2) with its bundle registered. See docs/UPGRADING.md, "To 2.7.0".';

    /** 2.12: the build error of unfurls without Messenger. */
    public const string UNFURLS_NEED_MESSENGER = 'nowo_chat_kit: unfurls.enabled needs symfony/messenger (composer require symfony/messenger) and an asynchronous transport for Nowo\\ChatKitBundle\\Unfurl\\Message\\UnfurlChatMessageLinks. See docs/USAGE.md, "Link unfurls".';

    /** 2.7: the build error of attachments without Messenger. */
    public const string ATTACHMENTS_NEED_MESSENGER = 'nowo_chat_kit: attachments.enabled needs symfony/messenger (composer require symfony/messenger) and an asynchronous transport for the scan (Nowo\\ChatKitBundle\\Attachment\\Message\\ScanChatAttachment). See docs/USAGE.md, "Attachments".';

    /** 1.32: parameter holding the `runtime.retention_days` setting id of the default profile (null: not configured). */
    public const RUNTIME_RETENTION_PARAMETER = 'nowo_chat_kit.runtime.retention_days';

    /** 1.32: the retention RuntimeSettingDefinition (tagged for the contract's registry). */
    public const RUNTIME_RETENTION_DEFINITION = 'nowo_chat_kit.runtime_setting.retention_days';

    /** 2.14: the build error of `runtime_settings.source: instance_settings` without NowoInstanceSettingsBundle. */
    public const string INSTANCE_SETTINGS_MISSING = 'nowo_chat_kit: runtime_settings.source is "instance_settings", but NowoInstanceSettingsBundle is not registered. Install nowo-tech/instance-settings-bundle (^1.25) and enable it, or use source "config".';

    /** 1.32: the bounded validator of the retention runtime setting (30..36500 days, refuse, never clamp). */
    public const RUNTIME_RETENTION_VALIDATOR = 'nowo_chat_kit.runtime_setting.retention_days.validator';

    /**
     * Registers the Doctrine mapping, maps ChatUserInterface to the configured user class and registers the
     * `nowo_chat_kit` asset package.
     *
     * @param ContainerBuilder $container The container being built
     */
    public function prepend(ContainerBuilder $container): void
    {
        /** @var array{default_profile: string, profiles: array<string, array{user_class: ?string, limits: array<string, int>, doctrine: array{user_reference: string}, client_api: array{limits: array{per_ip_per_minute: int, per_token_per_minute: int, writes_per_token_per_minute: int, previews_per_person_per_minute: int, presence_per_token_per_minute: int, contacts_per_person_per_minute: int}}, attachments: array{limits: array{uploads_per_minute: int, upload_bytes_per_hour: int, downloads_per_minute: int}}}>} $config */
        $config  = (new Processor())->processConfiguration(new Configuration(), $this->prependableConfigs($container));
        $profile = $config['profiles'][$config['default_profile']];
        $this->prependDoctrine($container, $config['default_profile'], $profile['user_class'], $profile['doctrine']['user_reference']);
        $this->prependFormKitProfile($container);

        if (!$container->hasExtension('framework')) {
            return;
        }

        $limits  = $profile['limits'];
        $limiter = static fn (int $limit, string $interval): array => ['policy' => 'sliding_window', 'limit' => $limit, 'interval' => $interval];
        $container->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'nowo_chat_send'        => $limiter($limits['send_per_minute'], '1 minute'),
                'nowo_chat_action'      => $limiter($limits['actions_per_minute'], '1 minute'),
                'nowo_chat_typing'      => $limiter($limits['typing_per_minute'], '1 minute'),
                'nowo_chat_read'        => $limiter($limits['reads_per_minute'], '1 minute'),
                'nowo_chat_reference'   => $limiter($limits['references_per_minute'], '1 minute'),
                'nowo_chat_buzz'        => $limiter(1, $limits['buzz_interval_seconds'] . ' seconds'),
                'nowo_chat_buzz_global' => $limiter($limits['buzz_per_minute'], '1 minute'),
                'nowo_chat_mention_all' => $limiter($limits['mention_all_per_hour'], '1 hour'),
                // 1.37: message searches (page, API, palette).
                'nowo_chat_search' => $limiter($limits['searches_per_minute'], '1 minute'),
                // 2.4: the client API's own budgets (per IP before the token, per token after it).
                'nowo_chat_client_ip'    => $limiter($profile['client_api']['limits']['per_ip_per_minute'], '1 minute'),
                'nowo_chat_client_token' => $limiter($profile['client_api']['limits']['per_token_per_minute'], '1 minute'),
                // 2.5: the client API's write budget per token.
                'nowo_chat_client_write' => $limiter($profile['client_api']['limits']['writes_per_token_per_minute'], '1 minute'),
                // 2.11: notification previews per person, desktop heartbeats per token.
                'nowo_chat_client_preview'  => $limiter($profile['client_api']['limits']['previews_per_person_per_minute'], '1 minute'),
                'nowo_chat_client_presence' => $limiter($profile['client_api']['limits']['presence_per_token_per_minute'], '1 minute'),
                // 2.28: people searches per person.
                'nowo_chat_client_contacts' => $limiter($profile['client_api']['limits']['contacts_per_person_per_minute'], '1 minute'),
                // 2.7 (spec 259): uploads per person (count and KiB, StorageKit does not limit its generic ports) and downloads.
                'nowo_chat_attachment_upload'   => $limiter($profile['attachments']['limits']['uploads_per_minute'], '1 minute'),
                'nowo_chat_attachment_bytes'    => $limiter(max(1, intdiv($profile['attachments']['limits']['upload_bytes_per_hour'], 1024)), '1 hour'),
                'nowo_chat_attachment_download' => $limiter($profile['attachments']['limits']['downloads_per_minute'], '1 minute'),
            ],
        ]);

        $container->prependExtensionConfig('framework', [
            'assets' => [
                'packages' => [
                    Configuration::ALIAS => [
                        'base_path' => self::ASSET_BASE_PATH,
                    ],
                ],
            ],
        ]);
    }

    /**
     * Default FormKit profile of the bundle forms: translation domain, no auto help / placeholder convention keys.
     * REQ-UI-003: no framework classes here — the UiKit form theme paints inputs through its theme slots; the dock
     * classes a type sets itself (`nowo-chat-*`, `data-part`) stay on the types.
     *
     * @return array<string, mixed>
     */
    public static function formKitProfile(): array
    {
        return [
            'alias'              => NowoChatKitBundle::FORM_KIT_PROFILE,
            'translation_domain' => NowoChatKitBundle::TRANSLATION_DOMAIN,
            'auto_help'          => false,
            'auto_placeholder'   => false,
            'defaults'           => [
                'attr'     => [],
                'row_attr' => [],
            ],
            'field_types' => [],
        ];
    }

    /**
     * Registers the FormKit profile {@see NowoChatKitBundle::FORM_KIT_PROFILE} used by every bundle form type
     * (#[FormKitConfig]). A host overrides it by defining `nowo_form_kit.profiles.chat_kit` itself (nothing is
     * prepended then). Does not change the host `default_profile`.
     */
    private function prependFormKitProfile(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('nowo_form_kit')) {
            return;
        }

        foreach ($container->getExtensionConfig('nowo_form_kit') as $config) {
            $profiles = $config['profiles'] ?? null;
            if (is_array($profiles) && array_key_exists(NowoChatKitBundle::FORM_KIT_PROFILE, $profiles)) {
                return;
            }
        }

        $container->prependExtensionConfig('nowo_form_kit', [
            'profiles' => [NowoChatKitBundle::FORM_KIT_PROFILE => self::formKitProfile()],
        ]);
    }

    /**
     * Processes the configuration and loads `Resources/config/services.php`.
     *
     * @param array<array<string, mixed>> $configs Raw `nowo_chat_kit` configs
     * @param ContainerBuilder $container The container being built
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        // No configuration at all still yields one defaulted profile (normalization only runs on given input).
        $config = $this->processConfiguration(new Configuration(), $configs === [] ? [[]] : $configs);

        $container->setParameter(Configuration::ALIAS . '.default_profile', $config['default_profile']);
        $container->setParameter(Configuration::ALIAS . '.profiles', $config['profiles']);

        $profile          = $config['profiles'][$config['default_profile']];
        $profile['icons'] = array_replace(Configuration::DEFAULT_ICONS, $profile['icons']);
        // 1.19: one dock icon per link provider (`provider_<key>`); an explicit `icons` entry wins.
        foreach ($profile['links']['providers'] as $key => $provider) {
            if ($provider['icon'] !== null) {
                $profile['icons']['provider_' . $key] ??= $provider['icon'];
            }
        }
        foreach (['user_class', 'retention_days', 'realtime', 'realtime_events', 'push', 'push_url', 'push_icon', 'push_preview', 'push_payload', 'push_desktop_dedupe', 'cache_pool', 'web_ui', 'reactions', 'icon_set', 'icons', 'presence_ttl', 'auto_away_minutes', 'status_presets', 'max_pins', 'auto_reply_interval_hours', 'limits', 'digest', 'doctrine', 'support', 'dock', 'links'] as $key) {
            $container->setParameter(Configuration::ALIAS . '.' . $key, $profile[$key]);
        }
        // 2.34: the person's typing budget, for the client API's `me.limits.typingPerMinute`.
        $container->setParameter(Configuration::ALIAS . '.limits.typing_per_minute', $profile['limits']['typing_per_minute']);
        // 1.35: the message menu; the quick reactions must be ones the server accepts.
        $accepted = ChatEmojiCatalog::accepted($profile['reactions'], $profile['message_menu']['quick_reactions']['picker']);
        foreach ($profile['message_menu']['quick_reactions']['emojis'] as $emoji) {
            if (!ChatEmojiCatalog::isAccepted($emoji, $accepted, $profile['reaction_skin_tones'])) {
                throw new InvalidConfigurationException(sprintf('nowo_chat_kit: message_menu.quick_reactions.emojis has "%s", which is neither in "reactions" nor (with quick_reactions.picker) in the picker catalog.', $emoji));
            }
        }
        // 2.50 (CK-REACTION-TONES): the skin-tone rule, and the dock picker's tone choice through the menu settings.
        $container->setParameter(Configuration::ALIAS . '.reaction_skin_tones', $profile['reaction_skin_tones']);
        $profile['message_menu']['quick_reactions']['skin_tones'] = $profile['reaction_skin_tones'];
        $container->setParameter(Configuration::ALIAS . '.message_menu', $profile['message_menu']);
        foreach ($profile['message_menu'] as $key => $value) {
            $container->setParameter(Configuration::ALIAS . '.message_menu.' . $key, $value);
        }
        $container->setParameter(Configuration::ALIAS . '.accepted_reactions', $accepted);
        // 2.18.1: whether the conversation lists create the missing channel rows.
        $container->setParameter(Configuration::ALIAS . '.channels.create_on_list', $profile['channels']['create_on_list']);
        // 1.37: message search and its optional SearchKit provider.
        foreach ($profile['search'] as $key => $value) {
            $container->setParameter(Configuration::ALIAS . '.search.' . $key, $value);
        }
        $container->setParameter(Configuration::ALIAS . '.search_kit.enabled', $profile['search_kit']['enabled']);
        $container->setParameter(Configuration::ALIAS . '.search.dock_link', $profile['search']['enabled'] === true && $profile['search']['dock_entry'] === true);
        $container->setParameter(Configuration::ALIAS . '.search.conversation_link', $profile['search']['enabled'] === true && $profile['search']['conversation_entry'] === true);

        // #references: every application service implementing the contract is a provider.
        $container->registerForAutoconfiguration(ChatReferenceProviderInterface::class)->addTag(ChatReferenceProviderInterface::TAG);
        // 1.25: sidebar sections, likewise (priority through #[AsTaggedItem] or the tag's `priority`).
        $container->registerForAutoconfiguration(ChatSidebarSectionProviderInterface::class)->addTag(ChatSidebarSectionProviderInterface::TAG);
        // 2.6 (spec 259): typed cards, composer actions and message menu slots, likewise.
        $container->registerForAutoconfiguration(ChatCardProviderInterface::class)->addTag(ChatCardProviderInterface::TAG);
        $container->registerForAutoconfiguration(ChatComposerActionProviderInterface::class)->addTag(ChatComposerActionProviderInterface::TAG);
        $container->registerForAutoconfiguration(ChatMessageMenuSlotProviderInterface::class)->addTag(ChatMessageMenuSlotProviderInterface::TAG);
        // 2.16 (Beacon spec 275): card action handlers and per-conversation bot identities, likewise.
        $container->registerForAutoconfiguration(ChatCardActionHandlerInterface::class)->addTag(ChatCardActionHandlerInterface::TAG);
        $container->registerForAutoconfiguration(ChatBotIdentityProviderInterface::class)->addTag(ChatBotIdentityProviderInterface::TAG);
        // 2.46: host links of the dock's Channel settings, likewise.
        $container->registerForAutoconfiguration(ChatChannelSettingsLinksInterface::class)->addTag(ChatChannelSettingsLinksInterface::TAG);
        $container->setParameter(Configuration::ALIAS . '.bots', $profile['bots']);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.php');
        // 2.0: the private entity manager is the only mode (a profile's `private_entity_manager: false` fails here).
        $this->registerPrivateEntityManager($container, $config['profiles'], $profile['doctrine']['entity_manager']);
        // 2.20 (CK-MCP-ORIGIN): side effects after the application's commit, and the origin badge labels.
        $this->registerAfterCommit($container, $profile['defer_side_effects_to_commit']);
        $container->setParameter(Configuration::ALIAS . '.origins.labels', $profile['origins']['labels']);
        foreach ($profile['digest'] as $key => $value) {
            $container->setParameter(Configuration::ALIAS . '.digest.' . $key, $value);
        }
        $container->setParameter(Configuration::ALIAS . '.doctrine.table_prefix', $profile['doctrine']['table_prefix']);
        $container->setParameter(Configuration::ALIAS . '.doctrine.table_name_prefix', $profile['doctrine']['table_name_prefix']);
        // 1.24: users referenced by id — the listener exists only then (the default mode costs nothing).
        $container->setParameter(Configuration::ALIAS . '.doctrine.user_reference', $profile['doctrine']['user_reference']);
        $userReference = $profile['doctrine']['user_reference'];
        if ($userReference === ChatUserReferences::RELATION) {
            $container->removeDefinition(UserReferenceListener::class);
        }
        // 1.27 (audit OJ-L1): string references only in `string` mode, and integer users never in it.
        $userClass = $profile['user_class'];
        if (is_string($userClass) && class_exists($userClass) && is_a($userClass, ChatUserReferenceInterface::class, true) !== ($userReference === ChatUserReferences::STRING)) {
            $message = $userReference === ChatUserReferences::STRING
                ? 'nowo_chat_kit: doctrine.user_reference is "string" but %s does not implement %s.'
                : 'nowo_chat_kit: %s implements %s, which needs "doctrine.user_reference: string".';

            throw new InvalidConfigurationException(sprintf($message, $userClass, ChatUserReferenceInterface::class));
        }
        if ($userReference !== ChatUserReferences::STRING) {
            $container->removeDefinition(StringReferenceSchemaGuard::class);
        }
        $this->registerSearch($container, $profile['search_kit']);
        $this->registerRuntimeRetention($container, $profile['runtime']['retention_days'] ?? null, $profile['retention_days']);
        $container->setParameter(Configuration::ALIAS . '.attachments.pending_ttl_hours', $profile['attachments']['pending_ttl_hours']);
        // 2.14: one rule for the client API's links route and `me.features.links`: links come from message text, so
        // the tab follows `links.enabled` and `attachments.files_tab`, whether attachments are on or off.
        $container->setParameter(Configuration::ALIAS . '.client_api.links_tab', $profile['links']['enabled'] && $profile['attachments']['files_tab']);
        $this->registerTableNames($container, $configs, $config['default_profile'], $profile['doctrine']);
        foreach ($profile['links'] as $key => $value) {
            $container->setParameter(Configuration::ALIAS . '.links.' . $key, $value);
        }
        $container->setParameter(Configuration::ALIAS . '.links.channel_members', $profile['links']['channel_managers'] === 'members');
        foreach ($profile['support'] as $key => $value) {
            $container->setParameter(Configuration::ALIAS . '.support.' . $key, $value);
        }
        $container->setAlias('nowo_chat_kit.cache', $profile['cache_pool']);
        // 2.11: the desktop heartbeats' pool (PresenceCachePoolPass checks it is a PSR-6 pool).
        $container->setAlias(PresenceCachePoolPass::ALIAS, $profile['presence_cache_pool'] ?? $profile['cache_pool']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.layout_template', $profile['web_ui']['layout_template']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.templates.page', $profile['web_ui']['templates']['page']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.assets', $profile['web_ui']['assets']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.channels_url', $profile['web_ui']['channels_url']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.page.full_height', $profile['web_ui']['page']['full_height']);
        // 1.25: the sidebar.
        $container->setParameter(Configuration::ALIAS . '.web_ui.page.open_recent', $profile['web_ui']['page']['open_recent']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.dock.sidebar_sections', $profile['web_ui']['dock']['sidebar_sections']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.dock.dialog_runtime', $profile['web_ui']['dock']['dialog_runtime']);
        // 2.26 (CK-SLACK-SIDEBAR): list header and filter, sidebar state and counts, empty state, Explore filter bar.
        $container->setParameter(Configuration::ALIAS . '.web_ui.list', $profile['web_ui']['list']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.sidebar', $profile['web_ui']['sidebar']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.sidebar.state_storage', $profile['web_ui']['sidebar']['state_storage']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.sidebar.section_counts', $profile['web_ui']['sidebar']['section_counts']);
        $container->setParameter(Configuration::ALIAS . '.web_ui.page.empty_state', $profile['web_ui']['page']['empty_state']);
        // 2.26: `new_group` waits for group conversations: never offered, logged at build (UnavailableBuiltInActionsPass).
        $unavailable = [];
        foreach (['web_ui.sidebar.conversations_actions' => $profile['web_ui']['sidebar']['conversations_actions'], 'web_ui.page.empty_state.actions' => $profile['web_ui']['page']['empty_state']['actions']] as $path => $kinds) {
            if (in_array('new_group', $kinds, true)) {
                $unavailable[] = $path;
            }
        }
        $container->setParameter(UnavailableBuiltInActionsPass::PARAMETER, $unavailable);
        $container->setParameter(Configuration::ALIAS . '.web_ui.explore.filter_bar', $profile['web_ui']['explore']['filter_bar']);
        // 2.26: the conversation list answers each row's unread mentions (the Mentions filter, the section counts).
        $container->setParameter(Configuration::ALIAS . '.web_ui.list_mentions', $profile['web_ui']['list']['filter_control'] === 'select' || $profile['web_ui']['sidebar']['section_counts']);
        // 1.33: the message context menu (null = UiKit's theme flag).
        $container->setParameter(Configuration::ALIAS . '.web_ui.message_context_menu', $profile['web_ui']['message_context_menu']);
        $this->registerClientApi($container, $profile['client_api'], $profile['realtime_events']);
        $this->registerChannels($container, $profile['channels']);
        $this->registerImport($container, $profile['import']);
        $this->registerAttachments($container, $profile['attachments']);
        $this->registerUnfurls($container, $profile['unfurls']);
        /** @var array{source: string, allowed_hosts: list<string>} $runtimeSettings */
        $runtimeSettings = $config['runtime_settings'];
        $this->registerRuntimeSettings($container, $runtimeSettings, isset($profile['runtime']['retention_days']), $this->runtimeLimits($profile));
    }

    /**
     * 2.14 (REQ-RUNTIME-004): the settings port. {@see ConfiguredChatKitConfigProvider} reads the processed bundle
     * parameters (env placeholders resolve at run time, as in 2.13); with `runtime_settings.source: instance_settings`
     * the Instance Settings provider and its `chat_kit` section are registered on top of it. The alias is set here, so
     * a host alias in its own services wins; {@see GuardedChatKitConfigProvider} decorates whatever the alias points at
     * (the env-only link guard). The retention port answers from the settings port by default.
     *
     * @param array{source: string, allowed_hosts: list<string>} $runtimeSettings The processed `runtime_settings`
     * @param bool $runtimeRetention Whether `runtime.retention_days` answers the retention (the section then leaves it out)
     * @param array<string, mixed> $limits 2.15: the configured values of {@see ChatKitConfig::LIMITS} by setting
     *
     * @throws InvalidConfigurationException When instance_settings is selected without NowoInstanceSettingsBundle
     */
    private function registerRuntimeSettings(ContainerBuilder $container, array $runtimeSettings, bool $runtimeRetention, array $limits = []): void
    {
        $p = '%' . Configuration::ALIAS . '.';
        $container->setParameter(Configuration::ALIAS . '.runtime_settings.source', $runtimeSettings['source']);
        $container->setParameter(Configuration::ALIAS . '.runtime_settings.allowed_hosts', $runtimeSettings['allowed_hosts']);
        $container->setDefinition(ConfiguredChatKitConfigProvider::class, new Definition(ConfiguredChatKitConfigProvider::class, [
            '$supportCloseAfterDays'      => $p . 'support.close_after_days%',
            '$supportResumeAfterDays'     => $p . 'support.resume_after_days%',
            '$autoReplyIntervalHours'     => $p . 'auto_reply_interval_hours%',
            '$digestDelayMinutes'         => $p . 'digest.delay_minutes%',
            '$digestIntervalMinutes'      => $p . 'digest.interval_minutes%',
            '$attachmentsPendingTtlHours' => $p . 'attachments.pending_ttl_hours%',
            '$pushUrl'                    => $p . 'push_url%',
            '$pushIcon'                   => $p . 'push_icon%',
            '$channelsUrl'                => $p . 'web_ui.channels_url%',
            '$limits'                     => $limits,
            '$pushPreview'                => $p . 'push_preview%',
            '$pushPayload'                => $p . 'push_payload%',
        ]));
        $container->setDefinition(LinkUrlPolicy::class, new Definition(LinkUrlPolicy::class, [$p . 'runtime_settings.allowed_hosts%']));

        $default = ConfiguredChatKitConfigProvider::class;
        if ($runtimeSettings['source'] === 'instance_settings') {
            if (!$this->hasInstanceSettings($container)) {
                throw new InvalidConfigurationException(self::INSTANCE_SETTINGS_MISSING);
            }
            $container->setDefinition(InstanceSettingsChatKitConfigProvider::class, new Definition(InstanceSettingsChatKitConfigProvider::class, [
                new Reference('Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface'),
                new Reference(ConfiguredChatKitConfigProvider::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                !$runtimeRetention,
            ]));
            $container->setDefinition(ChatKitSettingsSection::class, (new Definition(ChatKitSettingsSection::class, [!$runtimeRetention]))
                ->addTag('nowo_instance_settings.section'));
            $default = InstanceSettingsChatKitConfigProvider::class;
        }
        $container->setAlias(ChatKitConfigProviderInterface::class, $default)->setPublic(true);
        $container->setDefinition(GuardedChatKitConfigProvider::class, (new Definition(GuardedChatKitConfigProvider::class, [
            new Reference(GuardedChatKitConfigProvider::class . '.inner'),
            new Reference(ConfiguredChatKitConfigProvider::class),
            new Reference(LinkUrlPolicy::class),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setDecoratedService(ChatKitConfigProviderInterface::class));
        $container->setDefinition(ChatKitConfigRetentionPolicyProvider::class, new Definition(ChatKitConfigRetentionPolicyProvider::class, [
            new Reference(ChatKitConfigProviderInterface::class),
        ]));
    }

    /**
     * 2.15: the configured values of {@see ChatKitConfig::LIMITS} (env placeholders resolve at run time).
     *
     * @param array<string, mixed> $profile The processed default profile
     *
     * @return array<string, mixed>
     */
    private function runtimeLimits(array $profile): array
    {
        $paths  = array_column(ChatKitSettings::SETTINGS, 'config');
        $keys   = array_keys(ChatKitSettings::SETTINGS);
        $limits = [];
        foreach ($keys as $index => $setting) {
            if (!isset(ChatKitConfig::LIMITS[$setting])) {
                continue;
            }
            $value = $profile;
            foreach (array_slice(explode('.', $paths[$index]), 2) as $segment) {
                $value = is_array($value) ? ($value[$segment] ?? null) : null;
            }
            $limits[$setting] = $value;
        }

        return $limits;
    }

    /**
     * NowoInstanceSettingsBundle is registered (or its extension is loaded).
     */
    private function hasInstanceSettings(ContainerBuilder $container): bool
    {
        $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];

        return (is_array($bundles) && isset($bundles['NowoInstanceSettingsBundle'])) || $container->hasExtension('nowo_instance_settings');
    }

    /**
     * 2.12 (spec 008): link unfurls, only with `unfurls.enabled` (the `Unfurl` namespace is never autoloaded). The host's
     * fetcher does every fetch; the build fails without symfony/messenger (the fetch runs in a worker after the commit).
     *
     * @param array{enabled: bool, fetcher: string|null, max_per_message: int} $unfurls
     *
     * @throws InvalidConfigurationException When Messenger is missing
     */
    private function registerUnfurls(ContainerBuilder $container, array $unfurls): void
    {
        $container->setParameter(Configuration::ALIAS . '.unfurls.enabled', $unfurls['enabled']);
        if (!$unfurls['enabled']) {
            return;
        }
        if (!interface_exists(MessageBusInterface::class)) {
            throw new InvalidConfigurationException(self::UNFURLS_NEED_MESSENGER); // @codeCoverageIgnore
        }
        $container->register(ChatLinkUnfurls::class, ChatLinkUnfurls::class)
            ->setAutowired(true)->setAutoconfigured(false)->setPublic(false)
            ->setArgument('$fetcher', new Reference($unfurls['fetcher'] ?? ''))
            ->setArgument('$maxPerMessage', $unfurls['max_per_message'])
            ->setArgument('$bus', new Reference('messenger.default_bus', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->addTag('kernel.event_listener', ['event' => ChatMessageSentEvent::class, 'method' => 'onSent'])
            ->addTag('kernel.event_listener', ['event' => ChatMessageEditedEvent::class, 'method' => 'onEdited'])
            ->addTag('kernel.event_listener', ['event' => ChatMessageDeletedEvent::class, 'method' => 'onDeleted'])
            ->addTag('messenger.message_handler', ['handles' => UnfurlChatMessageLinks::class]);
    }

    /**
     * 2.7 (spec 259 block B): the attachment services, only with `attachments.enabled` (the `Attachment` namespace is
     * never autoloaded). The build fails without symfony/messenger, a scanner, or (2.12: without `attachments.storage`)
     * nowo-tech/storage-kit-bundle ^2.2.
     *
     * @param array{enabled: bool, scanner: string|null, policy: string|null, scope_resolver: string|null, storage: string|null, previews: array{provider: string|null, builtin_images: bool, url_ttl_seconds: int}, files_tab: bool, max_bytes: int, max_per_message: int, max_pending_per_user: int, pending_ttl_hours: int, types: list<string>, extra_types: array<string, string>, scan: array{timeout_seconds: int, lease_seconds: int, max_attempts: int, unscannable: string, alert_after_seconds: int}, download: array{url_ttl_seconds: int, bind_session: bool, storage_ttl_seconds: int}, audit_downloads: bool, limits: array<string, int>} $attachments
     *
     * @throws InvalidConfigurationException When a requirement is missing
     */
    private function registerAttachments(ContainerBuilder $container, array $attachments): void
    {
        $container->setParameter(Configuration::ALIAS . '.attachments.enabled', $attachments['enabled']);
        if (!$attachments['enabled']) {
            return;
        }
        // 2.12: StorageKit only for the default storage. Both are dev dependencies of the bundle: the refusals cannot run in its own test suite.
        $hostStorage = $attachments['storage'];
        if ($hostStorage === null && (!interface_exists(GenericFileContextInterface::class) || !interface_exists(FileRangeDeliveryInterface::class))) {
            throw new InvalidConfigurationException(self::ATTACHMENTS_NEED_STORAGE_KIT); // @codeCoverageIgnore
        }
        if (!interface_exists(MessageBusInterface::class)) {
            throw new InvalidConfigurationException(self::ATTACHMENTS_NEED_MESSENGER); // @codeCoverageIgnore
        }
        // Fixed bindings of every attachment service (autowired, never autoconfigured).
        $bindings = [
            TransactionRunnerInterface::class => new BoundArgument(new Reference(ChatKitTransactionRunner::SERVICE_ID), false),
            MessageBusInterface::class        => new BoundArgument(new Reference('messenger.default_bus', ContainerInterface::NULL_ON_INVALID_REFERENCE), false),
            LoggerInterface::class            => new BoundArgument(new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE), false),
            EventDispatcherInterface::class   => new BoundArgument(new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE), false),
            // 2.12 (spec 008): the host's storage, or StorageKit's adapter.
            ChatAttachmentStorageInterface::class => new BoundArgument(new Reference($hostStorage ?? StorageKitChatAttachmentStorage::class), false),
        ];
        $define = static function (string $class) use ($container, $bindings): Definition {
            return $container->register($class, $class)->setAutowired(true)->setAutoconfigured(false)->setPublic(false)->setBindings($bindings);
        };
        $define(ChatAttachmentOptions::class)->setAutowired(false)->setArguments([
            $attachments['max_bytes'],
            $attachments['max_per_message'],
            $attachments['max_pending_per_user'],
            $attachments['pending_ttl_hours'],
            $attachments['scan']['timeout_seconds'],
            $attachments['scan']['lease_seconds'],
            $attachments['scan']['max_attempts'],
            $attachments['scan']['unscannable'] === 'allow',
            $attachments['scan']['alert_after_seconds'],
            $attachments['download']['url_ttl_seconds'],
            $attachments['download']['bind_session'],
            $attachments['download']['storage_ttl_seconds'],
            $attachments['audit_downloads'],
            $attachments['previews']['url_ttl_seconds'],
            $attachments['previews']['builtin_images'],
            $attachments['files_tab'],
            // 2.15: the limits, sizes and TTLs are read from the settings port on every use (ChatAttachmentOptions::now()).
            new Reference(ChatKitConfigProviderInterface::class),
        ]);
        $define(ChatAttachmentTypes::class)->setAutowired(false)->setArguments([array_values($attachments['types']), $attachments['extra_types']]);
        $define(ChatAttachmentSigner::class)->setAutowired(false)->setArguments([new Parameter('kernel.secret')]);
        $define(ChatAttachmentViews::class);
        $define(ChatAttachmentCleanup::class);
        $define(ChatAttachmentObjects::class)->addTag('messenger.message_handler', ['handles' => RemoveChatAttachmentObjects::class]);
        $define(ChatAttachmentScan::class)
            ->setArgument('$scanner', new Reference($attachments['scanner'] ?? ''))
            ->addTag('messenger.message_handler', ['handles' => ScanChatAttachment::class]);
        $scopes = $attachments['scope_resolver'] === null ? null : new Reference($attachments['scope_resolver']);
        if ($hostStorage === null) {
            // StorageKit asks the scope resolver through ChatKit's file context.
            $define(StorageKitChatAttachmentStorage::class);
            $define(ChatAttachmentFileContext::class)
                ->setArgument('$scopes', $scopes)
                ->addTag(FileContextInterface::TAG);
        }
        $define(ChatAttachments::class)
            ->setArgument('$policy', $attachments['policy'] === null ? null : new Reference($attachments['policy']))
            // 2.12: a host storage gets the resolver's target in put().
            ->setArgument('$scopes', $hostStorage === null ? null : $scopes);
        $container->setAlias(ChatAttachmentsInterface::class, ChatAttachments::class)->setPublic(true);
        // 2.12 (spec 008): previews (the host's provider, built-in image thumbnails) and the shared files of the tab.
        $define(ChatAttachmentPreviews::class)->setArgument('$provider', $attachments['previews']['provider'] === null ? null : new Reference($attachments['previews']['provider']));
        $define(ChatSharedFiles::class);
        $container->setAlias(ChatSharedFilesInterface::class, ChatSharedFiles::class)->setPublic(true);
        $define(ChatAttachmentDownloads::class)->setArgument('$limiter', new Reference('limiter.nowo_chat_attachment_download', ContainerInterface::NULL_ON_INVALID_REFERENCE));
        $define(ChatAttachmentsSweepCommand::class)->addTag('console.command');
    }

    /**
     * 2.4: the client API v1 (`<client_api.prefix>/chat/v1`): its parameters (`client_api.enabled`, `client_api.prefix`,
     * `client_api.v1_path_prefix` for the host's security.yaml, `client_api.context_header`) and the host's resolver and
     * context policy on the guard. Without a principal resolver the API is off: the route import yields no route and the
     * guard answers 404.
     *
     * Audit ZBW-L2: the realtime stream is per person, not per context, so a host with a context policy must keep
     * message bodies off the hub (`realtime_events: ids`); with `full` the build fails. The web dock works with both.
     *
     * 2.4.1: the host's token revoker (`client_api.token_revoker`) goes on the guard too (`POST logout`).
     * 2.5: `client_api.writes` turns the write routes on (guard), exposed as `nowo_chat_kit.client_api.writes`.
     *
     * 2.28: `client_api.contacts` offers people and new direct conversations, exposed as `nowo_chat_kit.client_api.contacts`;
     * unset, only a host with a context policy does (there the ChatContextDirectoryInterface alias is the opt-in).
     *
     * 2.30: `client_api.card_actions` opens the card action routes, exposed as `nowo_chat_kit.client_api.card_actions`.
     *
     * 2.35: `client_api.host_entries` opens the host entries route, exposed as `nowo_chat_kit.client_api.host_entries`;
     * `client_api.link_previews` opens the link previews route, exposed as `nowo_chat_kit.client_api.link_previews`.
     *
     * 2.36: `client_api.support` opens the own support ticket routes, exposed as `nowo_chat_kit.client_api.support`.
     *
     * 2.37: `client_api.support_agents` (with `client_api.support`) opens the agents' inbox routes, exposed as
     * `nowo_chat_kit.client_api.support_agents`.
     *
     * 2.24: the host's web context resolver (`client_api.web_context_resolver`) and the context policy go on ChatWebContext.
     *
     * 2.38: `client_api.feature_policy` (default AllowAllChatClientFeaturePolicy) goes on ChatClientFeatureGate.
     *
     * @param array{principal_resolver: string|null, context_policy: string|null, feature_policy: string|null, web_context_resolver: string|null, token_revoker: string|null, writes: bool, contacts: bool|null, card_actions: bool, host_entries: bool, link_previews: bool, support: bool, support_agents: bool, agent_tickets_need_support: bool, prefix: string, context_header: string} $clientApi The processed `client_api` options
     * @param string $realtimeEvents The profile's `realtime_events`
     *
     * @throws InvalidConfigurationException When a context policy, or 2.37 `agent_tickets_need_support`, is configured with `realtime_events: full`
     */
    private function registerClientApi(ContainerBuilder $container, array $clientApi, string $realtimeEvents): void
    {
        if ($clientApi['context_policy'] !== null && $realtimeEvents !== 'ids') {
            throw new InvalidConfigurationException(self::CONTEXTS_NEED_IDS_EVENTS);
        }
        if ($clientApi['agent_tickets_need_support'] && $realtimeEvents !== 'ids') {
            throw new InvalidConfigurationException(self::AGENT_TICKETS_NEED_IDS_EVENTS);
        }
        $container->setParameter(Configuration::ALIAS . '.client_api.enabled', $clientApi['principal_resolver'] !== null);
        $container->setParameter(Configuration::ALIAS . '.client_api.prefix', $clientApi['prefix']);
        $container->setParameter(Configuration::ALIAS . '.client_api.v1_path_prefix', $clientApi['prefix'] . ChatClientApiRouteLoader::SEGMENT);
        $container->setParameter(Configuration::ALIAS . '.client_api.context_header', $clientApi['context_header']);
        $guard = $container->getDefinition(ChatClientApiGuard::class);
        $guard->setArgument('$resolver', $clientApi['principal_resolver'] === null ? null : new Reference($clientApi['principal_resolver']));
        $guard->setArgument('$contexts', $clientApi['context_policy'] === null ? null : new Reference($clientApi['context_policy']));
        $guard->setArgument('$revoker', $clientApi['token_revoker'] === null ? null : new Reference($clientApi['token_revoker']));
        // 2.38 (spec 023): the host's client feature policy; the default allows every feature and every kind.
        $container->getDefinition(ChatClientFeatureGate::class)
            ->setArgument('$policy', new Reference($clientApi['feature_policy'] ?? AllowAllChatClientFeaturePolicy::class));
        // 2.24: the web lists narrowed to the host's context, placed by the same context policy.
        $webContext = $container->getDefinition(ChatWebContext::class);
        $webContext->setArgument('$resolver', $clientApi['web_context_resolver'] === null ? null : new Reference($clientApi['web_context_resolver']));
        $webContext->setArgument('$policy', $clientApi['web_context_resolver'] === null || $clientApi['context_policy'] === null ? null : new Reference($clientApi['context_policy']));
        // 2.5: the write routes (deny by default: client_api.writes).
        $guard->setArgument('$writes', $clientApi['principal_resolver'] !== null && $clientApi['writes']);
        $container->setParameter(Configuration::ALIAS . '.client_api.writes', $clientApi['principal_resolver'] !== null && $clientApi['writes']);
        // 2.28: an upgrade gives no existing token the power to search people: off without a context policy.
        $container->setParameter(Configuration::ALIAS . '.client_api.contacts', $clientApi['principal_resolver'] !== null && ($clientApi['contacts'] ?? $clientApi['context_policy'] !== null));
        // 2.30: card actions through the client API, off until the host has checked its handlers.
        $container->setParameter(Configuration::ALIAS . '.client_api.card_actions', $clientApi['principal_resolver'] !== null && $clientApi['card_actions']);
        // 2.35: the host's composer actions and menu entries through the client API, off until the host has checked its providers.
        $container->setParameter(Configuration::ALIAS . '.client_api.host_entries', $clientApi['principal_resolver'] !== null && $clientApi['host_entries']);
        $container->setParameter(Configuration::ALIAS . '.client_api.link_previews', $clientApi['principal_resolver'] !== null && $clientApi['link_previews']);
        $container->setParameter(Configuration::ALIAS . '.client_api.support', $clientApi['principal_resolver'] !== null && $clientApi['support']);
        $container->setParameter(Configuration::ALIAS . '.client_api.support_agents', $clientApi['principal_resolver'] !== null && $clientApi['support'] && $clientApi['support_agents']);
        // 2.37 (spec 022 Q12): other people's tickets need `chat:support` on every client API route (off in 2.x).
        $guard->setArgument('$agentTicketsNeedSupport', $clientApi['agent_tickets_need_support']);
        $container->setParameter(Configuration::ALIAS . '.client_api.agent_tickets_need_support', $clientApi['agent_tickets_need_support']);
    }

    /**
     * 2.19 (spec 010): ChatKit-owned channels. Off, the store answers nothing and the routes answer 404; on, the
     * resolver decorates the channel port (owned prefix first) and the host's policy, group source and import source are
     * wired in.
     *
     * @param array{enabled: bool, key_prefix: string, policy: string|null, group_source: string|null, import_source: string|null, discovery_source: string|null, max_rules_per_request: int, trash_days: int, undeletable_names: list<scalar>} $channels The processed `channels` options
     */
    private function registerChannels(ContainerBuilder $container, array $channels): void
    {
        foreach ($channels as $key => $value) {
            $container->setParameter(Configuration::ALIAS . '.channels.' . $key, $value);
        }
        $container->getDefinition(ChatOwnedChannels::class)
            ->setArgument('$enabled', $channels['enabled'])
            ->setArgument('$prefix', $channels['key_prefix'])
            ->setArgument('$policy', $channels['policy'] === null ? null : new Reference($channels['policy']))
            ->setArgument('$groups', $channels['group_source'] === null ? null : new Reference($channels['group_source']))
            ->setArgument('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$undeletableNames', array_values(array_map(strval(...), $channels['undeletable_names'])))
            ->setArgument('$trashDays', $channels['trash_days']);
        $container->getDefinition(ChatChannelManager::class)
            ->setArgument('$maxRulesPerRequest', $channels['max_rules_per_request']);
        $container->getDefinition(ChatChannelImporter::class)
            ->setArgument('$source', $channels['import_source'] === null ? null : new Reference($channels['import_source']));
        $container->getDefinition(ChatChannelExplorer::class)
            ->setArgument('$discovery', $channels['discovery_source'] === null ? null : new Reference($channels['discovery_source']));
        if ($channels['enabled']) {
            $container->register(ChatChannelResolver::class, ChatChannelResolver::class)
                ->setDecoratedService(ChatChannelPort::class)
                ->setArguments([new Reference('.inner'), new Reference(ChatOwnedChannels::class), new Reference(ChatChannelRequestMemo::class), new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        }
    }

    /**
     * 2.25 (spec 011): the import facade. Off, every call throws `import_disabled`; on, the host's policy is wired in.
     *
     * @param array{enabled: bool, policy: string|null, chunk_size: int, chunk_bytes: int, max_guests: int, lease_seconds: int, replace_policy: string|null, merge_batch: int, step_budget_ms: int, abandon_after_hours: int} $import The processed `import` options
     */
    private function registerImport(ContainerBuilder $container, array $import): void
    {
        foreach ($import as $key => $value) {
            $container->setParameter(Configuration::ALIAS . '.import.' . $key, $value);
        }
        $container->getDefinition(ChatImporter::class)
            ->setArgument('$policy', $import['policy'] === null ? null : new Reference($import['policy']))
            ->setArgument('$enabled', $import['enabled'])
            ->setArgument('$leaseSeconds', $import['lease_seconds'])
            ->setArgument('$maxGuests', $import['max_guests'])
            // 2.45: a call's steps stay well below its lease (at most half of it).
            ->setArgument('$stepBudgetMs', min($import['step_budget_ms'], $import['lease_seconds'] * 500));
        // 2.45: the merge / replace steps.
        $container->getDefinition(ChatImportHistory::class)
            ->setArgument('$replacePolicy', $import['replace_policy'] === null ? null : new Reference($import['replace_policy']))
            ->setArgument('$mergeBatch', $import['merge_batch']);
        // 2.50 (CK-IMPORT-SWEEP): the sweep asks the same policy (never for the cleanup itself).
        $container->getDefinition(ChatImportSweeper::class)
            ->setArgument('$policy', $import['policy'] === null ? null : new Reference($import['policy']))
            ->setArgument('$abandonAfterHours', $import['abandon_after_hours']);
        $container->getDefinition(ChatImportChunkWriter::class)
            ->setArgument('$chunkSize', $import['chunk_size'])
            ->setArgument('$chunkBytes', $import['chunk_bytes']);
    }

    /**
     * 1.37: {@see ChatSearchSchemaListener} maps the MySQL / MariaDB FULLTEXT index (with search on, or while the index
     * exists: audit VA-4); with `search_kit.enabled` and nowo-tech/search-kit-bundle ^1.10 installed,
     * {@see ChatMessageSearchProvider} (`search_kit.messages`) and 1.38 {@see ChatConversationSearchProvider}
     * (`search_kit.channels`) are registered as SearchKit providers and recent resolvers (and only kept while SearchKit
     * revalidates recents or has them off: audit VA-3, {@see SearchKitRecentsPass}).
     *
     * @param array{enabled: bool, priority: int, messages: array{enabled: bool, max_candidates: int}, channels: array{enabled: bool, priority: int, max_candidates: int, direct_scan: int}} $searchKit The processed `search_kit` options
     */
    private function registerSearch(ContainerBuilder $container, array $searchKit): void
    {
        // Audit VA-4: always registered (it keeps an existing index even with search off); the options are read at run time.
        $container->register(ChatSearchSchemaListener::class, ChatSearchSchemaListener::class)
            ->setArguments([
                '%' . Configuration::ALIAS . '.doctrine.table_prefix%',
                '%' . Configuration::ALIAS . '.doctrine.table_name_prefix%',
                '%' . Configuration::ALIAS . '.search.enabled%',
                '%' . Configuration::ALIAS . '.search.fulltext%',
            ])
            ->addTag('doctrine.event_listener', ['event' => 'postGenerateSchema', 'method' => 'postGenerateSchema']);
        if ($searchKit['enabled'] !== true || !interface_exists(SearchProviderInterface::class) || !interface_exists(SearchReferenceResolverInterface::class)
            || !class_exists(EntitySearchDefinition::class) || !class_exists(SearchItemContext::class)) {
            return;
        }
        // 1.38: both groups on SearchKit's provider base; ChatKit registers the providers itself (no EntitySearchPass tag)
        // so that SearchKitRecentsPass can remove them while recents keep titles in the browser.
        $container->register(ChatSearchKitViewer::class, ChatSearchKitViewer::class)->setAutowired(true);
        if ($searchKit['messages']['enabled'] === true) {
            $container->register(ChatMessageSearchDefinition::class, ChatMessageSearchDefinition::class)
                ->setAutowired(true)
                ->setArgument('$maxCandidates', $searchKit['messages']['max_candidates']);
            $container->register(ChatMessageSearchProvider::class, ChatMessageSearchProvider::class)
                ->setAutowired(true)
                ->addTag(SearchProviderInterface::TAG, ['priority' => $searchKit['priority']])
                ->addTag(SearchReferenceResolverInterface::REFERENCE_RESOLVER_TAG, ['priority' => $searchKit['priority']]);
        }
        if ($searchKit['channels']['enabled'] === true) {
            $container->register(ChatConversationSearchDefinition::class, ChatConversationSearchDefinition::class)
                ->setAutowired(true)
                ->setArgument('$maxCandidates', $searchKit['channels']['max_candidates'])
                ->setArgument('$directScan', $searchKit['channels']['direct_scan']);
            $container->register(ChatConversationSearchProvider::class, ChatConversationSearchProvider::class)
                ->setAutowired(true)
                ->addTag(SearchProviderInterface::TAG, ['priority' => $searchKit['channels']['priority']])
                ->addTag(SearchReferenceResolverInterface::REFERENCE_RESOLVER_TAG, ['priority' => $searchKit['channels']['priority']]);
        }
    }

    /**
     * 1.32: `runtime.retention_days` registers the retention as a runtime setting of nowo-tech/runtime-setting-contract
     * (an optional dependency): a {@see RuntimeSettingDefinition} with a bounded validator, tagged for the contract's
     * registry (so `nowo:runtime-setting:*` can change it), and {@see RuntimeSettingRetentionPolicyProvider} behind the
     * retention port ({@see Compiler\RuntimeRetentionPass} aliases it once the host's services are known). Without the
     * node nothing is registered and nothing changes.
     *
     * @param array{source: string, key: string, on_error: string}|null $runtime The processed `runtime.retention_days`
     * @param mixed $configured The configured `retention_days` (an int or an `%env()%` placeholder): the env fallback
     *
     * @throws InvalidConfigurationException When the contract is not installed or the key is not a valid setting id
     */
    private function registerRuntimeRetention(ContainerBuilder $container, ?array $runtime, mixed $configured): void
    {
        $container->setParameter(self::RUNTIME_RETENTION_PARAMETER, $runtime['key'] ?? null);
        if ($runtime === null) {
            return;
        }
        if (!class_exists(RuntimeSettingDefinition::class) || !class_exists(RuntimeSettingsConfiguration::class)) {
            throw new InvalidConfigurationException('nowo_chat_kit: runtime.retention_days needs nowo-tech/runtime-setting-contract ^1.0 (composer require nowo-tech/runtime-setting-contract), or remove the node to keep the configured retention_days.');
        }

        try {
            RuntimeSettingId::fromString($runtime['key']);
        } catch (InvalidRuntimeSettingId) {
            throw new InvalidConfigurationException(sprintf('nowo_chat_kit: runtime.retention_days.key "%s" is not a valid runtime setting id: use "namespace.key" (lowercase) or an environment variable name.', $runtime['key']));
        }

        $container->register(self::RUNTIME_RETENTION_VALIDATOR, IntRange::class)
            ->setArguments([ChatRetention::MIN_DAYS, ChatRetention::MAX_DAYS, false]);
        RuntimeSettingsConfiguration::registerDefinition(
            $container,
            self::RUNTIME_RETENTION_DEFINITION,
            $runtime,
            RuntimeSettingType::Int,
            $configured,
            validatorServiceId: self::RUNTIME_RETENTION_VALIDATOR,
            // Audit RN-M1: no default. With `source: db` and nothing stored the purge fails instead of applying a
            // bundle default shorter than the host's retention_days (which would delete messages it meant to keep).
            required: true,
        );
        // The definition is built on first use, inside retentionDays(): a configuration error fails the purge cleanly.
        $container->register(RuntimeSettingRetentionPolicyProvider::class, RuntimeSettingRetentionPolicyProvider::class)
            ->setArguments([
                new Reference(RuntimeSettingResolver::class),
                new ServiceClosureArgument(new Reference(self::RUNTIME_RETENTION_DEFINITION)),
                $runtime['key'],
            ]);
    }

    /**
     * 1.27 (REQ-ARCH-001 rule 6): registers {@see ChatKitEntityManager} and {@see ChatKitManagerRegistry};
     * {@see PrivateEntityManagerReferencesPass} then points every bundle service at them, {@see PrivateEntityManagerPass}
     * attaches the rollback middleware (DBAL 4) to the source manager's connection, and the boundary listener drops the
     * private manager after the memos. 2.0: the private manager is the only mode. `doctrine.private_entity_manager:
     * false` (in any profile) fails the build; `true` is accepted as a deprecated no-op until 3.0.
     *
     * @param array<string, array{doctrine: array{private_entity_manager: bool|null}}> $profiles The processed profiles
     *
     * @throws InvalidConfigurationException When a profile sets `doctrine.private_entity_manager: false`
     */
    private function registerPrivateEntityManager(ContainerBuilder $container, array $profiles, string $emName): void
    {
        // Before any other check of the profiles (registerTableNames() refuses doctrine keys of the other profiles).
        foreach ($profiles as $profileName => $profile) {
            if ($profile['doctrine']['private_entity_manager'] === false) {
                throw new InvalidConfigurationException(self::privateEntityManagerFalseMessage((string) $profileName));
            }
        }
        // Kept for host code that reads it: always true since 2.0.
        $container->setParameter(PrivateEntityManagerReferencesPass::PARAMETER, true);
        $container->setParameter(PrivateEntityManagerReferencesPass::SOURCE_PARAMETER, $emName);

        $container->register(ChatKitEntityManager::class, ChatKitEntityManager::class)
            ->setArguments([new Reference('doctrine'), $emName, new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)])
            ->addTag('kernel.reset', ['method' => 'reset'])
            // Audit NJV-1: loads of the private manager inside a transaction are tracked like its writes.
            ->addTag('doctrine.event_listener', ['event' => 'postLoad', 'method' => 'postLoad', 'lazy' => true, 'entity_manager' => $emName]);
        $container->register(ChatKitManagerRegistry::class, ChatKitManagerRegistry::class)
            ->setArguments([new Reference('doctrine'), new Reference(ChatKitEntityManager::class), $emName]);
        if (PrivateEntityManagerPass::supportsRollbackMiddleware()) {
            $container->register(PrivateEntityManagerMiddleware::class, PrivateEntityManagerMiddleware::class)
                ->setArguments([new Reference(ChatKitEntityManager::class)])
                ->addTag('doctrine.middleware');
        }
        // The private manager last, after the memos that may still hold its rows.
        $listener = $container->getDefinition(ChatRequestBoundaryListener::class);
        $memos    = $listener->getArgument('$memos');
        $values   = $memos instanceof IteratorArgument ? $memos->getValues() : [];
        $values[] = new Reference(ChatKitEntityManager::class, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $listener->setArgument('$memos', new IteratorArgument($values));
    }

    /**
     * 2.20 (CK-MCP-ORIGIN): with `defer_side_effects_to_commit`, {@see ChatAfterCommit} (autowired into ChatPublisher and
     * ChatNotifier, told about commits and rollbacks by the DBAL middleware) and the dispatcher that holds the bundle's
     * events ({@see AfterCommitEventsPass}). Without it nothing is registered (2.19's behaviour exactly).
     *
     * @throws InvalidConfigurationException When the option is on without doctrine/dbal 4 (no middleware to tell it)
     */
    private function registerAfterCommit(ContainerBuilder $container, bool $enabled): void
    {
        $container->setParameter(AfterCommitEventsPass::PARAMETER, $enabled);
        if (!$enabled) {
            return;
        }
        if (!PrivateEntityManagerPass::supportsRollbackMiddleware()) {
            throw new InvalidConfigurationException(self::AFTER_COMMIT_NEEDS_DBAL4); // @codeCoverageIgnore
        }
        $container->register(ChatAfterCommit::class, ChatAfterCommit::class)
            ->setArguments([new Reference(ChatKitEntityManager::class), new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)])
            ->addTag('kernel.reset', ['method' => 'reset'])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => 2048])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse', 'priority' => -2048])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::TERMINATE, 'method' => 'onKernelTerminate', 'priority' => -2048])
            ->addTag('kernel.event_listener', ['event' => ConsoleEvents::TERMINATE, 'method' => 'flush', 'priority' => 2048])
            ->addTag('kernel.event_listener', ['event' => WorkerMessageHandledEvent::class, 'method' => 'flush', 'priority' => 2048])
            ->addTag('kernel.event_listener', ['event' => WorkerMessageFailedEvent::class, 'method' => 'flush', 'priority' => 2048]);
        $container->register(ChatAfterCommitEventDispatcher::class, ChatAfterCommitEventDispatcher::class)
            ->setArguments([new Reference('event_dispatcher'), new Reference(ChatAfterCommit::class)]);
        $container->getDefinition(PrivateEntityManagerMiddleware::class)->setArgument('$afterCommit', new Reference(ChatAfterCommit::class));
    }

    /**
     * 2.0: the build error for `doctrine.private_entity_manager: false`.
     *
     * @param string $profileName The profile that sets it
     */
    public static function privateEntityManagerFalseMessage(string $profileName): string
    {
        return sprintf('"nowo_chat_kit.profiles.%s.doctrine.private_entity_manager: false" is no longer supported: since 2.0 ChatKit always reads and writes its rows through its own private entity manager and never flushes the application\'s entity manager. Remove the option (true is accepted until 3.0 and has no effect); flush your own pending changes yourself. See UPGRADING.md, "To 2.0.0".', $profileName);
    }

    /**
     * The raw configs with only what prepend() needs (user class, limits, 1.24 `doctrine.user_reference`): other keys may hold %env()% values,
     * which are resolved later, in load(), never at prepend time.
     *
     * @return list<array<string, mixed>>
     */
    private function prependableConfigs(ContainerBuilder $container): array
    {
        $configs = [];
        foreach ($container->getExtensionConfig(Configuration::ALIAS) as $config) {
            foreach ($config['profiles'] ?? [] as $name => $profile) {
                $kept = array_intersect_key(is_array($profile) ? $profile : [], ['user_class' => true, 'limits' => true]);
                // 2.4: the client API's budgets (integers) feed its rate limiters.
                $clientApi = is_array($profile) && is_array($profile['client_api'] ?? null) ? $profile['client_api'] : [];
                if (array_key_exists('limits', $clientApi)) {
                    $kept['client_api'] = ['limits' => $clientApi['limits']];
                }
                // 2.7: the attachment budgets (integers) feed their rate limiters.
                $attachments = is_array($profile) && is_array($profile['attachments'] ?? null) ? $profile['attachments'] : [];
                if (array_key_exists('limits', $attachments)) {
                    $kept['attachments'] = ['limits' => $attachments['limits']];
                }
                // 1.24: only `doctrine.user_reference` (an enum, never an %env()%) is read here.
                $doctrine = is_array($profile) && is_array($profile['doctrine'] ?? null) ? $profile['doctrine'] : [];
                if (array_key_exists('user_reference', $doctrine)) {
                    $kept['doctrine'] = ['user_reference' => $doctrine['user_reference']];
                }
                $config['profiles'][$name] = $kept;
            }
            $configs[] = $config;
        }

        return $configs === [] ? [[]] : $configs;
    }

    /**
     * Entity mapping plus `resolve_target_entities` (ChatUserInterface → default profile `user_class`); 1.24: in
     * `doctrine.user_reference: id` mode no target is resolved (UserReferenceListener maps the user columns as strings).
     */
    private function prependDoctrine(ContainerBuilder $container, string $profileName, ?string $userClass, string $userReference): void
    {
        if (!$container->hasExtension('doctrine')) {
            return;
        }
        $byId = $userReference !== ChatUserReferences::RELATION;
        if (!$byId && ($userClass === null || $userClass === '')) {
            throw new InvalidArgumentException(sprintf('The "nowo_chat_kit.profiles.%s.user_class" configuration value is required.', $profileName));
        }

        $container->prependExtensionConfig('doctrine', [
            'orm' => ($byId ? [] : ['resolve_target_entities' => [ChatUserInterface::class => $userClass]]) + [
                'mappings' => [
                    'NowoChatKitBundle' => [
                        'type'      => 'attribute',
                        'is_bundle' => false,
                        'dir'       => __DIR__ . '/../Entity',
                        'prefix'    => 'Nowo\\ChatKitBundle\\Entity',
                    ],
                ],
            ],
        ]);
    }

    /**
     * Returns the configuration alias (`nowo_chat_kit`).
     *
     * @return string The alias
     */
    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /**
     * REQ-ORM-002: validates the table naming of the active profile and publishes the physical table names
     * (`nowo_chat_kit.doctrine.tables` and `nowo_chat_kit.doctrine.table.<key>`) for host SQL such as GDPR erasers.
     * The names are global: a non-default profile may only repeat the default profile's `doctrine` values.
     *
     * @param array<array<string, mixed>> $configs Raw `nowo_chat_kit` configs
     * @param string $defaultProfile Name of the active profile
     * @param array{table_name_prefix: string, table_prefix: string, user_reference: string} $doctrine Processed `doctrine` options of the active profile
     */
    private function registerTableNames(ContainerBuilder $container, array $configs, string $defaultProfile, array $doctrine): void
    {
        foreach ($configs as $raw) {
            $profiles = $raw['profiles'] ?? null;
            foreach (is_array($profiles) ? $profiles : [] as $name => $profile) {
                $options = is_array($profile) ? ($profile['doctrine'] ?? null) : null;
                if ($name === $defaultProfile || !is_array($options)) {
                    continue;
                }
                foreach ($options as $key => $value) {
                    if (($doctrine[$key] ?? null) !== $value) {
                        throw new InvalidConfigurationException(sprintf('nowo_chat_kit.profiles.%s.doctrine.%s is ignored: table names are global and come from the default profile "%s". Remove it or repeat the default profile\'s value.', (string) $name, (string) $key, $defaultProfile));
                    }
                }
            }
        }

        $tablePrefix     = $doctrine['table_prefix'];
        $tableNamePrefix = $doctrine['table_name_prefix'];
        // Table names are part of the schema: %env()% is not supported, so every published name is validated.
        if ($container->resolveEnvPlaceholders($tablePrefix) !== $tablePrefix || $container->resolveEnvPlaceholders($tableNamePrefix) !== $tableNamePrefix) {
            throw new InvalidConfigurationException('doctrine.table_prefix and doctrine.table_name_prefix do not support %env()%: the table names are part of the schema; set literal values.');
        }
        try {
            TablePrefixListener::validate($tablePrefix, $tableNamePrefix);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidConfigurationException($exception->getMessage(), 0, $exception);
        }

        $tables = [];
        foreach (TablePrefixListener::TABLES as $key => $mapped) {
            $tables[$key] = TablePrefixListener::physicalName($mapped, $tablePrefix, $tableNamePrefix);
            $container->setParameter(Configuration::ALIAS . '.doctrine.table.' . $key, $tables[$key]);
        }
        $container->setParameter(Configuration::ALIAS . '.doctrine.tables', $tables);
    }
}
