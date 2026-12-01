<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\DependencyInjection;

use Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface;
use Nowo\ChatKitBundle\DependencyInjection\NowoChatKitExtension;
use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface;
use Nowo\ChatKitBundle\Settings\ChatKitConfigRetentionPolicyProvider;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Settings\ChatKitSettingsSection;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\GuardedChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\InstanceSettingsChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\LinkUrlPolicy;
use Nowo\ChatKitBundle\Support\RetentionUnavailableException;
use Nowo\ChatKitBundle\Tests\Support\Entity\TestUser;
use Nowo\ChatKitBundle\Tests\Support\Settings\InMemoryInstanceSettings;
use Nowo\ChatKitBundle\Tests\Support\Settings\MutableChatKitConfigProvider;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 2.14 (REQ-RUNTIME-004): the settings port wiring. The default keeps the configuration (2.13); `runtime_settings.source:
 * instance_settings` needs NowoInstanceSettingsBundle (build error otherwise) and registers the provider and the
 * section; a host alias of the port wins and is still guarded.
 */
final class RuntimeSettingsWiringTest extends TestCase
{
    public function testTheDefaultIsTheConfiguredProviderOverTheConfiguration(): void
    {
        $container = $this->load([], ['retention_days' => 200, 'push_icon' => '/icon.png', 'support' => ['close_after_days' => 3], 'attachments' => ['pending_ttl_hours' => 12]]);

        self::assertSame('config', $container->getParameter('nowo_chat_kit.runtime_settings.source'));
        self::assertSame([], $container->getParameter('nowo_chat_kit.runtime_settings.allowed_hosts'));
        self::assertSame(ConfiguredChatKitConfigProvider::class, (string) $container->getAlias(ChatKitConfigProviderInterface::class));
        self::assertTrue($container->getAlias(ChatKitConfigProviderInterface::class)->isPublic());
        self::assertFalse($container->hasDefinition(InstanceSettingsChatKitConfigProvider::class));
        self::assertFalse($container->hasDefinition(ChatKitSettingsSection::class));
        self::assertSame([ChatKitConfigProviderInterface::class, null, 0], $container->getDefinition(GuardedChatKitConfigProvider::class)->getDecoratedService());
        self::assertSame(ChatKitConfigRetentionPolicyProvider::class, (string) $container->getAlias(RetentionPolicyProviderInterface::class));

        $compiled = $this->compile($container);
        $config   = $this->settings($compiled)->current();
        self::assertInstanceOf(GuardedChatKitConfigProvider::class, $this->settings($compiled));
        self::assertNull($config->retentionDays(), 'the configured retention_days keeps its own path');
        self::assertSame(3, $config->supportCloseAfterDays());
        self::assertSame(7, $config->supportResumeAfterDays());
        self::assertSame(12, $config->attachmentsPendingTtlHours());
        self::assertSame('/?chat={uuid}', $config->pushUrl());
        self::assertSame('/icon.png', $config->pushIcon());
        self::assertNull($this->retention($compiled)->retentionDays());
    }

