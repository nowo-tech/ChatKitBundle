<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use Closure;
use Nowo\ChatKitBundle\Support\ChatRetention;

use function in_array;
use function max;
use function min;
use function preg_match;
use function strlen;
use function strtolower;
use function trim;

/**
 * Effective runtime settings returned by {@see ChatKitConfigProviderInterface} (2.14, REQ-RUNTIME-004).
 *
 * The bundle validates every value it receives from a provider here (rule 9, a provider is never trusted):
 * - numbers are clamped to their documented range ({@see self::MAX_DAYS} and the other bounds; the minimums are the
 *   ones of the bundle configuration);
 * - the retention is never clamped: it deletes data, so a value outside {@see ChatRetention::MIN_DAYS} ..
 *   {@see ChatRetention::MAX_DAYS} marks it invalid and the purge and the search fail closed
 *   ({@see self::retentionInvalid()}, {@see ChatKitConfigRetentionPolicyProvider});
 * - a link (`push_url`, `push_icon`, `web_ui.channels_url`) is kept exactly as given (null `push_url`: the bundle
 *   default). The configured links are trusted and used byte for byte, as in 2.13 (audit ZFO-L2: a configured
 *   `data:` icon keeps working). Any other link is decided by {@see GuardedChatKitConfigProvider}, which decorates the
 *   port: a link {@see self::safeLink()} would change (control character, longer than {@see self::URL_MAX_LENGTH},
 *   script-capable scheme) or {@see LinkUrlPolicy} refuses gives way to the configured link, with a warning (audit
 *   ZFO-L1: it is never silently swapped for the bundle default before the guard sees it).
 *
 * Immutable; {@see self::with()} overlays the values a source sets. Holds no secret.
 */
