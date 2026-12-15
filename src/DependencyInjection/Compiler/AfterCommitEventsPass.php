<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\DependencyInjection\Compiler;

use Nowo\ChatKitBundle\Transaction\ChatAfterCommitEventDispatcher;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function is_array;
use function is_string;
use function str_starts_with;

/**
 * 2.20 (CK-MCP-ORIGIN, `defer_side_effects_to_commit: true`): every service of the bundle (a class of the
 * `Nowo\ChatKitBundle\` namespace, its inline definitions included) that was given the application's event dispatcher
 * (`event_dispatcher`, explicitly or by autowiring `EventDispatcherInterface`) gets {@see ChatAfterCommitEventDispatcher}
 * instead, so its events wait for the commit of an application's transaction. Host services are never touched. Without
 * the option (the parameter false or missing) nothing changes.
 *
 * Runs after autowiring (before the removing passes), so autowired arguments are rewritten too.
 *
 * @internal
 */
final class AfterCommitEventsPass implements CompilerPassInterface
{
    /** The option's parameter. */
    public const string PARAMETER = 'nowo_chat_kit.defer_side_effects_to_commit';

    /**
     * @param ContainerBuilder $container The container being compiled
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER) || $container->getParameter(self::PARAMETER) !== true || !$container->hasDefinition(ChatAfterCommitEventDispatcher::class)) {
            return;
        }
        $dispatcher = $this->resolve($container, 'event_dispatcher');
        foreach ($container->getDefinitions() as $id => $definition) {
            $class = $definition->getClass() ?? $id;
            if (!is_string($class) || !str_starts_with($class, 'Nowo\\ChatKitBundle\\') || str_starts_with($class, 'Nowo\\ChatKitBundle\\Tests\\') || $class === ChatAfterCommitEventDispatcher::class) {
                continue;
            }
            $this->rewrite($container, $definition, $dispatcher);
        }
    }

    private function rewrite(ContainerBuilder $container, Definition $definition, string $dispatcher): void
    {
        /** @var array<int|string, mixed> $arguments */
        $arguments = $this->replace($container, $definition->getArguments(), $dispatcher);
        $definition->setArguments($arguments);
        /** @var array<string, mixed> $properties */
        $properties = $this->replace($container, $definition->getProperties(), $dispatcher);
        $definition->setProperties($properties);
        $calls = [];
        foreach ($definition->getMethodCalls() as $call) {
            $call[1] = $this->replace($container, $call[1], $dispatcher);
            $calls[] = $call;
        }
        /* @var list<array{0: string, 1: array<mixed>, 2?: bool}> $calls */
        $definition->setMethodCalls($calls);
    }

    private function replace(ContainerBuilder $container, mixed $value, string $dispatcher): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->replace($container, $item, $dispatcher);
            }

            return $value;
        }
        if ($value instanceof ArgumentInterface) {
            /** @var array<int|string, mixed> $values */
            $values = $this->replace($container, $value->getValues(), $dispatcher);
            $value->setValues($values);

            return $value;
        }
        if ($value instanceof Definition) {
            $this->rewrite($container, $value, $dispatcher);

            return $value;
        }
        if ($value instanceof Reference && $this->resolve($container, (string) $value) === $dispatcher) {
            return new Reference(ChatAfterCommitEventDispatcher::class, $value->getInvalidBehavior());
        }

        return $value;
    }

    private function resolve(ContainerBuilder $container, string $id): string
    {
        $seen = [];
        while ($container->hasAlias($id) && !isset($seen[$id])) {
            $seen[$id] = true;
            $id        = (string) $container->getAlias($id);
        }

        return $id;
    }
}
