<?php
declare(strict_types=1);

use DataResQ\{BackupExecutor, BackupPath, BackupRunner, Config, Database, DatabaseCatalog, Logger, OperationFilter, OperationReport, OperationStore, RecoveryPlan, RestoreExecutor, Security, SqlServerRestoreExecutor};

require dirname(__DIR__) . '/src/bootstrap.php';

$passed = 0;
$failed = 0;
$temporary = sys_get_temp_dir() . '/dataresq-tests-' . bin2hex(random_bytes(8));
mkdir($temporary . '/storage', 0700, true);

function check(bool $value, string $message = 'Assertion failed'): void
{
    if (!$value) throw new RuntimeException($message);
}

function expectException(callable $callback): void
{
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException('Expected an exception.');
}

function test(string $name, callable $callback): void
{
    global $passed, $failed;
    try {
        $callback();
        $passed++;
        echo "PASS {$name}\n";
    } catch (Throwable $error) {
        $failed++;
        echo "FAIL {$name}: {$error->getMessage()}\n";
    }
}

final class MemoryStore implements OperationStore
{
    public array $events = [];
    public ?array $failure = null;
    public bool $completed = false;
    public bool $completionFails = false;
    public function __construct(public ?array $operation) {}
    public function heartbeat(): void { $this->events[] = 'heartbeat'; }
    public function claim(): ?array { $this->events[] = 'claim'; $value = $this->operation; $this->operation = null; return $value; }
    public function succeed(array $operation): void
    {
        $this->events[] = 'complete';
        if ($this->completionFails) throw new RuntimeException('metadata unavailable');
        $this->completed = true;
    }
    public function fail(string $id, string $status, string $message, ?string $reference): void
    {
        $this->events[] = 'fail';
        $this->failure = compact('id', 'status', 'message', 'reference');
    }
}

final class TestExecutor implements BackupExecutor
{
    public array $events = [];
    public function __construct(private string $failurePoint = '') {}
    public function assertTarget(string $database, string $type): void
    {
        $this->events[] = 'validate';
        if ($this->failurePoint === 'target') throw new DomainException('Database access was revoked.');
    }
    public function backup(string $database, string $path, string $type): void
    {
        $this->events[] = 'backup';
        if ($this->failurePoint === 'backup') throw new RuntimeException('Connection lost while backing up; secret=not-for-logs');
    }
    public function verify(string $path, string $database, string $type): array
    {
        $this->events[] = 'verify';
        if ($this->failurePoint === 'verify') throw new RuntimeException('Backup checksum failed.');
        return [];
    }
}

function scenario(string $failurePoint = '', bool $badPath = false, bool $completionFails = false): array
{
    global $temporary;
    $id = uuid();
    $operation = ['id' => $id, 'database_name' => 'DataResQ_Demo',
        'backup_path' => $badPath ? 'C:\\Other\\unapproved.bak' : BackupPath::forOperation('C:\\DataResQ\\Backups', $id)];
    $store = new MemoryStore($operation);
    $store->completionFails = $completionFails;
    $executor = new TestExecutor($failurePoint);
    $config = new Config(['BACKUP_DIRECTORY' => 'C:\\DataResQ\\Backups'], $temporary);
    $runner = new BackupRunner($store, $executor, $config, new Logger($temporary));
    check($runner->runOnce());
    return [$store, $executor];
}

test('UUIDs are distinct valid version 4 request identifiers', static function (): void {
    $ids = array_map(static fn (): string => uuid(), range(1, 100));
    check(count(array_unique($ids)) === 100);
    foreach ($ids as $id) check(Security::uuidValid($id));
    check(!Security::uuidValid('x\' OR 1=1--'));
});

test('Database allowlist fails closed and excludes metadata/system databases', static function (): void {
    foreach (['master', 'MASTER', 'model', 'msdb', 'tempdb', 'dataresq_metadata'] as $name) {
        check(!DatabaseCatalog::permitted($name, [$name], 'DataResQ_Metadata'));
    }
    check(!DatabaseCatalog::permitted('Sales', [], 'DataResQ_Metadata'));
    check(!DatabaseCatalog::permitted('Sales', ['Sales_Archive'], 'DataResQ_Metadata'));
    check(DatabaseCatalog::permitted('Sales', ['Sales'], 'DataResQ_Metadata'));
});

