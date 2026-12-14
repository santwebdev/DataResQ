<?php
declare(strict_types=1);

use DataResQ\{BackupPath, BackupRunner, BackupSchedule, Database, DatabaseCatalog, Logger, RecoveryPlan, RestoreExecutor,
    SqlOperationStore, SqlServerBackupExecutor, SqlServerRestoreExecutor};

$config = require dirname(__DIR__) . '/src/bootstrap.php';
if (($argv[1] ?? '') !== '--run') {
    exit("Run with --run on a local development SQL Server to create and remove disposable test databases.\n");
}

function verifyTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$connection = new Database($config);
$sql = $connection->connect('master', true);
$server = $sql->query("SELECT CONVERT(nvarchar(128), SERVERPROPERTY('MachineName'))")->fetchColumn();
verifyTest(is_string($server) && strcasecmp($server, gethostname()) === 0, 'Use a local SQL Server.');
$suffix = bin2hex(random_bytes(5));
$source = 'DataResQ_TestSource_' . $suffix;
$metadata = 'DataResQ_TestMeta_' . $suffix;
$copy = 'DataResQ_TestCopy_' . $suffix;
$target = Database::identifier($source);
$paths = [];
$moved = [];
$directories = $config->get('BACKUP_DIRECTORY');
$config = $config->withWorkspace([$source], $directories, 'UTC', [$source]);

