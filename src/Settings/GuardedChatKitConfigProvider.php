<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Settings;

use Psr\Log\LoggerInterface;

/**
 * 2.14 (REQ-RUNTIME-004 rule 8): decorates {@see ChatKitConfigProviderInterface}, whatever answers it (the configured
 * provider, Instance Settings, a host alias), and keeps the links of the answer under the env-only {@see LinkUrlPolicy}.
 *
 * A link equal to the configured one is trusted (as in 2.13). Any other `push_url`, `push_icon` or
 * `web_ui.channels_url` must pass the policy, which also refuses any link {@see ChatKitConfig::safeLink()} would
 * change (`javascript:`, `data:`, control characters, over-long values: {@see ChatKitConfig} keeps them raw so they
 * reach this guard); when it does not, the configured link is used instead and a warning names the setting, never
 * the value. Every other value is passed on (the {@see ChatKitConfig} constructor already
 * clamped it); 2.15 (audit ZFV-M1): a number, limit or push option the inner provider did not give explicitly is the
 * configured one ({@see ChatKitConfig::withConfiguredDefaults()}), so a host provider never loosens the configuration
 * by leaving a setting out. Stateless: asks the inner provider on every call (worker-safe).
 */
final readonly class GuardedChatKitConfigProvider implements ChatKitConfigProviderInterface
{
    /**
     * @param ChatKitConfigProviderInterface $inner The provider the port is aliased to
     * @param ConfiguredChatKitConfigProvider $configured The trusted configured links
     * @param LinkUrlPolicy $links The env-only link guard
     * @param LoggerInterface|null $logger Receives the refusals (setting name only)
     */
    public function __construct(
        private ChatKitConfigProviderInterface $inner,
        private ConfiguredChatKitConfigProvider $configured,
        private LinkUrlPolicy $links = new LinkUrlPolicy(),
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The inner answer with its untrusted links checked.
     */
    public function current(): ChatKitConfig
    {
        $configured = $this->configured->current();

        // 2.15 (audit ZFV-M1): a value the inner provider left out is the configured one, never the bundle default.
        return $this->inner->current()->withConfiguredDefaults($configured)->withGuardedLinks($configured, $this->links, $this->refused(...));
    }

    private function refused(string $setting): void
    {
        $this->logger?->warning('Chat Kit: the {setting} from the settings provider is not a same-site path or an https URL on runtime_settings.allowed_hosts and is ignored; using the configured value.', ['setting' => ChatKitSettings::SECTION . '.' . $setting]);
    }
}
