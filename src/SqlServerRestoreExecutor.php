<?php
declare(strict_types=1);

namespace DataResQ;

use DomainException;
use PDO;
use PDOStatement;
use RuntimeException;

final class SqlServerRestoreExecutor implements RestoreExecutor
{
    public function __construct(private PDO $pdo, private Config $config, private SqlOperationStore $store) {}

    public function prepare(array $operation): array
    {
        $source = $operation['database_name'];
        $target = $operation['restore_target'];
        if (!DatabaseCatalog::permitted($source, $this->config->approvedDatabases(), $this->config->get('DB_DATABASE'))) {
            throw new DomainException('The source database is no longer approved for restores.');
        }
        (new DatabaseCatalog($this->pdo, $this->config))->requireNewRestoreTarget($target, $source);

        $backup = $this->store->verifiedBackup($operation['restore_backup_id']);
        if ($backup === null || $backup['database_name'] !== $source || $backup['backup_path'] !== $operation['backup_path']
            || !self::matchesBackupPath($backup['backup_path'], $backup['operation_id'])) {
            throw new DomainException('The requested file does not match a verified DataResQ backup.');
        }

        $headers = $this->read('RESTORE HEADERONLY FROM DISK = ?', [$backup['backup_path']]);
        $header = $headers[0] ?? [];
        if (count($headers) !== 1 || ($header['DatabaseName'] ?? null) !== $source || (int) ($header['Position'] ?? 0) !== 1
            || (int) ($header['BackupType'] ?? 0) !== 1 || empty($header['IsCopyOnly']) || empty($header['HasBackupChecksums'])) {
            throw new DomainException('The file does not contain the expected checksummed, full copy-only backup.');
        }

        $rows = $this->read('RESTORE FILELISTONLY FROM DISK = ? WITH FILE = 1', [$backup['backup_path']]);
        $directories = $this->read("SELECT CAST(SERVERPROPERTY('InstanceDefaultDataPath') AS NVARCHAR(400)) AS data_directory,
            CAST(SERVERPROPERTY('InstanceDefaultLogPath') AS NVARCHAR(400)) AS log_directory", [])[0];
        $files = self::mapFiles($rows, (string) $directories['data_directory'], (string) $directories['log_directory'], $operation['id']);

        $statement = $this->execute('RESTORE VERIFYONLY FROM DISK = ? WITH FILE = 1, CHECKSUM, STOP_ON_ERROR, '
            . self::moves($files), [$backup['backup_path']]);
        Database::consume($statement);
        return $files;
    }

    private static function matchesBackupPath(string $path, string $operationId): bool
    {
        $separator = strrpos($path, '\\');
        return $separator !== false && Security::uuidValid($operationId)
            && BackupPath::forOperation(substr($path, 0, $separator + 1), $operationId) === $path;
    }

    public static function mapFiles(array $rows, string $dataDirectory, string $logDirectory, string $operationId): array
    {
        if (!Security::uuidValid($operationId)) {
            throw new DomainException('Invalid restore operation identifier.');
        }
        $dataDirectory = BackupPath::directory($dataDirectory);
        $logDirectory = BackupPath::directory($logDirectory);
        $files = [];
        $hasData = false;
        $hasLog = false;
        foreach ($rows as $row) {
            $type = $row['Type'];
            $logical = $row['LogicalName'];
            $fileId = (int) $row['FileId'];
            if (empty($row['IsPresent']) || $logical === '' || $fileId < 1 || isset($files[$fileId])) {
                throw new DomainException('The backup contains missing or invalid logical files.');
            }
            $extension = match ($type) {
                'D' => $hasData ? '.ndf' : '.mdf',
                'L' => '.ldf',
                'F', 'S' => '',
                default => throw new DomainException('The backup contains an unsupported logical file type.'),
            };
            $hasData = $hasData || $type === 'D';
            $hasLog = $hasLog || $type === 'L';
            $directory = $type === 'L' ? $logDirectory : $dataDirectory;
            $files[$fileId] = [
                'logical' => $logical,
                'path' => $directory . '\\dataresq_restore_' . strtolower($operationId) . '_' . $fileId . $extension,
            ];
        }
        if (!$hasData || !$hasLog) {
            throw new DomainException('The backup must contain both data and log files.');
        }
        return array_values($files);
    }

    public function restore(array $operation, array $files): void
    {
        $target = $operation['restore_target'];
        $sql = 'IF DB_ID(' . Database::literal($target) . ") IS NOT NULL
            THROW 50002, 'The restore target already exists.', 1;
            RESTORE DATABASE " . Database::identifier($target)
            . ' FROM DISK = ? WITH FILE = 1, RECOVERY, CHECKSUM, STOP_ON_ERROR, ' . self::moves($files);
        Database::consume($this->execute($sql, [$operation['backup_path']]));
    }

    public function check(string $database): void
    {
        $rows = $this->read('SELECT state_desc FROM sys.databases WHERE name = ?', [$database]);
        if (($rows[0]['state_desc'] ?? null) !== 'ONLINE') {
            throw new RuntimeException('Restored database is not online.');
        }
        $issues = $this->read('DBCC CHECKDB (' . Database::literal($database) . ') WITH NO_INFOMSGS, ALL_ERRORMSGS, TABLERESULTS', []);
        if ($issues !== []) {
            throw new RuntimeException('DBCC CHECKDB reported issues.');
        }
    }

    private static function moves(array $files): string
    {
        return implode(', ', array_map(static fn (array $file): string =>
            'MOVE ' . Database::literal($file['logical']) . ' TO ' . Database::literal($file['path']), $files));
    }

    private function execute(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT,
            $this->config->integer('BACKUP_QUERY_TIMEOUT_SECONDS', 3600, 30, 86400));
        $statement->execute($parameters);
        return $statement;
    }

    private function read(string $sql, array $parameters): array
    {
        $statement = $this->execute($sql, $parameters);
        $rows = [];
        do {
            if ($statement->columnCount() > 0) {
                array_push($rows, ...$statement->fetchAll());
            }
        } while ($statement->nextRowset());
        $statement->closeCursor();
        return $rows;
    }
}
