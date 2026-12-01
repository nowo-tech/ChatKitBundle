<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use Closure;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentOptions;
use Nowo\ChatKitBundle\DependencyInjection\Configuration;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Support\ChatRetention;

use function array_key_exists;
use function filter_var;
use function in_array;
use function is_int;
use function is_string;
use function max;
use function min;
use function preg_match;
use function strlen;
use function strtolower;
use function trim;

use const FILTER_VALIDATE_INT;
use const PHP_INT_MAX;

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
 * 2.15 (the rest of wave 1): the limits, sizes and TTLs of {@see self::LIMITS} ({@see self::limit()}) and the push
 * options ({@see self::pushPreview()}, {@see self::pushPayload()}). Each number is clamped to the bounds of the bundle
 * configuration (an option without a configured maximum has none here either, so every value the configuration
 * accepts is used byte for byte); a value that is not an integer gives the default. Two pairs are checked together:
 * `attachments.scan.lease_seconds` must exceed `attachments.scan.timeout_seconds` and `search.min_query_length` may not
 * exceed `search.max_query_length`; a broken pair keeps the previous pair in {@see self::with()} (fail closed: the
 * configured values) and gives the defaults in the constructor.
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

    /**
     * 2.15: the numeric runtime settings: setting => [minimum, maximum, default], the bounds and defaults of the bundle
     * configuration (PHP_INT_MAX where the configuration has no maximum).
     *
     * @var array<string, array{0: int, 1: int, 2: int}>
     */
    public const array LIMITS = [
        ChatKitSettings::PRESENCE_TTL                             => [30, PHP_INT_MAX, 90],
        ChatKitSettings::MAX_PINS                                 => [1, PHP_INT_MAX, 20],
        ChatKitSettings::AUTO_AWAY_MINUTES                        => [0, PHP_INT_MAX, 10],
        ChatKitSettings::ATTACHMENTS_PREVIEWS_URL_TTL_SECONDS     => [30, 600, 120],
        ChatKitSettings::ATTACHMENTS_MAX_BYTES                    => [1, ChatAttachmentOptions::CEILING, ChatAttachmentOptions::DEFAULT_MAX_BYTES],
        ChatKitSettings::ATTACHMENTS_MAX_PER_MESSAGE              => [1, 20, 10],
        ChatKitSettings::ATTACHMENTS_MAX_PENDING_PER_USER         => [1, 200, 20],
        ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS         => [1, 600, 60],
        ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS           => [30, 3600, 300],
        ChatKitSettings::ATTACHMENTS_SCAN_MAX_ATTEMPTS            => [1, 20, 5],
        ChatKitSettings::ATTACHMENTS_SCAN_ALERT_AFTER_SECONDS     => [60, PHP_INT_MAX, 300],
        ChatKitSettings::ATTACHMENTS_DOWNLOAD_URL_TTL_SECONDS     => [30, 3600, 300],
        ChatKitSettings::ATTACHMENTS_DOWNLOAD_STORAGE_TTL_SECONDS => [10, 300, 60],
        ChatKitSettings::LINKS_MAX_PINNED                         => [1, 200, 20],
        ChatKitSettings::UNFURLS_MAX_PER_MESSAGE                  => [1, 5, 3],
        ChatKitSettings::SEARCH_MIN_QUERY_LENGTH                  => [1, 50, 2],
        ChatKitSettings::SEARCH_MAX_QUERY_LENGTH                  => [10, 500, 200],
        ChatKitSettings::SEARCH_PAGE_SIZE                         => [1, ChatMessageSearch::MAX_PAGE_SIZE, 20],
        ChatKitSettings::QUOTE_MAX_LENGTH                         => [20, 4000, 1000],
        ChatKitSettings::SAVE_MAX_PER_USER                        => [0, PHP_INT_MAX, 500],
        ChatKitSettings::MESSAGE_INFO_PER_PERSON_MAX_MEMBERS      => [2, 500, 20],
        ChatKitSettings::FORWARD_MAX_TARGETS                      => [1, 20, 5],
        ChatKitSettings::EDIT_HISTORY_MAX_REVISIONS               => [1, 200, 20],
    ];

    /**
     * 2.15: the largest value the `chat_kit` Instance Settings section accepts for a setting the configuration leaves
     * open-ended (a stored value above it is ignored; the configured value still applies, whatever it is).
     *
     * @var array<string, int>
     */
    public const array STORED_CAPS = [
        ChatKitSettings::PRESENCE_TTL                         => 86_400,
        ChatKitSettings::MAX_PINS                             => 1000,
        ChatKitSettings::AUTO_AWAY_MINUTES                    => 1440,
        ChatKitSettings::ATTACHMENTS_SCAN_ALERT_AFTER_SECONDS => 86_400,
        ChatKitSettings::SAVE_MAX_PER_USER                    => 100_000,
    ];

    /** 2.15: default of `push_payload`. */
    public const string DEFAULT_PUSH_PAYLOAD = 'full';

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

    /** @var array<string, int> */
    private array $limits;

    private bool $pushPreview;

    private string $pushPayload;

    /**
     * Null means "not set": the documented default applies (for the retention: the configured `retention_days`).
     * `$retentionUnavailable` marks the retention unusable whatever its value (its source could not be read).
     *
     * @param array<string, mixed> $limits 2.15: values of {@see self::LIMITS} by setting (a missing one: the default)
     * @param bool|null $pushPreview 2.15: `push_preview`; null: false
     * @param string|null $pushPayload 2.15: `push_payload` (`full` or `ids`); null or another value: `full`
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
        array $limits = [],
        ?bool $pushPreview = null,
        ?string $pushPayload = null,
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
        $this->limits      = self::pairsChecked(self::clampedLimits($limits), null);
        $this->pushPreview = $pushPreview ?? false;
        $this->pushPayload = $pushPayload !== null && in_array($pushPayload, Configuration::PUSH_PAYLOADS, true) ? $pushPayload : self::DEFAULT_PUSH_PAYLOAD;
    }

    /**
     * A copy with the given values over these ones; null keeps the current value. 2.15: `$limits` overlays
     * {@see self::LIMITS} values (a null entry keeps the current one; a pair broken by the overlay keeps the current
     * pair) and a `$pushPayload` that is not `full` or `ids` keeps the current one.
     *
     * @param array<string, mixed> $limits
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
        array $limits = [],
        ?bool $pushPreview = null,
        ?string $pushPayload = null,
    ): self {
        $merged = $this->limits;
        foreach (self::clampedLimits($limits, false) as $setting => $value) {
            $merged[$setting] = $value;
        }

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
            self::pairsChecked($merged, $this->limits),
            $pushPreview ?? $this->pushPreview,
            $pushPayload !== null && in_array($pushPayload, Configuration::PUSH_PAYLOADS, true) ? $pushPayload : $this->pushPayload,
        );
    }

    /**
     * A copy with these links (null clears an optional link); every other value is kept.
     */
    public function withLinks(string $pushUrl, ?string $pushIcon, ?string $channelsUrl): self
    {
        return new self($this->retentionDays, $this->supportCloseAfterDays, $this->supportResumeAfterDays, $this->autoReplyIntervalHours, $this->digestDelayMinutes, $this->digestIntervalMinutes, $this->attachmentsPendingTtlHours, $pushUrl, $pushIcon, $channelsUrl, $this->retentionUnavailable, $this->limits, $this->pushPreview, $this->pushPayload);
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
     * 2.15: the click URL template, the icon, `push_preview` and `push_payload` of a Web Push delivery.
     *
     * @return array{0: string, 1: string|null, 2: bool, 3: string}
     */
    public function notificationOptions(): array
    {
        return [$this->pushUrl, $this->pushIcon, $this->pushPreview, $this->pushPayload];
    }

    /**
     * A copy whose retention is unusable (its source failed): the purge and the search fail closed.
     */
    public function withRetentionUnavailable(): self
    {
        return new self($this->retentionDays, $this->supportCloseAfterDays, $this->supportResumeAfterDays, $this->autoReplyIntervalHours, $this->digestDelayMinutes, $this->digestIntervalMinutes, $this->attachmentsPendingTtlHours, $this->pushUrl, $this->pushIcon, $this->channelsUrl, true, $this->limits, $this->pushPreview, $this->pushPayload);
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
     * 2.15: a numeric runtime setting of {@see self::LIMITS} (for example `limit(ChatKitSettings::MAX_PINS)`).
     *
     * @throws InvalidArgumentException For a setting that is not in {@see self::LIMITS}
     */
    public function limit(string $setting): int
    {
        if (!array_key_exists($setting, $this->limits)) {
            throw new InvalidArgumentException('Unknown Chat Kit limit "' . $setting . '".');
        }

        return $this->limits[$setting];
    }

    /**
     * 2.15: every numeric runtime setting, by setting.
     *
     * @return array<string, int>
     */
    public function limits(): array
    {
        return $this->limits;
    }

    /**
     * 2.15: `push_preview` (the first 140 characters of the message in the Web Push body).
     */
    public function pushPreview(): bool
    {
        return $this->pushPreview;
    }

    /**
     * 2.15: `push_payload` (`full` or `ids`).
     */
    public function pushPayload(): string
    {
        return $this->pushPayload;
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

    /**
     * The values given, clamped to their bounds; with `$fill`, every setting of {@see self::LIMITS} (a missing or
     * non-integer value: its default), else only the integers given (unknown settings are dropped).
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, int>
     */
    private static function clampedLimits(array $values, bool $fill = true): array
    {
        $limits = [];
        foreach (self::LIMITS as $setting => [$min, $max, $default]) {
            $value = self::integer($values[$setting] ?? null);
            if ($value === null && !$fill) {
                continue;
            }
            $limits[$setting] = $value === null ? $default : min($max, max($min, $value));
        }

        return $limits;
    }

    /**
     * The limits with both checked pairs valid: a broken pair takes the pair of `$previous` (or the defaults).
     *
     * @param array<string, int> $limits
     * @param array<string, int>|null $previous
     *
     * @return array<string, int>
     */
    private static function pairsChecked(array $limits, ?array $previous): array
    {
        foreach ([[ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS, ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS, true], [ChatKitSettings::SEARCH_MIN_QUERY_LENGTH, ChatKitSettings::SEARCH_MAX_QUERY_LENGTH, false]] as [$low, $high, $strict]) {
            if ($strict ? $limits[$high] > $limits[$low] : $limits[$high] >= $limits[$low]) {
                continue;
            }
            $limits[$low]  = $previous[$low] ?? self::LIMITS[$low][2];
            $limits[$high] = $previous[$high] ?? self::LIMITS[$high][2];
        }

        return $limits;
    }

    /**
     * An integer, or a string holding one (an env value the host did not cast); null for anything else.
     */
    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $parsed = filter_var(trim($value), FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }
}
