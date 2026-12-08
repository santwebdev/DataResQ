<?php
declare(strict_types=1);

namespace DataResQ;

use PDO;

final class SqlServerBackupExecutor implements BackupExecutor
{
    public function __construct(private PDO $pdo, private Config $config) {}

    public function assertTarget(string $database): void
    {
        (new DatabaseCatalog($this->pdo, $this->config))->requireBackupTarget($database);
    }

    public function backup(string $database, string $path): void
    {
        $statement = $this->pdo->prepare('BACKUP DATABASE ' . Database::identifier($database)
            . ' TO DISK = ? WITH COPY_ONLY, CHECKSUM, STOP_ON_ERROR, NOFORMAT, NOINIT');
        $statement->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT,
            $this->config->integer('BACKUP_QUERY_TIMEOUT_SECONDS', 3600, 30, 86400));
        $statement->execute([$path]);
        Database::consume($statement);
    }

    public function verify(string $path): void
    {
        $statement = $this->pdo->prepare('RESTORE VERIFYONLY FROM DISK = ? WITH CHECKSUM, STOP_ON_ERROR');
        $statement->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT,
            $this->config->integer('BACKUP_QUERY_TIMEOUT_SECONDS', 3600, 30, 86400));
        $statement->execute([$path]);
        Database::consume($statement);
    }
}
