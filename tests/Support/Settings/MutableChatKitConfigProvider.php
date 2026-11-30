<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Settings;

use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use RuntimeException;

/**
 * A host's own settings provider (REQ-RUNTIME-004 rule 4): the test changes `$config` between calls, as an
 * administrator would save a value in the host's database from another request. `$failing` makes it throw. It is the
 * "database": the services resetter does not clear it.
 */
final class MutableChatKitConfigProvider implements ChatKitConfigProviderInterface
{
    public ChatKitConfig $config;

    public bool $failing = false;

    public int $calls = 0;

    public function __construct()
    {
        $this->config = new ChatKitConfig();
    }

    public function current(): ChatKitConfig
    {
        ++$this->calls;
        if ($this->failing) {
            throw new RuntimeException('host settings store down');
        }

        return $this->config;
    }
}