test('Saved workspace approvals can include databases outside the initial approvals', static function () use ($temporary): void {
    $config = new Config(['MANAGED_DATABASES' => 'DataResQ_Demo'], $temporary);
    $effective = $config->withWorkspace(['New source'], 'C:\\DataResQ\\Backups', 'Asia/Kolkata');
    check($effective->approvedDatabases() === ['New source']);
    check($config->withWorkspace([], 'C:\\DataResQ\\Backups', 'Asia/Kolkata')->approvedDatabases() === []);
});

test('SQL identifiers escape delimiters and reject control characters', static function (): void {
    check(Database::identifier('Sales]2026') === '[Sales]]2026]');
    check(Database::identifier("x]; DROP DATABASE master;--") === '[x]]; DROP DATABASE master;--]');
    expectException(static fn () => Database::identifier("Sales\x00"));
    expectException(static fn () => Database::identifier(str_repeat('a', 129)));
});

test('Backup paths remain inside the configured Windows folder', static function (): void {
    $id = uuid();
    check(BackupPath::forOperation('C:/DataResQ/Backups/', $id) === 'C:\\DataResQ\\Backups\\dataresq_' . $id . '.bak');
    check(BackupPath::forOperation('D:\\', $id) === 'D:\\dataresq_' . $id . '.bak');
    foreach (['relative', 'C:relative', '\\\\host\\share', 'C:\\Backups\\..\\Windows', 'C:\\Backups\\.',
        'C:\\Backups:stream', 'C:\\Backups\\trailing.', "C:\\Backups\nOther", 'C:\\Backups\\*.bak'] as $directory) {
        expectException(static fn () => BackupPath::directory($directory));
    }
    expectException(static fn () => BackupPath::forOperation('C:\\Backups', '../../escape'));
});

test('CSRF rejects missing, array, or mismatched tokens', static function (): void {
    $_SESSION = [];
    check(!Security::validCsrf('anything'));
    $token = Security::csrfToken();
    check(Security::validCsrf($token));
    check(!Security::validCsrf(null));
    check(!Security::validCsrf([$token]));
    check(!Security::validCsrf(str_repeat('a', 64)));
});

test('Password validation prevents bcrypt truncation and weak short inputs', static function (): void {
    check(!Security::passwordValid('short'));
    check(!Security::passwordValid(str_repeat('x', 73)));
    check(!Security::passwordValid("a long password\0suffix"));
    check(Security::passwordValid('A long example password'));
    $hash = password_hash('A long example password', PASSWORD_DEFAULT);
    check(password_verify('A long example password', $hash));
    check(!password_verify('wrong', $hash));
});

test('Malformed form values are validation errors', static function (): void {
    foreach ([[], ['database' => ['master']], ['database' => null]] as $input) {
        try {
            Security::postString($input, 'database');
            throw new RuntimeException('Expected malformed input to fail.');
        } catch (DomainException) {}
    }
});

test('HTML output escapes stored names and messages', static function (): void {
    check(e('<script>"&\'</script>') === '&lt;script&gt;&quot;&amp;&#039;&lt;/script&gt;');
    check(!str_contains(url('backup', ['database' => 'Sales&other=x']), '&other=x'));
});

test('Environment file preserves Windows paths, equals signs, and literal secrets', static function () use ($temporary): void {
    file_put_contents($temporary . '/.env', "# sample\nBACKUP_DIRECTORY=C:\\DataResQ\\Backups\nTEST_LITERAL='a=b#c\$d'\n");
    $config = Config::load($temporary);
    check($config->get('BACKUP_DIRECTORY') === 'C:\\DataResQ\\Backups');
    check($config->get('TEST_LITERAL') === 'a=b#c$d');
    putenv('TEST_LITERAL=environment');
    try { check($config->get('TEST_LITERAL') === 'environment'); } finally { putenv('TEST_LITERAL'); }
});

