<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Unit\Settings;

use InvalidArgumentException;
use Nowo\ChatKitBundle\DependencyInjection\Configuration;
use Nowo\ChatKitBundle\Settings\ChatKitConfig;
use Nowo\ChatKitBundle\Settings\ChatKitSettings;
use Nowo\ChatKitBundle\Settings\ConfiguredChatKitConfigProvider;
use Nowo\ChatKitBundle\Settings\LinkUrlPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\IntegerNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;

use function array_keys;
use function array_map;
use function array_slice;
use function explode;

use const PHP_INT_MAX;

/**
 * 2.15 (REQ-RUNTIME-004 wave 1, the rest; rule 9): the limits, sizes, TTLs and push options of {@see ChatKitConfig}.
 * Defaults and bounds are the bundle configuration's own, so the configured provider stays byte-identical to 2.14.
 */
#[CoversClass(ChatKitConfig::class)]
#[CoversClass(ConfiguredChatKitConfigProvider::class)]
final class ChatKitConfigLimitsTest extends TestCase
{
    public function testDefaultsAndBoundsAreTheConfigurationOnes(): void
    {
        $config = new ChatKitConfig();
        $nodes  = $this->nodes();

        self::assertSame(array_keys(ChatKitConfig::LIMITS), array_keys($config->limits()));
        foreach (ChatKitConfig::LIMITS as $setting => [$min, $max, $default]) {
            self::assertSame(ChatKitSettings::SETTINGS[$setting]['default'], $default, $setting);
            self::assertSame($default, $config->limit($setting), $setting);
            $node = $nodes[$setting];
            self::assertSame($min, (new ReflectionProperty($node, 'min'))->getValue($node), $setting . ' minimum');
            self::assertSame($max === PHP_INT_MAX ? null : $max, (new ReflectionProperty($node, 'max'))->getValue($node), $setting . ' maximum');
            if ($max === PHP_INT_MAX) {
                self::assertArrayHasKey($setting, ChatKitConfig::STORED_CAPS, $setting . ': an open-ended option has a stored cap');
            }
        }
        self::assertFalse($config->pushPreview());
        self::assertSame('full', $config->pushPayload());
    }

    public function testNumbersAreClampedAndNonIntegersGiveTheDefault(): void
    {
        $low  = new ChatKitConfig(limits: array_map(static fn (): int => -PHP_INT_MAX, ChatKitConfig::LIMITS));
        $high = new ChatKitConfig(limits: array_map(static fn (): int => PHP_INT_MAX, ChatKitConfig::LIMITS));
        foreach (ChatKitConfig::LIMITS as $setting => [$min, $max]) {
            self::assertSame($min, $low->limit($setting), $setting);
            self::assertSame($max, $high->limit($setting), $setting);
        }

        $odd = new ChatKitConfig(limits: [
            ChatKitSettings::MAX_PINS                => '35',
            ChatKitSettings::PRESENCE_TTL            => ' 120 ',
            ChatKitSettings::LINKS_MAX_PINNED        => 'many',
            ChatKitSettings::QUOTE_MAX_LENGTH        => '0070',
            ChatKitSettings::UNFURLS_MAX_PER_MESSAGE => '2x',
            ChatKitSettings::SEARCH_PAGE_SIZE        => 12.5,
            ChatKitSettings::FORWARD_MAX_TARGETS     => null,
            'unknown'                                => 3,
        ]);
        self::assertSame(35, $odd->limit(ChatKitSettings::MAX_PINS), 'an env string holding an integer');
        self::assertSame(120, $odd->limit(ChatKitSettings::PRESENCE_TTL));
        self::assertSame(20, $odd->limit(ChatKitSettings::LINKS_MAX_PINNED), 'not an integer: the default');
        self::assertSame(70, $odd->limit(ChatKitSettings::QUOTE_MAX_LENGTH), 'leading zeros (audit ZFV-I1)');
        self::assertSame(3, $odd->limit(ChatKitSettings::UNFURLS_MAX_PER_MESSAGE));
        self::assertSame(20, $odd->limit(ChatKitSettings::SEARCH_PAGE_SIZE));
        self::assertSame(5, $odd->limit(ChatKitSettings::FORWARD_MAX_TARGETS));
        self::assertArrayNotHasKey('unknown', $odd->limits());

        $this->expectException(InvalidArgumentException::class);
        $odd->limit('unknown');
    }

    public function testAnOpenEndedConfiguredValueIsUsedAsConfigured(): void
    {
        $config = (new ConfiguredChatKitConfigProvider(limits: [ChatKitSettings::PRESENCE_TTL => 10_000_000, ChatKitSettings::SAVE_MAX_PER_USER => 5_000_000]))->current();

        self::assertSame(10_000_000, $config->limit(ChatKitSettings::PRESENCE_TTL));
        self::assertSame(5_000_000, $config->limit(ChatKitSettings::SAVE_MAX_PER_USER));
    }

