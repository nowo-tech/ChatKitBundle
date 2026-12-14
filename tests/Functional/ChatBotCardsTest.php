<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Notification\ChatNotificationPreviews;
use Nowo\ChatKitBundle\Service\ChatNotFoundException;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Service\ChatThreads;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertCardProvider;
use Nowo\ChatKitBundle\Tests\Support\Card\TestAlertStore;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingRealtime;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

use function assert;
use function json_decode;
use function json_encode;
use function strtoupper;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

/**
 * 2.16 (Beacon spec 275): cards posted by a bot identity (ChatBotCardsInterface) — the bot is shown as a bot and never as
 * a person, nobody can post as it, the card is rendered per viewer as any card, a thread reply's root must be in the
 * same conversation, and an update is in place, serialized and refused when stale.
 */
final class ChatBotCardsTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function cardProviders(): bool
    {
        return true;
    }

    protected function botCards(): bool
    {
        return true;
    }

    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => [
            'push'         => true,
            'push_preview' => true,
            'message_menu' => ['threads' => ['enabled' => true]],
            'bots'         => [
                'alerts' => ['name' => 'Beacon alerts', 'avatar_url' => '/bot.png', 'card_types' => ['alert']],
                'notes'  => ['name' => 'Notes bot', 'card_types' => ['note']],
            ],
        ]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->kernel->getContainer()->get('test.client');
        assert($client instanceof KernelBrowser);
        $client->disableReboot();
        $this->client = $client;
    }

    public function testTheBotPostsACardRenderedPerViewerAndShownAsABot(): void
    {
        [$ana, $guest, $channel]                       = $this->channel();
        $this->store()->roles[$ana->getChatPublicId()] = 'triage';
        $this->enablePush($guest);

        $view = $this->bot()->post($channel, 'alerts', 'alert', 'a1');
        self::assertSame(ChatMessage::KIND_CARD, $view->kind);
        self::assertNull($view->authorPublicId);
        self::assertSame('alerts', $view->botKey);
        self::assertSame(1, $view->cardRevision);
        self::assertSame('#[…](alert:a1)', $view->body);

        // A triager sees the card with its actions; the author is the bot, with the "Bot" badge, never a person.
        $message = $this->messages($ana, $channel)[0];
        self::assertSame('card', $message['kind']);
        self::assertNull($message['authorUuid']);
        self::assertFalse($message['mine']);
        self::assertSame('Beacon alerts', $message['authorName']);
        self::assertSame('B', $message['authorInitials']);
        self::assertSame('/bot.png', $message['authorAvatarUrl']);
        self::assertSame([['label' => 'Bot', 'variant' => 'info', 'title' => null]], $message['authorBadges']);
        self::assertSame('alerts', $message['authorBot']);
        self::assertSame(1, $message['cardRevision']);
        self::assertStringContainsString(TestAlertCardProvider::TITLE, $message['html']);
        self::assertStringContainsString('<button type="button" class="nowo-chat-card__action nowo-chat-card__action--post" data-card-action="resolve" data-card-slot="0" data-card-run="post">Resolve</button>', $message['html']);
        self::assertStringContainsString('data-card-run="select" aria-expanded="false">Assign</button>', $message['html']);
        self::assertStringContainsString('href="/issues/a1"', $message['html']);
        $list = $this->getJson('/chat/api/conversations')['conversations'][0]['lastMessage'];
        self::assertSame('Beacon alerts', $list['authorName']);

        // A member the provider leaves out gets the neutral chip: no title, no type.
        $html = $this->messages($guest, $channel)[0]['html'];
        self::assertStringContainsString('nowo-chat-ref--restricted', $html);
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, $html);
        self::assertStringNotContainsString('data-card-run', $html);

        // Push names the bot and reads the secret card's generic line, never its title; the hub carries no title.
        $push = json_encode($this->get(RecordingPushSender::class)->sent, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Beacon alerts', $push);
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, $push);
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, json_encode($this->get(RecordingRealtime::class)->published, JSON_THROW_ON_ERROR));
        $preview = $this->get(ChatNotificationPreviews::class)->preview($ana, $view->uuid, ChatPreviewLevel::Text);
        self::assertSame('Beacon alerts', $preview?->sender);

        // Nobody edits or deletes the bot's message as its author, and no API route posts as the bot.
        $messaging = $this->get(ChatMessagingInterface::class);
        self::assertFalse($messaging->can($ana, $channel, ChatMessagingInterface::EDIT, $view->uuid));
        self::assertFalse($messaging->can($ana, $channel, ChatMessagingInterface::DELETE, $view->uuid));
        self::assertTrue($messaging->can($ana, $channel, ChatMessagingInterface::THREAD, $view->uuid), 'people answer an alert in its thread');
    }

    public function testNobodyCanPostABotCardType(): void
    {
        [$ana, , $channel]                             = $this->channel();
        $this->store()->roles[$ana->getChatPublicId()] = 'triage';
        $config                                        = $this->login($ana);
        $base                                          = '/chat/api/conversations/' . $channel . '/messages';
        // The provider's canShare() says yes to anyone: the bot-only rule refuses it anyway (field and typed token).
        foreach ([['body' => 'x', 'cards' => [['type' => 'alert', 'id' => 'a1']]], ['body' => 'look #[Fake](alert:a1)']] as $body) {
            $this->client->request(Request::METHOD_POST, $base, server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));
            self::assertSame(422, $this->client->getResponse()->getStatusCode());
            self::assertSame('card_not_allowed', $this->decode()['error']);
        }
        self::assertSame(0, $this->rows());
        // A bot card type of another bot is refused to people too (the `note` type belongs to the `notes` bot here).
        $this->client->request(Request::METHOD_POST, $base, server: ['HTTP_X_CSRF_TOKEN' => $config['csrf'], 'CONTENT_TYPE' => 'application/json'], content: json_encode(['body' => 'x', 'cards' => [['type' => 'note', 'id' => 'n1']]], JSON_THROW_ON_ERROR));
        self::assertSame('card_not_allowed', $this->decode()['error']);
    }

    public function testPostRefusesUnknownBotsTypesIdsAndConversations(): void
    {
        [, , $channel] = $this->channel();
        $bot           = $this->bot();
        foreach ([
            ['ghost', 'alert', 'a1', ChatBotCardsInterface::UNKNOWN_BOT],
            ['alerts', 'note', 'n1', ChatBotCardsInterface::CARD_NOT_ALLOWED],
            ['alerts', 'missing', 'x1', ChatBotCardsInterface::CARD_NOT_ALLOWED],
            ['alerts', 'Alert', 'a1', ChatBotCardsInterface::INVALID_CARD],
            ['alerts', 'alert', 'a 1', ChatBotCardsInterface::INVALID_CARD],
        ] as [$botKey, $type, $id, $error]) {
            try {
                $bot->post($channel, $botKey, $type, $id);
                self::fail($botKey . ' ' . $type . ':' . $id);
            } catch (InvalidArgumentException $exception) {
                self::assertSame($error, $exception->getMessage());
            }
        }
        // REQ-SEC-006: an unknown or look-alike conversation uuid finds nothing.
        foreach (['00000000-0000-4000-8000-000000000000', strtoupper($channel)] as $uuid) {
            try {
                $bot->post($uuid, 'alerts', 'alert', 'a1');
                self::fail($uuid);
            } catch (ChatNotFoundException $notFound) {
                self::assertSame('conversation', $notFound->what);
            }
        }
        self::assertSame(0, $this->rows());
    }

    public function testThreadRepliesNeedARootOfTheSameConversation(): void
    {
        [$ana, $guest, $channel] = $this->channel();
        $chat                    = $this->get(ChatService::class);
        $dm                      = $chat->openDirect($ana, $guest);
        $root                    = $this->bot()->post($channel, 'alerts', 'alert', 'a1');
        $foreign                 = $this->bot()->post($dm->getUuid(), 'alerts', 'alert', 'a9');

        $reply = $this->bot()->post($channel, 'alerts', 'alert', 'a1', $root->uuid);
        self::assertSame($root->uuid, $reply->threadRootUuid);
        $stored = $this->message($root->uuid);
        self::assertSame(1, $stored->getThreadReplyCount());
        self::assertTrue($stored->isBotCard());

        // A person answers the alert, then the bot follows up under a person's message: both threads count.
        [$human] = $this->get(ChatThreads::class)->reply($ana, $stored, 'on it', 'k-1');
        self::assertSame(2, $this->message($root->uuid)->getThreadReplyCount());
        $text = $chat->send($ana, $this->conversation($channel), 'deploy 2.4.1');
        $this->bot()->post($channel, 'alerts', 'alert', 'a2', $text->getUuid());
        self::assertSame(1, $this->message($text->getUuid())->getThreadReplyCount());

        // Cross-conversation, unknown, look-alike and deleted roots are not found; a reply is no root.
        foreach ([$foreign->uuid, '00000000-0000-4000-8000-000000000000', strtoupper($root->uuid)] as $uuid) {
            try {
                $this->bot()->post($channel, 'alerts', 'alert', 'a1', $uuid);
                self::fail($uuid);
            } catch (ChatNotFoundException $notFound) {
                self::assertSame('message', $notFound->what);
            }
        }
        try {
            $this->bot()->post($channel, 'alerts', 'alert', 'a1', $human->getUuid());
            self::fail('a reply');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(ChatBotCardsInterface::NOT_THREADABLE, $exception->getMessage());
        }
        // Deleted between the host's read and the conversation lock: the reply is refused under the lock.
        $other = $chat->send($ana, $this->conversation($channel), 'rollback');
        $this->em->getConnection()->executeStatement('UPDATE ' . $this->em->getClassMetadata(ChatMessage::class)->getTableName() . " SET deleted_at = '2026-01-01 00:00:00' WHERE id = " . (int) $other->getId());
        try {
            $this->bot()->post($channel, 'alerts', 'alert', 'a1', $other->getUuid());
            self::fail('deleted under the lock');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(ChatBotCardsInterface::NOT_THREADABLE, $exception->getMessage());
        }
        $chat->delete($ana, $text);
        try {
            $this->bot()->post($channel, 'alerts', 'alert', 'a1', $text->getUuid());
            self::fail('deleted');
        } catch (ChatNotFoundException $notFound) {
            self::assertSame('message', $notFound->what);
        }
    }

    public function testATenantRenamesTheBotPerConversation(): void
    {
        [$ana, , $channel]                             = $this->channel();
        $this->store()->tenantName                     = 'Acme alerts';
        $this->store()->roles[$ana->getChatPublicId()] = 'view';
        $this->bot()->post($channel, 'alerts', 'alert', 'a1');
        $message = $this->messages($ana, $channel)[0];
        self::assertSame('Acme alerts', $message['authorName']);
        self::assertSame('/tenant/bot.png', $message['authorAvatarUrl']);
        self::assertStringNotContainsString('data-card-run', $message['html'], 'a viewer without triage gets no actions');
        // A direct conversation keeps the configured identity (the provider answers channels only).
        $dm = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $this->bot()->post($dm->getUuid(), 'alerts', 'alert', 'a2');
        self::assertSame('Beacon alerts', $this->messages($ana, $dm->getUuid())[0]['authorName']);
    }

    public function testUpdateReplacesTheCardInPlaceOnceAndOnlyForBotCards(): void
    {
        [$ana, , $channel]                             = $this->channel();
        $this->store()->roles[$ana->getChatPublicId()] = 'triage';
        $posted                                        = $this->bot()->post($channel, 'alerts', 'alert', 'a1');
        $realtime                                      = $this->get(RecordingRealtime::class);
        $realtime->published                           = [];

        $updated = $this->bot()->update($channel, $posted->uuid, 'alert', 'a2', 1);
        self::assertSame(2, $updated->cardRevision);
        self::assertSame('#[…](alert:a2)', $updated->body);
        self::assertNull($updated->editedAt, 'not an edit');
        self::assertSame(['message_updated'], $realtime->types());
        self::assertStringNotContainsString(TestAlertCardProvider::TITLE, json_encode($realtime->published, JSON_THROW_ON_ERROR));
        $message = $this->messages($ana, $channel)[0];
        self::assertFalse($message['edited']);
        self::assertSame(2, $message['cardRevision']);
        self::assertStringContainsString('data-card-id="a2"', $message['html']);

        // The update race: two hosts read revision 2; the first wins, the second is refused and changes nothing.
        $this->bot()->update($channel, $posted->uuid, 'alert', 'a3', 2);
        try {
            $this->bot()->update($channel, $posted->uuid, 'alert', 'a4', 2);
            self::fail('stale');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(ChatBotCardsInterface::CONFLICT, $exception->getMessage());
        }
        $this->em->clear();
        self::assertSame('#[…](alert:a3)', $this->message($posted->uuid)->getBody());
        self::assertSame(3, $this->message($posted->uuid)->getCardRevision());
        // Without an expected revision the last writer wins (the same card again: every reader renders it anew).
        self::assertSame(4, $this->bot()->update($channel, $posted->uuid, 'alert', 'a3')->cardRevision);

        // Only bot cards, only the bot's own types, only in their own conversation.
        $text = $this->get(ChatService::class)->send($ana, $this->conversation($channel), 'mine');
        $this->assertRefused(fn () => $this->bot()->update($channel, $text->getUuid(), 'alert', 'a1'), ChatBotCardsInterface::NOT_BOT_CARD);
        $this->assertRefused(fn () => $this->get(ChatService::class)->replaceBotCard($text, '#[…](alert:a1)'), ChatBotCardsInterface::NOT_BOT_CARD);
        $this->assertRefused(fn () => $this->bot()->update($channel, $posted->uuid, 'note', 'n1'), ChatBotCardsInterface::CARD_NOT_ALLOWED);
        $this->assertRefused(fn () => $this->bot()->update($channel, $posted->uuid, 'alert', 'bad id'), ChatBotCardsInterface::INVALID_CARD);
        $dm = $this->get(ChatService::class)->openDirect($ana, $this->user('Luis'));
        $this->assertRefused(fn () => $this->bot()->update($dm->getUuid(), $posted->uuid, 'alert', 'a1'), 'not_found');
        $this->assertRefused(fn () => $this->bot()->update($channel, strtoupper($posted->uuid), 'alert', 'a1'), 'not_found');
    }

    public function testUpdateOfADeletedCardIsNotFound(): void
    {
        [, , $channel] = $this->channel();
        $posted        = $this->bot()->post($channel, 'alerts', 'alert', 'a1');
        $message       = $this->message($posted->uuid);
        // Deleted between the host's read and the row lock: the update finds nothing to change.
        $this->em->getConnection()->executeStatement('UPDATE ' . $this->em->getClassMetadata(ChatMessage::class)->getTableName() . " SET deleted_at = '2026-01-01 00:00:00' WHERE id = " . (int) $message->getId());
        $this->assertRefused(fn () => $this->bot()->update($channel, $posted->uuid, 'alert', 'a2'), 'not_found');
        $this->em->clear();
        $this->assertRefused(fn () => $this->bot()->update($channel, $posted->uuid, 'alert', 'a2'), 'not_found');
    }

    /**
     * @param callable(): mixed $call
     */
    private function assertRefused(callable $call, string $error): void
    {
        try {
            $call();
            self::fail('expected ' . $error);
        } catch (InvalidArgumentException $exception) {
            self::assertSame($error, $exception->getMessage());
        }
    }

    /**
     * Ana (a member), Gus (a member the alert provider does not know) and the channel's uuid.
     *
     * @return array{TestUser, TestUser, string}
     */
    private function channel(): array
    {
        $ana     = $this->user('Ana');
        $guest   = $this->user('Gus');
        $chat    = $this->get(ChatService::class);
        $channel = $chat->openChannel($ana, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
        $chat->openChannel($guest, new ChatChannel(TestChannelProvider::KEY, 'Acme'));

        return [$ana, $guest, $channel->getUuid()];
    }

    private function bot(): ChatBotCardsInterface
    {
        return $this->get(ChatBotCardsInterface::class);
    }

    private function store(): TestAlertStore
    {
        return $this->get(TestAlertStore::class);
    }

    private function message(string $uuid): ChatMessage
    {
        $message = $this->em->getRepository(ChatMessage::class)->findOneBy(['uuid' => $uuid]);
        assert($message instanceof ChatMessage);

        return $message;
    }

    private function conversation(string $uuid): ChatConversation
    {
        $conversation = $this->em->getRepository(ChatConversation::class)->findOneBy(['uuid' => $uuid]);
        assert($conversation instanceof ChatConversation);

        return $conversation;
    }

    private function rows(): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(m)')->from(ChatMessage::class, 'm')->getQuery()->getSingleScalarResult();
    }

    private function enablePush(TestUser $user): void
    {
        $settings = $this->em->getRepository(ChatUserSettings::class)->forUser($user);
        $settings->setPushEnabled(true);
        $this->em->persist($settings);
        $this->em->flush();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messages(TestUser $viewer, string $conversation): array
    {
        $this->client->loginUser($viewer);

        /** @var list<array<string, mixed>> $messages */
        $messages = $this->getJson('/chat/api/conversations/' . $conversation . '/messages')['messages'];

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private function login(TestUser $user): array
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/page');
        /** @var array<string, mixed> $config */
        $config = json_decode((string) $crawler->filter('[data-nowo-chat-config]')->attr('data-nowo-chat-config'), true, 512, JSON_THROW_ON_ERROR);

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(string $url): array
    {
        $this->client->request(Request::METHOD_GET, $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return $this->decode();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }
}
