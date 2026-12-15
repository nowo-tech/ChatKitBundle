<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Channel;

use Nowo\ChatKitBundle\Channel\ChatChannelActionException;
use Nowo\ChatKitBundle\Channel\ChatChannelManager;
use Nowo\ChatKitBundle\Channel\ChatOwnedChannels;
use Nowo\ChatKitBundle\Controller\ChatPageController;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ChatChannelOrigin;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatChannelChangedEvent;
use Nowo\ChatKitBundle\Model\ChatChannelDraft;
use Nowo\ChatKitBundle\Model\ChatGroupRef;
use Nowo\ChatKitBundle\Repository\ChatChannelRuleRepository;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use ReflectionMethod;

/**
 * 2.19.1 (audit ZKF): replays never show or write more than the first request did — a create replay is a 404 once the
 * creator cannot see the channel (L1), a members replay writes nothing (L6); the settings of an archived channel are
 * 409 `archived` (I4); the full page's conversations carry the `channel` block (L7).
 */
final class ChatChannelReplayTest extends ChannelTestCase
{
    public function testACreateReplayIsA404OnceTheCreatorCannotSeeTheChannel(): void
    {
        $ana                = $this->user('Ana');
        $luis               = $this->user('Luis');
        $key                = ChatChannelManager::idempotencyKey('web', 'replay-1');
        $draft              = new ChatChannelDraft('Ops', null, ChatChannelVisibility::Private, null, [$luis->getChatPublicId() => ChatChannelRole::Admin]);
        [$channel]          = $this->manager()->create($ana, $draft, ChatChannelOrigin::Web, $key, 'hash');
        [$again, $replayed] = $this->manager()->create($ana, $draft, ChatChannelOrigin::Web, $key, 'hash');
        self::assertTrue($replayed);
        self::assertSame($channel->getUuid(), $again->getUuid());

        // Luis removes Ana from the private channel: her replay no longer shows it.
        $anaRule = $this->get(ChatChannelRuleRepository::class)->personRule($channel, $ana) ?? self::fail('no rule');
        $this->manager()->removeRule($luis, $channel, $anaRule->getUuid(), ChatChannelOrigin::Web);
        self::assertRefused('not_found', 404, fn (): mixed => $this->manager()->create($ana, $draft, ChatChannelOrigin::Web, $key, 'hash'));
    }

    public function testAMembersReplayWritesNothing(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $channel = $this->createChannel($ana, 'Ops');
        $people  = [$luis->getChatPublicId() => ChatChannelRole::Member];
        $first   = $this->manager()->addRules($ana, $channel, $people, [], ChatChannelOrigin::Web, 'add-1', 'hash');
        self::assertCount(1, $first['added']);
        $again = $this->manager()->addRules($ana, $channel, $people, [], ChatChannelOrigin::Web, 'add-1', 'hash');
        self::assertSame([[], [$first['added'][0]->getUuid()], true], [$again['added'], array_map(static fn ($rule): string => $rule->getUuid(), $again['unchanged']), $again['replayed']]);

        // Luis leaves; the replay of the same request does not add him back, posts no line and fires no event.
        $this->manager()->leave($luis, $channel, ChatChannelOrigin::Web);
        $lines = $this->em->getRepository(ChatMessage::class)->count(['conversation' => $channel->getConversation()]);
        $heard = $this->record(ChatChannelChangedEvent::class);
        $after = $this->manager()->addRules($ana, $channel, $people, [], ChatChannelOrigin::Web, 'add-1', 'hash');

        self::assertSame(['added' => [], 'unchanged' => [], 'replayed' => true], $after);
        self::assertFalse($this->get(ChatOwnedChannels::class)->isMember($luis, $channel));
        self::assertSame($lines, $this->em->getRepository(ChatMessage::class)->count(['conversation' => $channel->getConversation()]));
        self::assertSame([], $heard->events);

        // A group: the replay reports the group rule it holds now.
        $design = [new ChatGroupRef('user_group', 'design')];
        $group  = $this->manager()->addRules($ana, $channel, [], $design, ChatChannelOrigin::Web, 'add-2', 'hash-g');
        $replay = $this->manager()->addRules($ana, $channel, [], $design, ChatChannelOrigin::Web, 'add-2', 'hash-g');
        self::assertSame([$group['added'][0]->getUuid()], array_map(static fn ($rule): string => $rule->getUuid(), $replay['unchanged']));
    }

    public function testTheSettingsOfAnArchivedChannelAreReadOnly(): void
    {
        $ana     = $this->user('Ana');
        $channel = $this->createChannel($ana, 'Ops');
        $this->manager()->archive($ana, $channel, true, ChatChannelOrigin::Web);

        self::assertRefused('archived', 409, fn (): mixed => $this->manager()->update($ana, $channel, 'Renamed', false, null, null, ChatChannelOrigin::Web));
        self::assertSame('Ops', $channel->getName());
        $this->manager()->archive($ana, $channel, false, ChatChannelOrigin::Web);
        self::assertSame('Renamed', $this->manager()->update($ana, $channel, 'Renamed', false, null, null, ChatChannelOrigin::Web)->getName());
    }

    public function testThePageConversationsCarryTheChannelBlock(): void
    {
        $ana     = $this->user('Ana');
        $luis    = $this->user('Luis');
        $channel = $this->createChannel($ana, 'Ops');
        $direct  = $this->get(ChatService::class)->openDirect($ana, $luis);
        $summary = new ReflectionMethod(ChatPageController::class, 'summary');
        $page    = $this->get(ChatPageController::class);

        self::assertSame(['uuid' => $channel->getUuid(), 'visibility' => 'public', 'archived' => false, 'myRole' => 'admin'], $summary->invoke($page, $channel->getConversation(), $ana)['channel']);
        self::assertNull($summary->invoke($page, $direct, $ana)['channel']);
    }

    /**
     * @param callable(): mixed $call
     */
    private static function assertRefused(string $error, int $status, callable $call): void
    {
        try {
            $call();
            self::fail('Expected ' . $error);
        } catch (ChatChannelActionException $refused) {
            self::assertSame([$error, $status], [$refused->error, $refused->status]);
        }
    }
}
