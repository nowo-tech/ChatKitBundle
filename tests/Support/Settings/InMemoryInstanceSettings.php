<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Settings;

use LogicException;
use Nowo\InstanceSettingsBundle\File\StoredSettingFile;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use RuntimeException;

use function array_key_exists;
use function is_float;
use function is_int;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Fake Instance Settings store: plain values and secrets in memory, changed by the test between calls (a value saved
 * from another request or process). `$failing` makes every read throw.
 */
final class InMemoryInstanceSettings implements InstanceSettingsInterface
{
    /** @var array<string, bool|float|int|string|null> */
    public array $values = [];

    /** @var array<string, string> */
    public array $secrets = [];

    public bool $failing = false;

    public int $reads = 0;

    public function get(string $key): bool|float|int|string|null
    {
        $this->read();

        return $this->values[$key] ?? null;
    }

    public function getString(string $key): ?string
    {
        $value = $this->get($key);

        return is_string($value) ? $value : null;
    }

    public function getInt(string $key): ?int
    {
        $value = $this->get($key);

        return is_int($value) ? $value : null;
    }

    public function getFloat(string $key): ?float
    {
        $value = $this->get($key);

        return is_float($value) || is_int($value) ? (float) $value : null;
    }

    public function getBool(string $key): bool
    {
        return $this->get($key) === true;
    }

    public function getSecret(string $key): ?string
    {
        $this->read();

        return $this->secrets[$key] ?? null;
    }

    public function hasSecret(string $key): bool
    {
        return array_key_exists($key, $this->secrets);
    }

    public function getFile(string $key): ?StoredSettingFile
    {
        throw new LogicException('No image fields.');
    }

    public function isOverridden(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function getSection(string $section): array
    {
        $out = [];
        foreach ($this->values as $key => $value) {
            if (str_starts_with($key, $section . '.')) {
                $out[substr($key, strlen($section) + 1)] = $value;
            }
        }

        return $out;
    }

    public function save(string $section, array $values, string $origin = 'api'): array
    {
        throw new LogicException('Read-only fake.');
    }

    private function read(): void
    {
        ++$this->reads;
        if ($this->failing) {
            throw new RuntimeException('store down: secret-db-value');
        }
    }
}
