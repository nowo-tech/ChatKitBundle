<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\DependencyInjection\Compiler;

use LogicException;
use Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function implode;
use function is_string;
use function sort;
use function sprintf;

/**
 * 2.51 (spec 028): a legal hold is never off in silence. The port is optional, so without this pass ChatKit would hold
 * nothing when the application has a hold service that is not wired to it. The build fails when:
 *
 * - a service implements ChatPurgeHoldInterface and nothing is aliased to the interface (Symfony makes that alias only
 *   for a single implementation it autodiscovers: two implementations, or one defined by hand, get none);
 * - the alias points at a service that does not exist, or whose class does not implement the interface.
 *
 * Runs after the optimization passes: parent definitions, decorators and autoconfiguration are resolved, and nothing was
 * removed yet.
 *
 * @internal
 */
final class PurgeHoldPass implements CompilerPassInterface
{
    /**
     * @param ContainerBuilder $container The container being compiled
     *
     * @throws LogicException When a hold service exists that ChatKit would not ask
     */
    public function process(ContainerBuilder $container): void
    {
        $port = ChatPurgeHoldInterface::class;
        if ($container->hasAlias($port) || $container->hasDefinition($port)) {
            $id   = $port;
            $seen = [];
            while ($container->hasAlias($id) && !isset($seen[$id])) {
                $seen[$id] = true;
                $id        = (string) $container->getAlias($id);
            }
            if (!$container->hasDefinition($id)) {
                throw new LogicException(sprintf('nowo_chat_kit: %s is aliased to "%s", which is not a service, so no legal hold would apply. Alias it to your hold service.', $port, $id));
            }
            $class = $this->classOf($container, $id, $container->getDefinition($id));
            if ($class instanceof ReflectionClass && !$class->implementsInterface($port)) {
                throw new LogicException(sprintf('nowo_chat_kit: the service "%s" (%s) of %s must implement it.', $id, $class->getName(), $port));
            }

            return;
        }
        // What a decorator wraps is not a second implementation.
        $wrapped = [];
        foreach ($container->findTaggedServiceIds('container.decorator') as $tags) {
            foreach ($tags as $tag) {
                $wrapped[(string) ($tag['inner'] ?? '')] = true;
            }
        }
        $found = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!isset($wrapped[$id]) && !$definition->isAbstract() && !$definition->hasTag('container.excluded') && $this->classOf($container, $id, $definition)?->implementsInterface($port) === true) {
                $found[] = '"' . $id . '"';
            }
        }
        if ($found !== []) {
            sort($found);

            throw new LogicException(sprintf('nowo_chat_kit: %1$s is implemented by %2$s, but nothing is aliased to the interface, so no legal hold would apply. Alias the service ChatKit has to ask ("%1$s: \'@your_service\'" in config/services.yaml), or exclude the class from the container.', $port, implode(', ', $found)));
        }
    }

    /**
     * The class of a definition; null when it cannot be known or loaded.
     *
     * @return ReflectionClass<object>|null
     */
    private function classOf(ContainerBuilder $container, string $id, Definition $definition): ?ReflectionClass
    {
        $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);

        return is_string($class) ? $container->getReflectionClass($class, false) : null;
    }
}
