<?php
declare(strict_types=1);

namespace DataResQ;

use PDO;
use DomainException;

final class DatabaseCatalog
{
    public function __construct(private PDO $pdo, private Config $config) {}

    public function all(): array
    {
        $statement = $this->pdo->query('SELECT name, state_desc, recovery_model_desc, is_read_only FROM sys.databases WHERE database_id > 4 ORDER BY name');
        $rows = $statement->fetchAll();
        $statement->closeCursor();
        return array_values(array_filter($rows, fn (array $row): bool =>
            self::permitted($row['name'], $this->config->managedDatabases(), $this->config->get('DB_DATABASE'))));
    }

    public static function permitted(string $name, array $allowlist, string $metadata): bool
    {
        $lower = strtolower($name);
        return $name !== '' && !in_array($lower, ['master', 'model', 'msdb', 'tempdb', strtolower($metadata)], true)
            && in_array($name, $allowlist, true);
    }

    public function requireBackupTarget(string $name): array
    {
        foreach ($this->all() as $row) {
            if ($row['name'] === $name && $row['state_desc'] === 'ONLINE' && !(bool) $row['is_read_only']) {
                return $row;
            }
        }
        throw new DomainException('Choose an online, writable database from the approved database list.');
    }
}
