<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Functional;

use Nowo\ChatKitBundle\Model\ChatClientPrincipal;
use Nowo\ChatKitBundle\Tests\Support\ChannelTestCase;
use Nowo\ChatKitBundle\Tests\Support\ClientApiCalls;

use function array_replace_recursive;

/**
 * 2.19 (spec 010, Beacon condition 2): without `client_api.writes` the client API offers no channel route (every one
 * is the documented `404 not_found`) and `me.features.channelManagement` is false.
 */
final class ChatClientApiChannelsOffTest extends ChannelTestCase
{
    use ClientApiCalls;

    protected function chatKitConfig(): array
    {
        return array_replace_recursive(self::clientApiConfig(), self::channelsConfig());
    }

    public function testTheRoutesAreNotOffered(): void
    {
        $ana                                                    = $this->user('Ana');
        $this->contexts()->acmeMembers[$ana->getChatPublicId()] = true;
        $this->tokens()->grant('ana-r', $ana, [ChatClientPrincipal::SCOPE_READ]);

        $features = $this->ok('GET', '/api/chat/v1/me', 'ana-r', 'org:acme')['features'];
        self::assertFalse($features['channelManagement']);
        self::assertFalse($features['channelCreate']);
        self::assertFalse($features['channelExplore']);
        self::assertError($this->call('GET', '/api/chat/v1/channels', 'ana-r', 'org:acme'), 404, 'not_found');
        self::assertError($this->call('GET', '/api/chat/v1/channels/scopes', 'ana-r', 'org:acme'), 404, 'not_found');
        self::assertError($this->call('GET', '/api/chat/v1/channels/0190a1b2-0000-7000-8000-000000000000', 'ana-r', 'org:acme'), 404, 'not_found');
    }
}
