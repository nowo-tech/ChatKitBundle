<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Search\ChatMessageSearchHit;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;

use function array_column;
use function array_map;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.31 (client API v1, CK-CLIENT-SEARCH): ChatKit-owned channels in message search. A member finds the channel's
 * messages in the context its scope maps to only; after leaving a private channel, and when never added, nothing is
 * found, on the web as through the client.
 */
final class ChatClientApiSearchChannelsTest extends ChannelTestCase
{
    use ClientApiCalls;

    private const array RW = [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE];

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::clientApiConfig([
            'client_api' => ['writes' => true, 'limits' => ['per_ip_per_minute' => 100_000, 'per_token_per_minute' => 100_000, 'writes_per_token_per_minute' => 100_000]],
            'limits'     => ['searches_per_minute' => 100_000],
            'search'     => ['enabled' => true],
        ]), self::channelsConfig());
    }

    public function testLeftAndNeverJoinedChannelsAreNeverFound(): void
    {
        $ana  = $this->user('Ana');
        $bea  = $this->user('Bea');
        $cleo = $this->user('Cleo');
        foreach ([$ana, $bea, $cleo] as $user) {
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
        }
        $this->tokens()->grant('ana', $ana, self::RW);
        $this->tokens()->grant('bea', $bea, self::RW);
        $this->tokens()->grant('cleo', $cleo, self::RW);
        $body    = json_encode(['name' => 'Board', 'visibility' => 'private', 'members' => ['people' => [['uuid' => $bea->getChatPublicId()]]]], JSON_THROW_ON_ERROR);
        $created = $this->call('POST', '/api/chat/v1/channels', 'ana', 'org:acme', $body, ['Idempotency-Key' => 'c-1']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $channel      = self::decode($created)['channel'];
        $conversation = $this->get(ChatConversationRepository::class)->findOneByUuid($channel['conversationUuid']);
        self::assertInstanceOf(ChatConversation::class, $conversation);
        $message = $this->get(ChatService::class)->send($ana, $conversation, 'The heron budget of the board');

        // Members, in the context the channel's scope maps to; never in another context.
        self::assertSame([$message->getUuid()], $this->client('bea', 'org:acme'));
        self::assertSame([], $this->client('bea', 'personal'));
        self::assertSame([$message->getUuid()], $this->web($bea));
        // Never added: nothing on the web, nothing here.
        self::assertSame([], $this->web($cleo));
        self::assertSame([], $this->client('cleo', 'org:acme'));

        // Bea leaves the private channel: gone on the web and here.
        self::assertTrue($this->ok('POST', '/api/chat/v1/channels/' . $channel['uuid'] . '/leave', 'bea', 'org:acme')['ok']);
        self::assertSame([], $this->web($bea));
        self::assertSame([], $this->client('bea', 'org:acme'));
        self::assertSame([$message->getUuid()], $this->client('ana', 'org:acme'));
    }

    /**
     * @return list<string>
     */
    private function client(string $token, string $context): array
    {
        return array_column($this->ok('GET', '/api/chat/v1/search/messages?q=heron', $token, $context)['messages'], 'uuid');
    }

    /**
     * @return list<string>
     */
    private function web(TestUser $user): array
    {
        $search = $this->get(ChatMessageSearch::class);

        return array_map(static fn (ChatMessageSearchHit $hit): string => $hit->messageUuid, $search->search($user, $search->query('heron'))->hits);
    }
}
