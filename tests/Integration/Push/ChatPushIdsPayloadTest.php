<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Push;

use Nowo\ChatKitBundle\Contract\ChatDesktopPresenceInterface;
use Nowo\ChatKitBundle\Entity\ChatUserSettings;
use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\Chat\RecordingPushSender;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;

use function array_keys;
use function hash;
use function json_encode;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * 2.11: `push_payload: ids` (`{v, kind, id, url, tag}` only) and `push_desktop_dedupe` (no Web Push while the
 * person's desktop client shows notifications; a heartbeat with a context never counts here).
 */
final class ChatPushIdsPayloadTest extends DatabaseTestCase
{
    protected function chatKitConfig(): array
    {
        return ['profiles' => ['default' => ['push' => true, 'push_url' => '/inbox?chat={uuid}', 'push_preview' => true, 'push_payload' => 'ids', 'push_desktop_dedupe' => true]]];
    }

    public function testIdsOnlyAndTheDesktopDedupe(): void
    {
        $chat   = $this->get(ChatService::class);
        $sender = $this->get(RecordingPushSender::class);
        $ana    = $this->user('Ana');
        $luis   = $this->enablePush($this->user('Luis'));
        $dm     = $chat->openDirect($ana, $luis);

        $message = $chat->send($ana, $dm, 'Secret **deploy** plan');
        self::assertSame([
            'v'    => 1,
            'kind' => 'chat.message',
            'id'   => $message->getUuid(),
            'url'  => '/inbox?chat=' . $dm->getUuid(),
            'tag'  => 'c' . substr(hash('sha256', 'nowo-chat:' . $dm->getUuid()), 0, 32),
        ], $sender->sent[$luis->getChatPublicId()]);
        self::assertStringNotContainsString('deploy', json_encode($sender->sent, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Ana', json_encode($sender->sent, JSON_THROW_ON_ERROR));

        $presence = $this->get(ChatDesktopPresenceInterface::class);
        // A heartbeat of a context is not one without context: the push still goes out.
        $presence->record($luis, 'tok-luis', true, 'org:acme');
        $sender->sent = [];
        $chat->send($ana, $dm, 'two');
        self::assertSame([$luis->getChatPublicId()], array_keys($sender->sent));

        $presence->record($luis, 'tok-luis', true);
        $sender->sent = [];
        $chat->send($ana, $dm, 'three');
        self::assertSame([], $sender->sent);

        $presence->record($luis, 'tok-luis', false);
        $chat->send($ana, $dm, 'four');
        self::assertSame([$luis->getChatPublicId()], array_keys($sender->sent));
    }

    private function enablePush(TestUser $user): TestUser
    {
        $settings = $this->em->getRepository(ChatUserSettings::class)->forUser($user);
        $settings->setPushEnabled(true);
        $this->em->persist($settings);
        $this->em->flush();

        return $user;
    }
}
