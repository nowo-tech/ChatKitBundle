<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use Nowo\ChatKitBundle\NowoChatKitBundle;
use Nowo\ChatKitBundle\Support\ChatRetention;
use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;

/**
 * The `chat_kit` Instance Settings section (2.14, REQ-RUNTIME-004): the runtime settings of {@see ChatKitSettings}
 * that may come from the database. Registered only with `runtime_settings.source: instance_settings`. Every field left
 * empty falls back to the bundle configuration ({@see InstanceSettingsChatKitConfigProvider}); the numeric ranges
 * match the bounds of {@see ChatKitConfig}. The retention field is left out while `runtime.retention_days` answers
 * the retention. 2.15: the push options and every limit of {@see ChatKitConfig::LIMITS}.
 */
final class ChatKitSettingsSection extends AbstractSettingsSection
{
    /**
     * @param bool $retention Whether the retention field is offered (false while `runtime.retention_days` answers it)
     */
    public function __construct(
        private readonly bool $retention = true,
    ) {
    }

    /**
     * `chat_kit`.
     */
    public function getName(): string
    {
        return ChatKitSettings::SECTION;
    }

    /**
     * Section title key.
     */
    public function getLabel(): string
    {
        return 'instance_settings.label';
    }

    /**
     * `NowoChatKitBundle`.
     */
    public function getTranslationDomain(): string
    {
        return NowoChatKitBundle::TRANSLATION_DOMAIN;
    }

    /**
     * Intro key.
     */
    public function getIntro(): string
    {
        return 'instance_settings.intro';
    }

    /**
     * `tabler:message-circle`.
     */
    public function getIcon(): string
    {
        return 'tabler:message-circle';
    }

    /**
     * Fields in form order.
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        if ($this->retention) {
            yield SettingField::int(ChatKitSettings::RETENTION_DAYS, null, 'instance_settings.retention_days', 'instance_settings.retention_days_help', constraints: [new Range(min: ChatRetention::MIN_DAYS, max: ChatRetention::MAX_DAYS)]);
        }
        yield SettingField::int(ChatKitSettings::SUPPORT_CLOSE_AFTER_DAYS, null, 'instance_settings.support_close_after_days', 'instance_settings.support_close_after_days_help', constraints: [new Range(min: 0, max: ChatKitConfig::MAX_DAYS)]);
        yield SettingField::int(ChatKitSettings::SUPPORT_RESUME_AFTER_DAYS, null, 'instance_settings.support_resume_after_days', constraints: [new Range(min: 1, max: ChatKitConfig::MAX_DAYS)]);
        yield SettingField::int(ChatKitSettings::AUTO_REPLY_INTERVAL_HOURS, null, 'instance_settings.auto_reply_interval_hours', constraints: [new Range(min: 1, max: ChatKitConfig::MAX_AUTO_REPLY_INTERVAL_HOURS)]);
        yield SettingField::int(ChatKitSettings::DIGEST_DELAY_MINUTES, null, 'instance_settings.digest_delay_minutes', constraints: [new Range(min: 1, max: ChatKitConfig::MAX_DIGEST_MINUTES)]);
        yield SettingField::int(ChatKitSettings::DIGEST_INTERVAL_MINUTES, null, 'instance_settings.digest_interval_minutes', constraints: [new Range(min: 1, max: ChatKitConfig::MAX_DIGEST_MINUTES)]);
        yield SettingField::int(ChatKitSettings::ATTACHMENTS_PENDING_TTL_HOURS, null, 'instance_settings.attachments_pending_ttl_hours', constraints: [new Range(min: 1, max: ChatKitConfig::MAX_ATTACHMENTS_PENDING_TTL_HOURS)]);
        yield SettingField::string(ChatKitSettings::PUSH_URL, null, 'instance_settings.push_url', 'instance_settings.link_help', constraints: [new Length(max: ChatKitConfig::URL_MAX_LENGTH)]);
        yield SettingField::string(ChatKitSettings::PUSH_ICON, null, 'instance_settings.push_icon', 'instance_settings.link_help', constraints: [new Length(max: ChatKitConfig::URL_MAX_LENGTH)]);
        yield SettingField::string(ChatKitSettings::CHANNELS_URL, null, 'instance_settings.channels_url', 'instance_settings.link_help', constraints: [new Length(max: ChatKitConfig::URL_MAX_LENGTH)]);
        // 2.15: the push options, then every limit, size and TTL (bounds of the configuration; open-ended ones capped).
        yield SettingField::choice(ChatKitSettings::PUSH_PREVIEW, ['instance_settings.choice_on' => 'on', 'instance_settings.choice_off' => 'off'], null, 'instance_settings.push_preview', 'instance_settings.push_preview_help');
        yield SettingField::choice(ChatKitSettings::PUSH_PAYLOAD, ['instance_settings.push_payload_full' => 'full', 'instance_settings.push_payload_ids' => 'ids'], null, 'instance_settings.push_payload');
        foreach (ChatKitConfig::LIMITS as $setting => [$min, $max]) {
            yield SettingField::int($setting, null, 'instance_settings.' . $setting, constraints: [new Range(min: ChatKitConfig::STORED_MINIMUMS[$setting] ?? $min, max: ChatKitConfig::STORED_CAPS[$setting] ?? $max)]);
        }
    }
}
