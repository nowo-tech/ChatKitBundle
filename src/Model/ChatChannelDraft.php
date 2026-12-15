<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model;

use Nowo\ChatKitBundle\Enum\ChatChannelRole;
use Nowo\ChatKitBundle\Enum\ChatChannelVisibility;

/**
 * 2.19 (spec 010): what a person asks for when creating a ChatKit-owned channel (web dialog, client API, MCP).
 */
final readonly class ChatChannelDraft
{
    /**
     * @param string $name The name as typed
     * @param string|null $description The description
     * @param ChatChannelVisibility $visibility Public (default, Q-A-5) or private
     * @param string|null $scope The scope; null for ChatChannelPolicyInterface::defaultScope() (or the only scope)
     * @param array<string, ChatChannelRole> $people Other members by public id, with their role
     * @param list<ChatGroupRef> $groups Groups to add
     * @param ChatRequestContext|null $page The web page the request comes from
     * @param string|null $clientContext The client API context
     */
    public function __construct(
        public string $name,
        public ?string $description = null,
        public ChatChannelVisibility $visibility = ChatChannelVisibility::Public,
        public ?string $scope = null,
        public array $people = [],
        public array $groups = [],
        public ?ChatRequestContext $page = null,
        public ?string $clientContext = null,
    ) {
    }
}
