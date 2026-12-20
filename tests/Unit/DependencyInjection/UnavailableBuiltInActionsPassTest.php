<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\DependencyInjection;

use Nowo\ChatKitBundle\DependencyInjection\Compiler\UnavailableBuiltInActionsPass;
use Nowo\ChatKitBundle\DependencyInjection\NowoChatKitExtension;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_values;

/**
 * 2.26: `new_group` waits for group conversations — a configured one is logged at container build, never offered.
 */
final class UnavailableBuiltInActionsPassTest extends TestCase
{
    public function testAConfiguredNewGroupIsLoggedAtBuild(): void
    {
        $container = $this->load(['sidebar' => ['conversations_actions' => ['new_message', 'new_group']], 'page' => ['empty_state' => ['enabled' => true, 'actions' => ['new_group']]]]);
        self::assertSame(['web_ui.sidebar.conversations_actions', 'web_ui.page.empty_state.actions'], $container->getParameter(UnavailableBuiltInActionsPass::PARAMETER));
        (new UnavailableBuiltInActionsPass())->process($container);
        self::assertSame([
            UnavailableBuiltInActionsPass::class . ': ChatKit: new_group has no effect until group conversations exist (configured in web_ui.sidebar.conversations_actions).',
            UnavailableBuiltInActionsPass::class . ': ChatKit: new_group has no effect until group conversations exist (configured in web_ui.page.empty_state.actions).',
        ], array_values($container->getCompiler()->getLog()));
    }

    public function testNothingIsLoggedOtherwise(): void
    {
        $container = $this->load(['sidebar' => ['conversations_actions' => ['new_message']]]);
        self::assertSame([], $container->getParameter(UnavailableBuiltInActionsPass::PARAMETER));
        (new UnavailableBuiltInActionsPass())->process($container);
        self::assertSame([], $container->getCompiler()->getLog());

        // Without the parameter, or with an odd one.
        $bare = new ContainerBuilder();
        (new UnavailableBuiltInActionsPass())->process($bare);
        $bare->setParameter(UnavailableBuiltInActionsPass::PARAMETER, 'x');
        (new UnavailableBuiltInActionsPass())->process($bare);
        $bare->setParameter(UnavailableBuiltInActionsPass::PARAMETER, [1]);
        (new UnavailableBuiltInActionsPass())->process($bare);
        self::assertSame([], $bare->getCompiler()->getLog());
    }

    /**
     * @param array<string, mixed> $webUi
     */
    private function load(array $webUi): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new NowoChatKitExtension())->load([['profiles' => ['default' => ['user_class' => TestUser::class, 'web_ui' => $webUi]]]], $container);

        return $container;
    }
}
