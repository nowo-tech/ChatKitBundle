<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use Nowo\ChatKitBundle\DependencyInjection\Configuration;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Settings\ChatKitSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\BooleanNode;
use Symfony\Component\Config\Definition\IntegerNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Yaml\Yaml;

use function array_column;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function explode;
use function file_get_contents;
use function is_array;
use function iterator_to_array;
use function preg_match_all;
use function sort;

use const PREG_SET_ORDER;

/**
 * 2.14 (REQ-RUNTIME-004 rule 5, G7): every setting is declared in code and in docs/CONFIGURATION.md, both lists match,
 * and every scalar leaf of the configuration is classified (a new option cannot skip the table). The Instance Settings
 * section exposes exactly the runtime keys.
 */
#[CoversClass(ChatKitSettings::class)]
#[CoversClass(ChatKitSettingsSection::class)]
final class ChatKitSettingsTest extends TestCase
{
    private const array RUNTIME_KEYS = [
        'retention_days',
        'support_close_after_days',
        'support_resume_after_days',
        'auto_reply_interval_hours',
        'digest_delay_minutes',
        'digest_interval_minutes',
        'attachments_pending_ttl_hours',
        'push_url',
        'push_icon',
        'channels_url',
        'push_preview',
        'push_payload',
        'presence_ttl',
        'max_pins',
        'auto_away_minutes',
        'attachments_previews_url_ttl_seconds',
        'attachments_max_bytes',
        'attachments_max_per_message',
        'attachments_max_pending_per_user',
        'attachments_scan_timeout_seconds',
        'attachments_scan_lease_seconds',
        'attachments_scan_max_attempts',
        'attachments_scan_alert_after_seconds',
        'attachments_download_url_ttl_seconds',
        'attachments_download_storage_ttl_seconds',
        'links_max_pinned',
        'unfurls_max_per_message',
        'search_min_query_length',
        'search_max_query_length',
        'search_page_size',
        'message_menu_quote_max_length',
        'message_menu_save_max_per_user',
        'message_menu_message_info_per_person_max_members',
        'message_menu_forward_max_targets',
        'message_menu_edit_history_max_revisions',
    ];

    public function testRuntimeKeysAreTheNonEnvOnlySettingsAndNoneIsSecret(): void
    {
        self::assertSame(ChatKitSettings::SETTINGS, ChatKitSettings::settings());
        self::assertSame(self::RUNTIME_KEYS, ChatKitSettings::runtimeKeys());
        self::assertSame([], array_keys(array_filter(ChatKitSettings::settings(), static fn (array $s): bool => $s['secret'])), 'ChatKit owns no secret');
    }

    public function testEveryConfigurationLeafIsDeclaredWithItsDefault(): void
    {
        $leaves = [];
        $this->walk((new Configuration())->getConfigTreeBuilder()->buildTree(), '', $leaves, 0);

        $declared = array_column(ChatKitSettings::SETTINGS, 'config');
        $paths    = array_keys($leaves);
        sort($declared);
        sort($paths);
        self::assertSame($paths, $declared, 'every option is in ChatKitSettings::SETTINGS (and docs/CONFIGURATION.md)');

        foreach (ChatKitSettings::SETTINGS as $key => $setting) {
            $node = $leaves[$setting['config']];
            if ($node instanceof PrototypedArrayNode) {
                self::assertContains($setting['type'], ['list', 'map'], $key);

                continue;
            }
            self::assertSame($node->hasDefaultValue() ? $node->getDefaultValue() : null, $setting['default'], $key);
            if ($node instanceof IntegerNode) {
                self::assertSame('int', $setting['type'], $key);
            } elseif ($node instanceof BooleanNode) {
                self::assertSame('bool', $setting['type'], $key);
            }
        }
    }

