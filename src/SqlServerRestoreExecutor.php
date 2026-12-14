<?php
declare(strict_types=1);

namespace DataResQ;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use PDOException;
use RuntimeException;

final class SqlServerRestoreExecutor implements RestoreExecutor
{
    private readonly SqlBackupMedia $media;

    public function __construct(private PDO $pdo, private Config $config, private SqlOperationStore $store)
    {
        $this->media = new SqlBackupMedia($pdo, $config);
    }

    public function prepare(array $operation): array
    {
        $source = $operation['database_name'];
        $target = $operation['restore_target'];
        if (!DatabaseCatalog::permitted($source, $this->config->approvedDatabases(), $this->config->get('DB_DATABASE'))) {
            throw new DomainException('The source database is no longer approved for restores.');
        }
        $existing = ($operation['restore_mode'] ?? null) === 'existing';
        $catalog = new DatabaseCatalog($this->pdo, $this->config);
        if ($existing) {
            if ($target !== $source) {
                throw new DomainException('An overwrite must target the original approved database.');
            }
            $database = $catalog->requireExistingRestoreTarget($target);
            $identity = $catalog->recoveryIdentity($target);
        } else {
            $catalog->requireNewRestoreTarget($target, $source);
        }

        $backup = $this->store->verifiedBackup($operation['restore_backup_id']);
        if ($backup === null || $backup['database_name'] !== $source || $backup['backup_path'] !== $operation['backup_path']
            || $backup['operation_type'] === 'log_backup') {
            throw new DomainException('The requested full backup is unavailable.');
        }

        $header = $this->validateMedia($backup);
        $rows = $this->media->read('RESTORE FILELISTONLY FROM DISK = ? WITH FILE = 1', [$backup['backup_path']]);
        if (!$existing) {
            $directories = $this->media->read("SELECT CAST(SERVERPROPERTY('InstanceDefaultDataPath') AS NVARCHAR(400)) AS data_directory,
                CAST(SERVERPROPERTY('InstanceDefaultLogPath') AS NVARCHAR(400)) AS log_directory", [])[0];
            $files = self::mapFiles($rows, (string) $directories['data_directory'], (string) $directories['log_directory'], $operation['id']);
            $this->media->verify($backup['backup_path'], ', ' . self::moves($files));
            return ['files' => $files];
        }

        $family = $identity['family'] ?? null;
        $current = $this->media->read('SELECT file_id, type, physical_name, file_guid FROM sys.master_files WHERE database_id = ?',
            [$identity['database_id'] ?? 0]);
        $files = self::existingFiles($rows, $current);
        $primary = array_column($current, 'file_guid', 'file_id')[1] ?? null;
        $backupPrimary = array_column($rows, 'UniqueId', 'FileId')[1] ?? null;
        $samePrimary = $primary !== null && $backupPrimary !== null && strcasecmp($primary, $backupPrimary) === 0;
        if (($family !== null && $family !== $header['family'])
            || ($family === null && ($database['state_desc'] === 'ONLINE' || !$samePrimary))) {
            throw new DomainException('The backup and existing database have different or unknown database identities.');
        }
        $identity['family'] = $header['family'];
        $identity['primary_file'] = $samePrimary ? $primary : null;
        $logs = [];
        $stopAt = null;
        if ($operation['restore_at'] !== null) {
            $utc = (new DateTimeImmutable($operation['restore_at'], new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
            $stopAt = $this->media->stopAt($utc);
            $sequence = RecoveryPlan::at($this->store->verifiedBackups([$source]), $utc, $backup['id']);
            foreach (array_slice($sequence, 1) as $log) {
                $this->validateMedia($log);
                $logFiles = $this->media->read('RESTORE FILELISTONLY FROM DISK = ? WITH FILE = 1', [$log['backup_path']]);
                self::existingFiles($logFiles, $current, false);
                $logs[] = $log['backup_path'];
            }
        }
        return ['files' => $files, 'identity' => $identity, 'database' => $database, 'logs' => $logs, 'stop_at' => $stopAt];
    }

    private function validateMedia(array $backup): array
    {
        try {
            $path = $backup['backup_path'];
            if (!self::matchesBackupPath($path, $backup['operation_id'], $backup['operation_type'])) {
                throw new DomainException('The backup file does not match its recorded operation.');
            }
            $header = $this->media->header($path, $backup['database_name'], $backup['operation_type']);
            if ($backup['header'] !== null && $header !== $backup['header']) {
                throw new DomainException('The backup file does not match its recorded header.');
            }
            $this->media->verify($path);
            return $header;
        } catch (DomainException $error) {
            $this->store->markMediaUnusable($backup['id']);
            throw $error;
        } catch (PDOException $error) {
            foreach ($error->errorInfo ?? [] as $code) {
                if (in_array((int) $code, [3183, 3201, 3241, 3242, 3266, 3271], true)) {
                    $this->store->markMediaUnusable($backup['id']);
                    throw new DomainException('Required backup ' . strtolower($backup['id'])
                        . ' is missing or unreadable. Check History and the backup folder.', previous: $error);
                }
            }
            throw $error;
        }
    }

    public function recheck(string $backupId): void
    {
        $backup = $this->store->verifiedBackup($backupId, true);
        if ($backup === null || !DatabaseCatalog::permitted($backup['database_name'], $this->config->approvedDatabases(),
            $this->config->get('DB_DATABASE'))) {
            throw new DomainException('Choose a recorded backup from an approved database.');
        }
        $this->store->recordMediaRecheck($backupId, $this->validateMedia($backup));
    }

    private static function matchesBackupPath(string $path, string $operationId, string $type): bool
    {
        $separator = strrpos($path, '\\');
        return $separator !== false && Security::uuidValid($operationId)
            && BackupPath::forOperation(substr($path, 0, $separator + 1), $operationId, $type) === $path;
    }

    public static function existingFiles(array $rows, array $current, bool $requirePresent = true): array
    {
        $current = array_column($current, null, 'file_id');
        $files = [];
        $types = ['D' => 0, 'L' => 1, 'S' => 2, 'F' => 4];
        foreach ($rows as $row) {
            $id = (int) $row['FileId'];
            $file = $current[$id] ?? null;
            if ($file === null || isset($files[$id]) || !isset($types[$row['Type']]) || $types[$row['Type']] !== (int) $file['type']
                || ($requirePresent && empty($row['IsPresent'])) || $row['LogicalName'] === '' || $file['physical_name'] === ''
                || (isset($row['UniqueId'], $file['file_guid']) && strcasecmp($row['UniqueId'], $file['file_guid']) !== 0)
                || (!$requirePresent && isset($row['DropLSN']) && trim((string) $row['DropLSN'], '0') !== '')) {
                throw new DomainException('The backup file layout is incompatible with the existing database paths.');
            }
            $files[$id] = ['logical' => $row['LogicalName'], 'path' => $file['physical_name'], 'id' => $id];
        }
        if ($files === [] || count($files) !== count($current)) {
            throw new DomainException('The backup file layout is incompatible with the existing database paths.');
        }
        return array_values($files);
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

    public function restore(array $operation, array $plan): void
    {
        $target = $operation['restore_target'];
        if (isset($plan['identity'])) {
            $this->overwrite($operation, $plan);
            return;
        }
        $sql = 'IF DB_ID(' . Database::literal($target) . ") IS NOT NULL
            THROW 50002, 'The restore target already exists.', 1;
            RESTORE DATABASE " . Database::identifier($target)
            . ' FROM DISK = ? WITH FILE = 1, RECOVERY, CHECKSUM, STOP_ON_ERROR, ' . self::moves($plan['files']);
        Database::consume($this->media->execute($sql, [$operation['backup_path']]));
    }

    private function overwrite(array $operation, array $plan): void
    {
        $target = Database::identifier($operation['restore_target']);
        $identity = $plan['identity'];
        $sql = 'DECLARE @id int = DB_ID(' . Database::literal($operation['restore_target']) . '), @family uniqueidentifier;
            SELECT @family = family_guid FROM sys.database_recovery_status WHERE database_id = @id;
            IF @id IS NULL OR @id <> ' . (int) $identity['database_id'] . '
                OR (@family IS NOT NULL AND @family <> ' . Database::literal($identity['family']) . ')
                OR (SELECT COUNT(*) FROM sys.master_files WHERE database_id = @id) <> ' . count($plan['files']);
        $sql .= $identity['primary_file'] === null ? ' OR @family IS NULL' :
            " OR (@family IS NULL AND (NOT EXISTS (SELECT 1 FROM sys.databases WHERE database_id = @id
                AND state_desc IN ('OFFLINE', 'SUSPECT', 'RECOVERY_PENDING')) OR NOT EXISTS
                (SELECT 1 FROM sys.master_files WHERE database_id = @id AND file_id = 1 AND file_guid = "
            . Database::literal($identity['primary_file']) . ')))';
        foreach ($plan['files'] as $file) {
            $sql .= ' OR NOT EXISTS (SELECT 1 FROM sys.master_files WHERE database_id = @id AND file_id = '
                . $file['id'] . ' AND physical_name = ' . Database::literal($file['path']) . ')';
        }
        $sql .= " THROW 50004, 'The overwrite target changed after validation.', 1;
            IF EXISTS (SELECT 1 FROM sys.databases WHERE database_id = @id AND state_desc = 'ONLINE')
                ALTER DATABASE " . $target . ' SET SINGLE_USER WITH ROLLBACK IMMEDIATE;';
        $logs = $plan['logs'];
        $initial = $logs === [] ? 'RECOVERY, RESTRICTED_USER' : 'NORECOVERY';
        $sql .= ' RESTORE DATABASE ' . $target . ' FROM DISK = ? WITH FILE = 1, REPLACE, CHECKSUM, STOP_ON_ERROR, '
            . $initial . ', ' . self::moves($plan['files']);
        Database::consume($this->media->execute($sql, [$operation['backup_path']]));
        foreach ($logs as $index => $path) {
            $finish = $index === array_key_last($logs) ? 'RECOVERY, RESTRICTED_USER' : 'NORECOVERY';
            Database::consume($this->media->execute('RESTORE LOG ' . $target
                . ' FROM DISK = ? WITH FILE = 1, CHECKSUM, STOP_ON_ERROR, ' . $finish . ', STOPAT = '
                . Database::literal($plan['stop_at']), [$path]));
        }
    }

    public function check(string $database, array $plan): void
    {
        $rows = $this->media->read('SELECT state_desc FROM sys.databases WHERE name = ?', [$database]);
        if (($rows[0]['state_desc'] ?? null) !== 'ONLINE') {
            throw new RuntimeException('Restored database is not online.');
        }
        $issues = $this->media->read('DBCC CHECKDB (' . Database::literal($database) . ') WITH NO_INFOMSGS, ALL_ERRORMSGS, TABLERESULTS', []);
        if ($issues !== []) {
            throw new RuntimeException('DBCC CHECKDB reported issues.');
        }
        if (isset($plan['database'])) {
            $access = match ($plan['database']['user_access_desc']) {
                'RESTRICTED_USER' => 'RESTRICTED_USER',
                'SINGLE_USER' => 'SINGLE_USER',
                default => 'MULTI_USER',
            };
            Database::consume($this->media->execute('ALTER DATABASE ' . Database::identifier($database) . ' SET ' . $access, []));
        }
    }

    private static function moves(array $files): string
    {
        return implode(', ', array_map(static fn (array $file): string =>
            'MOVE ' . Database::literal($file['logical']) . ' TO ' . Database::literal($file['path']), $files));
    }

}