test('Invalid configuration is rejected instead of guessed', static function () use ($temporary): void {
    file_put_contents($temporary . '/.env', "invalid file line\n");
    expectException(static fn () => Config::load($temporary));
    $config = new Config(['TIMEOUT' => 'abc'], $temporary);
    expectException(static fn () => $config->integer('TIMEOUT', 30, 1, 60));
});

test('Successful backup is verified before it is recorded as complete', static function (): void {
    [$store, $executor] = scenario();
    check($executor->events === ['validate', 'backup', 'verify']);
    check($store->completed && $store->failure === null);
});

test('Revoked database access fails before any backup executes', static function (): void {
    [$store, $executor] = scenario('target');
    check($executor->events === ['validate']);
    check(!$store->completed && $store->failure['status'] === 'failed');
});

test('A changed destination fails before database access', static function (): void {
    [$store, $executor] = scenario('', true);
    check($executor->events === []);
    check($store->failure['status'] === 'failed');
});

test('Connection loss during backup requires review and does not run verification', static function (): void {
    [$store, $executor] = scenario('backup');
    check($executor->events === ['validate', 'backup']);
    check(!$store->completed && $store->failure['status'] === 'needs_review');
    check(!str_contains($store->failure['message'], 'secret'));
});

test('Failed verification never creates a successful backup record', static function (): void {
    [$store, $executor] = scenario('verify');
    check($executor->events === ['validate', 'backup', 'verify']);
    check(!$store->completed && $store->failure['status'] === 'needs_review');
});

test('Lost metadata write after backup/verification still requires review', static function (): void {
    [$store] = scenario('', false, true);
    check(!$store->completed && $store->failure['status'] === 'needs_review');
});

test('Restore maps every logical file to a unique new SQL Server destination', static function (): void {
    $id = uuid();
    $rows = [
        ['Type' => 'D', 'LogicalName' => "Customer's data", 'FileId' => 1, 'IsPresent' => 1],
        ['Type' => 'L', 'LogicalName' => 'Customer log', 'FileId' => 2, 'IsPresent' => 1],
        ['Type' => 'D', 'LogicalName' => 'Archive', 'FileId' => 3, 'IsPresent' => 1],
        ['Type' => 'S', 'LogicalName' => 'Stream', 'FileId' => 4, 'IsPresent' => 1],
    ];
    $files = SqlServerRestoreExecutor::mapFiles($rows, 'D:\\Data', 'E:\\Logs', $id);
    check($files[0]['logical'] === "Customer's data");
    check($files[0]['path'] === "D:\\Data\\dataresq_restore_{$id}_1.mdf");
    check($files[1]['path'] === "E:\\Logs\\dataresq_restore_{$id}_2.ldf");
    check($files[2]['path'] === "D:\\Data\\dataresq_restore_{$id}_3.ndf");
    check($files[3]['path'] === "D:\\Data\\dataresq_restore_{$id}_4");
    $rows[3]['IsPresent'] = 0;
    expectException(static fn () => SqlServerRestoreExecutor::mapFiles($rows, 'D:\\Data', 'E:\\Logs', $id));
});

test('Restore requires a successful consistency check before recording success', static function () use ($temporary): void {
    $operation = ['id' => uuid(), 'operation_type' => 'restore', 'restore_target' => 'Demo_Copy'];
    $restore = new class implements RestoreExecutor {
        public array $events = [];
        public bool $checkFails = false;

        public function prepare(array $operation): array { $this->events[] = 'prepare'; return ['files' => [['logical' => 'data']]]; }
        public function restore(array $operation, array $plan): void { $this->events[] = 'restore'; }
        public function check(string $database, array $plan): void
        {
            $this->events[] = 'check';
            if ($this->checkFails) throw new RuntimeException('DBCC raised an error.');
        }
    };
    $backups = new TestExecutor();
    $config = new Config([], $temporary);
    $logger = new Logger($temporary);
    $store = new MemoryStore($operation);
    check((new BackupRunner($store, $backups, $config, $logger, $restore))->runOnce());
    check($restore->events === ['prepare', 'restore', 'check'] && $store->completed);
    $restore->checkFails = true;
    $store = new MemoryStore($operation);
    check((new BackupRunner($store, $backups, $config, $logger, $restore))->runOnce());
    check(!$store->completed && $store->failure['status'] === 'needs_review');
    check($backups->events === []);
});

