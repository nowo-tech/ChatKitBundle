<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration;

use InvalidArgumentException;
use Nowo\ChatKitBundle\DependencyInjection\NowoChatKitExtension;
use Nowo\ChatKitBundle\Digest\ChatDigestDispatcher;
use Nowo\ChatKitBundle\Doctrine\TablePrefixListener;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Push\ChatPushDispatcher;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\Packages;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Loader\AttributeServicesLoader;
use Symfony\Component\Routing\RouterInterface;

use const E_DEPRECATED;
use const E_USER_DEPRECATED;

/**
 * Smoke test: the bundle boots in a real kernel with default configuration.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class BundleBootTest extends TestCase
{
    protected function tearDown(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-chat-kit-bundle');
    }

    public function testKernelBootsWithDefaultConfiguration(): void
    {
        $kernel = new TestKernel();
        $kernel->boot();

        try {
            $container = $kernel->getContainer();

            self::assertSame('default', $container->getParameter('nowo_chat_kit.default_profile'));
            self::assertSame(TestUser::class, $container->getParameter('nowo_chat_kit.user_class'));
            self::assertSame(365, $container->getParameter('nowo_chat_kit.retention_days'));

            $packages = $container->get(TestKernel::ASSET_PACKAGES_ALIAS);
            self::assertInstanceOf(Packages::class, $packages);
            self::assertSame('/bundles/nowochatkit/js/nowo-chat.js', $packages->getUrl('js/nowo-chat.js', 'nowo_chat_kit'));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testHandlersAndListenerAreWiredByTheirAttributes(): void
    {
        $kernel = new TestKernel();
        $kernel->boot();

        try {
            $tags = $kernel->getContainer()->getParameter(TestKernel::TAGS_PARAMETER);
            self::assertIsArray($tags);
            // #[AsMessageHandler(sign: true)] (symfony/messenger is installed here), #[AsDoctrineListener].
            foreach ([ChatPushDispatcher::class, ChatDigestDispatcher::class] as $handler) {
                self::assertTrue($tags[$handler]['messenger.message_handler'][0]['sign'] ?? false, $handler);
            }
            self::assertSame('loadClassMetadata', $tags[TablePrefixListener::class]['doctrine.event_listener'][0]['event'] ?? null);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testBundleExposesExtensionAlias(): void
    {
        $extension = (new NowoChatKitBundle())->getContainerExtension();

        self::assertInstanceOf(NowoChatKitExtension::class, $extension);
        self::assertSame('nowo_chat_kit', $extension->getAlias());
    }

    public function testPrependMapsTheUserInterfaceAndEntities(): void
    {
        $container = $this->containerWith('doctrine');
        $container->loadFromExtension('nowo_chat_kit', ['profiles' => ['default' => ['user_class' => TestUser::class]]]);

        (new NowoChatKitExtension())->prepend($container);

        $orm = $container->getExtensionConfig('doctrine')[0]['orm'];
        self::assertSame([ChatUserInterface::class => TestUser::class], $orm['resolve_target_entities']);
        self::assertSame('Nowo\\ChatKitBundle\\Entity', $orm['mappings']['NowoChatKitBundle']['prefix']);
        // 1.40.1: no `alias` (deprecated by DoctrineBundle 3.4, removed in 4.0; doctrine/orm 3 has no alias namespaces).
        self::assertArrayNotHasKey('alias', $orm['mappings']['NowoChatKitBundle']);
    }

    /**
     * 1.40.1: building the container raises no DoctrineBundle deprecation about the bundle's mapping (DoctrineBundle 3.4
     * deprecates `mappings.<name>.alias`; older DoctrineBundle versions never raise it).
     */
    public function testBootingRaisesNoMappingAliasDeprecation(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-chat-kit-bundle');
        $deprecations = [];
        // Restored right after the boot (a test, never a worker).
        // @phpstan-ignore frankenphp.worker.noSetErrorExceptionHandler (test only, restored right after the boot)
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED | E_DEPRECATED);
        $kernel = new TestKernel();

        try {
            $kernel->boot();
        } finally {
            restore_error_handler();
            $kernel->shutdown();
        }

        foreach ($deprecations as $message) {
            self::assertDoesNotMatchRegularExpression('/NowoChatKitBundle\.alias\b.*deprecated/i', $message);
        }
        // 2.0: the default configuration raises no deprecation of this bundle at all (1.39 announced the unset
        // private_entity_manager here; this assertion also keeps the test from being risky without any deprecation).
        self::assertSame([], array_values(array_filter($deprecations, static fn (string $message): bool => str_contains($message, 'nowo-tech/chat-kit-bundle') || str_contains($message, 'nowo_chat_kit'))));
    }

    public function testPrependIgnoresEnvValuesItDoesNotNeed(): void
    {
        $container = $this->containerWith('doctrine');
        $container->loadFromExtension('nowo_chat_kit', ['profiles' => ['default' => ['user_class' => TestUser::class, 'retention_days' => '%env(int:CHAT_RETENTION_DAYS)%']]]);

        (new NowoChatKitExtension())->prepend($container);

        self::assertSame([ChatUserInterface::class => TestUser::class], $container->getExtensionConfig('doctrine')[0]['orm']['resolve_target_entities']);
    }

    public function testPrependRequiresAUserClassWithDoctrine(): void
    {
        $container = $this->containerWith('doctrine');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowo_chat_kit.profiles.default.user_class');

        (new NowoChatKitExtension())->prepend($container);
    }

    public function testLoadWithoutConfigurationUsesTheDefaultProfile(): void
    {
        $container = new ContainerBuilder();
        (new NowoChatKitExtension())->load([], $container);

        $profiles = $container->getParameter('nowo_chat_kit.profiles');
        self::assertIsArray($profiles);
        self::assertSame(['default'], array_keys($profiles));
        self::assertNull($container->getParameter('nowo_chat_kit.user_class'));
    }

    /** 2.0: the web UI defaults without the removed `page_layout` (no `nowo_chat_kit.page_layout` parameter). */
    public function testTheWebUiDefaultsMeanTheUiKitLayout(): void
    {
        $container = new ContainerBuilder();
        (new NowoChatKitExtension())->load([['profiles' => ['default' => []]]], $container);
        self::assertFalse($container->hasParameter('nowo_chat_kit.page_layout'));
        self::assertNull($container->getParameter('nowo_chat_kit.web_ui.layout_template'));
        self::assertSame('@NowoChatKitBundle/page.html.twig', $container->getParameter('nowo_chat_kit.web_ui.templates.page'));
        self::assertTrue($container->getParameter('nowo_chat_kit.web_ui.assets'));
        self::assertFalse($container->getParameter('nowo_chat_kit.web_ui.page.full_height'));
    }

    public function testPrependIsNoopWithoutFrameworkExtension(): void
    {
        $container = new ContainerBuilder();
        (new NowoChatKitExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('framework'));
    }

    public function testPrependRegistersAssetPackage(): void
    {
        $container = $this->containerWith('framework');

        (new NowoChatKitExtension())->prepend($container);

        $framework = $container->getExtensionConfig('framework');
        self::assertSame(
            NowoChatKitExtension::ASSET_BASE_PATH,
            $framework[0]['assets']['packages']['nowo_chat_kit']['base_path'] ?? null,
        );
    }

    private function containerWith(string $alias): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new class($alias) extends Extension {
            public function __construct(private readonly string $alias)
            {
            }

            public function getAlias(): string
            {
                return $this->alias;
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        });
        $container->registerExtension(new NowoChatKitExtension());

        return $container;
    }

    /**
     * REQ-SF-004 rule 7: the chat routes exist only when the host imports routes.php; the host's default
     * `routing.controllers` resource (Symfony >= 7.3) must not pick the bundle controllers up.
     */
    public function testRoutingControllersDoesNotRegisterTheBundleRoutes(): void
    {
        if (!class_exists(AttributeServicesLoader::class)) {
            self::markTestSkipped('The routing.controllers resource needs symfony/routing >= 7.3.');
        }

        $kernel = new TestKernel([], true);
        $kernel->boot();

        try {
            $router = $kernel->getContainer()->get('router');
            self::assertInstanceOf(RouterInterface::class, $router);
            $names = array_keys($router->getRouteCollection()->all());

            self::assertSame([], array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'nowo_chat'))));
        } finally {
            $kernel->shutdown();
        }
    }
}
