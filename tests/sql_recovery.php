<?php
declare(strict_types=1);

use DataResQ\{BackupPath, BackupRunner, BackupSchedule, Database, DatabaseCatalog, Logger, RestoreExecutor,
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
    $operation = static fn (array $file, string $destination, ?string $mode = null): array => [
        'id' => uuid(), 'database_name' => $source, 'backup_path' => $file['backup_path'], 'restore_target' => $destination,
        'restore_mode' => $mode, 'restore_backup_id' => $file['id'],
    ];
    $runRestore = static function (array $op) use ($restore): void {
        $plan = $restore->prepare($op);
        $restore->restore($op, $plan);
        $restore->check($op['restore_target'], $plan);
    };

    $sql->exec("ALTER DATABASE {$target} SET RECOVERY SIMPLE");
    $sql->exec("CREATE TABLE {$target}.dbo.Samples (id int PRIMARY KEY); INSERT {$target}.dbo.Samples VALUES (1)");
    $simple = $runBackup('base');
    verifyTest($simple['header']['recovery_model'] === 'SIMPLE', 'The full backup did not work in SIMPLE recovery.');
    $sql->exec("ALTER DATABASE {$target} SET RECOVERY FULL");
    $originalFiles = $sql->query("SELECT physical_name FROM sys.master_files WHERE database_id = DB_ID(N'{$source}') ORDER BY file_id")->fetchAll(PDO::FETCH_COLUMN);
    $catalog = new DatabaseCatalog($sql, $config);
    verifyTest($store->baselineAt($source, $catalog->recoveryIdentity($source)) === null,
        'The full backup taken in SIMPLE was incorrectly accepted as a log backup baseline.');
    // Age the prior job so a repeated schedule poll can enqueue the baseline immediately.
    $pdo->prepare('UPDATE dbo.operations SET created_at = DATEADD(MINUTE, -16, SYSUTCDATETIME()) WHERE id = ?')
        ->execute([$simple['operation_id']]);
    $schedule = new BackupSchedule($store, $catalog);
    $schedule->enqueueDue($config);
    $schedule->enqueueDue($config);
    $queued = $pdo->query("SELECT id, backup_path FROM dbo.operations WHERE operation_type = 'base' AND created_by IS NULL")->fetchAll();
    verifyTest(count($queued) === 1, 'The scheduler should reserve one baseline for a new database.');
    $paths[] = $queued[0]['backup_path'];
    verifyTest($runner->runOnce(), 'The scheduled baseline was not claimed.');
    $base = $store->verifiedBackups([$source])[0] ?? null;
    if ($base === null || strcasecmp($base['operation_id'], $queued[0]['id']) !== 0) {
        $backup->verify($queued[0]['backup_path'], $source, 'base');
        throw new RuntimeException('The baseline was not recorded.');
    }
    echo "PASS: Unified full backup works in SIMPLE and a new FULL baseline is scheduled once and verified\n";
    $copyOnly = $runBackup('backup');
    $legacy = $copyOnly['header'];
    unset($legacy['recovery_model']);
    $legacy += ['fork_point_lsn' => null, 'last_valid' => null, 'point_in_time' => true];
    $pdo->prepare('UPDATE dbo.backup_files SET media_header = ? WHERE id = ?')
        ->execute([json_encode($legacy, JSON_THROW_ON_ERROR), $copyOnly['id']]);
    $restore->recheck($copyOnly['id']);

    $sql->exec("INSERT {$target}.dbo.Samples VALUES (2)");
    $log = $runBackup('log_backup');
    verifyTest(str_ends_with($log['backup_path'], '.trn'), 'Transaction log backup did not produce .trn media.');
    try {
        $restore->prepare($operation($log, $source, 'existing'));
        throw new RuntimeException('A log backup was accepted as a standalone restore.');
    } catch (DomainException) {
        echo "PASS: Verified transaction log backup is recorded and full restores require .bak media\n";
    }

    $runRestore($operation($base, $copy));
    verifyTest((int) $sql->query('SELECT COUNT(*) FROM ' . Database::identifier($copy) . '.dbo.Samples')->fetchColumn() === 1,
        'Restore to new database did not preserve the full backup state.');
    $query = $pdo->prepare('SELECT status FROM dbo.operations WHERE id = ?');
    $oldRequest = $store->enqueueRestore($base, $source, $user, uuid(), uuid(), 'existing');
    $pdo->prepare('UPDATE dbo.operations SET restore_at = SYSUTCDATETIME() WHERE id = ?')->execute([$oldRequest]);
    verifyTest($runner->runOnce(), 'The legacy restore request was not claimed.');
    $query->execute([$oldRequest]);
    verifyTest($query->fetchColumn() === 'failed', 'The legacy request should fail before overwrite.');
    $query->closeCursor();
    verifyTest((int) $sql->query("SELECT COUNT(*) FROM {$target}.dbo.Samples")->fetchColumn() === 2,
        'The failed legacy request modified the source.');
    echo "PASS: Restore to a new database works and a queued specific-time request leaves the original database intact\n";

    $missingPath = $base['backup_path'] . '.test-missing';
    verifyTest(rename($base['backup_path'], $missingPath), 'Could not simulate a missing backup file.');
    $moved[] = $missingPath;
    try {
        $restore->prepare($operation($base, $source, 'existing'));
        throw new RuntimeException('The missing full backup passed preflight.');
    } catch (DomainException) {
        verifyTest((int) $sql->query("SELECT COUNT(*) FROM {$target}.dbo.Samples")->fetchColumn() === 2,
            'Failed preflight changed the existing database.');
        verifyTest($store->verifiedBackup($base['id']) === null, 'Unreadable media still appears as usable.');
    }
    verifyTest(rename($missingPath, $base['backup_path']), 'Could not return the full backup to its original path.');
    $restore->recheck($base['id']);
    verifyTest($store->verifiedBackup($base['id']) !== null, 'Verified media did not become available again.');

    $interrupt = new class ($restore) implements RestoreExecutor {
        public function __construct(private RestoreExecutor $delegate) {}
        public function prepare(array $operation): array { return $this->delegate->prepare($operation); }
        public function restore(array $operation, array $plan): void { $this->delegate->restore($operation, $plan); }
        public function check(string $database, array $plan): void { throw new RuntimeException('Simulated interruption before CHECKDB.'); }
    };
    $restoreId = $store->enqueueRestore($base, $source, $user, uuid(), uuid(), 'existing');
    $runner = new BackupRunner($store, $backup, $config, new Logger($config->root), $interrupt);
    verifyTest($runner->runOnce(), 'The interrupted restore test was not claimed.');
    $query->execute([$restoreId]);
    verifyTest($query->fetchColumn() === 'needs_review', 'An interrupted restore must require manual review.');
    $query->closeCursor();
    verifyTest($sql->query("SELECT user_access_desc FROM sys.databases WHERE name = N'{$source}'")->fetchColumn() === 'RESTRICTED_USER',
        'The unchecked restore was exposed to ordinary database users.');
    try {
        $store->enqueue($source, 'C:\\unused.bak', $user, uuid(), uuid());
        throw new RuntimeException('An unresolved overwrite did not reserve its database.');
    } catch (DomainException) {
        $sql->exec("ALTER DATABASE {$target} SET MULTI_USER");
        verifyTest($store->closeInterrupted($restoreId), 'Could not close the reviewed operation.');
    }
    echo "PASS: An overwrite interrupted before consistency checks leaves the database reserved and restricted\n";

    $pdo->prepare('UPDATE dbo.backup_files SET media_header = NULL, verified_at = DATEADD(DAY, -3, SYSUTCDATETIME()) WHERE id = ?')
        ->execute([$copyOnly['id']]);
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
    echo "PASS: Missing full media is blocked before overwrite and older copy-only media restores an offline database to its original filenames\n";
    $runBackup('base');
    $sql->exec("INSERT {$target}.dbo.Samples VALUES (3)");
    $runBackup('log_backup');
    echo "PASS: A fresh full backup allows transaction log backups after an overwrite\n";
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