try {
    foreach ([$source, $metadata] as $name) {
        $sql->exec('CREATE DATABASE ' . Database::identifier($name));
    }
    $pdo = $connection->connect($metadata);
    foreach (['schema.sql', 'milestone2.sql', 'recovery.sql', 'recovery.sql'] as $migration) {
        foreach (preg_split('/^GO\s*$/mi', file_get_contents($config->root . '/database/' . $migration)) as $batch) {
            if (trim($batch) !== '') {
                $pdo->exec($batch);
            }
        }
    }
    $user = uuid();
    $pdo->prepare('INSERT dbo.users (id, name, email, password_hash) VALUES (?, ?, ?, ?)')
        ->execute([$user, 'Recovery test', 'recovery-test@example.invalid', 'fixture']);
    $store = new SqlOperationStore($pdo);
    $backup = new SqlServerBackupExecutor($sql, $config, $store);
    $restore = new SqlServerRestoreExecutor($sql, $config, $store);
    $runner = new BackupRunner($store, $backup, $config, new Logger($config->root), $restore);
    $runBackup = static function (string $type) use ($store, $backup, $runner, $source, $user, $directories, &$paths): array {
        $id = uuid();
        $path = BackupPath::forOperation($directories, $id, $type);
        $paths[] = $path;
        $store->enqueue($source, $path, $user, uuid(), $id, $type);
        verifyTest($runner->runOnce(), 'The backup was not claimed.');
        foreach ($store->verifiedBackups([$source]) as $file) {
            if (strcasecmp($file['operation_id'], $id) === 0) {
                return $file;
            }
        }
        // Re-run the preflight and header read directly to surface any SQL error on disposable media.
        $backup->assertTarget($source, $type);
        $backup->verify($path, $source, $type);
        throw new RuntimeException("Backup job {$id} did not record verified media.");
    };
    $operation = static fn (array $file, string $destination, ?string $mode = null, ?string $time = null): array => [
        'id' => uuid(), 'database_name' => $source, 'backup_path' => $file['backup_path'], 'restore_target' => $destination,
        'restore_mode' => $mode, 'restore_backup_id' => $file['id'], 'restore_at' => $time,
    ];
    $runRestore = static function (array $op) use ($restore): void {
        $plan = $restore->prepare($op);
        $restore->restore($op, $plan);
        $restore->check($op['restore_target'], $plan);
    };

    $sql->exec("ALTER DATABASE {$target} SET RECOVERY FULL");
    $sql->exec("CREATE TABLE {$target}.dbo.Samples (id int PRIMARY KEY); INSERT {$target}.dbo.Samples VALUES (1)");
    $originalFiles = $sql->query("SELECT physical_name FROM sys.master_files WHERE database_id = DB_ID(N'{$source}') ORDER BY file_id")->fetchAll(PDO::FETCH_COLUMN);
    $schedule = new BackupSchedule($store, new DatabaseCatalog($sql, $config));
    $schedule->enqueueDue($config);
    $schedule->enqueueDue($config);
    $queued = $pdo->query("SELECT id, backup_path FROM dbo.operations WHERE operation_type = 'base' AND created_by IS NULL")->fetchAll();
    verifyTest(count($queued) === 1, 'The scheduler should reserve one baseline for a new database.');
    $paths[] = $queued[0]['backup_path'];
    verifyTest($runner->runOnce(), 'The scheduled baseline was not claimed.');
    $base = $store->verifiedBackups([$source])[0] ?? null;
    if ($base === null) {
        $backup->verify($queued[0]['backup_path'], $source, 'base');
        throw new RuntimeException('The baseline was not recorded.');
    }
    echo "PASS: Migration reruns and a scheduled full backup is queued once and verified\n";
    $copyOnly = $runBackup('backup');

    $sql->exec("INSERT {$target}.dbo.Samples VALUES (2)");
    $runBackup('log_backup');
    $sql->exec("WAITFOR DELAY '00:00:01.100'; INSERT {$target}.dbo.Samples VALUES (3)");
    $stop = $sql->query('SELECT CONVERT(varchar(23), SYSUTCDATETIME(), 121)')->fetchColumn();
    $sql->exec("WAITFOR DELAY '00:00:01.100'; INSERT {$target}.dbo.Samples VALUES (4)");
    $log = $runBackup('log_backup');
    $sequence = RecoveryPlan::at($store->verifiedBackups([$source]), $stop);
    verifyTest(count($sequence) === 3, 'The restore should require both logs.');

    $runRestore($operation($base, $copy));
    verifyTest((int) $sql->query('SELECT COUNT(*) FROM ' . Database::identifier($copy) . '.dbo.Samples')->fetchColumn() === 1,
        'Restore to new database did not preserve the full backup state.');
    $point = $operation($base, $source, 'existing', $stop);
    $runRestore($point);
    $restored = array_map(intval(...), $sql->query("SELECT id FROM {$target}.dbo.Samples ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    verifyTest($restored === [1, 2, 3], 'Point-in-time restore returned rows ' . implode(', ', $restored) . ' for ' . $stop . '.');
    echo "PASS: Two logs restore the existing database to the requested time; restore to new database still works\n";

    $missingPath = $log['backup_path'] . '.test-missing';
    verifyTest(rename($log['backup_path'], $missingPath), 'Could not simulate a missing backup file.');
    $moved[] = $missingPath;
    try {
        $restore->prepare($point);
        throw new RuntimeException('The missing log file passed preflight.');
    } catch (DomainException) {
        verifyTest((int) $sql->query("SELECT COUNT(*) FROM {$target}.dbo.Samples")->fetchColumn() === 3,
            'Failed preflight changed the existing database.');
        verifyTest($store->verifiedBackup($log['id']) === null, 'Unreadable media still appears as usable.');
    }
    verifyTest(rename($missingPath, $log['backup_path']), 'Could not return the log file to its original path.');
    $restore->recheck($log['id']);
    verifyTest($store->verifiedBackup($log['id']) !== null, 'Verified media did not become available again.');

    $interrupt = new class ($restore) implements RestoreExecutor {
        public function __construct(private RestoreExecutor $delegate) {}
        public function prepare(array $operation): array { return $this->delegate->prepare($operation); }
        public function restore(array $operation, array $plan): void
        {
            $plan['logs'][array_key_last($plan['logs'])] .= '.test-interrupted';
            $this->delegate->restore($operation, $plan);
        }
        public function check(string $database, array $plan): void { $this->delegate->check($database, $plan); }
    };
    $restoreId = $store->enqueueRestore($base, $source, $user, uuid(), uuid(), 'existing', $stop);
    $runner = new BackupRunner($store, $backup, $config, new Logger($config->root), $interrupt);
    verifyTest($runner->runOnce(), 'The interrupted restore test was not claimed.');
    $query = $pdo->prepare('SELECT status FROM dbo.operations WHERE id = ?');
    $query->execute([$restoreId]);
    verifyTest($query->fetchColumn() === 'needs_review', 'An interrupted restore must require manual review.');
    $query->closeCursor();
    verifyTest($sql->query("SELECT state_desc FROM sys.databases WHERE name = N'{$source}'")->fetchColumn() === 'RESTORING',
        'The incomplete recovery was exposed as a usable database.');
    try {
        $store->enqueue($source, 'C:\\unused.bak', $user, uuid(), uuid());
        throw new RuntimeException('An unresolved overwrite did not reserve its database.');
    } catch (DomainException) {
        $sql->exec("RESTORE DATABASE {$target} WITH RECOVERY");
        verifyTest($store->closeInterrupted($restoreId), 'Could not close the reviewed operation.');
    }
    echo "PASS: Interrupted log replay leaves the database reserved and the operation in needs_review\n";

    $pdo->prepare('UPDATE dbo.backup_files SET media_header = NULL WHERE id = ?')->execute([$copyOnly['id']]);
    $sql->exec("ALTER DATABASE {$target} SET OFFLINE WITH ROLLBACK IMMEDIATE");
    $restoreId = $store->enqueueRestore($copyOnly, $source, $user, uuid(), uuid(), 'existing');
    $runner = new BackupRunner($store, $backup, $config, new Logger($config->root), $restore);
    verifyTest($runner->runOnce(), 'The offline overwrite was not claimed.');
    $query->execute([$restoreId]);
    verifyTest($query->fetchColumn() === 'succeeded', 'The offline overwrite did not pass the worker checks.');
    $query->closeCursor();
    verifyTest((int) $sql->query("SELECT COUNT(*) FROM {$target}.dbo.Samples")->fetchColumn() === 1,
        'Full-only overwrite did not restore the original sample.');
    verifyTest($originalFiles === $sql->query("SELECT physical_name FROM sys.master_files WHERE database_id = DB_ID(N'{$source}') ORDER BY file_id")
        ->fetchAll(PDO::FETCH_COLUMN), 'An in-place restore changed the physical filenames.');
    echo "PASS: A missing log is rejected before overwrite and a pre-upgrade full backup restores an offline database to its original filenames\n";
    $newBase = $runBackup('base');
    $sql->exec("WAITFOR DELAY '00:00:01.100'; INSERT {$target}.dbo.Samples VALUES (5)");
    $stop = $sql->query('SELECT CONVERT(varchar(23), SYSUTCDATETIME(), 121)')->fetchColumn();
    $sql->exec("WAITFOR DELAY '00:00:01.100'; INSERT {$target}.dbo.Samples VALUES (6)");
    $runBackup('log_backup');
    verifyTest(count(RecoveryPlan::at($store->verifiedBackups([$source]), $stop, $newBase['id'])) === 2,
        'The next full backup did not establish continuity on the new recovery fork.');
    echo "PASS: New verified backups provide a recovery window after an overwrite\n";
} finally {
    unset($schedule, $runner, $restore, $backup, $store, $pdo, $runBackup, $runRestore, $query);
    foreach ([$copy, $source, $metadata] as $name) {
        $identifier = Database::identifier($name);
        $sql->exec("IF EXISTS (SELECT 1 FROM sys.databases WHERE name = N'{$name}' AND state_desc = 'ONLINE')
            ALTER DATABASE {$identifier} SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE IF EXISTS {$identifier}");
    }
    foreach (array_merge($paths, $moved) as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
