<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface;
use Nowo\ChatKitBundle\Support\RetentionUnavailableException;
use Throwable;

/**
 * 2.14 (REQ-RUNTIME-004): the default retention port answers from {@see ChatKitConfigProviderInterface}, so the
 * retention can come from the same source as the other runtime settings (Instance Settings, a host provider).
 *
 * Null (the configured provider, nothing stored) keeps the configured `retention_days`. The retention deletes data, so
 * this path fails closed: a value outside 30..36500 days, a source that could not be read, or a provider that throws
 * raises {@see RetentionUnavailableException} and the purge deletes nothing (the search answers no rows). Asked on
 * every purge and search; holds no state (worker-safe).
 *
 * Sources of the retention, first match wins: a host alias of {@see RetentionPolicyProviderInterface}, then
 * `runtime.retention_days` (nowo-tech/runtime-setting-contract), then this provider (a host alias of the settings port,
 * or Instance Settings), then the configured `retention_days`.
 */
final readonly class ChatKitConfigRetentionPolicyProvider implements RetentionPolicyProviderInterface
{
    /** The setting named in the fail-closed error. */
    public const string SETTING = ChatKitSettings::SECTION . '.' . ChatKitSettings::RETENTION_DAYS;

    /**
     * @param ChatKitConfigProviderInterface $settings The settings port (guarded)
     */
    public function __construct(
        private ChatKitConfigProviderInterface $settings,
    ) {
    }

    /**
     * The retention override of the settings port, or null for the configured `retention_days`.
     *
     * @throws RetentionUnavailableException When the override is invalid or cannot be read
     */
    public function retentionDays(): ?int
    {
        try {
            $config = $this->settings->current();
        } catch (Throwable $exception) {
            throw new RetentionUnavailableException(self::SETTING, 'the settings provider failed (' . $exception::class . ')', $exception);
        }
        if ($config->retentionInvalid()) {
            throw new RetentionUnavailableException(self::SETTING, 'the value is outside 30..36500 days or its source could not be read');
        }

        return $config->retentionDays();
    }
}
