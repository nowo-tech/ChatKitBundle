<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\DependencyInjection;

use Nowo\ChatKitBundle\DependencyInjection\Compiler\AfterCommitEventsPass;
use Nowo\ChatKitBundle\Realtime\ChatPublisher;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Transaction\ChatAfterCommitEventDispatcher;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * 2.20 (CK-MCP-ORIGIN): with `defer_side_effects_to_commit`, only the bundle's services are moved onto the holding
 * dispatcher — arguments, properties, method calls, iterators and inline definitions, by alias too — and nothing
 * changes without the option.
 */
final class AfterCommitEventsPassTest extends TestCase
{
    public function testTheBundleServicesGetTheHoldingDispatcher(): void
    {
        $container = $this->container(true);
        (new AfterCommitEventsPass())->process($container);

        $service = $container->getDefinition(ChatService::class);
        self::assertSame(ChatAfterCommitEventDispatcher::class, (string) $service->getArgument(0));
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $service->getArgument(0)->getInvalidBehavior());
        self::assertSame('kept', $service->getArgument(1));
        self::assertSame(ChatAfterCommitEventDispatcher::class, (string) $service->getProperties()['events']);
        self::assertSame(ChatAfterCommitEventDispatcher::class, (string) $service->getMethodCalls()[0][1][0]);
        $iterator = $service->getArgument(2);
        self::assertInstanceOf(IteratorArgument::class, $iterator);
        self::assertSame(ChatAfterCommitEventDispatcher::class, (string) $iterator->getValues()[0]);
        $inline = $service->getArgument(3);
        self::assertInstanceOf(Definition::class, $inline);
        self::assertSame(ChatAfterCommitEventDispatcher::class, (string) $inline->getArgument(0));
        self::assertSame('other', (string) $service->getArgument(4));

        self::assertSame('event_dispatcher', (string) $container->getDefinition(ChatAfterCommitEventDispatcher::class)->getArgument(0), 'its own inner dispatcher stays');
        self::assertSame(EventDispatcherInterface::class, (string) $container->getDefinition('host.service')->getArgument(0), 'host services are never touched');
        self::assertSame('event_dispatcher', (string) $container->getDefinition('Nowo\ChatKitBundle\Tests\Fake')->getArgument(0), 'nor the bundle\'s tests');
    }

    public function testNothingChangesWithoutTheOption(): void
    {
        foreach ([false, null] as $enabled) {
            $container = $this->container($enabled);
            (new AfterCommitEventsPass())->process($container);
            self::assertSame(EventDispatcherInterface::class, (string) $container->getDefinition(ChatService::class)->getArgument(0));
        }
    }

    private function container(?bool $enabled): ContainerBuilder
    {
        $container = new ContainerBuilder();
        if ($enabled !== null) {
            $container->setParameter(AfterCommitEventsPass::PARAMETER, $enabled);
        }
        $container->register('event_dispatcher', stdClass::class);
        $container->setAlias(EventDispatcherInterface::class, 'event_dispatcher');
        $container->register(ChatAfterCommitEventDispatcher::class, ChatAfterCommitEventDispatcher::class)->setArguments([new Reference('event_dispatcher')]);
        $container->register(ChatService::class, ChatService::class)
            ->setArguments([
                new Reference(EventDispatcherInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                'kept',
                new IteratorArgument([new Reference('event_dispatcher')]),
                (new Definition(ChatPublisher::class))->setArguments([new Reference('event_dispatcher')]),
                new Reference('other'),
            ])
            ->setProperty('events', new Reference('event_dispatcher'))
            ->addMethodCall('setEvents', [new Reference('event_dispatcher')]);
        $container->register('host.service', stdClass::class)->setArguments([new Reference(EventDispatcherInterface::class)]);
        $container->register('Nowo\ChatKitBundle\Tests\Fake', stdClass::class)->setArguments([new Reference('event_dispatcher')]);

        return $container;
    }
}
