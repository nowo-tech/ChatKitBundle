<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

/**
 * Source of the env-style runtime settings of the bundle (2.14, REQ-RUNTIME-004): the retention override, the support
 * ticket windows, the automatic-reply and digest windows, the draft attachment TTL and the push / channels link
 * strings. The full list, env-only settings included, is {@see ChatKitSettings::SETTINGS}.
 *
 * The bundle asks the port on every use (each purge, search, support check, automatic reply, digest, push payload,
 * dock render and attachment sweep), never once when the container is built, so a value changed in the database
 * applies to the next use without a cache clear or a worker restart. The returned {@see ChatKitConfig} validates and
 * clamps every value itself: an implementation is never trusted.
 *
 * Default implementations: {@see ConfiguredChatKitConfigProvider} (bundle configuration and env, the 2.13 behaviour)
 * and, when the host sets `runtime_settings.source: instance_settings`, {@see InstanceSettingsChatKitConfigProvider}
 * (the `chat_kit` Instance Settings section over the bundle configuration). A host serves the settings from its own
 * store by aliasing this interface to its service. An implementation must be worker-safe: do not memoize across
 * requests, or reset the memo with `kernel.reset`.
 */
interface ChatKitConfigProviderInterface
{
    /**
     * Effective settings for a use happening now.
     */
    public function current(): ChatKitConfig;
}
