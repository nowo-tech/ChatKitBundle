<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Service\ChatService;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;
use Nowo\ChatKitBundle\Tests\Support\DatabaseTestCase;

use function array_column;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.18 (Beacon Desktop): deleted-message placeholders as the web UI shows them. `deletedReason` is `author` or
 * `moderator` ("Removed by a moderator"), `lastMessage.mine` tells "You deleted this message" on the list, and the
 * moderator is never named or identified (the web UI does not name them either). Without a web URL resolver every
 * `webUrl` is null.
 */
final class ChatClientApiDeletedMessagesTest extends DatabaseTestCase
{
    use ClientApiCalls;

    private const string API = '/api/chat/v1';

    protected function chatKitConfig(): array
    {
        return self::clientApiConfig();
    }

    public function testDeletedReasonAndTheListsOwnFlagWithoutNamingTheModerator(): void
    {
        $chat = $this->get(ChatService::class);
        $ana  = $this->user('Ana');
        $luis = $this->user('Luis');
        $eve  = $this->user('Eve Moderator');
        $this->tokens()->grant('ana', $ana);
        $this->tokens()->grant('luis', $luis);
        $dm   = $chat->openDirect($ana, $luis);
        $kept = $chat->send($ana, $dm, 'hello');
        $own  = $chat->send($luis, $dm, 'deleted by Luis');
        $chat->delete($luis, $own);

        // The author's own deletion: "You deleted this message" for Luis, "This message was deleted" for Ana.
        $luisRow = $this->ok('GET', self::API . '/conversations', 'luis')['conversations'][0];
        self::assertSame(['deleted' => true, 'moderated' => false, 'mine' => true, 'deletedReason' => 'author'], self::flags($luisRow['lastMessage']));
        self::assertNull($luisRow['webUrl']);
        $anaRow = $this->ok('GET', self::API . '/conversations/' . $dm->getUuid(), 'ana')['conversation'];
        self::assertSame(['deleted' => true, 'moderated' => false, 'mine' => false, 'deletedReason' => 'author'], self::flags($anaRow['lastMessage']));
        self::assertNull($anaRow['webUrl']);

        // A moderator's removal: `moderator`, and nothing about who.
        $spam = $chat->send($luis, $dm, 'spam');
        $chat->delete($eve, $spam);
        $luisRow = $this->ok('GET', self::API . '/conversations', 'luis')['conversations'][0];
        self::assertSame(['deleted' => true, 'moderated' => true, 'mine' => true, 'deletedReason' => 'moderator'], self::flags($luisRow['lastMessage']));

        $messages = $this->ok('GET', self::API . '/conversations/' . $dm->getUuid() . '/messages', 'ana')['messages'];
        self::assertSame([$kept->getUuid(), $own->getUuid(), $spam->getUuid()], array_column($messages, 'uuid'));
        self::assertSame([null, 'author', 'moderator'], array_column($messages, 'deletedReason'));
        self::assertSame([false, true, true], array_column($messages, 'deleted'));
        self::assertSame([null, null, null], array_column($messages, 'webUrl'));
        self::assertNull($messages[2]['body']);
        // The author of a removed message is still the author; the moderator appears nowhere.
        self::assertSame('Luis', $messages[2]['author']['name']);
        foreach ([$messages, $luisRow] as $payload) {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('Eve', $json);
            self::assertStringNotContainsString($eve->getChatPublicId(), $json);
            self::assertStringNotContainsString('removedBy', $json);
            self::assertStringNotContainsString('spam', $json);
        }
    }

    /**
     * @param array<string, mixed> $last
     *
     * @return array{deleted: mixed, moderated: mixed, mine: mixed, deletedReason: mixed}
     */
    private static function flags(array $last): array
    {
        return ['deleted' => $last['deleted'], 'moderated' => $last['moderated'], 'mine' => $last['mine'], 'deletedReason' => $last['deletedReason']];
    }
}
