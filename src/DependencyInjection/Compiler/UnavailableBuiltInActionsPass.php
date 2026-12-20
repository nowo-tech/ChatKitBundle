<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function is_array;
use function is_string;
use function sprintf;

/**
 * 2.26: `new_group` is a valid built-in action key, kept for the group conversations the bundle does not have yet; until
 * then it is never offered (no button, no dialog). When the configuration names it (`web_ui.sidebar.conversations_actions`
 * or `web_ui.page.empty_state.actions`), the container build logs that it has no effect.
 */
final class UnavailableBuiltInActionsPass implements CompilerPassInterface
{
    /** Configuration paths that name an action the bundle cannot offer yet (set by the extension). */
    public const string PARAMETER = 'nowo_chat_kit.web_ui.unavailable_actions';

    public const string MESSAGE = 'ChatKit: new_group has no effect until group conversations exist (configured in %s).';

    /**
     * @param ContainerBuilder $container The container being compiled
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER)) {
            return;
        }
        $paths = $container->getParameter(self::PARAMETER);
        if (!is_array($paths)) {
            return;
        }
        foreach ($paths as $path) {
            if (is_string($path)) {
                $container->log($this, sprintf(self::MESSAGE, $path));
            }
        }
    }
}
