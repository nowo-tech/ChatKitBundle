<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use Nowo\ChatKitBundle\Attachment\ChatAttachmentTypes;
use Nowo\ChatKitBundle\DependencyInjection\Configuration;

use function array_filter;
use function array_keys;

/**
 * Declared settings of the bundle (2.14, REQ-RUNTIME-004 rule 5), the same list as the table in
 * docs/CONFIGURATION.md: every scalar leaf of the `nowo_chat_kit` configuration, plus `runtime_settings.*`.
 *
 * Runtime settings (`env_only` false) are served by {@see ChatKitConfigProviderInterface} and can come from the
 * database. Env-only settings (`env_only` true) are compile-time wiring, rate limiters built with the container,
 * security controls, or values not moved behind the port yet: they are read from the bundle configuration when the
 * container is built and never from the database. ChatKit owns no secret (`secret` is false everywhere).
 *
 * `key` is the Instance Settings field name (section {@see self::SECTION}) for runtime settings and the configuration
 * path without `profiles.<name>.` for env-only ones; `config` is the configuration path (`*` = the profile, the bundle
 * reads the default profile); `env` is null everywhere: the host picks its own variables (for example
 * `retention_days: '%env(int:CHAT_RETENTION_DAYS)%'`).
 */
final class ChatKitSettings
{
    /** Instance Settings section name (key prefix `chat_kit.`). */
    public const string SECTION = 'chat_kit';

    public const string RETENTION_DAYS                = 'retention_days';
    public const string SUPPORT_CLOSE_AFTER_DAYS      = 'support_close_after_days';
    public const string SUPPORT_RESUME_AFTER_DAYS     = 'support_resume_after_days';
    public const string AUTO_REPLY_INTERVAL_HOURS     = 'auto_reply_interval_hours';
    public const string DIGEST_DELAY_MINUTES          = 'digest_delay_minutes';
    public const string DIGEST_INTERVAL_MINUTES       = 'digest_interval_minutes';
    public const string ATTACHMENTS_PENDING_TTL_HOURS = 'attachments_pending_ttl_hours';
    public const string PUSH_URL                      = 'push_url';
    public const string PUSH_ICON                     = 'push_icon';
    public const string CHANNELS_URL                  = 'channels_url';

    // 2.15 (REQ-RUNTIME-004 wave 1, the rest): limits, sizes, TTLs and the push options.
    public const string PUSH_PREVIEW                             = 'push_preview';
    public const string PUSH_PAYLOAD                             = 'push_payload';
    public const string PRESENCE_TTL                             = 'presence_ttl';
    public const string MAX_PINS                                 = 'max_pins';
    public const string AUTO_AWAY_MINUTES                        = 'auto_away_minutes';
    public const string ATTACHMENTS_PREVIEWS_URL_TTL_SECONDS     = 'attachments_previews_url_ttl_seconds';
    public const string ATTACHMENTS_MAX_BYTES                    = 'attachments_max_bytes';
    public const string ATTACHMENTS_MAX_PER_MESSAGE              = 'attachments_max_per_message';
    public const string ATTACHMENTS_MAX_PENDING_PER_USER         = 'attachments_max_pending_per_user';
    public const string ATTACHMENTS_SCAN_TIMEOUT_SECONDS         = 'attachments_scan_timeout_seconds';
    public const string ATTACHMENTS_SCAN_LEASE_SECONDS           = 'attachments_scan_lease_seconds';
    public const string ATTACHMENTS_SCAN_MAX_ATTEMPTS            = 'attachments_scan_max_attempts';
    public const string ATTACHMENTS_SCAN_ALERT_AFTER_SECONDS     = 'attachments_scan_alert_after_seconds';
    public const string ATTACHMENTS_DOWNLOAD_URL_TTL_SECONDS     = 'attachments_download_url_ttl_seconds';
    public const string ATTACHMENTS_DOWNLOAD_STORAGE_TTL_SECONDS = 'attachments_download_storage_ttl_seconds';
    public const string LINKS_MAX_PINNED                         = 'links_max_pinned';
    public const string UNFURLS_MAX_PER_MESSAGE                  = 'unfurls_max_per_message';
    public const string SEARCH_MIN_QUERY_LENGTH                  = 'search_min_query_length';
    public const string SEARCH_MAX_QUERY_LENGTH                  = 'search_max_query_length';
    public const string SEARCH_PAGE_SIZE                         = 'search_page_size';
    public const string QUOTE_MAX_LENGTH                         = 'message_menu_quote_max_length';
    public const string SAVE_MAX_PER_USER                        = 'message_menu_save_max_per_user';
    public const string MESSAGE_INFO_PER_PERSON_MAX_MEMBERS      = 'message_menu_message_info_per_person_max_members';
    public const string FORWARD_MAX_TARGETS                      = 'message_menu_forward_max_targets';
    public const string EDIT_HISTORY_MAX_REVISIONS               = 'message_menu_edit_history_max_revisions';

