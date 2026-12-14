<?php
declare(strict_types=1);

namespace DataResQ;

use PDO;
use DomainException;

final class DatabaseCatalog
{
    public function __construct(private PDO $pdo, private Config $config) {}

    public function discover(): array
    {
        $metadata = $this->config->get('DB_DATABASE');
        $statement = $this->pdo->prepare('SELECT name, state_desc, recovery_model_desc, is_read_only, user_access_desc FROM sys.databases
            WHERE database_id > 4 AND database_id <> ISNULL(DB_ID(?), 0) ORDER BY name');
        $statement->execute([$metadata]);
        $rows = $statement->fetchAll();
        $statement->closeCursor();
        return array_values(array_filter($rows, static fn (array $row): bool => self::isUserDatabase($row['name'], $metadata)));
    }

    public function all(): array
    {
        $approved = $this->config->approvedDatabases();
        return array_values(array_filter($this->discover(), static fn (array $row): bool => in_array($row['name'], $approved, true)));
    }

    public static function isUserDatabase(string $name, string $metadata): bool
    {
        return $name !== '' && !in_array(strtolower($name),
            ['master', 'model', 'msdb', 'tempdb', 'mssqlsystemresource', strtolower($metadata)], true);
    }

    public static function permitted(string $name, array $approved, string $metadata): bool
    {
        return self::isUserDatabase($name, $metadata) && in_array($name, $approved, true);
    }

    public function requireNewRestoreTarget(string $name, string $source): void
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,127}$/D', $name)) {
            throw new DomainException('Start the new database name with a letter and use only letters, digits, and underscores (up to 128 characters).');
        }
        if (!self::isUserDatabase($name, $this->config->get('DB_DATABASE')) || strcasecmp($name, $source) === 0) {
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

    public function requireExistingRestoreTarget(string $name): array
    {
        foreach ($this->all() as $row) {
            if ($row['name'] === $name && in_array($row['state_desc'], ['ONLINE', 'SUSPECT', 'RECOVERY_PENDING', 'OFFLINE'], true)) {
                return $row;
            }
        }
        throw new DomainException('Choose an approved existing database that is available for overwrite.');
    }

    public function recoveryIdentity(string $name): array
    {
        $query = $this->pdo->prepare('SELECT d.database_id, LOWER(CONVERT(varchar(36), r.family_guid)) AS family,
            LOWER(CONVERT(varchar(36), r.recovery_fork_guid)) AS fork
            FROM sys.databases d LEFT JOIN sys.database_recovery_status r ON d.database_id = r.database_id
            WHERE d.name = ?');
        $query->execute([$name]);
        $row = $query->fetch();
        $query->closeCursor();
        return $row ?: [];
    }
}
