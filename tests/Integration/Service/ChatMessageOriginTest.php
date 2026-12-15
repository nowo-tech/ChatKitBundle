<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Service;

use InvalidArgumentException;
use LogicException;
use Nowo\ChatKitBundle\Contract\ChatMessageActionsWithOriginInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingWithOriginInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceInterface;
use Nowo\ChatKitBundle\Contract\ChatServiceWithOriginInterface;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Model\ChatMessageView;
use Nowo\ChatKitBundle\Privacy\ChatPersonalData;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Search\ChatMessageSearchHit;
use Nowo\ChatKitBundle\Search\ChatMessageSearchQuery;
use Nowo\ChatKitBundle\Search\ChatSearchQueryException;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Security\ChatVoter;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatMessaging;
use Nowo\ChatKitBundle\Service\ChatPresenter;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\PreOriginChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Twig\ChatDockExtension;

use function array_map;
use function array_slice;
use function str_repeat;

/**
 * 2.20 (CK-MCP-ORIGIN, Beacon D-20261214-08): the per-message origin end to end — send, thread reply and edit through the
 * services a host's MCP server calls, the refusal of a value outside the slug rule before any write, the payloads every
 * reader gets, and the allowed-conversation filter of message search (`null`, `[]`, one uuid; it narrows, never widens).
 */