    public function testDocsTableMatchesTheCodeList(): void
    {
        $doc = (string) file_get_contents(__DIR__ . '/../../../docs/CONFIGURATION.md');
        preg_match_all('/^\| `([a-z_.]+)` \| (\w+) \| [^|]+ \| (yes|no) \| (yes|no) \| `([a-z_.*]+)` \|/m', $doc, $rows, PREG_SET_ORDER);

        $documented = [];
        foreach ($rows as $row) {
            $documented[$row[1]] = ['type' => $row[2], 'secret' => $row[3] === 'yes', 'env_only' => $row[4] === 'yes', 'config' => $row[5]];
        }
        $declared = array_map(static fn (array $s): array => ['type' => $s['type'], 'secret' => $s['secret'], 'env_only' => $s['env_only'], 'config' => $s['config']], ChatKitSettings::SETTINGS);

        self::assertSame($declared, $documented);

        // 2.15: wave 1 is complete — no setting is "runtime planned" any more, in the docs or in code (no marker).
        self::assertStringNotContainsString('runtime planned', $doc);
        foreach (ChatKitSettings::SETTINGS as $key => $setting) {
            self::assertArrayNotHasKey('runtime_planned', $setting, $key);
        }
        // Rule 6: the rate limiters and the security switches stay env-only.
        $envOnly = array_keys(array_filter(ChatKitSettings::settings(), static fn (array $s): bool => $s['env_only']));
        foreach (['limits.send_per_minute', 'client_api.limits.per_token_per_minute', 'attachments.limits.uploads_per_minute', 'attachments.scan.unscannable', 'attachments.download.bind_session', 'links.allow_http', 'client_api.writes', 'client_api.contacts', 'runtime_settings.allowed_hosts'] as $key) {
            self::assertContains($key, $envOnly);
        }
    }

    public function testSectionExposesTheRuntimeKeys(): void
    {
        $section = new ChatKitSettingsSection();
        /** @var list<SettingField> $fields */
        $fields = iterator_to_array($section->getFields(), false);

        self::assertSame(ChatKitSettings::SECTION, $section->getName());
        self::assertSame('instance_settings.label', $section->getLabel());
        self::assertSame('instance_settings.intro', $section->getIntro());
        self::assertSame('NowoChatKitBundle', $section->getTranslationDomain());
        self::assertSame('tabler:message-circle', $section->getIcon());
        self::assertSame(ChatKitSettings::runtimeKeys(), array_map(static fn (SettingField $f): string => $f->name, $fields));

        $withoutRetention = iterator_to_array((new ChatKitSettingsSection(false))->getFields(), false);
        self::assertSame(array_values(array_diff(self::RUNTIME_KEYS, ['retention_days'])), array_map(static fn (SettingField $f): string => $f->name, $withoutRetention));
    }

    public function testEverySectionLabelIsTranslatedInEveryLocale(): void
    {
        $base = __DIR__ . '/../../../src/Resources/translations/NowoChatKitBundle.';
        $en   = Yaml::parseFile($base . 'en.yaml');
        self::assertIsArray($en['instance_settings'] ?? null);
        $keys = array_keys($en['instance_settings']);
        foreach (['de', 'es', 'fr', 'it', 'nl', 'pt'] as $locale) {
            $other = Yaml::parseFile($base . $locale . '.yaml');
            self::assertTrue(is_array($other['instance_settings'] ?? null), $locale);
            self::assertSame($keys, array_keys($other['instance_settings']), $locale);
        }
        foreach ((new ChatKitSettingsSection())->getFields() as $field) {
            self::assertContains(explode('.', (string) $field->label, 2)[1], $keys);
            if ($field->help !== null) {
                self::assertContains(explode('.', (string) $field->help, 2)[1], $keys);
            }
        }
    }

    /**
     * @param array<string, NodeInterface> $leaves
     */
    private function walk(NodeInterface $node, string $path, array &$leaves, int $depth): void
    {
        self::assertLessThan(12, $depth, 'the configuration tree is shallow');
        if ($node instanceof PrototypedArrayNode) {
            if ($path === 'profiles') {
                $this->walk($node->getPrototype(), 'profiles.*', $leaves, $depth + 1);
            } else {
                $leaves[$path] = $node;
            }

            return;
        }
        if ($node instanceof ArrayNode) {
            foreach ($node->getChildren() as $name => $child) {
                $this->walk($child, $path === '' ? $name : $path . '.' . $name, $leaves, $depth + 1);
            }

            return;
        }
        $leaves[$path] = $node;
    }
}
