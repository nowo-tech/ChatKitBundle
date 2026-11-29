<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\DependencyInjection\Compiler;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function class_exists;
use function is_a;
use function is_string;
use function sprintf;

/**
 * 2.11: `presence_cache_pool` (the desktop heartbeats' pool, alias {@see self::ALIAS}) must name a service of the
 * container that is a PSR-6 pool (`Psr\Cache\CacheItemPoolInterface`, which every Symfony cache pool is). The class is
 * read from the definition, through the parents of a child definition (`framework.cache.pools` builds child
 * definitions of an adapter). A definition whose class is only known at run time (a factory) is left to the
 * constructor's type check.
 */
final class PresenceCachePoolPass implements CompilerPassInterface
{
    /** The alias of the heartbeats' pool. */
    public const string ALIAS = 'nowo_chat_kit.presence_cache';

    /**
     * @param ContainerBuilder $container The container being compiled
     *
     * @throws InvalidConfigurationException When the service is missing or is not a PSR-6 pool
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasAlias(self::ALIAS)) {
            return;
        }
        $id = (string) $container->getAlias(self::ALIAS);
        if (!$container->has($id)) {
            throw new InvalidConfigurationException(sprintf('nowo_chat_kit: presence_cache_pool "%s" is not a service of the container.', $id));
        }
        $class = self::classOf($container, $container->findDefinition($id));
        if ($class !== null && class_exists($class) && !is_a($class, CacheItemPoolInterface::class, true)) {
            throw new InvalidConfigurationException(sprintf('nowo_chat_kit: presence_cache_pool "%s" is a %s, not a PSR-6 cache pool (Psr\Cache\CacheItemPoolInterface).', $id, $class));
        }
    }

    /** The class of a definition, through the parents of a child definition; null when not known at build time. */
    private static function classOf(ContainerBuilder $container, Definition $definition): ?string
    {
        $class = $container->getParameterBag()->resolveValue($definition->getClass());
        while ($class === null && $definition instanceof ChildDefinition && $container->has($definition->getParent())) {
            $definition = $container->findDefinition($definition->getParent());
            $class      = $container->getParameterBag()->resolveValue($definition->getClass());
        }

        return is_string($class) ? $class : null;
    }
}
