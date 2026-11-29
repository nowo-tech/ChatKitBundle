<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use ArrayObject;
use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\ChatDesktopPresenceInterface;
use Nowo\ChatKitBundle\Contract\ChatNotificationPreviewsInterface;
use Nowo\ChatKitBundle\Entity\ChatConversation;
use Nowo\ChatKitBundle\Entity\ChatMessage;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Enum\ChatPreviewLevel;
use Nowo\ChatKitBundle\Event\ChatDesktopPresenceEvent;
use Nowo\ChatKitBundle\Model\ChatChannel;
use Nowo\ChatKitBundle\Notification\ChatNotificationPreviews;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestPreviewPolicy;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_map;
use function assert;
use function json_encode;
use function mb_strlen;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.11 (client API v1): notification previews (levels, the host's maximum, per-viewer text, the indistinguishable 404s)
 * and the desktop heartbeat (per person and context, `false` at once and never refused by its budget), with
 * `request_id` / `X-Request-Id` on every answer.
 */
final class ChatClientNotificationsTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    private TestUser $ana;

    private TestUser $luis;

    private TestUser $bea;

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig(['client_api' => ['limits' => ['presence_per_token_per_minute' => 2, 'previews_per_person_per_minute' => 20]]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToDenials();
        $this->ana  = $this->user('Ana');
        $this->luis = $this->user('Luis');
        $this->bea  = $this->user('Bea');
        $this->tokens()->grant('ana-token', $this->ana);
        $this->tokens()->grant('luis-token', $this->luis);
        $this->tokens()->grant('bea-token', $this->bea);
        $this->contexts()->acmeMembers = [$this->bea->getChatPublicId() => true, $this->ana->getChatPublicId() => true];
    }

    public function testEachLevelAnswersOnlyItsFieldsWithExplicitNulls(): void
    {
        $dm      = $this->chat()->openDirect($this->ana, $this->bea);
        $message = $this->chat()->send($this->ana, $dm, 'Lunch at **one**?');
        $url     = self::API . '/notifications/preview/' . $message->getUuid();

        $none     = $this->call('GET', $url, 'bea-token');
        $expected = ['ok' => true, 'level' => 'none', 'messageUuid' => $message->getUuid(), 'conversationUuid' => $dm->getUuid(), 'sender' => null, 'place' => null, 'text' => null, 'attachments' => 0];
        self::assertSame($expected, self::decode($none));
        self::assertSame('no-store, private', $none->headers->get('Cache-Control'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $none->headers->get('X-Request-Id'));
        // An unknown level (or a list) is none, never 400.
        self::assertSame($expected, $this->ok('GET', $url . '?level=everything', 'bea-token'));
        self::assertSame($expected, $this->ok('GET', $url . '?level[]=text', 'bea-token'));

        self::assertSame(['sender' => 'Ana', 'place' => ['type' => 'direct'], 'text' => null, 'attachments' => 0], self::fields($this->ok('GET', $url . '?level=sender', 'bea-token')));
        $text = $this->ok('GET', $url . '?level=text', 'bea-token');
        self::assertSame('text', $text['level']);
        self::assertSame(['sender' => 'Ana', 'place' => ['type' => 'direct'], 'text' => 'Lunch at one?', 'attachments' => 0], self::fields($text));
    }

    public function testTheHostMaximumClampsEveryRequestedLevel(): void
    {
        $channel = $this->channel($this->ana);
        $this->channel($this->bea);
        $message = $this->chat()->send($this->ana, $channel, 'Deploy at five');
        $url     = self::API . '/notifications/preview/' . $message->getUuid() . '?level=text';
        $policy  = $this->get(TestPreviewPolicy::class);

        self::assertSame(['sender' => 'Ana', 'place' => ['type' => 'channel', 'name' => 'Acme'], 'text' => 'Deploy at five', 'attachments' => 0], self::fields($this->ok('GET', $url, 'bea-token', 'org:acme')));
        // The host saw the conversation and the request's context.
        self::assertSame($channel->getUuid(), $policy->asked[0][0]->uuid);
        self::assertSame(TestChannelProvider::KEY, $policy->asked[0][0]->channelKey);
        self::assertSame('org:acme', $policy->asked[0][1]);

        $policy->maximum = ChatPreviewLevel::Sender;
        $sender          = $this->ok('GET', $url, 'bea-token', 'org:acme');
        self::assertSame('sender', $sender['level']);
        self::assertSame(['sender' => 'Ana', 'place' => ['type' => 'channel', 'name' => 'Acme'], 'text' => null, 'attachments' => 0], self::fields($sender));

        $policy->maximum = ChatPreviewLevel::None;
        $none            = $this->ok('GET', $url, 'bea-token', 'org:acme');
        self::assertSame('none', $none['level']);
        self::assertSame(['sender' => null, 'place' => null, 'text' => null, 'attachments' => 0], self::fields($none));
        self::assertStringNotContainsString('Deploy', json_encode($none, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Ana', json_encode($none, JSON_THROW_ON_ERROR));
    }

    public function testTheTextIsTheViewersAndCutAtOneHundredCharacters(): void
    {
        $channel = $this->channel($this->ana);
        $this->channel($this->bea);
        $secret = $this->chat()->send($this->ana, $channel, 'See #[Secret plan](task:2) now');
        $text   = $this->ok('GET', self::API . '/notifications/preview/' . $secret->getUuid() . '?level=text', 'bea-token', 'org:acme')['text'];
        self::assertSame('See [Content not visible] now', $text);

        $long = $this->chat()->send($this->ana, $channel, str_repeat('👍🏽', 150));
        $cut  = $this->ok('GET', self::API . '/notifications/preview/' . $long->getUuid() . '?level=text', 'bea-token', 'org:acme')['text'];
        self::assertIsString($cut);
        // 99 grapheme clusters (two code points each) and the ellipsis: no cluster is split.
        self::assertSame(str_repeat('👍🏽', 99) . '…', $cut);
        self::assertSame(199, mb_strlen($cut));
    }

    public function testBuzzesSystemLinesAndSupportReplies(): void
    {
        $dm   = $this->chat()->openDirect($this->ana, $this->bea);
        $buzz = $this->chat()->buzz($this->ana, $dm);
        self::assertSame('Ana sent you a buzz', $this->ok('GET', self::API . '/notifications/preview/' . $buzz->getUuid() . '?level=text', 'bea-token')['text']);
        $line   = $this->chat()->postSystemLine($dm, 'chat.buzz_received', 'NowoChatKitBundle', ['name' => 'X']);
        $system = $this->ok('GET', self::API . '/notifications/preview/' . $line->getUuid() . '?level=text', 'bea-token');
        self::assertSame(['sender' => null, 'place' => ['type' => 'direct'], 'text' => null, 'attachments' => 0], self::fields($system));
        // A message without text (files only): no text, never a file name.
        $empty = $this->chat()->sendWith($this->ana, $dm, '', null, null, null, false, true);
        self::assertNull($this->ok('GET', self::API . '/notifications/preview/' . $empty->getUuid() . '?level=text', 'bea-token')['text']);

        $agent = $this->user('Agent Smith');
        $this->tokens()->grant('agent-token', $agent);
        $ticket = $this->chat()->openSupport($this->ana);
        $reply  = $this->chat()->send($agent, $ticket, 'We are on it');
        // The support team answers as the team, never as the agent.
        self::assertSame(['sender' => 'Support', 'place' => ['type' => 'support'], 'text' => 'We are on it', 'attachments' => 0], self::fields($this->ok('GET', self::API . '/notifications/preview/' . $reply->getUuid() . '?level=text', 'ana-token')));
    }

    public function testThePersonsOwnPreviewChoiceCapsTextAtSender(): void
    {
        $dm      = $this->chat()->openDirect($this->ana, $this->bea);
        $message = $this->chat()->send($this->ana, $dm, 'Private words');
        $url     = self::API . '/notifications/preview/' . $message->getUuid() . '?level=text';

        $settings = $this->em->getRepository(ChatUserSettings::class)->forUser($this->bea);
        $settings->setPushPreview(false);
        $this->em->persist($settings);
        $this->em->flush();

        $capped = $this->ok('GET', $url, 'bea-token');
        self::assertSame('sender', $capped['level']);
        self::assertSame(['sender' => 'Ana', 'place' => ['type' => 'direct'], 'text' => null, 'attachments' => 0], self::fields($capped));
        self::assertStringNotContainsString('Private', json_encode($capped, JSON_THROW_ON_ERROR));
        // Ana keeps her own choice (on): her previews still show text.
        $reply = $this->chat()->send($this->bea, $dm, 'Reply words');
        self::assertSame('Reply words', $this->ok('GET', self::API . '/notifications/preview/' . $reply->getUuid() . '?level=text', 'ana-token')['text']);
        // The choice never turns a refusal into something else: a muted conversation is still the same 404.
        $this->chat()->mute($this->bea, $dm, new DateTimeImmutable('+1 hour'));
        self::assertError($this->call('GET', $url, 'bea-token'), 404, 'not_found');
    }

    public function testADeletedAuthorIsTheDeletedUser(): void
    {
        $dm       = $this->chat()->openDirect($this->ana, $this->bea);
        $orphan   = new ChatMessage($dm, null, 'left', '<p>left</p>');
        $previews = $this->get(ChatNotificationPreviewsInterface::class);
        self::assertInstanceOf(ChatNotificationPreviews::class, $previews);
        $preview = $previews->previewOf($this->bea, $orphan, true, ChatPreviewLevel::Sender);
        self::assertNotNull($preview);
        self::assertSame('Deleted user', $preview->sender);
    }

    public function testEveryRefusalIsTheSameNotFound(): void
    {
        $dm      = $this->chat()->openDirect($this->ana, $this->bea);
        $message = $this->chat()->send($this->ana, $dm, 'hello');
        $deleted = $this->chat()->send($this->ana, $dm, 'oops');
        $this->chat()->delete($this->ana, $deleted);
        $hidden   = $this->chat()->openDirect($this->ana, $this->luis);
        $inHidden = $this->chat()->send($this->luis, $hidden, 'hidden');

        $this->contexts()->hidden = [$hidden->getUuid()];

        $muted   = $this->chat()->openDirect($this->luis, $this->bea);
        $inMuted = $this->chat()->send($this->luis, $muted, 'muted');
        $this->chat()->mute($this->bea, $muted, new DateTimeImmutable('+1 hour'));

        $cases = [
            ['bea-token', '00000000-0000-4000-8000-000000000000'], // unknown
            ['bea-token', $deleted->getUuid()],                     // deleted
            ['luis-token', $message->getUuid()],                    // not readable
            ['ana-token', $inHidden->getUuid()],                    // out of context
            ['bea-token', $inMuted->getUuid()],                     // muted
        ];
        $bodies = [];
        foreach ($cases as [$token, $uuid]) {
            $response = $this->call('GET', self::API . '/notifications/preview/' . $uuid . '?level=text', $token);
            self::assertError($response, 404, 'not_found');
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
            $body = self::decode($response);
            unset($body['request_id']);
            $bodies[] = $body;
        }
        self::assertSame(array_map(static fn (): array => ['ok' => false, 'error' => 'not_found'], $cases), $bodies);
        self::assertSame(['not_found', 'not_found', 'not_found', 'not_found', 'not_found'], array_map(static fn ($event): string => $event->reason, $this->denied));
        // The muted conversation previews again once unmuted.
        $this->chat()->mute($this->bea, $muted, null);
        self::assertSame('muted', $this->ok('GET', self::API . '/notifications/preview/' . $inMuted->getUuid() . '?level=text', 'bea-token')['text']);
    }

    public function testTheServiceAppliesTheSameRules(): void
    {
        $previews = $this->get(ChatNotificationPreviewsInterface::class);
        $dm       = $this->chat()->openDirect($this->ana, $this->bea);
        $message  = $this->chat()->send($this->ana, $dm, 'hi');
        $preview  = $previews->preview($this->bea, $message->getUuid(), ChatPreviewLevel::Text);
        self::assertNotNull($preview);
        self::assertSame('hi', $preview->text);
        self::assertNull($previews->preview($this->luis, $message->getUuid(), ChatPreviewLevel::Text));
        self::assertNull($previews->preview($this->bea, '00000000-0000-4000-8000-000000000000', ChatPreviewLevel::Text));

        self::assertTrue($previews->canRead($this->bea, $message->getUuid()));
        self::assertTrue($previews->canRead($this->bea->getChatPublicId(), $message->getUuid()));
        self::assertFalse($previews->canRead($this->luis, $message->getUuid()));
        self::assertFalse($previews->canRead($this->bea, '00000000-0000-4000-8000-000000000000'));
        // Mute does not matter for canRead; a deleted message is never readable.
        $this->chat()->mute($this->bea, $dm, new DateTimeImmutable('+1 hour'));
        self::assertTrue($previews->canRead($this->bea, $message->getUuid()));
        $this->chat()->delete($this->ana, $message);
        self::assertFalse($previews->canRead($this->bea, $message->getUuid()));
    }

    public function testTheHeartbeatIsPerPersonAndContext(): void
    {
        /** @var ArrayObject<int, ChatDesktopPresenceEvent> $events */
        $events     = new ArrayObject();
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ChatDesktopPresenceEvent::class, static function (ChatDesktopPresenceEvent $event) use ($events): void {
            $events->append($event);
        });
        $presence = $this->get(ChatDesktopPresenceInterface::class);

        self::assertSame(['ok' => true, 'notifications' => true, 'ttlSeconds' => 120, 'intervalSeconds' => 60], $this->ok('POST', self::API . '/presence/desktop', 'ana-token', 'org:acme', '{"notifications":true}'));
        self::assertTrue($presence->canShowNotifications($this->ana, 'org:acme'));
        self::assertTrue($presence->canShowNotifications($this->ana->getChatPublicId(), 'org:acme'));
        // Another context, no context, another person: never.
        self::assertFalse($presence->canShowNotifications($this->ana, 'personal'));
        self::assertFalse($presence->canShowNotifications($this->ana));
        self::assertFalse($presence->canShowNotifications($this->bea, 'org:acme'));
        self::assertCount(1, $events);
        $first = $events[0];
        self::assertInstanceOf(ChatDesktopPresenceEvent::class, $first);
        self::assertSame([$this->ana->getChatPublicId(), true, 'org:acme'], [$first->userPublicId, $first->notifications, $first->contextKey]);

        // `false` applies at once, within 30 s of a `true`.
        $this->ok('POST', self::API . '/presence/desktop', 'ana-token', 'org:acme', '{"notifications":false}');
        self::assertFalse($presence->canShowNotifications($this->ana, 'org:acme'));
        $second = $events[1];
        self::assertInstanceOf(ChatDesktopPresenceEvent::class, $second);
        self::assertFalse($second->notifications);
    }

    public function testFalseIsNeverRefusedByTheHeartbeatBudget(): void
    {
        $url = self::API . '/presence/desktop';
        $this->ok('POST', $url, 'ana-token', 'personal', '{"notifications":true}');
        $this->ok('POST', $url, 'ana-token', 'personal', '{"notifications":true}');
        $limited = $this->call('POST', $url, 'ana-token', 'personal', '{"notifications":true}');
        self::assertError($limited, 429, 'rate_limited');
        self::assertGreaterThanOrEqual(1, (int) $limited->headers->get('Retry-After'));
        // The heartbeat budget is the token's own: Bea's token and Ana's false still pass.
        $this->ok('POST', $url, 'bea-token', 'personal', '{"notifications":true}');
        $this->ok('POST', $url, 'ana-token', 'personal', '{"notifications":false}');
        $this->ok('POST', $url, 'ana-token', 'personal', '{"notifications":false}');
        self::assertFalse($this->get(ChatDesktopPresenceInterface::class)->canShowNotifications($this->ana, 'personal'));
    }

    public function testTheHeartbeatBodyIsExactlyOneFlag(): void
    {
        $url = self::API . '/presence/desktop';
        foreach (['', 'nope', '[]', '{"notifications":1}', '{"notifications":"true"}', '{"notifications":true,"x":1}', '{"other":true}', '{"notifications":' . str_repeat(' ', 300) . 'true}'] as $i => $body) {
            // A malformed body spends the heartbeat budget like a `true` (only a well-formed `false` is free): one token each.
            $this->tokens()->grant('body-' . $i, $this->ana, ['chat:read'], null, 'tok-body-' . $i);
            self::assertError($this->call('POST', $url, 'body-' . $i, 'personal', $body), 422, 'invalid_notifications');
        }
        // The guard comes first: no token is 401, whatever the body.
        self::assertError($this->call('POST', $url, null, 'personal', 'nope'), 401, 'invalid_token');
        // A client-supplied request id is kept when valid.
        $kept = $this->call('POST', $url, 'ana-token', 'personal', '{"notifications":true}', ['X-Request-Id' => 'proxy-1234.abc']);
        self::assertSame('proxy-1234.abc', $kept->headers->get('X-Request-Id'));
        $replaced = $this->call('POST', $url, 'ana-token', 'personal', '{"notifications":false}', ['X-Request-Id' => 'bad id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $replaced->headers->get('X-Request-Id'));
    }

    /**
     * @param array<string, mixed> $preview
     *
     * @return array<string, mixed>
     */
    private static function fields(array $preview): array
    {
        return ['sender' => $preview['sender'], 'place' => $preview['place'], 'text' => $preview['text'], 'attachments' => $preview['attachments']];
    }

    private function chat(): ChatService
    {
        return $this->get(ChatService::class);
    }

    private function channel(TestUser $user): ChatConversation
    {
        return $this->chat()->openChannel($user, new ChatChannel(TestChannelProvider::KEY, 'Acme'));
    }
}
