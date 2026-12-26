<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Chat;

use Nowo\ChatKitBundle\Contract\ChatChannelSettingsLinksInterface;
use Nowo\ChatKitBundle\Model\ChatChannelView;
use Nowo\ChatKitBundle\Model\ChatHostLink;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use RuntimeException;

use function array_map;
use function range;

/**
 * 2.46: the test host's links of Channel settings, like Beacon's: "Previous histories" only for whoever manages the
 * channel (its label carries markup the dock must show as text). `$mode`: `throw` fails, `stray` adds an element that
 * is not a ChatHostLink, `many` answers more links than the cap. `$calls` records each question.
 */
final class TestChannelSettingsLinks implements ChatChannelSettingsLinksInterface
{
    /** The label of the managers' link (markup on purpose). */
    public const string LABEL = 'Previous <b>histories</b> & "more"';

    public string $mode = 'managers';

    /** @var list<array{viewer: string, channel: ChatChannelView}> */
    public array $calls = [];

    public function linksFor(ChatUserInterface $viewer, ChatChannelView $channel): array
    {
        $this->calls[] = ['viewer' => $viewer->getChatDisplayName(), 'channel' => $channel];
        /** @var list<ChatHostLink> $stray a stray element on purpose: ChatKit must drop it alone */
        $stray = ['/not-a-link', new ChatHostLink('Board', '/board/' . $channel->uuid, 'layout-board')];

        return match ($this->mode) {
            'throw' => throw new RuntimeException('host failure for ' . $viewer->getChatDisplayName()),
            'stray' => $stray,
            'many'  => array_map(static fn (int $index): ChatHostLink => new ChatHostLink('Link ' . $index, '/links/' . $index, 'link'), range(1, 15)),
            default => $channel->canManage ? [new ChatHostLink(self::LABEL, '/chat/channels/' . $channel->uuid . '/histories', 'history')] : [],
        };
    }
}
