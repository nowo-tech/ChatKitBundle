<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\DependencyInjection;

use Nowo\ChatKitBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * 2.25 (spec 011): `import.*` needs a policy and ChatKit-owned channels; the limits have bounds.
 */
final class ImportConfigurationTest extends TestCase
{
    public function testEnabledWithPolicyAndChannels(): void
    {
        $config = $this->process(['channels' => ['enabled' => true, 'policy' => 'p'], 'import' => ['enabled' => true, 'policy' => 'app.import_policy', 'chunk_size' => 50, 'lease_seconds' => 30]]);
        self::assertEquals(['enabled' => true, 'policy' => 'app.import_policy', 'chunk_size' => 50, 'chunk_bytes' => 2_097_152, 'max_guests' => 500, 'lease_seconds' => 30, 'replace_policy' => null, 'merge_batch' => 500, 'step_budget_ms' => 20_000, 'abandon_after_hours' => 24], $config['import']);
    }

    public function testEnabledNeedsAPolicy(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('import.enabled needs import.policy');
        $this->process(['channels' => ['enabled' => true, 'policy' => 'p'], 'import' => ['enabled' => true]]);
    }

    public function testEnabledNeedsChannels(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('import.enabled needs channels.enabled');
        $this->process(['import' => ['enabled' => true, 'policy' => 'p']]);
    }

    public function testChunkSizeIsBounded(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process(['import' => ['chunk_size' => 1001]]);
    }

    /**
     * @param array<string, mixed> $profile
     *
     * @return array<string, mixed>
     */
    private function process(array $profile): array
    {
        /** @var array{profiles: array<string, array<string, mixed>>} $processed */
        $processed = (new Processor())->processConfiguration(new Configuration(), [['profiles' => ['default' => $profile]]]);

        return $processed['profiles']['default'];
    }
}
