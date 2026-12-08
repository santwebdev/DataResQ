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
        $existing = $this->byRequestKey($requestKey, $userId);
        if ($existing !== null) {
            return $existing;
        }
        try {
            $statement = $this->pdo->prepare('INSERT INTO dbo.operations (id, request_key, database_name, backup_path, created_by) VALUES (?, ?, ?, ?, ?)');
            $statement->execute([$id, $requestKey, $database, $path, $userId]);
            $statement->closeCursor();
        } catch (PDOException $error) {
            if (in_array((int) ($error->errorInfo[1] ?? 0), [2601, 2627], true)) {
                $existing = $this->byRequestKey($requestKey, $userId);
                if ($existing !== null) {
                    return $existing;
                }
                throw new DomainException('This database already has a queued, running, or unresolved operation. Check History first.');
            }
            throw $error;
        }
        return $id;
    }

    private function byRequestKey(string $key, string $userId): ?string
    {
        $statement = $this->pdo->prepare('SELECT id FROM dbo.operations WHERE request_key = ? AND created_by = ?');
        $statement->execute([$key, $userId]);
        $id = $statement->fetchColumn();
        $statement->closeCursor();
        return $id === false ? null : (string) $id;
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
            message = N'Backup started. Verification follows automatically.' OUTPUT INSERTED.*;");
        $row = $statement->fetch();
        $statement->closeCursor();
        return $row === false ? null : $row;
    }

    public function succeed(array $operation): void
    {
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare('INSERT INTO dbo.backup_files (id, operation_id, database_name, backup_path) VALUES (?, ?, ?, ?)');
            $statement->execute([uuid(), $operation['id'], $operation['database_name'], $operation['backup_path']]);
            $statement->closeCursor();
            $statement = $this->pdo->prepare("UPDATE dbo.operations SET status = 'succeeded', finished_at = SYSUTCDATETIME(),
                message = N'Full backup completed and RESTORE VERIFYONLY passed.' WHERE id = ? AND status = 'running'");
            $statement->execute([$operation['id']]);
            $statement->closeCursor();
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

    public function recent(string $status = '', int $limit = 50): array
    {
        if (!in_array($status, ['', 'queued', 'running', 'succeeded', 'failed', 'needs_review'], true)) {
            throw new DomainException('Choose a valid operation status.');
        }
        $limit = max(1, min(100, $limit));
        $sql = "SELECT TOP ({$limit}) o.*, u.name AS user_name FROM dbo.operations o JOIN dbo.users u ON u.id = o.created_by";
        $sql .= $status === '' ? '' : ' WHERE o.status = ?';
        $statement = $this->pdo->prepare($sql . ' ORDER BY o.created_at DESC, o.id');
        $statement->execute($status === '' ? [] : [$status]);
        $rows = $statement->fetchAll();
        $statement->closeCursor();
        return $rows;
    }

    public function summary(): array
    {
        $statement = $this->pdo->query('SELECT status, COUNT(*) AS total FROM dbo.operations GROUP BY status');
        $totals = array_fill_keys(['queued', 'running', 'succeeded', 'failed', 'needs_review'], 0);
        foreach ($statement->fetchAll() as $row) {
            $totals[$row['status']] = (int) $row['total'];
        }
        $statement->closeCursor();
        return $totals;
    }

    public function closeInterrupted(string $id): bool
    {
        $statement = $this->pdo->prepare("UPDATE dbo.operations SET status = 'failed', finished_at = SYSUTCDATETIME(),
            message = N'Closed manually after checking SQL Server and any backup file. Not automatically retried.'
            OUTPUT INSERTED.id WHERE id = ? AND status IN ('running', 'needs_review')");
        $statement->execute([$id]);
        $updated = $statement->fetchColumn() !== false;
        $statement->closeCursor();
        return $updated;
    }
}
