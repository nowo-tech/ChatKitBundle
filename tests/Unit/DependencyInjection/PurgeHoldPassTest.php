<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\DependencyInjection;

use LogicException;
use Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\PurgeHoldPass;
use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPurgeHold;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_filter;

/**
 * 2.51 (spec 028): a hold service ChatKit would not ask fails the build; no hold service at all, or one wired to the port,
 * does not.
 */
final class PurgeHoldPassTest extends TestCase
{
    public function testTheBundleRegistersThePassAfterTheOptimization(): void
    {
        $container = new ContainerBuilder();
        (new NowoChatKitBundle())->build($container);
        self::assertCount(1, array_filter($container->getCompilerPassConfig()->getOptimizationPasses(), static fn (object $pass): bool => $pass instanceof PurgeHoldPass));
    }

    #[DoesNotPerformAssertions]
    public function testNoHoldServiceIsFine(): void
    {
        $container = $this->container();
        $container->register('app.other', stdClass::class);
        $container->register('app.unknown', 'App\Missing');
        $container->register('app.hold.template', TestPurgeHold::class)->setAbstract(true);
        $container->register('app.hold.excluded', TestPurgeHold::class)->addTag('container.excluded');
        $container->compile();
    }

    #[DoesNotPerformAssertions]
    public function testAnAliasedServiceAmongSeveralIsFine(): void
    {
        $container = $this->container();
        $container->register('app.a', TestPurgeHold::class);
        $container->register('app.b', TestPurgeHold::class);
        $container->setAlias('app.hold', 'app.b');
        $container->setAlias(ChatPurgeHoldInterface::class, 'app.hold');
        $container->compile();
    }

    #[DoesNotPerformAssertions]
    public function testADecoratedHoldServiceIsFine(): void
    {
        $container = $this->container();
        $container->register('app.hold', TestPurgeHold::class);
        $container->register('app.logging', TestPurgeHold::class)->setDecoratedService('app.hold');
        $container->setAlias(ChatPurgeHoldInterface::class, 'app.hold');
        $container->compile();
    }

    /**
     * What a decorator wraps is not a second implementation to choose from.
     */
    public function testTheMessageNamesADecoratorOnce(): void
    {
        $container = $this->container();
        $container->register('app.hold', TestPurgeHold::class);
        $container->register('app.logging', TestPurgeHold::class)->setDecoratedService('app.hold');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is implemented by "app.logging", but');
        $container->compile();
    }

    #[DoesNotPerformAssertions]
    public function testAServiceUnderTheInterfaceIdOrFromAFactoryIsFine(): void
    {
        $container = $this->container();
        $container->register(ChatPurgeHoldInterface::class, ChatPurgeHoldInterface::class)->setFactory([self::class, 'hold']);
        $container->compile();
    }

    public function testTwoServicesWithoutAnAliasFailTheBuild(): void
    {
        $container = $this->container();
        $container->register('app.b', TestPurgeHold::class);
        $container->register('app.a', TestPurgeHold::class);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ChatPurgeHoldInterface is implemented by "app.a", "app.b", but nothing is aliased to the interface');
        $container->compile();
    }

    public function testOneServiceWithoutAnAliasFailsTheBuild(): void
    {
        $container = $this->container();
        $container->register('app.base', TestPurgeHold::class)->setAbstract(true);
        $container->setDefinition('app.child', new ChildDefinition('app.base'));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is implemented by "app.child", but');
        $container->compile();
    }

    public function testAnAliasToAServiceThatDoesNotExistFailsTheBuild(): void
    {
        $container = $this->container();
        $container->setAlias(ChatPurgeHoldInterface::class, 'app.typo');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is aliased to "app.typo", which is not a service');
        $container->compile();
    }

    public function testAnAliasToAnotherKindOfServiceFailsTheBuild(): void
    {
        $container = $this->container();
        $container->register('app.other', stdClass::class);
        $container->setAlias(ChatPurgeHoldInterface::class, 'app.other');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('the service "app.other" (stdClass) of');
        $container->compile();
    }

    /**
     * A factory of the application.
     */
    public static function hold(): ChatPurgeHoldInterface
    {
        return new TestPurgeHold();
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new PurgeHoldPass(), PassConfig::TYPE_OPTIMIZE);

        return $container;
    }
}
