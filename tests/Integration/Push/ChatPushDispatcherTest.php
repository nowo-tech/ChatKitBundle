<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Push;

use DateTimeImmutable;
use Nowo\ChatKitBundle\Contract\ChatPushSenderInterface;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Push\ChatPushDispatcher;
use Nowo\ChatKitBundle\Push\DeliverChatPushMessage;
use Nowo\ChatKitBundle\Realtime\ChatPresence;
use Nowo\ChatKitBundle\Repository\ChatMessageRepository;
use Nowo\ChatKitBundle\Repository\ChatParticipantRepository;
use Nowo\ChatKitBundle\Repository\ChatUserSettingsRepository;
use Nowo\ChatKitBundle\Security\ChatAccess;
use Nowo\ChatKitBundle\Service\ChatMarkdownRenderer;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\Chat\TestChannelProvider;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Web Push selection at delivery time (push on, inline delivery without Messenger).
 */
final class ChatPushDispatcherTest extends DatabaseTestCase
{
    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['push' => true, 'push_url' => '/inbox?chat={uuid}', 'push_icon' => '/icon.png', 'push_preview' => true]]];
    }

    public function testOnlyParticipantsWhoWantItAndAreAway(): void
    {
        $chat   = $this->get(ChatService::class);
        $sender = $this->get(RecordingPushSender::class);
        $ana    = $this->user('Ana');
        $luis   = $this->enablePush($this->user('Luis'));
        $eve    = $this->enablePush($this->user('Eve'));
        $dm     = $chat->openDirect($ana, $luis);

        $message = $chat->send($ana, $dm, '**Deploy** at 5');
        self::assertSame([$luis->getChatPublicId()], array_keys($sender->sent), 'Ana wrote it; Eve is not in the conversation');
        self::assertSame([
            'event' => 'chat.message',
            'title' => 'Ana',
            'body'  => 'Deploy at 5',
            'tag'   => 'chat-' . $dm->getUuid(),
            'url'   => '/inbox?chat=' . $dm->getUuid(),
            'icon'  => '/icon.png',
            'badge' => '/icon.png',
        ], $sender->sent[$luis->getChatPublicId()]);

        // App open in a visible tab: no push.
        $sender->sent = [];
        $this->get(ChatPresence::class)->heartbeat($luis, true);
        $chat->send($ana, $dm, 'again');
        self::assertSame([], $sender->sent);
        $this->get(ChatPresence::class)->forget($luis);

        // Already read, muted, buzz refused, deleted message, unknown message: nothing.
        $dispatch = $this->get(ChatPushDispatcher::class);
        $chat->markRead($luis, $dm, (int) $message->getId());
        $dispatch(new DeliverChatPushMessage((int) $message->getId(), [(int) $luis->getId()]));
        $dispatch(new DeliverChatPushMessage(999_999, [(int) $luis->getId()]));
        $dispatch(new DeliverChatPushMessage((int) $message->getId(), []));
        self::assertSame([], $sender->sent);

        $settings = $this->em->getRepository(ChatUserSettings::class)->forUser($luis);
        $settings->setBuzzEnabled(false);
        $this->em->flush();
        $chat->buzz($ana, $dm);
        self::assertSame([], $sender->sent, 'buzzes refused');

        $chat->participant($dm, $luis)->muteUntil(new DateTimeImmutable('+1 hour'));
        $this->em->flush();
        $chat->send($ana, $dm, 'muted');
        self::assertSame([], $sender->sent);
        $chat->participant($dm, $luis)->muteUntil(null);
        $this->em->flush();

        $deleted      = $chat->send($ana, $dm, 'oops');
        $sender->sent = [];
        $chat->delete($ana, $deleted);
        $dispatch(new DeliverChatPushMessage((int) $deleted->getId(), [(int) $luis->getId()]));
        self::assertSame([], $sender->sent);

        $settings->setBuzzEnabled(true);
        $this->em->flush();
        $chat->buzz($ana, $dm);
        self::assertSame('Ana sent you a buzz', $this->get(RecordingPushSender::class)->sent[$luis->getChatPublicId()]['body'] ?? null);
        unset($eve);
    }

    public function testTitlesForChannelsAndSupportInTheRecipientsLocale(): void
    {
        $chat   = $this->get(ChatService::class);
        $sender = $this->get(RecordingPushSender::class);
        $ana    = $this->enablePush($this->user('Ana'));
        $ana->setChatLocale('es');
        $agent = $this->enablePush($this->user('Agent Smith'));
        $this->em->flush();

        $channel = $chat->openChannel($ana, $this->get(ChatAccess::class)->channel(TestChannelProvider::KEY) ?? self::fail('channel'));
        $chat->openChannel($agent, $this->get(ChatAccess::class)->channel(TestChannelProvider::KEY) ?? self::fail('channel'));
        $chat->send($agent, $channel, 'release today');
        self::assertSame('#Acme · Agent Smith', $sender->sent[$ana->getChatPublicId()]['title']);

        $support = $chat->openSupport($ana);
        $chat->participant($support, $agent);
        $this->em->flush();
        $chat->send($agent, $support, 'fixed');
        self::assertSame('Soporte', $sender->sent[$ana->getChatPublicId()]['title'], 'Spanish, from the agent side');
        $chat->send($ana, $support, 'thanks');
        self::assertSame('Ana', $sender->sent[$agent->getChatPublicId()]['title']);
    }

    private function enablePush(TestUser $user): TestUser
    {
        $settings = $this->em->getRepository(ChatUserSettings::class)->forUser($user);
        $settings->setPushEnabled(true);
        $this->em->persist($settings);
        $this->em->flush();

        return $user;
    }

    public function testPreviewShowsReferencesAsEachRecipientMaySeeThem(): void
    {
        $chat   = $this->get(ChatService::class);
        $sender = $this->get(RecordingPushSender::class);
        $ana    = $this->user('Ana');
        $luis   = $this->enablePush($this->user('Luis'));
        $nora   = $this->enablePush($this->user('NoTasks Nora'));

        $chat->send($ana, $chat->openDirect($ana, $luis), 'see #[x](task:1)');
        self::assertSame('see #Deploy the API', $sender->sent[$luis->getChatPublicId()]['body'] ?? null);
        // Nora may open no task: the item is not even kept in a conversation with her; a forged slot would read neutral.
        $chat->send($ana, $chat->openDirect($ana, $nora), 'see #[x](task:1)');
        self::assertSame('see #x', $sender->sent[$nora->getChatPublicId()]['body'] ?? null);
    }

    public function testGenericBodyWithoutPreview(): void
    {
        $sender = new RecordingPushSender();
        $chat   = $this->get(ChatService::class);
        $ana    = $this->user('Ana');
        $luis   = $this->enablePush($this->user('Luis'));
        $dm     = $chat->openDirect($ana, $luis);
        $this->get(ChatPushDispatcher::class); // container-built with push_preview: true (see chatKitConfig)

        $dispatcher = new ChatPushDispatcher(
            $this->get(ChatMessageRepository::class),
            $this->get(ChatParticipantRepository::class),
            $this->get(ChatUserSettingsRepository::class),
            $this->get(ChatPresence::class),
            $this->get(ChatAccess::class),
            $this->get(ChatMarkdownRenderer::class),
            $this->get(TranslatorInterface::class),
            $sender,
        );
        $message = $chat->send($ana, $dm, 'salary review is on Friday');
        $dispatcher(new DeliverChatPushMessage((int) $message->getId(), [(int) $luis->getId()]));
        self::assertSame('New message', $sender->sent[$luis->getChatPublicId()]['body'] ?? null, 'CHAT-SEC-03: no message text on lock screens by default');
    }

    /**
     * 2.14 (REQ-RUNTIME-004): with the settings port the click URL and the icon are read on every delivery.
     */
    public function testTheLinksComeFromTheSettingsPortOnEveryDelivery(): void
    {
        $chat       = $this->get(ChatService::class);
        $sender     = new RecordingPushSender();
        $settings   = new MutableChatKitConfigProvider();
        $ana        = $this->user('Ana');
        $luis       = $this->enablePush($this->user('Luis'));
        $dm         = $chat->openDirect($ana, $luis);
        $dispatcher = new ChatPushDispatcher(
            $this->get(ChatMessageRepository::class),
            $this->get(ChatParticipantRepository::class),
            $this->get(ChatUserSettingsRepository::class),
            $this->get(ChatPresence::class),
            $this->get(ChatAccess::class),
            $this->get(ChatMarkdownRenderer::class),
            $this->get(TranslatorInterface::class),
            $sender,
            '/ignored/{uuid}',
            '/ignored.png',
            runtimeSettings: $settings,
        );

        $settings->config = new ChatKitConfig(pushUrl: '/inbox/{uuid}', pushIcon: '/chat.png');
        $dispatcher(new DeliverChatPushMessage((int) $chat->send($ana, $dm, 'one')->getId(), [(int) $luis->getId()]));
        self::assertSame('/inbox/' . $dm->getUuid(), $sender->sent[$luis->getChatPublicId()]['url'] ?? null);
        self::assertSame('/chat.png', $sender->sent[$luis->getChatPublicId()]['icon'] ?? null);

        $settings->config = new ChatKitConfig(pushUrl: '/c/{uuid}');
        $dispatcher(new DeliverChatPushMessage((int) $chat->send($ana, $dm, 'two')->getId(), [(int) $luis->getId()]));
        self::assertSame('/c/' . $dm->getUuid(), $sender->sent[$luis->getChatPublicId()]['url'] ?? null);
        self::assertArrayNotHasKey('icon', $sender->sent[$luis->getChatPublicId()] ?? [], 'no icon now');
    }

    public function testPreviewAndPayloadComeFromTheSettingsPortOnEveryDelivery(): void
    {
        $chat       = $this->get(ChatService::class);
        $sender     = new RecordingPushSender();
        $settings   = new MutableChatKitConfigProvider();
        $ana        = $this->user('Ana');
        $luis       = $this->enablePush($this->user('Luis'));
        $dm         = $chat->openDirect($ana, $luis);
        $dispatcher = new ChatPushDispatcher(
            $this->get(ChatMessageRepository::class),
            $this->get(ChatParticipantRepository::class),
            $this->get(ChatUserSettingsRepository::class),
            $this->get(ChatPresence::class),
            $this->get(ChatAccess::class),
            $this->get(ChatMarkdownRenderer::class),
            $this->get(TranslatorInterface::class),
            $sender,
            '/ignored/{uuid}',
            null,
            preview: false,
            payloadMode: 'full',
            runtimeSettings: $settings,
        );
        $luisId = $luis->getChatPublicId();

        // 2.15: push_preview on from the port although the constructor says off.
        $settings->config = new ChatKitConfig(pushPreview: true);
        $dispatcher(new DeliverChatPushMessage((int) $chat->send($ana, $dm, 'secret plan')->getId(), [(int) $luis->getId()]));
        self::assertSame('secret plan', $sender->sent[$luisId]['body'] ?? null);

        $settings->config = new ChatKitConfig(pushPreview: false);
        $dispatcher(new DeliverChatPushMessage((int) $chat->send($ana, $dm, 'other plan')->getId(), [(int) $luis->getId()]));
        self::assertNotSame('other plan', $sender->sent[$luisId]['body'] ?? null, 'the next delivery: generic body');

        $settings->config = new ChatKitConfig(pushPreview: true, pushPayload: 'ids');
        $message          = $chat->send($ana, $dm, 'ids only');
        $dispatcher(new DeliverChatPushMessage((int) $message->getId(), [(int) $luis->getId()]));
        self::assertSame($message->getUuid(), $sender->sent[$luisId]['id'] ?? null);
        self::assertArrayNotHasKey('body', $sender->sent[$luisId] ?? [], 'ids only: no text');
    }

    public function testDoNotDisturbAndThePreviewOptOut(): void
    {
        $chat     = $this->get(ChatService::class);
        $sender   = $this->get(RecordingPushSender::class);
        $ana      = $this->user('Ana');
        $luis     = $this->enablePush($this->user('Luis'));
        $dm       = $chat->openDirect($ana, $luis);
        $settings = $this->em->getRepository(ChatUserSettings::class)->forUser($luis);

        // Do not disturb: no push at all (the badge stays).
        $settings->setStatus('dnd');
        $this->em->flush();
        $chat->send($ana, $dm, 'are you there?');
        self::assertSame([], $sender->sent);

        // An expired "do not disturb" is over.
        $settings->setStatus('dnd', null, null, new DateTimeImmutable('-1 minute'));
        $this->em->flush();
        $chat->send($ana, $dm, 'now?');
        self::assertSame('now?', $this->get(RecordingPushSender::class)->sent[$luis->getChatPublicId()]['body'] ?? null);

        // The recipient turned the message text off: a generic body even though the application allows previews.
        $sender->sent = [];
        $settings->setPushPreview(false);
        $this->em->flush();
        $chat->send($ana, $dm, 'salary review is on Friday');
        self::assertSame('New message', $this->get(RecordingPushSender::class)->sent[$luis->getChatPublicId()]['body'] ?? null);
    }

    public function testSenderFailuresPropagateForMessengerRetries(): void
    {
        $chat    = $this->get(ChatService::class);
        $ana     = $this->user('Ana');
        $luis    = $this->enablePush($this->user('Luis'));
        $dm      = $chat->openDirect($ana, $luis);
        $message = $chat->send($ana, $dm, 'hello');
        $failing = new class implements ChatPushSenderInterface {
            public function send(array $recipients, callable $payloadFor): void
            {
                throw new RuntimeException('push service down');
            }
        };
        $dispatcher = new ChatPushDispatcher(
            $this->get(ChatMessageRepository::class),
            $this->get(ChatParticipantRepository::class),
            $this->get(ChatUserSettingsRepository::class),
            $this->get(ChatPresence::class),
            $this->get(ChatAccess::class),
            $this->get(ChatMarkdownRenderer::class),
            $this->get(TranslatorInterface::class),
            $failing,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('push service down');
        $dispatcher(new DeliverChatPushMessage((int) $message->getId(), [(int) $luis->getId()]));
    }
}
