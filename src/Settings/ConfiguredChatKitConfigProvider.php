<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

/**
 * {@see ChatKitConfigProviderInterface} that reads only the bundle configuration (and the env variables the host put
 * in it): the 2.13 behaviour, and the default unless the host opts in to `runtime_settings.source: instance_settings`
 * or aliases the port to its own provider.
 *
 * The retention override is null: the configured `retention_days` applies through the purge's own path, unchanged.
 * The values are fixed for the process (they come from env and YAML), so the provider builds its settings once.
 * Immutable and stateless: worker-safe.
 */
final readonly class ConfiguredChatKitConfigProvider implements ChatKitConfigProviderInterface
{
    private ChatKitConfig $config;

    /**
     * Builds the settings from the processed bundle configuration (default profile).
     *
     * @param array<string, mixed> $limits 2.15: the configured values of {@see ChatKitConfig::LIMITS} by setting
     * @param bool $pushPreview 2.15: `push_preview`
     * @param string $pushPayload 2.15: `push_payload`
     */
    public function __construct(
        int $supportCloseAfterDays = ChatKitConfig::DEFAULT_SUPPORT_CLOSE_AFTER_DAYS,
        int $supportResumeAfterDays = ChatKitConfig::DEFAULT_SUPPORT_RESUME_AFTER_DAYS,
        int $autoReplyIntervalHours = ChatKitConfig::DEFAULT_AUTO_REPLY_INTERVAL_HOURS,
        int $digestDelayMinutes = ChatKitConfig::DEFAULT_DIGEST_DELAY_MINUTES,
        int $digestIntervalMinutes = ChatKitConfig::DEFAULT_DIGEST_INTERVAL_MINUTES,
        int $attachmentsPendingTtlHours = ChatKitConfig::DEFAULT_ATTACHMENTS_PENDING_TTL_HOURS,
        string $pushUrl = ChatKitConfig::DEFAULT_PUSH_URL,
        ?string $pushIcon = null,
        ?string $channelsUrl = null,
        array $limits = [],
        bool $pushPreview = false,
        string $pushPayload = ChatKitConfig::DEFAULT_PUSH_PAYLOAD,
    ) {
        $this->config = new ChatKitConfig(
            null,
            $supportCloseAfterDays,
            $supportResumeAfterDays,
            $autoReplyIntervalHours,
            $digestDelayMinutes,
            $digestIntervalMinutes,
            $attachmentsPendingTtlHours,
            $pushUrl,
            $pushIcon,
            $channelsUrl,
            limits: $limits,
            pushPreview: $pushPreview,
            pushPayload: $pushPayload,
        );
    }

    /**
     * The configured settings.
     */
    public function current(): ChatKitConfig
    {
        return $this->config;
    }
}