    /**
     * Every env-style setting: type, default, secret, env_only, configuration path and environment variable.
     *
     * 2.15: the limits, sizes, TTLs and push options marked "runtime planned" in 2.14 are runtime settings now (the
     * `runtime_planned` marker is gone); the rate limiters stay env-only (built with the container).
     *
     * @var array<string, array{type: string, default: mixed, secret: bool, env_only: bool, config: string, env: string|null}>
     */
    public const array SETTINGS = [
        self::RETENTION_DAYS                           => ['type' => 'int', 'default' => 365, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.retention_days', 'env' => null],
        self::SUPPORT_CLOSE_AFTER_DAYS                 => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.support.close_after_days', 'env' => null],
        self::SUPPORT_RESUME_AFTER_DAYS                => ['type' => 'int', 'default' => 7, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.support.resume_after_days', 'env' => null],
        self::AUTO_REPLY_INTERVAL_HOURS                => ['type' => 'int', 'default' => 4, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.auto_reply_interval_hours', 'env' => null],
        self::DIGEST_DELAY_MINUTES                     => ['type' => 'int', 'default' => 15, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.digest.delay_minutes', 'env' => null],
        self::DIGEST_INTERVAL_MINUTES                  => ['type' => 'int', 'default' => 60, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.digest.interval_minutes', 'env' => null],
        self::ATTACHMENTS_PENDING_TTL_HOURS            => ['type' => 'int', 'default' => 24, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.pending_ttl_hours', 'env' => null],
        self::PUSH_URL                                 => ['type' => 'url', 'default' => '/?chat={uuid}', 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.push_url', 'env' => null],
        self::PUSH_ICON                                => ['type' => 'url', 'default' => null, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.push_icon', 'env' => null],
        self::CHANNELS_URL                             => ['type' => 'url', 'default' => null, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.web_ui.channels_url', 'env' => null],
        self::PUSH_PREVIEW                             => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.push_preview', 'env' => null],
        self::PUSH_PAYLOAD                             => ['type' => 'enum', 'default' => 'full', 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.push_payload', 'env' => null],
        self::PRESENCE_TTL                             => ['type' => 'int', 'default' => 90, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.presence_ttl', 'env' => null],
        self::MAX_PINS                                 => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.max_pins', 'env' => null],
        self::AUTO_AWAY_MINUTES                        => ['type' => 'int', 'default' => 10, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.auto_away_minutes', 'env' => null],
        self::ATTACHMENTS_PREVIEWS_URL_TTL_SECONDS     => ['type' => 'int', 'default' => 120, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.previews.url_ttl_seconds', 'env' => null],
        self::ATTACHMENTS_MAX_BYTES                    => ['type' => 'int', 'default' => 26214400, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.max_bytes', 'env' => null],
        self::ATTACHMENTS_MAX_PER_MESSAGE              => ['type' => 'int', 'default' => 10, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.max_per_message', 'env' => null],
        self::ATTACHMENTS_MAX_PENDING_PER_USER         => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.max_pending_per_user', 'env' => null],
        self::ATTACHMENTS_SCAN_TIMEOUT_SECONDS         => ['type' => 'int', 'default' => 60, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.scan.timeout_seconds', 'env' => null],
        self::ATTACHMENTS_SCAN_LEASE_SECONDS           => ['type' => 'int', 'default' => 300, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.scan.lease_seconds', 'env' => null],
        self::ATTACHMENTS_SCAN_MAX_ATTEMPTS            => ['type' => 'int', 'default' => 5, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.scan.max_attempts', 'env' => null],
        self::ATTACHMENTS_SCAN_ALERT_AFTER_SECONDS     => ['type' => 'int', 'default' => 300, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.scan.alert_after_seconds', 'env' => null],
        self::ATTACHMENTS_DOWNLOAD_URL_TTL_SECONDS     => ['type' => 'int', 'default' => 300, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.download.url_ttl_seconds', 'env' => null],
        self::ATTACHMENTS_DOWNLOAD_STORAGE_TTL_SECONDS => ['type' => 'int', 'default' => 60, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.attachments.download.storage_ttl_seconds', 'env' => null],
        self::LINKS_MAX_PINNED                         => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.links.max_pinned', 'env' => null],
        self::UNFURLS_MAX_PER_MESSAGE                  => ['type' => 'int', 'default' => 3, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.unfurls.max_per_message', 'env' => null],
        self::SEARCH_MIN_QUERY_LENGTH                  => ['type' => 'int', 'default' => 2, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.search.min_query_length', 'env' => null],
        self::SEARCH_MAX_QUERY_LENGTH                  => ['type' => 'int', 'default' => 200, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.search.max_query_length', 'env' => null],
        self::SEARCH_PAGE_SIZE                         => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.search.page_size', 'env' => null],
        self::QUOTE_MAX_LENGTH                         => ['type' => 'int', 'default' => 1000, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.message_menu.quote.max_length', 'env' => null],
        self::SAVE_MAX_PER_USER                        => ['type' => 'int', 'default' => 500, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.message_menu.save.max_per_user', 'env' => null],
        self::MESSAGE_INFO_PER_PERSON_MAX_MEMBERS      => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.message_menu.message_info.per_person_max_members', 'env' => null],
        self::FORWARD_MAX_TARGETS                      => ['type' => 'int', 'default' => 5, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.message_menu.forward.max_targets', 'env' => null],
        self::EDIT_HISTORY_MAX_REVISIONS               => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => false, 'config' => 'profiles.*.message_menu.edit_history.max_revisions', 'env' => null],
        'default_profile'                              => ['type' => 'string', 'default' => 'default', 'secret' => false, 'env_only' => true, 'config' => 'default_profile', 'env' => null],
        'enabled'                                      => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.enabled', 'env' => null],
        'user_class'                                   => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.user_class', 'env' => null],
        'runtime.retention_days.source'                => ['type' => 'enum', 'default' => 'db_then_env', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.runtime.retention_days.source', 'env' => null],
        'runtime.retention_days.key'                   => ['type' => 'string', 'default' => 'chat.retention_days', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.runtime.retention_days.key', 'env' => null],
        'runtime.retention_days.on_error'              => ['type' => 'enum', 'default' => 'fail_closed', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.runtime.retention_days.on_error', 'env' => null],
        'realtime'                                     => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.realtime', 'env' => null],
        'realtime_events'                              => ['type' => 'enum', 'default' => 'full', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.realtime_events', 'env' => null],
        'defer_side_effects_to_commit'                 => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.defer_side_effects_to_commit', 'env' => null],
        'origins.labels'                               => ['type' => 'map', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.origins.labels', 'env' => null],
        'push'                                         => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.push', 'env' => null],
        'push_desktop_dedupe'                          => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.push_desktop_dedupe', 'env' => null],
        'presence_cache_pool'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.presence_cache_pool', 'env' => null],
        'doctrine.table_name_prefix'                   => ['type' => 'string', 'default' => 'nowo_chat_', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.doctrine.table_name_prefix', 'env' => null],
        'doctrine.table_prefix'                        => ['type' => 'string', 'default' => '', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.doctrine.table_prefix', 'env' => null],
        'doctrine.user_reference'                      => ['type' => 'enum', 'default' => 'relation', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.doctrine.user_reference', 'env' => null],
        'doctrine.entity_manager'                      => ['type' => 'string', 'default' => 'default', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.doctrine.entity_manager', 'env' => null],
        'doctrine.private_entity_manager'              => ['type' => 'bool', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.doctrine.private_entity_manager', 'env' => null],
        'digest.enabled'                               => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.digest.enabled', 'env' => null],
        'web_ui.layout_template'                       => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.layout_template', 'env' => null],
        'web_ui.assets'                                => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.assets', 'env' => null],
        'web_ui.message_context_menu'                  => ['type' => 'bool', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.message_context_menu', 'env' => null],
        'web_ui.page.full_height'                      => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.page.full_height', 'env' => null],
        'web_ui.page.open_recent'                      => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.page.open_recent', 'env' => null],
        'web_ui.dock.sidebar_sections'                 => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.dock.sidebar_sections', 'env' => null],
        'web_ui.dock.dialog_runtime'                   => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.dock.dialog_runtime', 'env' => null],
        'web_ui.page.empty_state.enabled'              => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.page.empty_state.enabled', 'env' => null],
        'web_ui.page.empty_state.image'                => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.page.empty_state.image', 'env' => null],
        'web_ui.page.empty_state.title'                => ['type' => 'string', 'default' => 'chat.empty_state_title', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.page.empty_state.title', 'env' => null],
        'web_ui.page.empty_state.line'                 => ['type' => 'string', 'default' => 'chat.empty_state_line', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.page.empty_state.line', 'env' => null],
        'web_ui.page.empty_state.actions'              => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.page.empty_state.actions', 'env' => null],
        'web_ui.list.header_channel_actions'           => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.list.header_channel_actions', 'env' => null],
        'web_ui.list.filter_control'                   => ['type' => 'enum', 'default' => 'chips', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.list.filter_control', 'env' => null],
        'web_ui.list.filter_label'                     => ['type' => 'string', 'default' => 'chat.filter_show', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.list.filter_label', 'env' => null],
        'web_ui.list.filter_icon'                      => ['type' => 'string', 'default' => 'filter', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.list.filter_icon', 'env' => null],
        'web_ui.list.clear_icon'                       => ['type' => 'string', 'default' => 'close', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.list.clear_icon', 'env' => null],
        'web_ui.sidebar.state_storage'                 => ['type' => 'enum', 'default' => 'device', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.sidebar.state_storage', 'env' => null],
        'web_ui.sidebar.section_counts'                => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.sidebar.section_counts', 'env' => null],
        'web_ui.sidebar.conversations_actions'         => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.sidebar.conversations_actions', 'env' => null],
        'web_ui.explore.filter_bar'                    => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.explore.filter_bar', 'env' => null],
        'web_ui.templates.page'                        => ['type' => 'string', 'default' => '@NowoChatKitBundle/page.html.twig', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.web_ui.templates.page', 'env' => null],
        'cache_pool'                                   => ['type' => 'string', 'default' => 'cache.app', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.cache_pool', 'env' => null],
        'reactions'                                    => ['type' => 'list', 'default' => ['👍', '❤️', '😂', '😮', '😢', '🎉'], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.reactions', 'env' => null],
        'reaction_skin_tones'                          => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.reaction_skin_tones', 'env' => null],
        'icon_set'                                     => ['type' => 'enum', 'default' => 'ux_icon', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.icon_set', 'env' => null],
        'icons'                                        => ['type' => 'map', 'default' => Configuration::DEFAULT_ICONS, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.icons', 'env' => null],
        'dock.overlay'                                 => ['type' => 'enum', 'default' => 'hide', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.dock.overlay', 'env' => null],
        'dock.watch_aria_modal'                        => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.dock.watch_aria_modal', 'env' => null],
        'dock.secret_handoff'                          => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.dock.secret_handoff', 'env' => null],
        'attachments.enabled'                          => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.enabled', 'env' => null],
        'attachments.scanner'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.scanner', 'env' => null],
        'attachments.policy'                           => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.policy', 'env' => null],
        'attachments.scope_resolver'                   => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.scope_resolver', 'env' => null],
        'attachments.storage'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.storage', 'env' => null],
        'attachments.previews.provider'                => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.previews.provider', 'env' => null],
        'attachments.previews.builtin_images'          => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.previews.builtin_images', 'env' => null],
        'attachments.files_tab'                        => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.files_tab', 'env' => null],
        'attachments.types'                            => ['type' => 'list', 'default' => ChatAttachmentTypes::DEFAULT_GROUPS, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.types', 'env' => null],
        'attachments.extra_types'                      => ['type' => 'map', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.extra_types', 'env' => null],
        'bots'                                         => ['type' => 'map', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.bots', 'env' => null],
        'attachments.scan.unscannable'                 => ['type' => 'enum', 'default' => 'block', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.scan.unscannable', 'env' => null],
        'attachments.download.bind_session'            => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.download.bind_session', 'env' => null],
        'attachments.audit_downloads'                  => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.audit_downloads', 'env' => null],
        'attachments.limits.uploads_per_minute'        => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.limits.uploads_per_minute', 'env' => null],
        'attachments.limits.upload_bytes_per_hour'     => ['type' => 'int', 'default' => 524288000, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.limits.upload_bytes_per_hour', 'env' => null],
        'attachments.limits.downloads_per_minute'      => ['type' => 'int', 'default' => 600, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.attachments.limits.downloads_per_minute', 'env' => null],
        'links.enabled'                                => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.links.enabled', 'env' => null],
        'links.allow_http'                             => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.links.allow_http', 'env' => null],
        'links.channel_managers'                       => ['type' => 'enum', 'default' => 'members', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.links.channel_managers', 'env' => null],
        'links.providers'                              => ['type' => 'map', 'default' => Configuration::DEFAULT_LINK_PROVIDERS, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.links.providers', 'env' => null],
        'unfurls.enabled'                              => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.unfurls.enabled', 'env' => null],
        'unfurls.fetcher'                              => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.unfurls.fetcher', 'env' => null],
        'client_api.principal_resolver'                => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.principal_resolver', 'env' => null],
        // 2.19 (spec 010): ChatKit-owned channels (wiring: never from the database).
        'channels.enabled'       => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.enabled', 'env' => null],
        'channels.key_prefix'    => ['type' => 'string', 'default' => 'chatkit:', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.key_prefix', 'env' => null],
        'channels.policy'        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.policy', 'env' => null],
        'channels.group_source'  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.group_source', 'env' => null],
        'channels.import_source' => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.import_source', 'env' => null],
        // 2.21: the host's channels in Explore (wiring).
        'channels.discovery_source'                        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.discovery_source', 'env' => null],
        'channels.max_rules_per_request'                   => ['type' => 'int', 'default' => 50, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.max_rules_per_request', 'env' => null],
        'channels.trash_days'                              => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.trash_days', 'env' => null],
        'channels.undeletable_names'                       => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.undeletable_names', 'env' => null],
        'client_api.context_policy'                        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.context_policy', 'env' => null],
        'client_api.feature_policy'                        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.feature_policy', 'env' => null],
        'client_api.web_context_resolver'                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.web_context_resolver', 'env' => null],
        'client_api.token_revoker'                         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.token_revoker', 'env' => null],
        'client_api.writes'                                => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.writes', 'env' => null],
        'client_api.contacts'                              => ['type' => 'bool', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.contacts', 'env' => null],
        'client_api.card_actions'                          => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.card_actions', 'env' => null],
        'client_api.host_entries'                          => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.host_entries', 'env' => null],
        'client_api.link_previews'                         => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.link_previews', 'env' => null],
        'client_api.support'                               => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.support', 'env' => null],
        'client_api.support_agents'                        => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.support_agents', 'env' => null],
        'client_api.agent_tickets_need_support'            => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.agent_tickets_need_support', 'env' => null],
        'client_api.prefix'                                => ['type' => 'string', 'default' => '/api', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.prefix', 'env' => null],
        'client_api.context_header'                        => ['type' => 'string', 'default' => 'X-Chat-Context', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.context_header', 'env' => null],
        'client_api.limits.per_ip_per_minute'              => ['type' => 'int', 'default' => 300, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.limits.per_ip_per_minute', 'env' => null],
        'client_api.limits.per_token_per_minute'           => ['type' => 'int', 'default' => 60, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.limits.per_token_per_minute', 'env' => null],
        'client_api.limits.writes_per_token_per_minute'    => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.limits.writes_per_token_per_minute', 'env' => null],
        'client_api.limits.previews_per_person_per_minute' => ['type' => 'int', 'default' => 60, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.limits.previews_per_person_per_minute', 'env' => null],
        'client_api.limits.presence_per_token_per_minute'  => ['type' => 'int', 'default' => 5, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.limits.presence_per_token_per_minute', 'env' => null],
        'client_api.limits.contacts_per_person_per_minute' => ['type' => 'int', 'default' => 60, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.client_api.limits.contacts_per_person_per_minute', 'env' => null],
        'search.enabled'                                   => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search.enabled', 'env' => null],
        'search.dock_entry'                                => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search.dock_entry', 'env' => null],
        'search.conversation_entry'                        => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search.conversation_entry', 'env' => null],
        'search.fulltext'                                  => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search.fulltext', 'env' => null],
        'search.postgresql_config'                         => ['type' => 'string', 'default' => 'simple', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search.postgresql_config', 'env' => null],
        'search.mysql_min_token_length'                    => ['type' => 'int', 'default' => 3, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search.mysql_min_token_length', 'env' => null],
        'search_kit.enabled'                               => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search_kit.enabled', 'env' => null],
        'search_kit.priority'                              => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search_kit.priority', 'env' => null],
        'search_kit.messages.enabled'                      => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search_kit.messages.enabled', 'env' => null],
        'search_kit.messages.max_candidates'               => ['type' => 'int', 'default' => 100, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search_kit.messages.max_candidates', 'env' => null],
        'channels.create_on_list'                          => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.channels.create_on_list', 'env' => null],
        // 2.25 (spec 011): the import facade (host code only).
        'import.enabled'       => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.enabled', 'env' => null],
        'import.policy'        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.policy', 'env' => null],
        'import.chunk_size'    => ['type' => 'int', 'default' => 200, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.chunk_size', 'env' => null],
        'import.chunk_bytes'   => ['type' => 'int', 'default' => 2097152, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.chunk_bytes', 'env' => null],
        'import.max_guests'    => ['type' => 'int', 'default' => 500, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.max_guests', 'env' => null],
        'import.lease_seconds' => ['type' => 'int', 'default' => 120, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.lease_seconds', 'env' => null],
        // 2.45 (Q-MG-16): the merge / replace steps.
        'import.replace_policy'                       => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.replace_policy', 'env' => null],
        'import.merge_batch'                          => ['type' => 'int', 'default' => 500, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.merge_batch', 'env' => null],
        'import.step_budget_ms'                       => ['type' => 'int', 'default' => 20000, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.step_budget_ms', 'env' => null],
        'import.abandon_after_hours'                  => ['type' => 'int', 'default' => 24, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.import.abandon_after_hours', 'env' => null],
        'search_kit.channels.enabled'                 => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search_kit.channels.enabled', 'env' => null],
        'search_kit.channels.priority'                => ['type' => 'int', 'default' => 35, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search_kit.channels.priority', 'env' => null],
        'search_kit.channels.max_candidates'          => ['type' => 'int', 'default' => 100, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search_kit.channels.max_candidates', 'env' => null],
        'search_kit.channels.direct_scan'             => ['type' => 'int', 'default' => 200, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.search_kit.channels.direct_scan', 'env' => null],
        'message_menu.quick_reactions.emojis'         => ['type' => 'list', 'default' => Configuration::DEFAULT_QUICK_REACTIONS, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.quick_reactions.emojis', 'env' => null],
        'message_menu.quick_reactions.picker'         => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.quick_reactions.picker', 'env' => null],
        'message_menu.copy_text'                      => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.copy_text', 'env' => null],
        'message_menu.quote.enabled'                  => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.quote.enabled', 'env' => null],
        'message_menu.mark_unread'                    => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.mark_unread', 'env' => null],
        'message_menu.save.enabled'                   => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.save.enabled', 'env' => null],
        'message_menu.save.dock_entry'                => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.save.dock_entry', 'env' => null],
        'message_menu.message_info.enabled'           => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.message_info.enabled', 'env' => null],
        'message_menu.message_info.read_times'        => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.message_info.read_times', 'env' => null],
        'message_menu.message_info.own_messages_only' => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.message_info.own_messages_only', 'env' => null],
        'message_menu.forward.enabled'                => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.forward.enabled', 'env' => null],
        'message_menu.forward.from_support'           => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.forward.from_support', 'env' => null],
        'message_menu.threads.enabled'                => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.threads.enabled', 'env' => null],
        'message_menu.threads.broadcast'              => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.threads.broadcast', 'env' => null],
        'message_menu.edit_history.enabled'           => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.edit_history.enabled', 'env' => null],
        'message_menu.order'                          => ['type' => 'list', 'default' => Configuration::MESSAGE_MENU_ITEMS, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.message_menu.order', 'env' => null],
        'status_presets.quick'                        => ['type' => 'list', 'default' => Configuration::DEFAULT_STATUS_PRESETS['quick'], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.status_presets.quick', 'env' => null],
        'status_presets.more'                         => ['type' => 'list', 'default' => Configuration::DEFAULT_STATUS_PRESETS['more'], 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.status_presets.more', 'env' => null],
        'support.ticket_prefix'                       => ['type' => 'string', 'default' => 'SUP-', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.support.ticket_prefix', 'env' => null],
        'support.ticket_digits'                       => ['type' => 'int', 'default' => 6, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.support.ticket_digits', 'env' => null],
        'support.emojis'                              => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.support.emojis', 'env' => null],
        'support.translation_domain'                  => ['type' => 'string', 'default' => 'NowoChatKitBundle', 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.support.translation_domain', 'env' => null],
        'support.topics'                              => ['type' => 'list', 'default' => Configuration::DEFAULT_SUPPORT_TOPICS, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.support.topics', 'env' => null],
        'limits.send_per_minute'                      => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.send_per_minute', 'env' => null],
        'limits.actions_per_minute'                   => ['type' => 'int', 'default' => 240, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.actions_per_minute', 'env' => null],
        'limits.typing_per_minute'                    => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.typing_per_minute', 'env' => null],
        'limits.reads_per_minute'                     => ['type' => 'int', 'default' => 600, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.reads_per_minute', 'env' => null],
        'limits.references_per_minute'                => ['type' => 'int', 'default' => 120, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.references_per_minute', 'env' => null],
        'limits.buzz_interval_seconds'                => ['type' => 'int', 'default' => 15, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.buzz_interval_seconds', 'env' => null],
        'limits.buzz_per_minute'                      => ['type' => 'int', 'default' => 10, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.buzz_per_minute', 'env' => null],
        'limits.searches_per_minute'                  => ['type' => 'int', 'default' => 30, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.searches_per_minute', 'env' => null],
        'limits.mention_all_per_hour'                 => ['type' => 'int', 'default' => 6, 'secret' => false, 'env_only' => true, 'config' => 'profiles.*.limits.mention_all_per_hour', 'env' => null],
        'runtime_settings.source'                     => ['type' => 'enum', 'default' => 'config', 'secret' => false, 'env_only' => true, 'config' => 'runtime_settings.source', 'env' => null],
        'runtime_settings.allowed_hosts'              => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'runtime_settings.allowed_hosts', 'env' => null],
    ];

    /**
     * The declared settings (same as {@see self::SETTINGS}), for a host settings screen or a generic seed.
     *
     * @return array<string, array{type: string, default: mixed, secret: bool, env_only: bool, config: string, env: string|null}>
     */
    public static function settings(): array
    {
        return self::SETTINGS;
    }

    /**
     * Keys served by {@see ChatKitConfigProviderInterface} (the settings that may come from the database).
     *
     * @return list<string>
     */
    public static function runtimeKeys(): array
    {
        return array_keys(array_filter(self::SETTINGS, static fn (array $s): bool => !$s['env_only']));
    }
}
