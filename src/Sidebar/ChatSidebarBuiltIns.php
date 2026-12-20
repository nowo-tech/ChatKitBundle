<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Sidebar;

use Nowo\ChatKitBundle\Channel\ChatChannels;
use Nowo\ChatKitBundle\ClientApi\ChatWebContext;
use Nowo\ChatKitBundle\Model\ChatSidebarAction;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_values;
use function in_array;

/**
 * 2.26 (CK-SLACK-SIDEBAR): which of the bundle's built-in actions (ChatSidebarAction::BUILT_IN_KINDS) a viewer is offered,
 * the same rules as the dock's own entries:
 *
 * - `new_message`: always (the people picker of the dock);
 * - `explore_channels`: ChatKit-owned channels on (`channels.enabled`);
 * - `create_channel`: channels on and ChatChannelPolicyInterface::canCreate() allowed in at least one of the person's
 *   scopes of the current web context (2.24, ChatWebContext; every scope without one);
 * - `new_group`: never, until the bundle has group conversations (a valid key, kept for them; a configured one is
 *   logged at container build, UnavailableBuiltInActionsPass).
 *
 * An action the bundle would refuse is never offered (deny by default). Stateless (worker mode): asked again on every
 * call; the policy's answers are the host's.
 */
final readonly class ChatSidebarBuiltIns
{
    /** The dock icon of each kind. */
    public const array ICONS = ['explore_channels' => 'search', 'create_channel' => 'plus', 'new_message' => 'compose'];

    /** The dialog size of each kind (forms `md`, the Explore list `wide`). */
    public const array SIZES = ['explore_channels' => 'wide', 'create_channel' => 'md', 'new_message' => 'md'];

    /**
     * @param ChatChannels|null $channels ChatKit-owned channels (creatable scopes); null: no channel action
     * @param ChatWebContext|null $webContext 2.24: the host's context narrows the creatable scopes
     * @param TranslatorInterface|null $translator Default labels (`chat.sidebar_action_<kind>`)
     */
    public function __construct(
        private ?ChatChannels $channels = null,
        private ?ChatWebContext $webContext = null,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * The kinds offered to the viewer, in BUILT_IN_KINDS order.
     *
     * @param ChatUserInterface $viewer The signed-in chat user
     *
     * @return list<string>
     */
    public function offered(ChatUserInterface $viewer): array
    {
        $kinds = ['new_message'];
        if ($this->channels instanceof ChatChannels && $this->channels->enabled()) {
            $kinds[] = 'explore_channels';
            if ($this->canCreate($this->channels, $viewer)) {
                $kinds[] = 'create_channel';
            }
        }

        return array_values(array_filter(ChatSidebarAction::BUILT_IN_KINDS, static fn (string $kind): bool => in_array($kind, $kinds, true)));
    }

    /**
     * The view rows of the given kinds the viewer is offered (the configuration's `conversations_actions`, the empty
     * state's actions), in the given order.
     *
     * @param ChatUserInterface $viewer The signed-in chat user
     * @param list<string> $kinds Kinds asked for (unknown ones are left out)
     * @param list<string>|null $offered offered() already computed for this viewer, or null
     *
     * @return list<array{key: string, label: string, url: null, dialogUrl: null, dialogSize: string, icon: string|null, iconSvg?: string, builtIn: string}>
     */
    public function rows(ChatUserInterface $viewer, array $kinds, ?array $offered = null): array
    {
        if ($kinds === []) {
            return [];
        }
        $offered ??= $this->offered($viewer);
        $rows = [];
        foreach ($kinds as $kind) {
            if (in_array($kind, $offered, true) && !isset($rows[$kind])) {
                $rows[$kind] = $this->row($kind, $kind, null, null);
            }
        }

        return array_values($rows);
    }

    /**
     * One built-in action as the dock receives it.
     *
     * @param string $kind One of BUILT_IN_KINDS
     * @param string $key Key within the section
     * @param string|null $label The host's label (already cleaned), or null for the bundle's
     * @param array{icon: string|null, iconSvg?: string}|null $icon The host's icon, or null for the kind's
     *
     * @return array{key: string, label: string, url: null, dialogUrl: null, dialogSize: string, icon: string|null, iconSvg?: string, builtIn: string}
     */
    public function row(string $kind, string $key, ?string $label, ?array $icon): array
    {
        return [
            'key'        => $key,
            'label'      => $label ?? $this->label($kind),
            'url'        => null,
            'dialogUrl'  => null,
            'dialogSize' => self::SIZES[$kind] ?? 'md',
        ] + ($icon ?? ['icon' => self::ICONS[$kind] ?? 'plus']) + ['builtIn' => $kind];
    }

    /**
     * The bundle's label of a kind.
     */
    private function label(string $kind): string
    {
        $key = 'chat.sidebar_action_' . $kind;
        if (!$this->translator instanceof TranslatorInterface) {
            return $key;
        }

        return $this->translator->trans($key, [], ChatPresenter::DOMAIN);
    }

    /**
     * Whether the viewer may create a channel in at least one scope of the current web context.
     */
    private function canCreate(ChatChannels $channels, ChatUserInterface $viewer): bool
    {
        $context = $this->webContext?->keyFor($viewer);
        foreach ($channels->scopes($viewer)['scopes'] as $scope) {
            if ($scope['canCreate'] && ($context === null || $channels->contextOf($scope['key']) === $context)) {
                return true;
            }
        }

        return false;
    }
}
