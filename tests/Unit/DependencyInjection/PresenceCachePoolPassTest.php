<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\DependencyInjection;

use ArrayObject;
use Nowo\ChatKitBundle\DependencyInjection\Compiler\PresenceCachePoolPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 2.11: `presence_cache_pool` must name a PSR-6 pool of the container (child definitions of an adapter included).
 */
final class PresenceCachePoolPassTest extends TestCase
{
    public function testAPsr6PoolIsAccepted(): void
    {
        $container = new ContainerBuilder();
        $container->register('cache.adapter.redis', RedisAdapter::class)->setAbstract(true);
        $container->setDefinition('cache.presence', new ChildDefinition('cache.adapter.redis'));
        $container->setAlias(PresenceCachePoolPass::ALIAS, 'cache.presence');
        (new PresenceCachePoolPass())->process($container);

        // A class known only at run time (a factory) is left to the constructor's type check.
        $container = new ContainerBuilder();
        $container->register('cache.factory')->setFactory('make_pool');
        $container->setAlias(PresenceCachePoolPass::ALIAS, 'cache.factory');
        (new PresenceCachePoolPass())->process($container);

        // Nothing to check without the alias.
        (new PresenceCachePoolPass())->process(new ContainerBuilder());
        $this->addToAssertionCount(3);
    }

    public function testTheClassComesFromAParameter(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('pool.class', ArrayAdapter::class);
        $container->register('cache.param', '%pool.class%');
        $container->setAlias(PresenceCachePoolPass::ALIAS, 'cache.param');
        (new PresenceCachePoolPass())->process($container);
        $this->addToAssertionCount(1);
    }

    public function testAnotherServiceIsRefused(): void
    {
        $container = new ContainerBuilder();
        $container->register('not.a.pool', ArrayObject::class);
        $container->setAlias(PresenceCachePoolPass::ALIAS, 'not.a.pool');
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('presence_cache_pool "not.a.pool" is a ArrayObject, not a PSR-6 cache pool');
        (new PresenceCachePoolPass())->process($container);
    }

    public function testAMissingServiceIsRefused(): void
    {
        $container = new ContainerBuilder();
        $container->setAlias(PresenceCachePoolPass::ALIAS, 'cache.missing');
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('presence_cache_pool "cache.missing" is not a service of the container.');
        (new PresenceCachePoolPass())->process($container);
    }
}
