<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use Closure;
use InvalidArgumentException;
use Nowo\ChatKitBundle\Attachment\ChatAttachmentOptions;
use Nowo\ChatKitBundle\DependencyInjection\Configuration;
use Nowo\ChatKitBundle\Search\ChatMessageSearch;
use Nowo\ChatKitBundle\Support\ChatRetention;

use function array_diff;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function in_array;
use function is_int;
use function is_string;
use function max;
use function min;
use function preg_match;
use function strlen;
use function strtolower;
use function trim;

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

    /**
     * 2.15 (audit ZFV-L1): the smallest value the `chat_kit` Instance Settings section accepts where the configuration's
     * own minimum means "no limit": a stored `message_menu_save_max_per_user` of 0 would lift the cap, so it is
     * configuration-only. (`auto_away_minutes` 0 = never away and `support_close_after_days` 0 = never read-only stay
     * storable: they switch a convenience off, they lift no cap.).
     *
     * @var array<string, int>
     */
    public const array STORED_MINIMUMS = [
        ChatKitSettings::SAVE_MAX_PER_USER => 1,
    ];

    /** 2.15: the 2.14 numbers whose absence the guard fills with the configured value (audit ZFV-M1). */
    private const array TRACKED_INTS = [
        ChatKitSettings::SUPPORT_CLOSE_AFTER_DAYS      => true,
        ChatKitSettings::SUPPORT_RESUME_AFTER_DAYS     => true,
        ChatKitSettings::AUTO_REPLY_INTERVAL_HOURS     => true,
        ChatKitSettings::DIGEST_DELAY_MINUTES          => true,
        ChatKitSettings::DIGEST_INTERVAL_MINUTES       => true,
        ChatKitSettings::ATTACHMENTS_PENDING_TTL_HOURS => true,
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
     * 2.15 (audit ZFV-M1): the settings this object was given explicitly (the others hold the bundle default). The
     * guard of the port fills every other one with the configured value ({@see self::withConfiguredDefaults()}).
     *
     * @var list<string>
     */
    private array $explicit;

    /**
     * Null means "not set". Read through the port, a value left out is the **configured** one (2.15, audit ZFV-M1: the
     * guard of the port fills it in); a bare object holds the bundle default. For the retention: the configured
     * `retention_days`. `$retentionUnavailable` marks the retention unusable whatever its value (its source could not
     * be read).
     *
     * @param array<string, mixed> $limits 2.15: values of {@see self::LIMITS} by setting (a missing one: the default)
     * @param bool|null $pushPreview 2.15: `push_preview`; null: false
     * @param string|null $pushPayload 2.15: `push_payload` (`full` or `ids`); null or another value: `full`
     * @param list<string>|null $explicit Internal (copies): the settings given explicitly; null: the arguments given above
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
        ?array $explicit = null,
    ) {
        $given = $explicit ?? $this->given([
            ChatKitSettings::SUPPORT_CLOSE_AFTER_DAYS      => $supportCloseAfterDays,
            ChatKitSettings::SUPPORT_RESUME_AFTER_DAYS     => $supportResumeAfterDays,
            ChatKitSettings::AUTO_REPLY_INTERVAL_HOURS     => $autoReplyIntervalHours,
            ChatKitSettings::DIGEST_DELAY_MINUTES          => $digestDelayMinutes,
            ChatKitSettings::DIGEST_INTERVAL_MINUTES       => $digestIntervalMinutes,
            ChatKitSettings::ATTACHMENTS_PENDING_TTL_HOURS => $attachmentsPendingTtlHours,
        ], $limits, $pushPreview, $pushPayload);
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
        $clamped           = $this->clampedLimits($limits);
        $this->limits      = $this->pairsChecked($clamped, null);
        if ($explicit === null && $this->limits !== $clamped) {
            // A pair reset to the defaults was not given (audit ZFV-M1: the guard then fills it with the configured pair).
            // Decided by key (audit ZFV-v-I1), not by value: both keys of a reset pair leave the list, even one equal to its default.
            $reset = [];
            foreach ($this->pairs() as [$low, $high]) {
                if ($this->limits[$low] !== $clamped[$low] || $this->limits[$high] !== $clamped[$high]) {
                    $reset[] = $low;
                    $reset[] = $high;
                }
            }
            $given = array_values(array_diff($given, $reset));
        }
        $this->explicit    = $given;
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
        foreach ($this->clampedLimits($limits, false) as $setting => $value) {
            $merged[$setting] = $value;
        }

        $checked  = $this->pairsChecked($merged, $this->limits);
        $rejected = [];
        foreach ($this->pairs() as [$low, $high]) {
            if ($checked[$low] !== $merged[$low] || $checked[$high] !== $merged[$high]) {
                // Audit ZFV-v2-L1: an overlay the pair check rejected is not given (by key, as in the constructor).
                $rejected[] = $low;
                $rejected[] = $high;
            }
        }
        $given = array_diff($this->given([
            ChatKitSettings::SUPPORT_CLOSE_AFTER_DAYS      => $supportCloseAfterDays,
            ChatKitSettings::SUPPORT_RESUME_AFTER_DAYS     => $supportResumeAfterDays,
            ChatKitSettings::AUTO_REPLY_INTERVAL_HOURS     => $autoReplyIntervalHours,
            ChatKitSettings::DIGEST_DELAY_MINUTES          => $digestDelayMinutes,
            ChatKitSettings::DIGEST_INTERVAL_MINUTES       => $digestIntervalMinutes,
            ChatKitSettings::ATTACHMENTS_PENDING_TTL_HOURS => $attachmentsPendingTtlHours,
        ], $limits, $pushPreview, $pushPayload), $rejected);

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
            $checked,
            $pushPreview ?? $this->pushPreview,
            $pushPayload !== null && in_array($pushPayload, Configuration::PUSH_PAYLOADS, true) ? $pushPayload : $this->pushPayload,
            array_values(array_unique([...$this->explicit, ...$given])),
        );
    }

    /**
     * 2.15 (audit ZFV-M1): these settings with every value that was not given explicitly taken from `$configured`
     * (the numbers of 2.14, the limits of {@see self::LIMITS}, `push_preview`, `push_payload`), so a provider that
     * leaves a setting out never loosens the configured one to the bundle default. The links, the retention and the
     * explicit values are kept (the link guard decides on the links). Returns this object when nothing is missing.
     */
    public function withConfiguredDefaults(self $configured): self
    {
        if ($this === $configured) {
            return $this;
        }
        $missing = array_flip(array_diff([...array_keys(self::TRACKED_INTS), ...array_keys(self::LIMITS), ChatKitSettings::PUSH_PREVIEW, ChatKitSettings::PUSH_PAYLOAD], $this->explicit));
        if ($missing === []) {
            return $this;
        }
        $limits = $this->limits;
        foreach (array_keys(self::LIMITS) as $setting) {
            if (isset($missing[$setting])) {
                $limits[$setting] = $configured->limits[$setting];
            }
        }
        $pick = static fn (string $setting, int $own, int $other): int => isset($missing[$setting]) ? $other : $own;
        $ints = [
            $pick(ChatKitSettings::SUPPORT_CLOSE_AFTER_DAYS, $this->supportCloseAfterDays, $configured->supportCloseAfterDays),
            $pick(ChatKitSettings::SUPPORT_RESUME_AFTER_DAYS, $this->supportResumeAfterDays, $configured->supportResumeAfterDays),
            $pick(ChatKitSettings::AUTO_REPLY_INTERVAL_HOURS, $this->autoReplyIntervalHours, $configured->autoReplyIntervalHours),
            $pick(ChatKitSettings::DIGEST_DELAY_MINUTES, $this->digestDelayMinutes, $configured->digestDelayMinutes),
            $pick(ChatKitSettings::DIGEST_INTERVAL_MINUTES, $this->digestIntervalMinutes, $configured->digestIntervalMinutes),
            $pick(ChatKitSettings::ATTACHMENTS_PENDING_TTL_HOURS, $this->attachmentsPendingTtlHours, $configured->attachmentsPendingTtlHours),
        ];
        $limits  = $this->pairsChecked($limits, $configured->limits);
        $preview = isset($missing[ChatKitSettings::PUSH_PREVIEW]) ? $configured->pushPreview : $this->pushPreview;
        $payload = isset($missing[ChatKitSettings::PUSH_PAYLOAD]) ? $configured->pushPayload : $this->pushPayload;
        if ($ints === [$this->supportCloseAfterDays, $this->supportResumeAfterDays, $this->autoReplyIntervalHours, $this->digestDelayMinutes, $this->digestIntervalMinutes, $this->attachmentsPendingTtlHours] && $limits === $this->limits && $preview === $this->pushPreview && $payload === $this->pushPayload) {
            return $this;
        }

        return new self($this->retentionDays, ...$ints, pushUrl: $this->pushUrl, pushIcon: $this->pushIcon, channelsUrl: $this->channelsUrl, retentionUnavailable: $this->retentionUnavailable, limits: $limits, pushPreview: $preview, pushPayload: $payload, explicit: $this->explicit);
    }

    /**
     * A copy with these links (null clears an optional link); every other value is kept.
     */
    public function withLinks(string $pushUrl, ?string $pushIcon, ?string $channelsUrl): self
    {
        return new self($this->retentionDays, $this->supportCloseAfterDays, $this->supportResumeAfterDays, $this->autoReplyIntervalHours, $this->digestDelayMinutes, $this->digestIntervalMinutes, $this->attachmentsPendingTtlHours, $pushUrl, $pushIcon, $channelsUrl, $this->retentionUnavailable, $this->limits, $this->pushPreview, $this->pushPayload, $this->explicit);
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
        return new self($this->retentionDays, $this->supportCloseAfterDays, $this->supportResumeAfterDays, $this->autoReplyIntervalHours, $this->digestDelayMinutes, $this->digestIntervalMinutes, $this->attachmentsPendingTtlHours, $this->pushUrl, $this->pushIcon, $this->channelsUrl, true, $this->limits, $this->pushPreview, $this->pushPayload, $this->explicit);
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
    private function clampedLimits(array $values, bool $fill = true): array
    {
        $limits = [];
        foreach (self::LIMITS as $setting => [$min, $max, $default]) {
            $value = $this->integer($values[$setting] ?? null);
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
    private function pairsChecked(array $limits, ?array $previous): array
    {
        foreach ($this->pairs() as [$low, $high, $strict]) {
            if ($strict ? $limits[$high] > $limits[$low] : $limits[$high] >= $limits[$low]) {
                continue;
            }
            $limits[$low]  = $previous[$low] ?? self::LIMITS[$low][2];
            $limits[$high] = $previous[$high] ?? self::LIMITS[$high][2];
        }

        return $limits;
    }

    /**
     * The linked limit pairs: low, high, and whether high must be strictly above low.
     *
     * @return list<array{string, string, bool}>
     */
    private function pairs(): array
    {
        return [
            [ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS, ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS, true],
            [ChatKitSettings::SEARCH_MIN_QUERY_LENGTH, ChatKitSettings::SEARCH_MAX_QUERY_LENGTH, false],
        ];
    }

    /**
     * The settings given (not null) among these arguments.
     *
     * @param array<string, int|null> $ints The 2.14 numbers by setting
     * @param array<string, mixed> $limits
     *
     * @return list<string>
     */
    private function given(array $ints, array $limits, ?bool $pushPreview, ?string $pushPayload): array
    {
        $given = array_keys(array_filter($ints, static fn (?int $value): bool => $value !== null));
        foreach (array_keys(self::LIMITS) as $setting) {
            if ($this->integer($limits[$setting] ?? null) !== null) {
                $given[] = $setting;
            }
        }
        if ($pushPreview !== null) {
            $given[] = ChatKitSettings::PUSH_PREVIEW;
        }
        if ($pushPayload !== null && in_array($pushPayload, Configuration::PUSH_PAYLOADS, true)) {
            $given[] = ChatKitSettings::PUSH_PAYLOAD;
        }

        return $given;
    }

    /**
     * An integer, or a string holding one (an env value the host did not cast); null for anything else.
     */
    private function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }

        // Leading zeros and a sign are accepted (`'07'` is 7, audit ZFV-I1); anything else is not an integer.
        return preg_match('/^\s*[+-]?\d+\s*$/', $value) === 1 ? (int) trim($value) : null;
    }
}
