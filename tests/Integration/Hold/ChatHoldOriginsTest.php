<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Hold;

use Nowo\ChatKitBundle\Contract\ChatHeldContentInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingWithOriginInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;
use Nowo\ChatKitBundle\Event\ChatMessageDeletedEvent;
use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Model\ChatMessageOrigin;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\HoldTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

use function array_column;
use function array_replace_recursive;
use function assert;
use function count;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_replace;
use function strtolower;

use const JSON_THROW_ON_ERROR;

/**
 * 2.51 (spec 028): a hold keeps the same from an agent that writes for a person (`mcp`, the messaging service) as from
 * the web and the client API, and nobody deletes or edits somebody else's message through any of them.
 */
final class ChatHoldOriginsTest extends HoldTestCase
{
    use ClientApiCalls;

    private const string FIRST = 'first zebracorn';

    private const string SECOND = 'second zebracorn';

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::clientApiConfig(['client_api' => ['writes' => true]]), parent::chatKitConfig());
    }

    /**
     * The author edits, then deletes: both texts stay for the host, and no other table has them.
     */
    public function testTheAuthorsEditAndDeleteKeepTheSameFromEveryOrigin(): void
    {
        [$luis, , $place] = $this->channel();
        $kept             = $this->get(ChatHeldContentInterface::class);
        $deleted          = $this->record(ChatMessageDeletedEvent::class);
        $results          = [];
        foreach (['web', 'api', ChatMessageOrigin::MCP] as $origin) {
            $uuid = $this->write($origin, $luis, $place);
            self::assertSame('done', $this->edit($origin, $luis, $place, $uuid));
            self::assertSame([self::FIRST], array_column($kept->previousTexts($uuid), 'text'), $origin);
            self::assertSame('done', $this->delete($origin, $luis, $place, $uuid));

            $row              = $this->sent($uuid);
            $results[$origin] = [
                'deleted'  => $row->isDeleted(),
                'by'       => $row->isModerated() ? 'a moderator' : 'the author',
                'shown'    => [$row->getBody(), $row->getBodyHtml()],
                'kept'     => $kept->heldBody($uuid),
                'previous' => array_column($kept->previousTexts($uuid), 'text'),
                'event'    => $deleted->events[count($deleted->events) - 1]->moderated,
            ];
            // The label is the only difference, and it says nothing of a hold.
            self::assertSame($origin === ChatMessageOrigin::MCP ? [ChatMessageOrigin::MCP, ChatMessageOrigin::MCP] : [null, null], [$row->getOrigin(), $row->getEditedOrigin()]);
        }

        self::assertSame(['deleted' => true, 'by' => 'the author', 'shown' => ['', ''], 'kept' => self::SECOND, 'previous' => [self::FIRST], 'event' => false], $results['web']);
        self::assertSame($results['web'], $results['api']);
        self::assertSame($results['web'], $results[ChatMessageOrigin::MCP]);
        self::assertSame(['nowo_chat_message_held'], $this->tablesWith('zebracorn'));
    }

    /**
     * A moderator (admin of the channel, moderator of its scope) is refused from everywhere; the message stays as it was
     * and nothing is put aside.
     */
    #[DataProvider('origins')]
    public function testAModeratorIsRefusedFromEveryOrigin(string $origin): void
    {
        [$luis, $mod, $place] = $this->channel();
        $uuid                 = $this->write('web', $luis, $place);

        self::assertSame('refused', $this->edit($origin, $mod, $place, $uuid));
        self::assertSame('refused', $this->delete($origin, $mod, $place, $uuid));

        $row = $this->sent($uuid);
        self::assertSame([false, self::FIRST, null], [$row->isDeleted(), $row->getBody(), $row->getEditedAt()]);
        self::assertSame(0, $this->rowsOf('nowo_chat_message_held'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function origins(): iterable
    {
        foreach (['web', 'api', ChatMessageOrigin::MCP] as $origin) {
            yield $origin => [$origin];
        }
    }

    /**
     * An application that lets its moderators remove a message calls the chat service itself: under a hold on the author
     * the text stays for the host, as when the author deletes it.
     */
    public function testARemovalByTheApplicationForAModeratorKeepsTheText(): void
    {
        [$luis, $mod, $place]        = $this->channel();
        $this->hold()->conversations = [];
        $this->hold()->authors       = [$this->author($luis)];
        $uuid                        = $this->write(ChatMessageOrigin::MCP, $luis, $place);

        $this->get(ChatService::class)->delete($mod, $this->sent($uuid));

        $row = $this->sent($uuid);
        self::assertSame([true, true, ''], [$row->isDeleted(), $row->isModerated(), $row->getBody()]);
        self::assertSame(self::FIRST, $this->heldBody($uuid));
        self::assertSame(['nowo_chat_message_held'], $this->tablesWith('zebracorn'));
    }

    /**
     * A held channel: Luis writes, "Mod Ana" moderates.
     *
     * @return array{TestUser, TestUser, ChatConversation}
     */
    private function channel(): array
    {
        [$mod, $luis] = [$this->user('Mod Ana'), $this->user('Luis')];
        foreach (['mod' => $mod, 'luis' => $luis] as $token => $user) {
            $this->contexts()->acmeMembers[$user->getChatPublicId()] = true;
            $this->tokens()->grant($token, $user, [ChatClientPrincipal::SCOPE_READ, ChatClientPrincipal::SCOPE_WRITE]);
        }
        $place                       = $this->createChannel($mod, 'Ops', ChatChannelVisibility::Private, [$luis->getChatPublicId() => ChatChannelRole::Member])->getConversation();
        $this->hold()->conversations = [$place->getUuid()];

        return [$luis, $mod, $place];
    }

    private function write(string $origin, TestUser $author, ChatConversation $place): string
    {
        return $this->get(ChatMessagingWithOriginInterface::class)->send($author, $place->getUuid(), self::FIRST, $origin === ChatMessageOrigin::MCP ? $origin : null)->uuid;
    }

    private function edit(string $origin, TestUser $actor, ChatConversation $place, string $uuid): string
    {
        return match ($origin) {
            'web'   => $this->web($actor, 'PATCH', $place, $uuid, ['body' => self::SECOND]),
            'api'   => $this->api($actor, 'PATCH', $place, $uuid, ['text' => self::SECOND]),
            default => $this->agent(static fn (ChatMessagingWithOriginInterface $chat): mixed => $chat->edit($actor, $place->getUuid(), $uuid, self::SECOND, $origin)),
        };
    }

    private function delete(string $origin, TestUser $actor, ChatConversation $place, string $uuid): string
    {
        return match ($origin) {
            'web'   => $this->web($actor, 'DELETE', $place, $uuid),
            'api'   => $this->api($actor, 'DELETE', $place, $uuid),
            default => $this->agent(static function (ChatMessagingWithOriginInterface $chat) use ($actor, $place, $uuid): void {
                $chat->delete($actor, $place->getUuid(), $uuid);
            }),
        };
    }

    /**
     * @param callable(ChatMessagingWithOriginInterface): mixed $write
     */
    private function agent(callable $write): string
    {
        try {
            $write($this->get(ChatMessagingWithOriginInterface::class));
        } catch (ChatNotFoundException) {
            return 'refused';
        }

        return 'done';
    }

    /**
     * @param array<string, string> $body
     */
    private function web(TestUser $actor, string $method, ChatConversation $place, string $uuid, array $body = []): string
    {
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $client->loginUser($actor);
        /** @var array{csrf: string} $config */
        $config = json_decode((string) $client->request('GET', '/page')->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);
        $client->request($method, sprintf('/chat/api/conversations/%s/messages/%s', $place->getUuid(), $uuid), server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));

        return self::outcome($client->getResponse()->getStatusCode(), 404, (string) $client->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $body
     */
    private function api(TestUser $actor, string $method, ChatConversation $place, string $uuid, array $body = []): string
    {
        $token    = str_replace('mod ana', 'mod', strtolower($actor->getChatDisplayName()));
        $response = $this->call($method, sprintf('/api/chat/v1/conversations/%s/messages/%s', $place->getUuid(), $uuid), $token, 'org:acme', $body === [] ? null : json_encode($body, JSON_THROW_ON_ERROR), ['Idempotency-Key' => $method . '-' . $uuid]);

        return self::outcome($response->getStatusCode(), 403, (string) $response->getContent());
    }

    private static function outcome(int $status, int $refusal, string $answer): string
    {
        self::assertContains($status, [200, $refusal], $answer);

        return $status === 200 ? 'done' : 'refused';
    }
}