test('Point-in-time recovery requires a continuous chain and retains a base before the 72-hour window', static function (): void {
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $format = static fn (int $hours): string => $now->modify("-{$hours} hours")->format('Y-m-d H:i:s.v');
    $entry = static fn (string $id, string $type, string $first, string $last, ?string $valid): array => [
        'id' => $id, 'operation_type' => $type, 'header' => ['family' => 'family', 'first_fork' => 'fork', 'fork' => 'fork',
            'first_lsn' => str_pad($first, 25, '0', STR_PAD_LEFT), 'last_lsn' => str_pad($last, 25, '0', STR_PAD_LEFT),
            'finished' => $format(80), 'last_valid' => $valid, 'point_in_time' => true],
    ];
    $base = $entry('base', 'base', '9000000000000000000000000', '9000000000000000000000001', null);
    $first = $entry('first', 'log_backup', '9000000000000000000000000', '9000000000000000000000002', $format(74));
    $last = $entry('last', 'log_backup', '9000000000000000000000002', '9000000000000000000000003', $format(2));
    check(array_column(RecoveryPlan::at([$first, $last, $base], $format(72)), 'id') === ['base', 'first', 'last']);
    check(RecoveryPlan::windows([$first, $last, $base])[0]['from'] >= $format(72));
    expectException(static fn () => RecoveryPlan::at([$last, $base], $format(72)));
    expectException(static fn () => RecoveryPlan::at([$first, $last, $base], $format(2)));
    $last['header']['family'] = 'different';
    expectException(static fn () => RecoveryPlan::at([$first, $last, $base], $format(72)));
});

test('Existing restore reuses its paths and rejects a file from another layout', static function (): void {
    $current = [['file_id' => 1, 'type' => 0, 'physical_name' => 'C:\\Data\\original.mdf', 'file_guid' => 'file-a']];
    $files = [['FileId' => 1, 'Type' => 'D', 'LogicalName' => 'OldName', 'UniqueId' => 'file-a', 'IsPresent' => 1]];
    check(SqlServerRestoreExecutor::existingFiles($files, $current)[0]['path'] === $current[0]['physical_name']);
    $files[0]['UniqueId'] = 'file-b';
    expectException(static fn () => SqlServerRestoreExecutor::existingFiles($files, $current));
});

test('Recovery time uses the configured timezone and rejects a repeated local hour', static function (): void {
    check(RecoveryPlan::requestedTime('2024-04-01T10:00:01', 'Asia/Kolkata') === '2024-04-01 04:30:01.000');
    expectException(static fn () => RecoveryPlan::requestedTime('2024-11-03T01:30:00', 'America/New_York'));
    expectException(static fn () => RecoveryPlan::requestedTime('2024-03-10T02:30:00', 'America/New_York'));
});

test('Inclusive local report dates use the correct UTC boundary across DST', static function (): void {
    $filter = new OperationFilter(['from' => '2026-03-08', 'to' => '2026-03-08', 'type' => 'restore'], 'America/New_York');
    check($filter->parameters === ['restore', '2026-03-08 05:00:00', '2026-03-09 04:00:00']);
    expectException(static fn () => new OperationFilter(['from' => '2026-02-30']));
    expectException(static fn () => new OperationFilter(['from' => "2026-03-08\0"]));
    expectException(static fn () => new OperationFilter(['from' => '2026-03-02', 'to' => '2026-03-01']));
    expectException(static fn () => new OperationFilter(['status' => ['failed']]));
});

test('CSV fields retain text and neutralize spreadsheet formulas', static function (): void {
    check(OperationReport::csvField('  =A1') === "'  =A1");
    check(OperationReport::csvField("\tName") === "'\tName");
    check(OperationReport::csvField('Sales, "West"') === 'Sales, "West"');
});

test('Idle queue does not execute a backup or invent a successful result', static function () use ($temporary): void {
    $store = new MemoryStore(null);
    $executor = new TestExecutor();
    $runner = new BackupRunner($store, $executor, new Config([], $temporary), new Logger($temporary));
    check(!$runner->runOnce());
    check($executor->events === [] && !$store->completed);
});

