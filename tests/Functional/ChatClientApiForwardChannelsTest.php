<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Event\ChatMessageForwardingEvent;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function array_filter;
use function array_intersect_key;
use function array_replace_recursive;
use function array_values;
use function assert;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.33 (spec 018): forward into a ChatKit-owned channel through the client API — only in the context its scope maps to,
 * never once archived, and a channel archived between the checks and the write refuses the forward under the channel
 * row's lock (nothing written).
 */
final class ChatClientApiForwardChannelsTest extends ChannelTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private TestUser $ana;

    private TestUser $luis;

    private ChatMessage $source;

    /** @var array<string, mixed> */
    private array $board;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::clientApiConfig([
            'client_api'   => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'message_menu' => ['forward' => ['enabled' => true]],
        ]), self::channelsConfig());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana                                                    = $this->user('Ana');
        $this->luis                                                   = $this->user('Luis');
        $this->contexts()->acmeMembers[$this->ana->getChatPublicId()] = true;
        $this->tokens()->grant('ana', $this->ana, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        $chat         = $this->get(ChatService::class);
        $dm           = $chat->openDirect($this->ana, $this->luis);
        $this->source = $chat->send($this->luis, $dm, 'news');
        $response     = $this->call('POST', self::API . '/channels', 'ana', 'org:acme', json_encode(['name' => 'Board', 'visibility' => 'public'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'c-1']);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
        $this->board = self::decode($response)['channel'];
    }

    public function testAnOwnedChannelIsATargetInItsContextOnly(): void
    {
        self::assertContains($this->board['conversationUuid'], $this->targets('org:acme'));
        self::assertNotContains($this->board['conversationUuid'], $this->targets('personal'));
        self::assertError($this->forward('f-1', 'personal'), 404, 'not_found');
        $done = $this->forward('f-2', 'org:acme');
        self::assertSame(Response::HTTP_CREATED, $done->getStatusCode(), (string) $done->getContent());
        self::assertSame(['uuid' => $this->board['conversationUuid'], 'kind' => 'channel'], array_intersect_key(self::decode($done)['messages'][0]['conversation'], ['uuid' => 1, 'kind' => 1]));
    }

    public function testAnArchivedChannelIsNoTarget(): void
    {
        $this->ok('POST', self::API . '/channels/' . $this->board['uuid'] . '/archive', 'ana', 'org:acme');
        self::assertNotContains($this->board['conversationUuid'], $this->targets('org:acme'));
        $before = $this->messageCount();
        self::assertError($this->forward('f-3', 'org:acme'), 403, 'forward_forbidden', ['target' => 0]);
        self::assertSame($before, $this->messageCount());
    }

    /**
     * Archived after every check passed and before the unit (here: by the host's veto listener, which runs between
     * them): the channel row read under its shared lock is archived, so the forward is refused with the channel's index
     * and nothing is written; the key's claim rolls back.
     */
    public function testAChannelArchivedMeanwhileRefusesTheForward(): void
    {
        $connection = $this->em->getConnection();
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $board = $this->board;
        $dispatcher->addListener(ChatMessageForwardingEvent::class, static function (ChatMessageForwardingEvent $event) use ($connection, $board): void {
            if ($event->targetConversationUuid() === $board['conversationUuid']) {
                $connection->executeStatement('UPDATE nowo_chat_channel SET archived_at = ? WHERE uuid = ?', ['2026-12-01 10:00:00', $board['uuid']]);
            }
        });
        $dm     = $this->source->getConversation();
        $before = $this->messageCount();
        $keys   = (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_idempotency');
        $body   = ['targets' => [['conversationUuid' => $dm->getUuid()], ['conversationUuid' => $this->board['conversationUuid']]], 'comment' => 'look'];
        self::assertError($this->call('POST', $this->sourceUrl(), 'ana', 'org:acme', json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'f-4']), 403, 'forward_forbidden', ['target' => 1]);
        self::assertSame($before, $this->messageCount());
        self::assertSame($keys, (int) $connection->fetchOne('SELECT COUNT(*) FROM nowo_chat_idempotency'), 'the claim was rolled back');
    }

    /**
     * Audit ZOV: a copy in a conversation of several contexts (a direct conversation) names its source channel only in
     * the context the channel belongs to; elsewhere the marker is the neutral "Forwarded".
     */
    public function testTheForwardedFromLabelFollowsTheContext(): void
    {
        $board = $this->board['conversationUuid'];
        $sent  = self::decode($this->call('POST', self::API . '/conversations/' . $board . '/messages', 'ana', 'org:acme', json_encode(['text' => 'agenda'], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 's-1']))['message'];
        $dm    = $this->source->getConversation()->getUuid();
        $done  = $this->call('POST', self::API . '/conversations/' . $board . '/messages/' . $sent['uuid'] . '/forward', 'ana', 'org:acme', json_encode(['targets' => [['conversationUuid' => $dm]]], JSON_THROW_ON_ERROR), ['Idempotency-Key' => 'f-5']);
        self::assertSame(Response::HTTP_CREATED, $done->getStatusCode(), (string) $done->getContent());
        $copy = self::decode($done)['messages'][0]['message']['uuid'];
        self::assertSame('channel', $this->forwardedOf($dm, $copy, 'org:acme')['from']);
        self::assertSame(['from' => null, 'label' => null], $this->forwardedOf($dm, $copy, 'personal'));
    }

    /**
     * @return array<string, mixed>
     */
    private function forwardedOf(string $conversation, string $message, string $context): array
    {
        $single = $this->ok('GET', self::API . '/conversations/' . $conversation . '/messages/' . $message, 'ana', $context)['message'];
        $page   = array_values(array_filter($this->ok('GET', self::API . '/conversations/' . $conversation . '/messages', 'ana', $context)['messages'], static fn (array $row): bool => $row['uuid'] === $message));
        self::assertSame($single['forwarded'], $page[0]['forwarded']);

        return $single['forwarded'];
    }

    /**
     * @return list<string|null>
     */
    private function targets(string $context): array
    {
        return array_column($this->ok('GET', self::API . '/forward-targets', 'ana', $context)['targets'], 'conversationUuid');
    }

    private function forward(string $key, string $context): Response
    {
        return $this->call('POST', $this->sourceUrl(), 'ana', $context, json_encode(['targets' => [['conversationUuid' => $this->board['conversationUuid']]]], JSON_THROW_ON_ERROR), ['Idempotency-Key' => $key]);
    }

    private function sourceUrl(): string
    {
        return self::API . '/conversations/' . $this->source->getConversation()->getUuid() . '/messages/' . $this->source->getUuid() . '/forward';
    }

    private function messageCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM nowo_chat_message');
    }
}
