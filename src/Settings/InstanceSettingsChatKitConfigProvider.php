<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function trim;

/**
 * {@see ChatKitConfigProviderInterface} over the `chat_kit` Instance Settings section ({@see ChatKitSettingsSection});
 * every field left empty falls back to the bundle configuration ({@see ConfiguredChatKitConfigProvider}). Selected
 * with `runtime_settings.source: instance_settings` (2.14, REQ-RUNTIME-004).
 *
 * - A stored number outside its range is ignored (the configured value applies) and a warning names the key, never
 *   the value. The retention is the exception: it deletes data, so an out-of-range stored retention is kept as
 *   invalid and the purge fails closed ({@see ChatKitConfigRetentionPolicyProvider}).
 * - A stored link (`push_url`, `push_icon`, `channels_url`) is passed on as stored: {@see GuardedChatKitConfigProvider},
 *   which decorates the port, uses it only when {@see LinkUrlPolicy} accepts it (same-site path, or https on an
 *   env-only allowed host), whatever provider answers.
 * - A store that cannot be read never breaks the chat: the bundle configuration applies, the retention is marked
 *   unavailable (the purge deletes nothing rather than fall back to a shorter configured window), and a warning with
 *   the exception class only is logged.
 *
 * Reads the store on every call and keeps nothing (Instance Settings memoizes per request and clears its memo when a
 * section is saved), so a saved value applies to the next use, in FPM and in worker mode.
 */
final readonly class InstanceSettingsChatKitConfigProvider implements ChatKitConfigProviderInterface
{
    /**
     * @param bool $retention Whether the retention is read from the section (false while `runtime.retention_days` answers it)
     */
    public function __construct(
        private InstanceSettingsInterface $settings,
        private ChatKitConfigProviderInterface $fallback,
        private ?LoggerInterface $logger = null,
        private bool $retention = true,
    ) {
    }

    /**
     * Stored values over the bundle configuration.
     */
    public function current(): ChatKitConfig
    {
        $fallback = $this->fallback->current();

        try {
            return $fallback->with(
                retentionDays: $this->retention ? $this->settings->getInt($this->key(ChatKitSettings::RETENTION_DAYS)) : null,
                supportCloseAfterDays: $this->int(ChatKitSettings::SUPPORT_CLOSE_AFTER_DAYS, 0, ChatKitConfig::MAX_DAYS),
                supportResumeAfterDays: $this->int(ChatKitSettings::SUPPORT_RESUME_AFTER_DAYS, 1, ChatKitConfig::MAX_DAYS),
                autoReplyIntervalHours: $this->int(ChatKitSettings::AUTO_REPLY_INTERVAL_HOURS, 1, ChatKitConfig::MAX_AUTO_REPLY_INTERVAL_HOURS),
                digestDelayMinutes: $this->int(ChatKitSettings::DIGEST_DELAY_MINUTES, 1, ChatKitConfig::MAX_DIGEST_MINUTES),
                digestIntervalMinutes: $this->int(ChatKitSettings::DIGEST_INTERVAL_MINUTES, 1, ChatKitConfig::MAX_DIGEST_MINUTES),
                attachmentsPendingTtlHours: $this->int(ChatKitSettings::ATTACHMENTS_PENDING_TTL_HOURS, 1, ChatKitConfig::MAX_ATTACHMENTS_PENDING_TTL_HOURS),
                pushUrl: $this->link(ChatKitSettings::PUSH_URL),
                pushIcon: $this->link(ChatKitSettings::PUSH_ICON),
                channelsUrl: $this->link(ChatKitSettings::CHANNELS_URL),
            );
        } catch (Throwable $e) {
            // The exception class only: a store error message is not needed and could quote a value.
            $this->logger?->warning('Chat Kit settings could not be read from the instance settings ({exception_class}); using the bundle configuration.', ['exception_class' => $e::class]);

            return $this->retention ? $fallback->withRetentionUnavailable() : $fallback;
        }
    }

    private function key(string $field): string
    {
        return ChatKitSettings::SECTION . '.' . $field;
    }

    private function int(string $field, int $min, int $max): ?int
    {
        $value = $this->settings->getInt($this->key($field));
        if ($value !== null && ($value < $min || $value > $max)) {
            $this->logger?->warning('Chat Kit: the stored {key} is outside {min}..{max} and is ignored; using the configured value.', ['key' => $this->key($field), 'min' => $min, 'max' => $max]);

            return null;
        }

        return $value;
    }

    private function link(string $field): ?string
    {
        $value = $this->settings->getString($this->key($field));

        return $value === null || trim($value) === '' ? null : $value;
    }
}