test('Logs omit exception messages and connection secrets', static function () use ($temporary): void {
    $reference = (new Logger($temporary))->error(new RuntimeException('password=SECRET-DO-NOT-LOG'), 'test');
    $log = file_get_contents($temporary . '/storage/app.log');
    check(str_contains($log, $reference));
    check(!str_contains($log, 'SECRET-DO-NOT-LOG'));
    check(!str_contains($log, 'not-for-logs'));
});

test('Every page template renders without PHP warnings', static function () use ($temporary): void {
    $config = new Config(['DB_SERVER' => 'localhost', 'DB_DATABASE' => 'DataResQ_Metadata',
        'BACKUP_DIRECTORY' => 'C:\\DataResQ\\Backups', 'MANAGED_DATABASES' => 'DataResQ_Demo'], $temporary);
    $error = null;
    $flash = null;
    $workerOnline = false;
    $requestKey = uuid();
    $filters = [];
    $verifiedCount = 1;
    $pageNumber = 1;
    $hasNext = $print = false;
    $backups = [['id' => uuid(), 'database_name' => '<Demo>', 'verified_at' => '2026-12-08 10:00:00']];
    $approvalCandidates = [
        ['name' => 'DataResQ_Demo', 'state_desc' => 'ONLINE', 'is_read_only' => 0],
        ['name' => 'New source', 'state_desc' => 'ONLINE', 'is_read_only' => 1],
    ];
    $settingsData = ['revision' => 1, 'approved_databases' => ['DataResQ_Demo'],
        'backup_directory' => 'C:\\DataResQ\\Backups', 'display_timezone' => 'Asia/Kolkata'];
    $audit = [];
    $databases = [['name' => '<Demo>', 'state_desc' => 'ONLINE', 'recovery_model_desc' => 'SIMPLE', 'is_read_only' => 0]];
    $summary = array_fill_keys(['queued', 'running', 'succeeded', 'failed', 'needs_review'], 0);
    $operations = [['id' => uuid(), 'database_name' => '<Demo>', 'user_name' => 'Test', 'backup_path' => 'C:\\Backups\\test.bak',
        'status' => 'queued', 'operation_type' => 'backup', 'restore_target' => null, 'created_at' => '2026-12-08 10:00:00', 'started_at' => null, 'finished_at' => null,
        'message' => '<unsafe>', 'error_reference' => null]];
    $_SESSION['user'] = ['id' => uuid(), 'name' => 'Test', 'email' => 'test@example.com'];
    set_error_handler(static function (int $severity, string $message): never { throw new RuntimeException($message); });
    try {
        foreach (['login', 'dashboard', 'databases', 'backup', 'history', 'settings', 'restore', 'reports', 'not-found'] as $view) {
            $page = $view;
            $title = ucfirst($view);
            ob_start();
            try {
                require dirname(__DIR__) . '/views/' . $view . '.php';
                $content = ob_get_contents();
            } finally { ob_end_clean(); }
            check(strlen($content) > 0);
            check(!str_contains($content, '<unsafe>'));
            if ($view === 'settings') {
                check(preg_match('/value="DataResQ_Demo"\s+checked/', $content) === 1);
                check(preg_match('/value="New source"\s*>/', $content) === 1);
                check(str_contains($content, 'Read only'));
            }
            ob_start();
            try { require dirname(__DIR__) . '/views/layout.php'; } finally { ob_end_clean(); }
        }
        // Empty history/catalog are also valid application states.
        $operations = [];
        $databases = [];
        foreach (['operations-table', 'databases', 'backup'] as $view) {
            ob_start();
            try { require dirname(__DIR__) . '/views/' . $view . '.php'; } finally { ob_end_clean(); }
        }
    } finally { restore_error_handler(); }
});

foreach (glob($temporary . '/storage/*') ?: [] as $path) unlink($path);
if (is_file($temporary . '/.env')) unlink($temporary . '/.env');
rmdir($temporary . '/storage');
rmdir($temporary);
echo "\n{$passed} passed, {$failed} failed. SQL Server integration requires the Windows checklist in docs/TESTING.md.\n";
exit($failed > 0 ? 1 : 0);