    public function testBrokenPairsGiveTheDefaultsInTheConstructorAndKeepThePreviousPairInWith(): void
    {
        $broken = new ChatKitConfig(limits: [
            ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS => 600,
            ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS   => 600,
            ChatKitSettings::SEARCH_MIN_QUERY_LENGTH          => 50,
            ChatKitSettings::SEARCH_MAX_QUERY_LENGTH          => 10,
        ]);
        self::assertSame([60, 300], [$broken->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS), $broken->limit(ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS)]);
        self::assertSame([2, 200], [$broken->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH), $broken->limit(ChatKitSettings::SEARCH_MAX_QUERY_LENGTH)]);

        $base = new ChatKitConfig(limits: [ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS => 100, ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS => 400, ChatKitSettings::SEARCH_MIN_QUERY_LENGTH => 3, ChatKitSettings::SEARCH_MAX_QUERY_LENGTH => 30]);
        $over = $base->with(limits: [ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS => 90, ChatKitSettings::SEARCH_MAX_QUERY_LENGTH => 10, ChatKitSettings::SEARCH_MIN_QUERY_LENGTH => 11, ChatKitSettings::MAX_PINS => 7]);
        self::assertSame(400, $over->limit(ChatKitSettings::ATTACHMENTS_SCAN_LEASE_SECONDS), 'lease not above the timeout: the previous pair');
        self::assertSame(100, $over->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS));
        self::assertSame([3, 30], [$over->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH), $over->limit(ChatKitSettings::SEARCH_MAX_QUERY_LENGTH)]);
        self::assertSame(7, $over->limit(ChatKitSettings::MAX_PINS), 'other values still apply');

        $equal = $base->with(limits: [ChatKitSettings::SEARCH_MIN_QUERY_LENGTH => 30]);
        self::assertSame(30, $equal->limit(ChatKitSettings::SEARCH_MIN_QUERY_LENGTH), 'min may equal max');
        self::assertSame(100, $base->with(limits: [ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS => 400])->limit(ChatKitSettings::ATTACHMENTS_SCAN_TIMEOUT_SECONDS), 'a lease equal to the timeout is refused');
    }

    public function testPushOptions(): void
    {
        $config = new ChatKitConfig(pushPreview: true, pushPayload: 'ids');
        self::assertTrue($config->pushPreview());
        self::assertSame('ids', $config->pushPayload());
        self::assertSame(['/?chat={uuid}', null, true, 'ids'], $config->notificationOptions());
        self::assertSame(['/?chat={uuid}', null], $config->notificationLinks());
        self::assertSame('full', (new ChatKitConfig(pushPayload: 'everything'))->pushPayload(), 'unknown: the default');
        self::assertSame('ids', $config->with(pushPayload: 'everything')->pushPayload(), 'unknown in an overlay: kept');
        self::assertSame('full', $config->with(pushPayload: 'full')->pushPayload());
        self::assertFalse($config->with(pushPreview: false)->pushPreview());
        self::assertTrue($config->with()->pushPreview());
    }

    public function testEveryCopyKeepsTheLimitsAndThePushOptions(): void
    {
        $config = new ChatKitConfig(channelsUrl: '/a', limits: [ChatKitSettings::MAX_PINS => 9], pushPreview: true, pushPayload: 'ids');

        foreach ([$config->withLinks('/x', null, null), $config->withRetentionUnavailable(), $config->with(supportCloseAfterDays: 3), $config->withGuardedLinks(new ChatKitConfig(), new LinkUrlPolicy())] as $copy) {
            self::assertSame(9, $copy->limit(ChatKitSettings::MAX_PINS));
            self::assertTrue($copy->pushPreview());
            self::assertSame('ids', $copy->pushPayload());
        }
    }

    public function testTheConfiguredProviderPassesTheConfiguredValues(): void
    {
        $config = (new ConfiguredChatKitConfigProvider(limits: [ChatKitSettings::ATTACHMENTS_MAX_BYTES => 1024], pushPreview: true, pushPayload: 'ids'))->current();

        self::assertSame(1024, $config->limit(ChatKitSettings::ATTACHMENTS_MAX_BYTES));
        self::assertTrue($config->pushPreview());
        self::assertSame('ids', $config->pushPayload());
    }

    /**
     * The integer node of every limit, by setting.
     *
     * @return array<string, IntegerNode>
     */
    private function nodes(): array
    {
        $root = (new Configuration())->getConfigTreeBuilder()->buildTree();
        self::assertInstanceOf(ArrayNode::class, $root);
        $profiles = $root->getChildren()['profiles'];
        self::assertInstanceOf(PrototypedArrayNode::class, $profiles);
        $nodes = [];
        foreach (array_keys(ChatKitConfig::LIMITS) as $setting) {
            $node = $profiles->getPrototype();
            foreach (array_slice(explode('.', ChatKitSettings::SETTINGS[$setting]['config']), 2) as $segment) {
                self::assertInstanceOf(ArrayNode::class, $node);
                $node = $node->getChildren()[$segment];
            }
            self::assertInstanceOf(NodeInterface::class, $node);
            self::assertInstanceOf(IntegerNode::class, $node, $setting);
            $nodes[$setting] = $node;
        }

        return $nodes;
    }
}
