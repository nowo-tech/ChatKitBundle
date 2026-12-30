<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\DBAL\Driver\Connection;
use Nowo\ChatKitBundle\Attachment\Message\RemoveChatAttachmentObjects;
use Nowo\ChatKitBundle\Attachment\Message\ScanChatAttachment;
use Nowo\ChatKitBundle\Contract\ChatAccessPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatAuthorBadgeProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatAvatarUrlResolverInterface;
use Nowo\ChatKitBundle\Contract\ChatChannelSourceInterface;
use Nowo\ChatKitBundle\Contract\ChatContextDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatConversationContextInterface;
use Nowo\ChatKitBundle\Contract\ChatDirectoryInterface;
use Nowo\ChatKitBundle\Contract\ChatLinkPreviewProviderInterface;
use Nowo\ChatKitBundle\Contract\ChatNotificationPreviewPolicyInterface;
use Nowo\ChatKitBundle\Contract\ChatParticipantResolverInterface;
use Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface;
use Nowo\ChatKitBundle\Contract\ChatPushSenderInterface;
use Nowo\ChatKitBundle\Contract\ChatRealtimeTransportInterface;
use Nowo\ChatKitBundle\Contract\ChatWebUrlResolverInterface;
use Nowo\ChatKitBundle\Doctrine\ChatKitEntityManager;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Tests\Support\Attachment\InMemoryStorage;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestAttachmentPolicy;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestHostStorage;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestPreviewProvider;
use Nowo\ChatKitBundle\Tests\Support\Attachment\TestScanner;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertActionHandler;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\Card\TestBotIdentityProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestComposerActionProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestMenuSlotProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestNoteCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestVaultCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\CountingAvatarResolver;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingLogger;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestAccessPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestAuthorBadgeProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestBatchChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelImportSource;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelSettingsLinks;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientContextPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientFeaturePolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientPrincipalResolver;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestClientTokenRevoker;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestContextDirectory;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestConversationContext;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestDirectory;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestGrantReferenceProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestGroupSource;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestImportPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestLinkPreviewProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPreviewPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPurgeHold;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReferenceProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestReplacePolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestSecondSidebarProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestSidebarProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestUnfurlFetcher;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestWebContextResolver;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestWebUrlResolver;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCounter;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\QueryCountingMiddleware;
use Nowo\ChatKitBundle\Tests\Support\Doctrine\TestKindFilter;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use Nowo\ChatKitBundle\Tests\Support\Transaction\HostEntityManagerRunner;
use Nowo\ChatKitBundle\Tests\Support\TwinPorts\TwinChannelSource;
use Nowo\ChatKitBundle\Tests\Support\TwinPorts\TwinParticipantResolver;
use Nowo\ChatKitBundle\Tests\Support\TwinPorts\TwinRealtime;
use Nowo\ChatKitBundle\Unfurl\Message\UnfurlChatMessageLinks;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\RuntimeSettingContract\Bridge\Symfony\NowoRuntimeSettingBundle;
use Nowo\RuntimeSettingContract\InMemory\InMemoryRuntimeSettingStore;
use Nowo\SearchKitBundle\Test\QueryCounter as SearchKitQueryCounter;
use Nowo\SearchKitBundle\Test\QueryCountingMiddleware as SearchKitQueryCountingMiddleware;
use Nowo\StorageKitBundle\Context\FileContextInterface;
use Nowo\StorageKitBundle\Download\FileDeliveryResponder;
use Nowo\StorageKitBundle\Download\FileRangeDeliveryInterface;
use Nowo\StorageKitBundle\Download\FileReaderInterface;
use Nowo\StorageKitBundle\Lifecycle\FileRemoverInterface;
use Nowo\StorageKitBundle\Reference\FileReferencesInterface;
use Nowo\StorageKitBundle\Reference\FileUris;
use Nowo\StorageKitBundle\Upload\FileUploaderInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Translation\DataCollectorTranslator;
use Symfony\UX\Icons\UXIconsBundle;
use Twig\Environment;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function class_exists;
use function dirname;
use function is_string;
use function str_repeat;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Kernel for integration and functional tests: SQLite in memory, the test user, in-memory contracts and the
 * bundle routes under /chat.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public const ASSET_PACKAGES_ALIAS = 'nowo_chat_kit_test.assets_packages';

    public const ENTITY_MANAGER_ALIAS = 'nowo_chat_kit_test.entity_manager';

    /** Records every translation lookup, like the profiler does (missing messages included). */
    public const TRANSLATOR_COLLECTOR = 'nowo_chat_kit_test.translator_collector';

    /** Parameter listing the Messenger / Doctrine tags autoconfiguration gave the bundle services (id → tags). */
    public const TAGS_PARAMETER = 'nowo_chat_kit_test.tags';

    /**
     * @param array<string, mixed> $chatKitConfig
     */
    public function __construct(
        private readonly array $chatKitConfig = [],
        private readonly bool $hostControllersRoutesOnly = false,
        private readonly bool $sidebarProviders = false,
        private readonly bool $grantReferences = false,
        private readonly bool $twinPortsKernel = false,
        private readonly bool $authorBadges = false,
        private readonly bool $scriptedRunner = false,
        private readonly bool $runtimeSettings = false,
        private readonly bool $uiKitContextMenus = false,
        private readonly bool $hostFixtures = false,
        private readonly ?string $removedPortsFixture = null,
        private readonly bool $cardProviders = false,
        private readonly bool $attachments = false,
        private readonly bool $settingsProvider = false,
        private readonly bool $botCards = false,
        private readonly bool $webUrls = false,
        private readonly bool $contextDirectory = false,
        private readonly bool $channelSettingsLinks = false,
        private readonly bool $purgeHolds = false,
    ) {
        // Own environment for the routing.controllers-only host: its container class must not collide with the
        // default one (PHP keeps the first declared class, whose lazy ghosts live in another cache dir). 2.0: likewise
        // for the hosts that autodiscover a removed-port fixture (tests/Fixtures/RemovedPorts).
        parent::__construct($removedPortsFixture !== null ? 'test_removed_ports' : ($hostControllersRoutesOnly ? 'test_controllers' : 'test'), false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        // REQ-TWIG-004: Twig Extra registered like in a Flex application.
        yield new TwigExtraBundle();
        yield new DoctrineBundle();
        yield new UXIconsBundle();
        yield new NowoUiKitBundle();
        yield new NowoFormKitBundle();
        yield new NowoChatKitBundle();
        // 1.32: nowo-tech/runtime-setting-contract's Symfony bridge, only for the runtime retention tests.
        if ($this->runtimeSettings) {
            yield new NowoRuntimeSettingBundle();
        }
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * 1.24: `CHAT_KIT_USER_REFERENCE=id` runs the suite with `doctrine.user_reference: id` (a test's own config wins).
     */
    public static function userReference(): ?string
    {
        $mode = getenv('CHAT_KIT_USER_REFERENCE');

        return is_string($mode) && $mode !== '' ? $mode : null;
    }

    /**
     * 2.0: whether this kernel writes its fixtures through the application's manager; otherwise through ChatKit's
     * private manager, as a host using the chat services would write chat rows.
     */
    public function usesHostFixtures(): bool
    {
        return $this->hostFixtures;
    }

    /**
     * 1.27: `CHAT_KIT_PORTS=twin` runs the suite with the current-user resolver behind its framework-free twin too
     * (tests/Support/TwinPorts; 2.0: the channel source and the realtime transport always are, the twins being their
     * only host interfaces).
     */
    public static function twinPorts(): bool
    {
        return getenv('CHAT_KIT_PORTS') === 'twin';
    }

    /**
     * 1.27: whether this kernel wires the twins (its constructor flag or `CHAT_KIT_PORTS=twin`).
     */
    public function usesTwinPorts(): bool
    {
        return $this->twinPortsKernel || self::twinPorts();
    }

    /** 1.30: whether doctrine/dbal 3 is installed (its Connection::rollBack() returns a bool). */
    public static function dbal3(): bool
    {
        return (string) (new ReflectionMethod(Connection::class, 'rollBack'))->getReturnType() !== 'void';
    }

    /** The database of ChatChannelRaceTest (`CHAT_KIT_RACE_DATABASE_URL`); null = in-memory SQLite. */
    public static function databaseUrl(): ?string
    {
        $url = getenv('CHAT_KIT_RACE_DATABASE_URL');

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/nowo-chat-kit-bundle/' . md5(serialize([$this->chatKitConfig, $this->hostControllersRoutesOnly, $this->sidebarProviders, $this->grantReferences, self::databaseUrl(), getenv('CHAT_KIT_RACE_ID_GENERATION'), self::userReference(), $this->usesTwinPorts(), $this->usesHostFixtures(), $this->authorBadges, $this->scriptedRunner, $this->runtimeSettings, $this->uiKitContextMenus, $this->removedPortsFixture, $this->cardProviders, $this->attachments, $this->settingsProvider, $this->botCards, $this->webUrls, $this->contextDirectory, $this->channelSettingsLinks, $this->purgeHolds])) . '/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo-chat-kit-bundle/logs';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'                => 'chat-kit-test',
            'test'                  => true,
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'assets'                => ['enabled' => true],
            'translator'            => ['enabled' => true, 'fallbacks' => ['en']],
            'default_locale'        => 'en',
            'csrf_protection'       => true,
            'session'               => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            // Filesystem, not array: the services resetter empties array pools between browser requests.
            'cache'  => ['app' => 'cache.adapter.filesystem'],
            'router' => ['utf8' => true],
        ]);
        $container->extension('security', [
            'providers' => ['test_users' => ['entity' => ['class' => TestUser::class, 'property' => 'publicId']]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'test_users']],
        ]);
        $container->extension('twig', ['strict_variables' => true, 'auto_reload' => true, 'paths' => [__DIR__ . '/templates' => 'ChatKitTest']]);
        // Only `send` and `x` exist: the other dock icons fall back to the built-in SVG.
        $container->extension('ux_icons', ['icon_dir' => __DIR__ . '/icons', 'iconify' => ['enabled' => false]]);
        $container->extension('doctrine', [
            // 1.30: DBAL 3 nests transactions with savepoints only when asked (DBAL 4 always does); ChatKit needs them.
            'dbal' => (self::databaseUrl() === null ? ['driver' => 'pdo_sqlite', 'memory' => true] : ['url' => self::databaseUrl()]) + (self::dbal3() ? ['use_savepoints' => true] : []),
            'orm'  => [
                // 1.27: an application filter the private entity manager mirrors (disabled by default).
                'filters'  => ['test_kind' => ['class' => TestKindFilter::class, 'enabled' => false]],
                'mappings' => [
                    'TestSupport' => [
                        'type'      => 'attribute',
                        'is_bundle' => false,
                        'dir'       => __DIR__ . '/Entity',
                        'prefix'    => 'Nowo\ChatKitBundle\Tests\Support\Entity',
                    ],
                ],
            ],
        ]);
        // ChatChannelRaceTest: Postgres with a sequence, the default on DBAL 3.
        $idGeneration = getenv('CHAT_KIT_RACE_ID_GENERATION');
        if (is_string($idGeneration) && $idGeneration !== '') {
            $container->extension('doctrine', ['orm' => ['identity_generation_preferences' => ['Doctrine\\DBAL\\Platforms\\PostgreSQLPlatform' => $idGeneration]]]);
        }
        // 1.33: UiKit's theme flag for every kebab's context menu, only for the tests that ask for it.
        if ($this->uiKitContextMenus) {
            $container->extension('nowo_ui_kit', ['theme' => ['context_menus' => true]]);
        }
        $container->extension('nowo_chat_kit', array_replace_recursive(
            ['profiles' => ['default' => ['user_class' => TestUser::class, 'doctrine' => self::userReference() === null ? [] : ['user_reference' => self::userReference()]]]],
            $this->chatKitConfig,
        ));

        $services = $container->services()->defaults()->autowire()->public();
        foreach ([TestDirectory::class, TestAccessPolicy::class, TestChannelProvider::class, RecordingRealtime::class, RecordingPushSender::class, TestLinkPreviewProvider::class, CountingAvatarResolver::class, TestClientPrincipalResolver::class, TestClientContextPolicy::class, TestClientFeaturePolicy::class, TestClientTokenRevoker::class, TestPreviewPolicy::class, TestConversationContext::class, TestChannelPolicy::class, TestBatchChannelPolicy::class, TestGroupSource::class, TestChannelImportSource::class, TestWebContextResolver::class, TestImportPolicy::class, TestReplacePolicy::class] as $class) {
            $services->set($class);
        }
        // #references: one provider, autoconfigured through the interface's tag.
        $services->set(TestReferenceProvider::class)->autoconfigure();
        // 1.26.3: `/doc` grants read from a table on every call (worker tests revoke with SQL between requests).
        if ($this->grantReferences) {
            $services->set(TestGrantReferenceProvider::class)->autoconfigure();
        }
        // 1.25: two sidebar section providers (autoconfigured; priority order), only for the tests that ask for them.
        // 1.29: an author badge provider, only for the tests that ask for one (the others run with the default).
        if ($this->authorBadges) {
            $services->set(TestAuthorBadgeProvider::class);
            $services->alias(ChatAuthorBadgeProviderInterface::class, TestAuthorBadgeProvider::class);
        }
        // 1.30 (audit QD-M3): a host that binds TransactionRunnerInterface to a runner on its own manager (as
        // DoctrineDeadlockRetryBundle's adapter): ChatKit must never use it.
        if ($this->scriptedRunner) {
            $services->set(HostEntityManagerRunner::class)->args([service('doctrine.orm.entity_manager')]);
            $services->alias(TransactionRunnerInterface::class, HostEntityManagerRunner::class);
        }
        // 2.6 (spec 259): card, composer action and message menu slot providers, only for the tests that ask for them.
        if ($this->cardProviders) {
            foreach ([TestVaultCardProvider::class, TestNoteCardProvider::class, TestComposerActionProvider::class, TestMenuSlotProvider::class] as $class) {
                $services->set($class)->autoconfigure();
            }
            // SC-001: every log record of the kernel is captured (the framework's default logger is only registered
            // when no `logger` service exists).
            $services->set('logger', RecordingLogger::class);
            $services->alias(LoggerInterface::class, 'logger');
        }
        // 2.46: a host links provider of Channel settings (autoconfigured, like an application's), and the recording logger.
        if ($this->channelSettingsLinks) {
            $services->set(TestChannelSettingsLinks::class)->autoconfigure();
            $services->set('logger', RecordingLogger::class);
            $services->alias(LoggerInterface::class, 'logger');
        }
        // 2.51 (spec 028): the host's hold service, only for the tests that ask for it.
        if ($this->purgeHolds) {
            $services->set(TestPurgeHold::class);
            $services->alias(ChatPurgeHoldInterface::class, TestPurgeHold::class);
            $services->set('logger', RecordingLogger::class);
            $services->alias(LoggerInterface::class, 'logger');
        }
        // 2.28: the people of a client API context, only for the tests that ask for them.
        if ($this->contextDirectory) {
            $services->set(TestContextDirectory::class);
            $services->alias(ChatContextDirectoryInterface::class, TestContextDirectory::class);
        }
        // 2.18: the client API's `webUrl` through a test resolver, only for the tests that ask for it.
        if ($this->webUrls) {
            $services->set(TestWebUrlResolver::class);
            $services->alias(ChatWebUrlResolverInterface::class, TestWebUrlResolver::class);
            $services->set('logger', RecordingLogger::class);
            $services->alias(LoggerInterface::class, 'logger');
        }
        // 2.16 (Beacon spec 275): the bot-only `alert` card, its action handler and the per-conversation bot identity.
        if ($this->botCards) {
            $services->set(TestAlertStore::class);
            foreach ([TestAlertCardProvider::class, TestAlertActionHandler::class, TestBotIdentityProvider::class] as $class) {
                $services->set($class)->autoconfigure();
            }
            if (!$this->cardProviders) {
                $services->set('logger', RecordingLogger::class);
                $services->alias(LoggerInterface::class, 'logger');
            }
        }
        // 2.7 (spec 259): StorageKit's generic-file ports in memory, the test scanner, and the scan / removal messages on
        // an in-memory transport the tests drain themselves.
        if ($this->attachments) {
            $services->set(InMemoryStorage::class)->args([tagged_iterator(FileContextInterface::TAG)]);
            foreach ([FileUploaderInterface::class, FileRemoverInterface::class, FileReaderInterface::class, FileRangeDeliveryInterface::class, FileReferencesInterface::class] as $port) {
                $services->alias($port, InMemoryStorage::class);
            }
            $services->set(FileUris::class);
            $services->set(FileDeliveryResponder::class);
            $services->set(TestScanner::class);
            $services->set(TestAttachmentPolicy::class);
            // 2.12: a host storage (attachments.storage) and its scope resolver.
            $services->set(TestHostStorage::class);
            $services->set(TestPreviewProvider::class);
            $services->set(TestUnfurlFetcher::class);
            $container->extension('framework', ['messenger' => [
                'transports' => ['chat_attachments' => 'in-memory://'],
                'routing'    => [ScanChatAttachment::class => 'chat_attachments', RemoveChatAttachmentObjects::class => 'chat_attachments', UnfurlChatMessageLinks::class => 'chat_attachments'],
            ]]);
        }
        if ($this->sidebarProviders) {
            $services->set(TestSidebarProvider::class)->autoconfigure();
            $services->set(TestSecondSidebarProvider::class)->autoconfigure();
        }
        // Query-count regression tests (N+1): every SQL statement of the connection is recorded.
        $services->set(QueryCounter::class);
        $services->set(QueryCountingMiddleware::class)->tag('doctrine.middleware');
        // 1.38: SearchKit's test-kit counter (EntitySearchProviderTestCase's query budget), only for kernels with the
        // SearchKit groups on (it records every statement: the memory tests' kernels must not carry it), and on DBAL 4
        // only (the kit's middleware does not implement DBAL 3's driver interfaces: audit VO-5).
        if (class_exists(SearchKitQueryCountingMiddleware::class) && !self::dbal3() && ($this->chatKitConfig['profiles']['default']['search_kit']['enabled'] ?? false) === true) {
            $services->set(SearchKitQueryCounter::class);
            $services->set(SearchKitQueryCountingMiddleware::class)->tag('doctrine.middleware');
        }
        $services->alias(ChatDirectoryInterface::class, TestDirectory::class);
        $services->alias(ChatAccessPolicyInterface::class, TestAccessPolicy::class);
        // 2.0: the host ports through their framework-free twins (the only host interfaces), over the recording test
        // implementations the tests read.
        $services->set(TwinChannelSource::class);
        $services->set(TwinRealtime::class);
        $services->alias(ChatChannelSourceInterface::class, TwinChannelSource::class);
        $services->alias(ChatRealtimeTransportInterface::class, TwinRealtime::class);
        $services->alias(ChatPushSenderInterface::class, RecordingPushSender::class);
        // 2.11: the preview maximum the tests set.
        $services->alias(ChatNotificationPreviewPolicyInterface::class, TestPreviewPolicy::class);
        $services->alias(ChatConversationContextInterface::class, TestConversationContext::class);
        $services->alias(ChatLinkPreviewProviderInterface::class, TestLinkPreviewProvider::class);
        // 1.16: records the picture batches; answers nothing (like the null default) until a test fills `urls`.
        $services->alias(ChatAvatarUrlResolverInterface::class, CountingAvatarResolver::class);
        $services->alias(self::ASSET_PACKAGES_ALIAS, 'assets.packages');
        // 2.0: the fixtures are written through ChatKit's private manager (as a host using the chat services would write
        // chat rows), or through the application's manager for the tests and the replay that ask for it.
        $services->alias(self::ENTITY_MANAGER_ALIAS, $this->usesHostFixtures() ? 'doctrine.orm.entity_manager' : ChatKitEntityManager::class);
        if ($this->usesTwinPorts()) {
            $services->set(TwinParticipantResolver::class);
            $services->alias(ChatParticipantResolverInterface::class, TwinParticipantResolver::class);
        }
        // 1.32: the contract's in-memory reference store as the host's source and writer (commands enabled).
        if ($this->runtimeSettings) {
            $container->extension('nowo_runtime_setting', [
                'source'      => InMemoryRuntimeSettingStore::class,
                'writer'      => InMemoryRuntimeSettingStore::class,
                'version_ttl' => 0,
                // The test kernel.secret is shorter than the 16 bytes the fingerprinter needs (not a credential).
                'fingerprint_key' => str_repeat('REDACTED-TEST-', 2),
                'command'         => ['enabled' => true],
            ]);
            $services->set(InMemoryRuntimeSettingStore::class);
        }
        // 2.0 (W1-1): an application that autodiscovers its services (`App\: resource: ../src/`) from one directory of
        // tests/Fixtures/RemovedPorts; AliasedToTheTwin registers its class explicitly and aliases the twin's id to it.
        if ($this->removedPortsFixture !== null) {
            $namespace = 'Nowo\\ChatKitBundle\\Tests\\Fixtures\\RemovedPorts\\' . $this->removedPortsFixture . '\\';
            $directory = dirname(__DIR__) . '/Fixtures/RemovedPorts/' . $this->removedPortsFixture . '/';
            if ($this->removedPortsFixture === 'AliasedToTheTwin') {
                $container->services()->set($namespace . 'OldChannels');
                $container->services()->alias(ChatChannelSourceInterface::class, $namespace . 'OldChannels');
            } else {
                $container->services()->defaults()->autowire()->autoconfigure()->load($namespace, $directory);
            }
        }
        // 2.14 (REQ-RUNTIME-004 rule 4): a host's own settings provider aliased over the bundle's port.
        if ($this->settingsProvider) {
            $services->set(MutableChatKitConfigProvider::class);
            $services->alias(ChatKitConfigProviderInterface::class, MutableChatKitConfigProvider::class);
        }
        $services->set(self::TRANSLATOR_COLLECTOR, DataCollectorTranslator::class)->decorate('translator')->args([service('.inner')]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        if ($this->hostControllersRoutesOnly) {
            // Symfony's default config/routes.yaml (`controllers: { resource: routing.controllers }`), no bundle import.
            $routes->import('routing.controllers');

            return;
        }

        $routes->import('@NowoChatKitBundle/Resources/config/routes.php')->prefix('/chat');
        // 2.4: the client API (no route while client_api.principal_resolver is null).
        $routes->import('.', 'nowo_chat_kit_client_api');
        $routes->add('test_page', '/page')->controller([self::class, 'page']);
        $routes->add('test_project_page', '/projects/acme/page')->controller([self::class, 'page']);
        $routes->add('test_bundler_page', '/bundler-page')->controller([self::class, 'bundlerPage']);
        $routes->add('test_signed_in', '/signed-in')->controller([self::class, 'signedIn']);
    }

    /**
     * 1.26: a host route behind the same firewall with no bundle code (loads the user from the session): the framework's
     * own memory cost of a request, the baseline of the worker memory test on Symfony pre-releases.
     */
    public function signedIn(Security $security): Response
    {
        return new Response((string) $security->getUser()?->getUserIdentifier());
    }

    /** A signed-in page of the host application: renders the dock. */
    public function page(Environment $twig): Response
    {
        return new Response($twig->render('@NowoChatKitBundle/dock.html.twig'));
    }

    /** A bundler host (1.6): its own assets and Stimulus controller on the dock root, no template override. */
    public function bundlerPage(Environment $twig): Response
    {
        return new Response($twig->createTemplate("{{ include('@NowoChatKitBundle/dock.html.twig', {nowo_chat_manual: true, nowo_chat_assets: false, nowo_chat_root_attr: {'data-controller': 'chat-dock', class: 'host-dock', 'data-testid': 'ignored', 'data-flag': true, onclick: false, 'bad name': 'x'}}) }}")->render());
    }

    protected function build(ContainerBuilder $container): void
    {
        // Expose the bundle services to the tests and record the tags autoconfiguration gave them.
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $tags = [];
                foreach ($container->getDefinitions() as $id => $definition) {
                    // 2.0: the removed-port fixtures stay private (an unused one is removed as in an application).
                    if ((str_starts_with($id, 'Nowo\\ChatKitBundle\\') && !str_starts_with($id, 'Nowo\\ChatKitBundle\\Tests\\Fixtures\\')) || str_starts_with($id, 'limiter.nowo_chat')) {
                        $definition->setPublic(true);
                    }
                    foreach (['messenger.message_handler', 'doctrine.event_listener'] as $tag) {
                        if (str_starts_with($id, 'Nowo\\ChatKitBundle\\') && $definition->hasTag($tag)) {
                            $tags[$id][$tag] = $definition->getTag($tag);
                        }
                    }
                }
                $container->setParameter(TestKernel::TAGS_PARAMETER, $tags);
            }
        });
    }
}
