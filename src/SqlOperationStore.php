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

    public function enqueue(string $database, string $path, string $userId, string $requestKey, string $id): string
    {
        return $this->enqueueOperation($database, $path, $userId, $requestKey, $id, 'backup', null, null);
    }

    public function enqueueRestore(array $backup, string $target, string $userId, string $requestKey, string $id): string
    {
        return $this->enqueueOperation($backup['database_name'], $backup['backup_path'], $userId, $requestKey,
            $id, 'restore', $target, $backup['id']);
    }

    private function enqueueOperation(string $database, string $path, string $userId, string $requestKey, string $id,
        string $type, ?string $target, ?string $backupId): string
    {
        $existing = $this->byRequestKey($requestKey, $userId, $type);
        if ($existing !== null) {
            return $existing;
        }
        try {
            $statement = $this->pdo->prepare('INSERT INTO dbo.operations (id, request_key, database_name, backup_path,
                created_by, operation_type, restore_target, restore_backup_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $statement->execute([$id, $requestKey, $database, $path, $userId, $type, $target, $backupId]);
            $statement->closeCursor();
        } catch (PDOException $error) {
            if (in_array((int) ($error->errorInfo[1] ?? 0), [2601, 2627], true)) {
                $existing = $this->byRequestKey($requestKey, $userId, $type);
                if ($existing !== null) {
                    return $existing;
                }
                throw new DomainException('The source or restore target already has an active or unresolved operation, or the request was already used. Check History.');
            }
            throw $error;
        }
        return $id;
    }

    public function byRequestKey(string $key, string $userId, string $type): ?string
    {
        $statement = $this->pdo->prepare('SELECT id FROM dbo.operations WHERE request_key = ? AND created_by = ? AND operation_type = ?');
        $statement->execute([$key, $userId, $type]);
        $id = $statement->fetchColumn();
        $statement->closeCursor();
        return $id === false ? null : strtolower((string) $id);
    }

    public function verifiedBackup(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM dbo.backup_files WHERE id = ?');
        $statement->execute([$id]);
        $backup = $statement->fetch();
        $statement->closeCursor();
        return $backup === false ? null : $backup;
    }

    public function verifiedBackups(array $approved): array
    {
        $statement = $this->pdo->query('SELECT * FROM dbo.backup_files ORDER BY verified_at DESC, id');
        $rows = $statement->fetchAll();
        $statement->closeCursor();
        return array_values(array_filter($rows, static fn (array $backup): bool =>
            in_array($backup['database_name'], $approved, true)));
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
                : 'Full backup completed and RESTORE VERIFYONLY passed.';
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
                $statement = $this->pdo->prepare('INSERT INTO dbo.backup_files (id, operation_id, database_name, backup_path) VALUES (?, ?, ?, ?)');
                $statement->execute([uuid(), $operation['id'], $operation['database_name'], $operation['backup_path']]);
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
        $sql = 'SELECT o.*, u.name AS user_name FROM dbo.operations o JOIN dbo.users u ON u.id = o.created_by'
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
        $statement = $this->pdo->query('SELECT COUNT(*) FROM dbo.backup_files');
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