final class ChatMessageOriginTest extends DatabaseTestCase
{
    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => [
            'search'       => ['enabled' => true],
            'message_menu' => ['threads' => ['enabled' => true]],
            'origins'      => ['labels' => ['mcp' => 'chat.origin.agent', 'import' => 'chat.edited']],
        ]]];
    }

    public function testTheServicesAreAliasedToTheirOriginInterfaces(): void
    {
        self::assertInstanceOf(ChatService::class, $this->get(ChatServiceWithOriginInterface::class));
        self::assertInstanceOf(ChatMessaging::class, $this->get(ChatMessagingWithOriginInterface::class));
        self::assertInstanceOf(ChatMessageActionsWithOriginInterface::class, $this->get(ChatMessageActionsWithOriginInterface::class));
    }

    public function testSendReplyAndEditRoundTrip(): void
    {
        $messaging = $this->get(ChatMessagingWithOriginInterface::class);
        $actions   = $this->get(ChatMessageActionsWithOriginInterface::class);
        $ana       = $this->user('Ana');
        $luis      = $this->user('Luis');
        $dm        = $this->get(ChatService::class)->openDirect($ana, $luis);

        $sent = $messaging->send($ana, $dm->getUuid(), 'written by an agent', 'mcp');
        self::assertSame('mcp', $sent->origin);
        self::assertNull($sent->editedOrigin);
        $typed = $messaging->send($ana, $dm->getUuid(), 'typed');
        self::assertNull($typed->origin, 'no origin: typed by a person, as in 2.19');

        $reply = $actions->replyInThread($ana, $dm->getUuid(), $typed->uuid, 'a reply by an agent', 'key-1', 'mcp');
        self::assertSame('mcp', $reply->origin);
        self::assertSame($reply->uuid, $actions->replyInThread($ana, $dm->getUuid(), $typed->uuid, 'a reply by an agent', 'key-1', 'mcp')->uuid, 'a replay');
        try {
            $actions->replyInThread($ana, $dm->getUuid(), $typed->uuid, 'a reply by an agent', 'key-1');
            self::fail('a replay with another origin is a mismatch');
        } catch (InvalidArgumentException $mismatch) {
            self::assertSame('idempotency_mismatch', $mismatch->getMessage());
        }
        $personReply = $actions->replyInThread($luis, $dm->getUuid(), $typed->uuid, 'typed reply', 'key-2');
        self::assertNull($personReply->origin);

        // The agent edits a typed message: the first origin stays (none), the edit is recorded.
        $edited = $messaging->edit($ana, $dm->getUuid(), $typed->uuid, 'typed, then edited by an agent', 'mcp');
        self::assertNull($edited->origin);
        self::assertSame('mcp', $edited->editedOrigin);
        // A person edits the agent's message: it keeps `mcp`, the latest edit is a person's.
        $again = $messaging->edit($ana, $dm->getUuid(), $sent->uuid, 'fixed by hand');
        self::assertSame('mcp', $again->origin);
        self::assertNull($again->editedOrigin);
        $this->get(ChatServiceWithOriginInterface::class)->edit($this->message($sent->uuid), 'agent again', 'import');

        $this->em->clear();
        $stored = $this->message($sent->uuid);
        self::assertSame('mcp', $stored->getOrigin());
        self::assertSame('import', $stored->getEditedOrigin());
        self::assertSame('mcp', ChatMessageView::of($stored)->origin);
    }

    public function testAnInvalidOriginIsRefusedBeforeAnyWrite(): void
    {
        $messaging = $this->get(ChatMessagingWithOriginInterface::class);
        $actions   = $this->get(ChatMessageActionsWithOriginInterface::class);
        $chat      = $this->get(ChatService::class);
        $ana       = $this->user('Ana');
        $dm        = $chat->openDirect($ana, $this->user('Luis'));
        $kept      = $chat->send($ana, $dm, 'kept');

        foreach (['MCP', '', 'mcp agent', '1mcp', 'm' . str_repeat('x', 32), "mcp\n", 'mcp<script>'] as $bad) {
            foreach ([
                static fn () => $messaging->send($ana, $dm->getUuid(), 'x', $bad),
                static fn () => $messaging->edit($ana, $dm->getUuid(), $kept->getUuid(), 'changed', $bad),
                static fn () => $actions->replyInThread($ana, $dm->getUuid(), $kept->getUuid(), 'x', 'k-' . $bad, $bad),
            ] as $call) {
                try {
                    $call();
                    self::fail('refused: ' . $bad);
                } catch (InvalidArgumentException $refused) {
                    self::assertSame(ChatMessageOrigin::INVALID, $refused->getMessage());
                }
            }
        }
        $this->em->clear();
        self::assertSame(1, $this->em->getRepository(ChatMessage::class)->count([]), 'nothing was written');
        self::assertSame('kept', $this->message($kept->getUuid())->getBody());
        self::assertTrue(ChatMessageOrigin::isValid('m' . str_repeat('x', 31)));
        self::assertFalse(ChatMessageOrigin::isValid(null));
    }

    public function testTheOriginOfAStoredMessageNeverChanges(): void
    {
        $chat    = $this->get(ChatService::class);
        $ana     = $this->user('Ana');
        $message = $chat->send($ana, $chat->openDirect($ana, $this->user('Luis')), 'x', 'mcp');

        $this->expectException(LogicException::class);
        $message->originate(null);
    }

    public function testAHandWrittenValueOutsideTheRuleIsNeverShown(): void
    {
        $chat    = $this->get(ChatService::class);
        $ana     = $this->user('Ana');
        $message = $chat->send($ana, $chat->openDirect($ana, $this->user('Luis')), 'x');
        $this->em->getConnection()->executeStatement('UPDATE nowo_chat_message SET origin = ?, edited_origin = ? WHERE id = ?', ['<b>MCP</b>', 'Bad Value', $message->getId()]);
        $this->em->clear();

        $stored = $this->message($message->getUuid());
        self::assertNull($stored->getOrigin());
        self::assertNull($stored->getEditedOrigin());
        self::assertArrayNotHasKey('origin', $this->get(ChatPresenter::class)->message($stored, $ana));
    }

    public function testEveryReaderGetsTheOriginInTheirPayloads(): void
    {
        $chat     = $this->get(ChatService::class);
        $realtime = $this->get(RecordingRealtime::class);
        $ana      = $this->user('Ana');
        $luis     = $this->user('Luis');
        $dm       = $chat->openDirect($ana, $luis);
        $typed    = $chat->send($ana, $dm, 'typed');
        $agent    = $chat->send($ana, $dm, 'agent', 'mcp');
        $chat->edit($typed, 'typed, agent edit', 'mcp');
        $presenter = $this->get(ChatPresenter::class);

        self::assertArrayNotHasKey('origin', $presenter->message($typed, $luis), 'a typed message keeps 2.19\'s shape');
        self::assertSame('mcp', $presenter->message($typed, $luis)['editedOrigin']);
        self::assertSame('mcp', $presenter->message($agent, $luis)['origin']);
        self::assertSame('mcp', $presenter->message($agent, $ana)['origin'], 'the author sees it too');
        self::assertArrayNotHasKey('editedOrigin', $presenter->message($agent, $luis));
        self::assertSame('mcp', $realtime->published[1]['payload']['message']['origin'] ?? null, 'the realtime payload');

        $extension = $this->get(ChatDockExtension::class);
        self::assertSame('via agent', $extension->originLabel('mcp'));
        self::assertSame('edited', $extension->originLabel('import'), 'the host\'s key');
        self::assertSame('via agent', $extension->originLabel('api'), 'an origin without a label');
    }

    public function testADecoratedServiceWithoutOriginsRefusesAnOrigin(): void
    {
        $ana       = $this->user('Ana');
        $dm        = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $messaging = $this->messagingOver(new PreOriginChatService($this->get(ChatService::class)));

        self::assertNull($messaging->send($ana, $dm->getUuid(), 'without an origin it works')->origin);
        $this->expectException(LogicException::class);
        $messaging->send($ana, $dm->getUuid(), 'with one it refuses', 'mcp');
    }

    public function testADecoratedServiceWithoutOriginsRefusesAnOriginOnEdit(): void
    {
        $ana       = $this->user('Ana');
        $inner     = $this->get(ChatService::class);
        $dm        = $inner->openDirect($ana, $this->user('Luis'));
        $message   = $inner->send($ana, $dm, 'x');
        $messaging = $this->messagingOver(new PreOriginChatService($inner));

        self::assertSame('y', $messaging->edit($ana, $dm->getUuid(), $message->getUuid(), 'y')->body);
        $this->expectException(LogicException::class);
        $messaging->edit($ana, $dm->getUuid(), $message->getUuid(), 'z', 'mcp');
    }

    public function testTheExportCarriesTheOrigins(): void
    {
        $chat = $this->get(ChatService::class);
        $ana  = $this->user('Ana');
        $dm   = $chat->openDirect($ana, $this->user('Luis'));
        $chat->send($ana, $dm, 'by agent', 'mcp');
        $typed = $chat->send($ana, $dm, 'typed');
        $chat->edit($typed, 'typed, agent edit', 'mcp');

        $rows = $this->get(ChatPersonalData::class)->export($ana)['messages'];
        self::assertSame(['mcp', null], array_column($rows, 'origin'));
        self::assertSame([null, 'mcp'], array_column($rows, 'edited_origin'));
    }

    public function testSearchNarrowsToTheAllowedConversations(): void
    {
        $chat   = $this->get(ChatService::class);
        $search = $this->get(ChatMessageSearch::class);
        $ana    = $this->user('Ana');
        $luis   = $this->user('Luis');
        $eva    = $this->user('Eva');
        $one    = $chat->openDirect($ana, $luis);
        $two    = $chat->openDirect($ana, $eva);
        $others = $chat->openDirect($luis, $eva);
        $room   = $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $chat->send($ana, $one, 'zebra one', 'mcp');
        $chat->send($ana, $two, 'zebra two');
        $chat->send($luis, $others, 'zebra not Ana\'s');
        $chat->send($ana, $room, 'zebra room');

        $conversations = static fn (array $hits): array => array_map(static fn (ChatMessageSearchHit $hit): string => $hit->conversationUuid, $hits);
        self::assertEqualsCanonicalizing([$one->getUuid(), $two->getUuid(), $room->getUuid()], $conversations($search->search($ana, $search->query('zebra'))->hits), 'null: every readable conversation (2.19)');
        self::assertSame([], $search->search($ana, $search->query('zebra', conversationUuids: []))->hits, '[]: none');
        $only = $search->search($ana, $search->query('zebra', conversationUuids: [$one->getUuid(), $one->getUuid(), '  ', str_repeat('x', 65)]));
        self::assertSame([$one->getUuid()], $conversations($only->hits));
        self::assertSame('mcp', $only->hits[0]->origin);
        self::assertSame('mcp', $only->hits[0]->toArray()['origin'] ?? null);
        self::assertArrayNotHasKey('origin', $search->search($ana, $search->query('zebra two'))->hits[0]->toArray());
        // ZKM-L-4: a person's message whose current text an agent wrote shows the badge too.
        $edited = $chat->send($ana, $two, 'quokka original');
        $chat->edit($edited, 'quokka by agent', 'mcp');
        self::assertSame('mcp', $search->search($ana, $search->query('quokka'))->hits[0]->origin);
        // Never widens: a conversation Ana cannot read stays out, even when named.
        self::assertSame([], $search->search($ana, $search->query('zebra', conversationUuids: [$others->getUuid()]))->hits);
        self::assertSame([$room->getUuid()], $conversations($search->search($ana, $search->query('zebra', conversationUuids: [$others->getUuid(), $room->getUuid()]))->hits));
        // Paging stays exact: one hit per page, two allowed conversations, then the end.
        $first = $search->search($ana, $search->query('zebra', conversationUuids: [$one->getUuid(), $two->getUuid()]), 1);
        self::assertCount(1, $first->hits);
        self::assertNotNull($first->next);
        $second = $search->search($ana, $search->query('zebra', cursor: $first->next, conversationUuids: [$one->getUuid(), $two->getUuid()]), 1);
        self::assertCount(1, $second->hits);
        self::assertEqualsCanonicalizing([$one->getUuid(), $two->getUuid()], [...$conversations($first->hits), ...$conversations($second->hits)]);
    }

    public function testTooManyAllowedConversationsAreRefused(): void
    {
        $uuids = [];
        for ($i = 0; $i <= ChatMessageSearchQuery::MAX_ALLOWED_CONVERSATIONS; ++$i) {
            $uuids[] = 'c-' . $i;
        }
        try {
            $this->get(ChatMessageSearch::class)->query('zebra', conversationUuids: $uuids);
            self::fail('refused');
        } catch (ChatSearchQueryException $refused) {
            self::assertSame(ChatSearchQueryException::TOO_MANY_CONVERSATIONS, $refused->errorCode);
            self::assertSame('The search names too many conversations.', $refused->getMessage());
        }
        self::assertCount(ChatMessageSearchQuery::MAX_ALLOWED_CONVERSATIONS, ChatMessageSearchQuery::create('zebra', 1, 100, conversationUuids: array_slice($uuids, 1))->conversationUuids ?? []);
    }

    private function message(string $uuid): ChatMessage
    {
        $message = $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $uuid]);
        self::assertInstanceOf(ChatMessage::class, $message);

        return $message;
    }

    private function messagingOver(ChatServiceInterface $chat): ChatMessaging
    {
        return new ChatMessaging(
            $chat,
            $this->get(ChatConversationRepository::class),
            $this->get(ChatMessageRepository::class),
            $this->em,
            $this->get(ChatVoter::class),
            $this->get(ChatAccess::class),
            markdown: $this->get(ChatMarkdownRenderer::class),
        );
    }
}
