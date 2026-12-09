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

    public function requireNewRestoreTarget(string $name, string $source): void
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,127}$/D', $name)) {
            throw new DomainException('Start the new database name with a letter and use only letters, digits, and underscores (up to 128 characters).');
        }
        if (in_array(strtolower($name), ['master', 'model', 'msdb', 'tempdb', 'mssqlsystemresource',
            strtolower($source), strtolower($this->config->get('DB_DATABASE'))], true)) {
            throw new DomainException('Choose a new database name.');
        }
        $statement = $this->pdo->prepare('SELECT DB_ID(?)');
        $statement->execute([$name]);
        $id = $statement->fetchColumn();
        $statement->closeCursor();
        if ($id !== null && $id !== false) {
            throw new DomainException('That database already exists. Choose a new name.');
        }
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