    public function testTheConfiguredLimitsReachThePortByteForByte(): void
    {
        $default  = $this->settings($this->compile($this->load([])))->current();
        $expected = [];
        foreach (ChatKitConfig::LIMITS as $setting => [, , $value]) {
            $expected[$setting] = $value;
        }
        self::assertSame($expected, $default->limits(), 'nothing configured: the 2.14 defaults');
        self::assertFalse($default->pushPreview());
        self::assertSame('full', $default->pushPayload());

        $config = $this->settings($this->compile($this->load([], [
            'presence_ttl'      => 10_000_000,
            'max_pins'          => 33,
            'auto_away_minutes' => 0,
            'push_preview'      => true,
            'push_payload'      => 'ids',
            'attachments'       => ['max_bytes' => 1024, 'scan' => ['timeout_seconds' => 5, 'lease_seconds' => 40], 'download' => ['url_ttl_seconds' => 31], 'previews' => ['url_ttl_seconds' => 599]],
            'links'             => ['max_pinned' => 200],
            'unfurls'           => ['max_per_message' => 5],
            'search'            => ['min_query_length' => 4, 'max_query_length' => 40, 'page_size' => 50],
            'message_menu'      => ['quote' => ['max_length' => 20], 'save' => ['max_per_user' => 0], 'message_info' => ['per_person_max_members' => 2], 'forward' => ['max_targets' => 20], 'edit_history' => ['max_revisions' => 200]],
        ])))->current();
        self::assertSame(10_000_000, $config->limit(ChatKitSettings::PRESENCE_TTL), 'an open-ended configured value is not capped');
        self::assertSame(33, $config->limit(ChatKitSettings::MAX_PINS));
        self::assertSame(0, $config->limit(ChatKitSettings::AUTO_AWAY_MINUTES));
        self::assertSame(1024, $config->limit(ChatKitSettings::ATTACHMENTS_MAX_BYTES));
        self::assertSame([5, 40], [$config->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS), $config->limit(ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS)]);
        self::assertSame(31, $config->limit(ChatKitSettings::ATTACHMENTS_DOWNLOAD_URL_TTL_SECONDS));
        self::assertSame(599, $config->limit(ChatKitSettings::ATTACHMENTS_PREVIEWS_URL_TTL_SECONDS));
        self::assertSame(200, $config->limit(ChatKitSettings::LINKS_MAX_PINNED));
        self::assertSame(5, $config->limit(ChatKitSettings::UNFURLS_MAX_PER_MESSAGE));
        self::assertSame([4, 40, 50], [$config->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH), $config->limit(ChatKitSettings::SEARCH_MAX_QUERY_LENGTH), $config->limit(ChatKitSettings::SEARCH_PAGE_SIZE)]);
        self::assertSame([20, 0, 2, 20, 200], [$config->limit(ChatKitSettings::QUOTE_MAX_LENGTH), $config->limit(ChatKitSettings::SAVE_MAX_PER_USER), $config->limit(ChatKitSettings::MESSAGE_INFO_PER_PERSON_MAX_MEMBERS), $config->limit(ChatKitSettings::FORWARD_MAX_TARGETS), $config->limit(ChatKitSettings::EDIT_HISTORY_MAX_REVISIONS)]);
        self::assertTrue($config->pushPreview());
        self::assertSame('ids', $config->pushPayload());
    }

    public function testInstanceSettingsWithoutItsBundleFailsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(NowoChatKitExtension::INSTANCE_SETTINGS_MISSING);

        $this->load(['source' => 'instance_settings']);
    }

    public function testAnAllowedHostMustBeAHostName(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('runtime_settings.allowed_hosts');

        $this->load(['allowed_hosts' => ['https://cdn.example.com']]);
    }

    public function testInstanceSettingsServeTheSectionOverTheConfiguration(): void
    {
        $container = $this->load(['source' => 'instance_settings', 'allowed_hosts' => ['cdn.example.com']], [], true);

        self::assertSame(InstanceSettingsChatKitConfigProvider::class, (string) $container->getAlias(ChatKitConfigProviderInterface::class));
        self::assertTrue($container->getDefinition(ChatKitSettingsSection::class)->hasTag('nowo_instance_settings.section'));
        self::assertSame([true], $container->getDefinition(ChatKitSettingsSection::class)->getArguments());
        self::assertSame(['cdn.example.com'], $container->getParameter('nowo_chat_kit.runtime_settings.allowed_hosts'));

        $store     = new InMemoryInstanceSettings();
        $compiled  = $this->compile($container, $store);
        $settings  = $this->settings($compiled);
        $retention = $this->retention($compiled);
        self::assertNull($retention->retentionDays());

        $store->values = ['chat_kit.retention_days' => 90, 'chat_kit.push_url' => 'https://evil.example/{uuid}', 'chat_kit.push_icon' => 'https://cdn.example.com/i.png'];
        self::assertSame(90, $retention->retentionDays(), 'no rebuild: the next run reads the stored value');
        self::assertSame('/?chat={uuid}', $settings->current()->pushUrl(), 'refused by the guard: the configured link');
        self::assertSame('https://cdn.example.com/i.png', $settings->current()->pushIcon());

        $store->values = ['chat_kit.retention_days' => 5];
        $this->expectException(RetentionUnavailableException::class);
        $retention->retentionDays();
    }

    public function testWithTheRuntimeRetentionSettingTheSectionLeavesTheRetentionOut(): void
    {
        $container = $this->load(['source' => 'instance_settings'], ['runtime' => ['retention_days' => 'chat.retention_days']], true);

        self::assertSame([false], $container->getDefinition(ChatKitSettingsSection::class)->getArguments());
        self::assertFalse($container->getDefinition(InstanceSettingsChatKitConfigProvider::class)->getArgument(3));
    }

    public function testAHostAliasOfThePortWinsAndIsStillGuarded(): void
    {
        $container = $this->load([]);
        $container->register(MutableChatKitConfigProvider::class)->setPublic(true);
        $container->setAlias(ChatKitConfigProviderInterface::class, MutableChatKitConfigProvider::class)->setPublic(true);
        $compiled = $this->compile($container);

        $host         = $this->host($compiled);
        $host->config = $host->config->with(supportResumeAfterDays: 2, pushUrl: '//evil.example/{uuid}', retentionDays: 120);
        $config       = $this->settings($compiled)->current();
        self::assertSame(2, $config->supportResumeAfterDays());
        self::assertSame('/?chat={uuid}', $config->pushUrl());
        self::assertSame(120, $this->retention($compiled)->retentionDays());
    }

    private function settings(ContainerBuilder $container): ChatKitConfigProviderInterface
    {
        $service = $container->get(ChatKitConfigProviderInterface::class);
        self::assertInstanceOf(ChatKitConfigProviderInterface::class, $service);

        return $service;
    }

    private function retention(ContainerBuilder $container): RetentionPolicyProviderInterface
    {
        $service = $container->get(RetentionPolicyProviderInterface::class);
        self::assertInstanceOf(RetentionPolicyProviderInterface::class, $service);

        return $service;
    }

    private function host(ContainerBuilder $container): MutableChatKitConfigProvider
    {
        $service = $container->get(MutableChatKitConfigProvider::class);
        self::assertInstanceOf(MutableChatKitConfigProvider::class, $service);

        return $service;
    }

    /**
     * @param array<string, mixed> $runtimeSettings
     * @param array<string, mixed> $profile
     */
    private function load(array $runtimeSettings, array $profile = [], bool $instanceSettings = false): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', $instanceSettings ? ['NowoInstanceSettingsBundle' => 'Nowo\\InstanceSettingsBundle\\NowoInstanceSettingsBundle'] : []);
        (new NowoChatKitExtension())->load([['runtime_settings' => $runtimeSettings, 'profiles' => ['default' => ['user_class' => TestUser::class] + $profile]]], $container);

        return $container;
    }

    /**
     * Only the settings services, compiled (decoration and aliases resolved).
     */
    private function compile(ContainerBuilder $loaded, ?InstanceSettingsInterface $store = null): ContainerBuilder
    {
        $container = new ContainerBuilder($loaded->getParameterBag());
        foreach ([ConfiguredChatKitConfigProvider::class, LinkUrlPolicy::class, GuardedChatKitConfigProvider::class, ChatKitConfigRetentionPolicyProvider::class, InstanceSettingsChatKitConfigProvider::class, MutableChatKitConfigProvider::class] as $id) {
            if ($loaded->hasDefinition($id)) {
                $container->setDefinition($id, $loaded->getDefinition($id));
            }
        }
        $container->setAlias(ChatKitConfigProviderInterface::class, (string) $loaded->getAlias(ChatKitConfigProviderInterface::class))->setPublic(true);
        $container->setAlias(RetentionPolicyProviderInterface::class, (string) $loaded->getAlias(RetentionPolicyProviderInterface::class))->setPublic(true);
        if ($store instanceof InstanceSettingsInterface) {
            $container->register(InstanceSettingsInterface::class)->setSynthetic(true);
            $container->set(InstanceSettingsInterface::class, $store);
        }
        $container->compile();
        if ($store instanceof InstanceSettingsInterface) {
            $container->set(InstanceSettingsInterface::class, $store);
        }

        return $container;
    }
}
