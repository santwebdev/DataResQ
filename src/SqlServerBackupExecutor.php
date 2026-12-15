<?php
declare(strict_types=1);

namespace DataResQ;

use DomainException;
use PDO;

final class SqlServerBackupExecutor implements BackupExecutor
{
    private readonly SqlBackupMedia $media;

    public function __construct(private PDO $pdo, private Config $config, private SqlOperationStore $store)
    {
        $this->media = new SqlBackupMedia($pdo, $config);
    }

    public function assertTarget(string $database, string $type): void
    {
        $catalog = new DatabaseCatalog($this->pdo, $this->config);
        $row = $catalog->requireBackupTarget($database);
        if ($type === 'log_backup' && $row['recovery_model_desc'] !== 'FULL') {
            throw new DomainException('Transaction log protection requires the FULL recovery model.');
        }
        if ($type === 'log_backup' && $this->store->baselineAt($database, $catalog->recoveryIdentity($database)) === null) {
            throw new DomainException('Create a verified full backup with the database in FULL recovery first.');
        }
    }

    public function backup(string $database, string $path, string $type): void
    {
        $kind = $type === 'log_backup' ? 'LOG' : 'DATABASE';
        $copyOnly = $type === 'backup' ? 'COPY_ONLY, ' : ''; // Honor copy-only requests already in the queue.
        Database::consume($this->media->execute('BACKUP ' . $kind . ' ' . Database::identifier($database)
            . ' TO DISK = ? WITH ' . $copyOnly . 'CHECKSUM, STOP_ON_ERROR, NOFORMAT, NOINIT', [$path]));
    }

    public function verify(string $path, string $database, string $type): array
    {
        $this->media->verify($path);
        return $this->media->header($path, $database, $type);
    }
}
