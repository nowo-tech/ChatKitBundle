<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support;

use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Entity\ChatChannel;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelPolicy;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestGroupSource;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * 2.19 (spec 010): a kernel with ChatKit-owned channels on (TestChannelPolicy, TestGroupSource), plus helpers.
 */
abstract class ChannelTestCase extends DatabaseTestCase
{
    /**
     * @return array<string, mixed>
     */
    protected static function channelsConfig(string $prefix = 'chatkit:'): array
    {
        return ['profiles' => ['default' => ['channels' => [
            'enabled'      => true,
            'key_prefix'   => $prefix,
            'policy'       => TestChannelPolicy::class,
            'group_source' => TestGroupSource::class,
        ]]]];
    }

    protected function chatKitConfig(): array
    {
        return self::channelsConfig();
    }

    protected function manager(): ChatChannelManager
    {
        return $this->get(ChatChannelManager::class);
    }

    protected function policy(): TestChannelPolicy
    {
        return $this->get(TestChannelPolicy::class);
    }

    protected function groupSource(): TestGroupSource
    {
        return $this->get(TestGroupSource::class);
    }

    /**
     * @param array<string, ChatChannelRole> $people
     * @param list<ChatGroupRef> $groups
     */
    protected function createChannel(TestUser $actor, string $name, ChatChannelVisibility $visibility = ChatChannelVisibility::Public, array $people = [], array $groups = [], ?string $description = null): ChatChannel
    {
        return $this->manager()->create($actor, new ChatChannelDraft($name, $description, $visibility, null, $people, $groups), ChatChannelOrigin::Web)[0];
    }

    /**
     * Records the events of a class.
     *
     * @template E of object
     *
     * @param class-string<E> $class
     *
     * @return object{events: list<E>}
     */
    protected function record(string $class): object
    {
        $heard = new class {
            /** @var list<object> */
            public array $events = [];
        };
        $this->get(EventDispatcherInterface::class)->addListener($class, static function (object $event) use ($heard): void {
            $heard->events[] = $event;
        });

        return $heard; // @phpstan-ignore return.type
    }
}
