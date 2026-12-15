<?php
declare(strict_types=1);

namespace DataResQ;

use DomainException;
use PDO;
use PDOException;
use Throwable;

final class SqlOperationStore implements OperationStore
{
    public function __construct(private PDO $pdo) {}

    public function enqueue(string $database, string $path, string $userId, string $requestKey, string $id, string $type = 'base'): string
    {
        return $this->enqueueOperation($database, $path, $userId, $requestKey, $id, $type);
    }

    public function enqueueRestore(array $backup, string $target, string $userId, string $requestKey, string $id,
        ?string $mode = null): string
    {
        return $this->enqueueOperation($backup['database_name'], $backup['backup_path'], $userId, $requestKey,
            $id, 'restore', $target, $backup['id'], $mode);
    }

    public function enqueueScheduled(string $database, string $directory, string $type): void
    {
        $id = uuid();
        $this->enqueueOperation($database, BackupPath::forOperation($directory, $id, $type), null, uuid(), $id, $type);
    }

    private function enqueueOperation(string $database, string $path, ?string $userId, string $requestKey, string $id,
        string $type, ?string $target = null, ?string $backupId = null, ?string $mode = null): ?string
    {
        $this->pdo->beginTransaction();
        try {
            // Serialize reservations across source and destination roles, including scheduler submissions.
            $lock = $this->pdo->query("DECLARE @result int; EXEC @result = sys.sp_getapplock
                @Resource = 'DataResQ enqueue', @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 10000;
                IF @result < 0 THROW 50003, 'Could not reserve the operation queue.', 1;");
            Database::consume($lock);
            if ($userId !== null && ($existing = $this->byRequestKey($requestKey, $userId)) !== null) {
                $this->pdo->commit();
                return $existing;
            }
            $other = $target ?? $database;
            $statement = $this->pdo->prepare("SELECT TOP (1) 1 FROM dbo.operations WHERE
                (status IN ('queued', 'running', 'needs_review') AND (database_name IN (?, ?) OR restore_target IN (?, ?)))
                OR (? = 1 AND database_name = ? AND operation_type = ?
                    AND created_at > DATEADD(MINUTE, -15, SYSUTCDATETIME()))");
            $statement->execute([$database, $other, $database, $other, (int) ($userId === null), $database, $type]);
            $blocked = $statement->fetchColumn() !== false;
            $statement->closeCursor();
            if ($blocked) {
                if ($userId !== null) {
                    throw new DomainException('The source or restore target already has an active or unresolved operation. Check History.');
                }
                $this->pdo->commit();
                return null;
            }
            $statement = $this->pdo->prepare('INSERT INTO dbo.operations (id, request_key, database_name, backup_path,
                created_by, operation_type, restore_target, restore_backup_id, restore_mode)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $statement->execute([$id, $requestKey, $database, $path, $userId, $type, $target, $backupId, $mode]);
            $statement->closeCursor();
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($error instanceof PDOException && in_array((int) ($error->errorInfo[1] ?? 0), [2601, 2627], true)) {
                throw new DomainException('This request conflicts with an existing operation. Check History.');
            }
            throw $error;
        }
        return $id;
    }

    public function byRequestKey(string $key, string $userId): ?string
    {
        $statement = $this->pdo->prepare('SELECT id FROM dbo.operations WHERE request_key = ? AND created_by = ?');
        $statement->execute([$key, $userId]);
        $id = $statement->fetchColumn();
        $statement->closeCursor();
        return $id === false ? null : strtolower((string) $id);
    }

    public function verifiedBackup(string $id, bool $includeUnusable = false): ?array
    {
        $statement = $this->pdo->prepare('SELECT b.*, o.operation_type FROM dbo.backup_files b
            JOIN dbo.operations o ON o.id = b.operation_id WHERE b.id = ?' . ($includeUnusable ? '' : ' AND b.unusable_at IS NULL'));
        $statement->execute([$id]);
        $backup = $statement->fetch();
        $statement->closeCursor();
        return $backup === false ? null : self::decodeHeader($backup);
    }

    public function verifiedBackups(array $approved): array
    {
        if ($approved === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($approved), '?'));
        $statement = $this->pdo->prepare('SELECT b.*, o.operation_type FROM dbo.backup_files b JOIN dbo.operations o ON o.id = b.operation_id
            WHERE b.unusable_at IS NULL AND b.database_name IN (' . $placeholders . ') ORDER BY b.verified_at DESC, b.id');
        $statement->execute($approved);
        $rows = $statement->fetchAll();
        $statement->closeCursor();
        return array_map(self::decodeHeader(...), array_values(array_filter($rows, static fn (array $backup): bool =>
            in_array($backup['database_name'], $approved, true))));
    }

    public function baselineAt(string $database, array $identity): ?string
    {
        $statement = $this->pdo->prepare("SELECT b.verified_at, b.media_header FROM dbo.backup_files b
            JOIN dbo.operations o ON o.id = b.operation_id WHERE b.unusable_at IS NULL AND b.database_name = ?
            AND o.operation_type = 'base' ORDER BY b.verified_at DESC");
        $statement->execute([$database]);
        try {
            while ($row = $statement->fetch()) {
                $header = self::decodeHeader($row)['header'];
                // Existing regular full backups were only allowed in FULL recovery.
                if ($header !== null && ($header['recovery_model'] ?? 'FULL') === 'FULL'
                    && $header['family'] === ($identity['family'] ?? null)
                    && $header['fork'] === ($identity['fork'] ?? null)) {
                    return $row['verified_at'];
                }
            }
            return null;
        } finally {
            $statement->closeCursor();
        }
    }

    public function markMediaUnusable(string $id): void
    {
        $statement = $this->pdo->prepare('UPDATE dbo.backup_files SET unusable_at = SYSUTCDATETIME() WHERE id = ?');
        $statement->execute([$id]);
        $statement->closeCursor();
    }

    public function recordMediaRecheck(string $id, array $header): void
    {
        $statement = $this->pdo->prepare('UPDATE dbo.backup_files SET unusable_at = NULL, media_header = ? WHERE id = ?');
        $statement->execute([json_encode($header, JSON_THROW_ON_ERROR), $id]);
        $statement->closeCursor();
    }

    private static function decodeHeader(array $row): array
    {
        $row['header'] = $row['media_header'] === null ? null : json_decode($row['media_header'], true, flags: JSON_THROW_ON_ERROR);
        return $row;
    }

    public function heartbeat(): void
    {
        $this->pdo->exec('UPDATE dbo.worker_status SET last_seen_at = SYSUTCDATETIME() WHERE id = 1');
    }

    public function workerOnline(): bool
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM dbo.worker_status WHERE id = 1 AND last_seen_at >= DATEADD(SECOND, -20, SYSUTCDATETIME())');
        $online = (int) $statement->fetchColumn() === 1;
        $statement->closeCursor();
        return $online;
    }

    public function claim(): ?array
    {
        // One atomic update claims the next job. SQL locks prevent two workers claiming it.
        $statement = $this->pdo->query(";WITH next_job AS (
            SELECT TOP (1) * FROM dbo.operations WITH (UPDLOCK, READPAST, ROWLOCK)
            WHERE status = 'queued' ORDER BY created_at, id
        ) UPDATE next_job SET status = 'running', started_at = SYSUTCDATETIME(),
            message = CASE operation_type WHEN 'restore' THEN N'Restore worker is validating the backup and destination.'
                ELSE N'Backup started. Verification follows automatically.' END OUTPUT INSERTED.*;");
        $row = $statement->fetch();
        $statement->closeCursor();
        return $row === false ? null : $row;
    }

    public function succeed(array $operation): void
    {
        $this->pdo->beginTransaction();
        try {
            $isRestore = $operation['operation_type'] === 'restore';
            $message = $isRestore ? 'Restored database is online and DBCC CHECKDB passed.'
                : OperationFilter::TYPES[$operation['operation_type']] . ' completed and RESTORE VERIFYONLY passed.';
            $files = $isRestore ? json_encode($operation['restored_files'], JSON_THROW_ON_ERROR) : null;
            $statement = $this->pdo->prepare("UPDATE dbo.operations SET status = 'succeeded', finished_at = SYSUTCDATETIME(),
                message = ?, restored_files = ? WHERE id = ? AND status = 'running'");
            $statement->execute([$message, $files, $operation['id']]);
            $updated = $statement->rowCount();
            $statement->closeCursor();
            if ($updated !== 1) {
                throw new DomainException('The operation is no longer running.');
            }
            if (!$isRestore) {
                $statement = $this->pdo->prepare('INSERT INTO dbo.backup_files (id, operation_id, database_name, backup_path,
                    media_header) VALUES (?, ?, ?, ?, ?)');
                $statement->execute([uuid(), $operation['id'], $operation['database_name'], $operation['backup_path'],
                    json_encode($operation['media_header'], JSON_THROW_ON_ERROR)]);
                $statement->closeCursor();
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function fail(string $id, string $status, string $message, ?string $reference): void
    {
        if (!in_array($status, ['failed', 'needs_review'], true)) {
            throw new DomainException('Invalid failure status.');
        }
        $statement = $this->pdo->prepare("UPDATE dbo.operations SET status = ?, finished_at = SYSUTCDATETIME(),
            message = ?, error_reference = ? WHERE id = ? AND status = 'running'");
        $statement->execute([$status, $message, $reference, $id]);
        $statement->closeCursor();
    }

    public function matching(OperationFilter $filter, ?int $limit = null, int $offset = 0): iterable
    {
        $sql = "SELECT o.*, COALESCE(u.name, N'Backup schedule') AS user_name, b.id AS backup_file_id, b.unusable_at
            FROM dbo.operations o LEFT JOIN dbo.users u ON u.id = o.created_by
            LEFT JOIN dbo.backup_files b ON b.operation_id = o.id"
            . $filter->where . ' ORDER BY o.created_at DESC, o.id';
        if ($limit !== null) {
            $sql .= " OFFSET {$offset} ROWS FETCH NEXT {$limit} ROWS ONLY";
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($filter->parameters);
        try {
            while (($row = $statement->fetch()) !== false) {
                yield $row;
            }
        } finally {
            $statement->closeCursor();
        }
    }

    public function verifiedCount(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM dbo.backup_files WHERE unusable_at IS NULL');
        $count = (int) $statement->fetchColumn();
        $statement->closeCursor();
        return $count;
    }

    public function summary(OperationFilter $filter): array
    {
        $statement = $this->pdo->prepare('SELECT o.status, COUNT(*) AS total FROM dbo.operations o'
            . $filter->where . ' GROUP BY o.status');
        $statement->execute($filter->parameters);
        $totals = array_fill_keys(OperationFilter::STATUSES, 0);
        foreach ($statement->fetchAll() as $row) {
            $totals[$row['status']] = (int) $row['total'];
        }
        $statement->closeCursor();
        return $totals;
    }

    public function closeInterrupted(string $id): bool
    {
        $statement = $this->pdo->prepare("UPDATE dbo.operations SET status = 'failed', finished_at = SYSUTCDATETIME(),
            message = N'Closed manually after checking SQL Server and any resulting files. No automatic retry.'
            OUTPUT INSERTED.id WHERE id = ? AND status IN ('running', 'needs_review')");
        $statement->execute([$id]);
        $updated = $statement->fetchColumn() !== false;
        $statement->closeCursor();
        return $updated;
    }
}
