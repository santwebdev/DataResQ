<?php
declare(strict_types=1);

namespace DataResQ;

use RuntimeException;

final class Config
{
    public function __construct(private array $values, public readonly string $root, private array $workspace = []) {}

    public static function load(string $root): self
    {
        $values = [];
        $path = $root . '/.env';
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/D', $line, $matches)) {
                    throw new RuntimeException('Invalid .env entry. Expected KEY=value.');
                }
                $value = trim($matches[2]);
                if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"'))
                    || ($value[0] === "'" && str_ends_with($value, "'")))) {
                    $value = substr($value, 1, -1);
                }
                // No interpolation or escape processing: Windows paths remain literal.
                $values[$matches[1]] = $value;
            }
        }
        return new self($values, $root);
    }

    public function get(string $key, string $default = ''): string
    {
        if (isset($this->workspace[$key])) {
            return $this->workspace[$key];
        }
        $environment = getenv($key);
        return $environment !== false ? $environment : ($this->values[$key] ?? $default);
    }

    public function integer(string $key, int $default, int $min, int $max): int
    {
        $value = $this->get($key, (string) $default);
        if (!ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
            throw new RuntimeException("Invalid configuration: {$key}.");
        }
        return (int) $value;
    }

    public function initialDatabaseApprovals(): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $this->get('MANAGED_DATABASES'))),
            static fn (string $name): bool => $name !== '')));
    }

    public function approvedDatabases(): array
    {
        return $this->workspace['approved_databases'] ?? $this->initialDatabaseApprovals();
    }

    public function scheduledDatabases(): array
    {
        return $this->workspace['scheduled_databases'] ?? [];
    }

    public function withWorkspace(array $approved, string $directory, string $timezone, array $scheduled = []): self
    {
        return new self($this->values, $this->root, [
            'approved_databases' => $approved,
            'scheduled_databases' => $scheduled,
            'BACKUP_DIRECTORY' => $directory,
            'APP_TIMEZONE' => $timezone,
        ]);
    }

    public function configured(): bool
    {
        return $this->get('DB_DATABASE') !== '' && $this->get('DB_SERVER') !== '';
    }
}
