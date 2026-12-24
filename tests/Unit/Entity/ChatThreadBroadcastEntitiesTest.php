<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Entity;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Enum\ConversationKind;
use Nowo\ChatKitBundle\Model\ChatThreadContextView;
use Nowo\ChatKitBundle\Search\ChatMessageSearchHit;
use Nowo\ChatKitBundle\Service\ChatMenuOptions;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function mb_strlen;
use function str_repeat;

/**
 * 2.42 (spec 027): the broadcast flag of a reply, its per-reader context, where it is allowed and the menu option.
 */
final class ChatThreadBroadcastEntitiesTest extends TestCase
{
    public function testTheFlagBelongsToARepliesOnly(): void
    {
        $ana  = $this->user('Ana', 1);
        $room = ChatConversation::channel('project:acme');
        $root = new ChatMessage($room, $ana, 'root', '<p>root</p>');
        $loud = new ChatMessage($room, $ana, 'loud', '<p>loud</p>');
        $loud->replyIn($root, true);
        $quiet = new ChatMessage($room, $ana, 'quiet', '<p>quiet</p>');
        $quiet->replyIn($root);
        self::assertTrue($loud->isThreadBroadcast());
        self::assertFalse($quiet->isThreadBroadcast());
        self::assertFalse($root->isThreadBroadcast());
        // Only an imported live reply is marked by a re-import (native ones never).
        self::assertFalse($quiet->markImportedBroadcast());
        self::assertFalse($quiet->isThreadBroadcast());
        self::assertFalse($root->markImportedBroadcast());
    }

    public function testTheContextOfABroadcastReply(): void
    {
        $ana  = $this->user('Ana', 1);
        $room = ChatConversation::channel('project:acme');
        $root = new ChatMessage($room, $ana, '**Deploy** at five? ' . str_repeat('x', 100), '<p>Deploy</p>');
        $loud = new ChatMessage($room, $ana, 'yes', '<p>yes</p>');
        $loud->replyIn($root, true);
        $context = ChatThreadContextView::of($loud);
        self::assertInstanceOf(ChatThreadContextView::class, $context);
        self::assertSame($root->getUuid(), $context->rootUuid);
        self::assertSame($ana->getChatPublicId(), $context->authorPublicId);
        self::assertNotNull($context->excerpt);
        self::assertStringStartsWith('Deploy at five?', $context->excerpt);
        self::assertLessThanOrEqual(ChatThreadContextView::EXCERPT_LENGTH + 1, mb_strlen($context->excerpt));
        self::assertFalse($context->deleted);

        // A root holding a #reference has no excerpt (the reader may not see its title).
        $referenced = new ChatMessage($room, $ana, 'see #[Spec](task:12)', '<p>see</p>');
        self::assertNull(ChatThreadContextView::excerptOf($referenced));

        // A deleted root: no author, no excerpt; a deleted reply: no context at all.
        $root->delete($ana);
        $gone = ChatThreadContextView::of($loud);
        self::assertNotNull($gone);
        self::assertSame([null, null, true], [$gone->authorPublicId, $gone->excerpt, $gone->deleted]);
        $loud->delete($ana);
        self::assertNull(ChatThreadContextView::of($loud));

        // A plain reply has none.
        $quiet = new ChatMessage($room, $ana, 'q', '<p>q</p>');
        $quiet->replyIn($referenced);
        self::assertNull(ChatThreadContextView::of($quiet));
    }

    public function testWhereAndWhenItIsOffered(): void
    {
        $ana  = $this->user('Ana', 1);
        $luis = $this->user('Luis', 2);
        self::assertTrue(ChatThreads::broadcastable(ChatConversation::channel('project:acme')));
        self::assertTrue(ChatThreads::broadcastable(ChatConversation::direct($ana, $luis)));
        self::assertFalse(ChatThreads::broadcastable(ChatConversation::support($ana)));

        self::assertFalse((new ChatMenuOptions())->threadBroadcastEnabled(), 'threads off');
        self::assertTrue((new ChatMenuOptions([], ['enabled' => true]))->threadBroadcastEnabled());
        self::assertTrue((new ChatMenuOptions([], ['enabled' => true, 'broadcast' => true]))->threadBroadcastEnabled());
        self::assertFalse((new ChatMenuOptions([], ['enabled' => true, 'broadcast' => false]))->threadBroadcastEnabled());
    }

    public function testASearchHitSaysSoOnlyWhenTrue(): void
    {
        $hit = self::hit(false);
        self::assertArrayNotHasKey('threadBroadcast', $hit->toArray());
        self::assertTrue(self::hit(true)->toArray()['threadBroadcast'] ?? false);
    }

    private static function hit(bool $broadcast): ChatMessageSearchHit
    {
        return new ChatMessageSearchHit('m-1', 'r-1', 'c-1', ConversationKind::Channel, 'ops', 'Ana', 'p-1', new DateTimeImmutable('2026-12-24T10:00:00Z'), 'snippet', [], threadBroadcast: $broadcast);
    }

    private function user(string $name, int $id): TestUser
    {
        $user = new TestUser($name);
        (new ReflectionProperty(TestUser::class, 'id'))->setValue($user, $id);

        return $user;
    }
}