final readonly class ChatKitConfig
{
    /** Default of `push_url` (also the link of each digest item). */
    public const string DEFAULT_PUSH_URL = '/?chat={uuid}';

    public const int DEFAULT_SUPPORT_CLOSE_AFTER_DAYS = 30;

    public const int DEFAULT_SUPPORT_RESUME_AFTER_DAYS = 7;

    public const int DEFAULT_AUTO_REPLY_INTERVAL_HOURS = 4;

    public const int DEFAULT_DIGEST_DELAY_MINUTES = 15;

    public const int DEFAULT_DIGEST_INTERVAL_MINUTES = 60;

    public const int DEFAULT_ATTACHMENTS_PENDING_TTL_HOURS = 24;

    /** Largest day count of the support windows (100 years, as the retention). */
    public const int MAX_DAYS = 36500;

    /** Largest automatic-reply interval (one year). */
    public const int MAX_AUTO_REPLY_INTERVAL_HOURS = 8760;

    /** Largest digest delay or interval (one year). */
    public const int MAX_DIGEST_MINUTES = 525_600;

    /** Largest draft attachment TTL (the bundle configuration's own maximum, 30 days). */
    public const int MAX_ATTACHMENTS_PENDING_TTL_HOURS = 720;

    /** Longest link accepted. */
    public const int URL_MAX_LENGTH = 2048;

    /** Schemes a link may never have (they run script or read local data when opened). */
    public const array FORBIDDEN_SCHEMES = ['javascript', 'data', 'vbscript', 'blob', 'file'];

    private ?int $retentionDays;

    private bool $retentionUnavailable;

    private bool $retentionInvalid;

    private int $supportCloseAfterDays;

    private int $supportResumeAfterDays;

    private int $autoReplyIntervalHours;

    private int $digestDelayMinutes;

    private int $digestIntervalMinutes;

    private int $attachmentsPendingTtlHours;

    private string $pushUrl;

    private ?string $pushIcon;

    private ?string $channelsUrl;

    /**
     * Null means "not set": the documented default applies (for the retention: the configured `retention_days`).
     * `$retentionUnavailable` marks the retention unusable whatever its value (its source could not be read).
     */
    public function __construct(
        ?int $retentionDays = null,
        ?int $supportCloseAfterDays = null,
        ?int $supportResumeAfterDays = null,
        ?int $autoReplyIntervalHours = null,
        ?int $digestDelayMinutes = null,
        ?int $digestIntervalMinutes = null,
        ?int $attachmentsPendingTtlHours = null,
        ?string $pushUrl = null,
        ?string $pushIcon = null,
        ?string $channelsUrl = null,
        bool $retentionUnavailable = false,
    ) {
        $this->retentionDays              = $retentionDays;
        $this->retentionUnavailable       = $retentionUnavailable;
        $this->retentionInvalid           = $retentionUnavailable || ($retentionDays !== null && ($retentionDays < ChatRetention::MIN_DAYS || $retentionDays > ChatRetention::MAX_DAYS));
        $this->supportCloseAfterDays      = $this->clamp($supportCloseAfterDays, self::DEFAULT_SUPPORT_CLOSE_AFTER_DAYS, 0, self::MAX_DAYS);
        $this->supportResumeAfterDays     = $this->clamp($supportResumeAfterDays, self::DEFAULT_SUPPORT_RESUME_AFTER_DAYS, 1, self::MAX_DAYS);
        $this->autoReplyIntervalHours     = $this->clamp($autoReplyIntervalHours, self::DEFAULT_AUTO_REPLY_INTERVAL_HOURS, 1, self::MAX_AUTO_REPLY_INTERVAL_HOURS);
        $this->digestDelayMinutes         = $this->clamp($digestDelayMinutes, self::DEFAULT_DIGEST_DELAY_MINUTES, 1, self::MAX_DIGEST_MINUTES);
        $this->digestIntervalMinutes      = $this->clamp($digestIntervalMinutes, self::DEFAULT_DIGEST_INTERVAL_MINUTES, 1, self::MAX_DIGEST_MINUTES);
        $this->attachmentsPendingTtlHours = $this->clamp($attachmentsPendingTtlHours, self::DEFAULT_ATTACHMENTS_PENDING_TTL_HOURS, 1, self::MAX_ATTACHMENTS_PENDING_TTL_HOURS);
        // Kept raw (audits ZFO-L1, ZFO-L2): the guard decorating the port decides on any link that is not the configured one.
        $this->pushUrl     = $pushUrl ?? self::DEFAULT_PUSH_URL;
        $this->pushIcon    = $pushIcon;
        $this->channelsUrl = $channelsUrl;
    }

    /**
     * A copy with the given values over these ones; null keeps the current value.
     */
    public function with(
        ?int $retentionDays = null,
        ?int $supportCloseAfterDays = null,
        ?int $supportResumeAfterDays = null,
        ?int $autoReplyIntervalHours = null,
        ?int $digestDelayMinutes = null,
        ?int $digestIntervalMinutes = null,
        ?int $attachmentsPendingTtlHours = null,
        ?string $pushUrl = null,
        ?string $pushIcon = null,
        ?string $channelsUrl = null,
    ): self {
        return new self(
            $retentionDays ?? $this->retentionDays,
            $supportCloseAfterDays ?? $this->supportCloseAfterDays,
            $supportResumeAfterDays ?? $this->supportResumeAfterDays,
            $autoReplyIntervalHours ?? $this->autoReplyIntervalHours,
            $digestDelayMinutes ?? $this->digestDelayMinutes,
            $digestIntervalMinutes ?? $this->digestIntervalMinutes,
            $attachmentsPendingTtlHours ?? $this->attachmentsPendingTtlHours,
            $pushUrl ?? $this->pushUrl,
            $pushIcon ?? $this->pushIcon,
            $channelsUrl ?? $this->channelsUrl,
            $this->retentionUnavailable,
        );
    }

    /**
     * A copy with these links (null clears an optional link); every other value is kept.
     */
    public function withLinks(string $pushUrl, ?string $pushIcon, ?string $channelsUrl): self
    {
        return new self($this->retentionDays, $this->supportCloseAfterDays, $this->supportResumeAfterDays, $this->autoReplyIntervalHours, $this->digestDelayMinutes, $this->digestIntervalMinutes, $this->attachmentsPendingTtlHours, $pushUrl, $pushIcon, $channelsUrl, $this->retentionUnavailable);
    }

    /**
     * These settings with their links checked against the configured ones (REQ-RUNTIME-004 rule 8): a link equal to
     * the configured one is trusted, any other must pass the policy, else the configured link replaces it and
     * `$refused` gets the setting name (never the value). Returns this object when nothing changes.
     *
     * @param (Closure(string): void)|null $refused Called with the name of each refused setting
     */
    public function withGuardedLinks(self $configured, LinkUrlPolicy $policy, ?Closure $refused = null): self
    {
        if ($this === $configured) {
            return $this;
        }
        $pushUrl     = $this->guarded(ChatKitSettings::PUSH_URL, $this->pushUrl, $configured->pushUrl, $policy, $refused) ?? $configured->pushUrl;
        $pushIcon    = $this->guarded(ChatKitSettings::PUSH_ICON, $this->pushIcon, $configured->pushIcon, $policy, $refused);
        $channelsUrl = $this->guarded(ChatKitSettings::CHANNELS_URL, $this->channelsUrl, $configured->channelsUrl, $policy, $refused);

        return $pushUrl === $this->pushUrl && $pushIcon === $this->pushIcon && $channelsUrl === $this->channelsUrl
            ? $this
            : $this->withLinks($pushUrl, $pushIcon, $channelsUrl);
    }

    /**
     * The click URL template and the icon of a Web Push payload.
     *
     * @return array{0: string, 1: string|null}
     */
    public function notificationLinks(): array
    {
        return [$this->pushUrl, $this->pushIcon];
    }

    /**
     * A copy whose retention is unusable (its source failed): the purge and the search fail closed.
     */
    public function withRetentionUnavailable(): self
    {
        return new self($this->retentionDays, $this->supportCloseAfterDays, $this->supportResumeAfterDays, $this->autoReplyIntervalHours, $this->digestDelayMinutes, $this->digestIntervalMinutes, $this->attachmentsPendingTtlHours, $this->pushUrl, $this->pushIcon, $this->channelsUrl, true);
    }

    /**
     * Retention override in days; null: the configured `retention_days` applies. Check {@see self::retentionInvalid()}
     * first: an invalid value must never be used.
     */
    public function retentionDays(): ?int
    {
        return $this->retentionDays;
    }

    /**
     * Whether the retention override is outside 30..36500 days or its source failed (the purge and the search then
     * fail closed).
     */
    public function retentionInvalid(): bool
    {
        return $this->retentionInvalid;
    }

    /**
     * `support.close_after_days` (0: resolved tickets never turn read-only).
     */
    public function supportCloseAfterDays(): int
    {
        return $this->supportCloseAfterDays;
    }

    /**
     * `support.resume_after_days`.
     */
    public function supportResumeAfterDays(): int
    {
        return $this->supportResumeAfterDays;
    }

    /**
     * `auto_reply_interval_hours`.
     */
    public function autoReplyIntervalHours(): int
    {
        return $this->autoReplyIntervalHours;
    }

    /**
     * `digest.delay_minutes`.
     */
    public function digestDelayMinutes(): int
    {
        return $this->digestDelayMinutes;
    }

    /**
     * `digest.interval_minutes`.
     */
    public function digestIntervalMinutes(): int
    {
        return $this->digestIntervalMinutes;
    }

    /**
     * `attachments.pending_ttl_hours`.
     */
    public function attachmentsPendingTtlHours(): int
    {
        return $this->attachmentsPendingTtlHours;
    }

    /**
     * `push_url` (Web Push click URL and digest item link; `{uuid}` is the conversation id).
     */
    public function pushUrl(): string
    {
        return $this->pushUrl;
    }

    /**
     * `push_icon`; null: the payload has no icon.
     */
    public function pushIcon(): ?string
    {
        return $this->pushIcon;
    }

    /**
     * `web_ui.channels_url`; null: no link.
     */
    public function channelsUrl(): ?string
    {
        return $this->channelsUrl;
    }

    /**
     * The link when it is safe to hand to a browser, else null. {@see LinkUrlPolicy::accepts()} requires it unchanged
     * for every link that is not the configured one; the configured links are not passed through it.
     */
    public static function safeLink(?string $url): ?string
    {
        if ($url === null || trim($url) === '' || strlen($url) > self::URL_MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }
        if (preg_match('/^\s*([A-Za-z][A-Za-z0-9+.\-]*):/', $url, $m) === 1 && in_array(strtolower($m[1]), self::FORBIDDEN_SCHEMES, true)) {
            return null;
        }

        return $url;
    }

    /**
     * @param (Closure(string): void)|null $refused
     */
    private function guarded(string $setting, ?string $value, ?string $configured, LinkUrlPolicy $policy, ?Closure $refused): ?string
    {
        if ($value === null || $value === $configured || $policy->accepts($value)) {
            return $value;
        }
        if ($refused instanceof Closure) {
            $refused($setting);
        }

        return $configured;
    }

    private function clamp(?int $value, int $default, int $min, int $max): int
    {
        return $value === null ? $default : min($max, max($min, $value));
    }
}
