<?php
declare(strict_types=1);

use DataResQ\{BackupPath, BackupRunner, BackupSchedule, Config, Database, DatabaseCatalog, Logger, Security, SqlOperationStore, SqlServerBackupExecutor, SqlServerRestoreExecutor, WorkspaceSettings};

/** @var Config $config */
$config = require dirname(__DIR__) . '/src/bootstrap.php';
$logger = new Logger($config->root);

function ask(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $line = fgets(STDIN);
    if ($line === false) {
        throw new RuntimeException('Input cancelled.');
    }
    return trim($line);
}

function readPassword(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    // Redirected stdin is supported for local automation. No password CLI argument is accepted.
    $terminal = function_exists('stream_isatty') && stream_isatty(STDIN);
    if (!$terminal) {
        $line = fgets(STDIN);
        if ($line === false) throw new RuntimeException('Password input cancelled.');
        return rtrim($line, "\r\n");
    }
    if (PHP_OS_FAMILY === 'Windows') {
        if (!function_exists('shell_exec')) {
            throw new RuntimeException('Secure terminal password input requires shell_exec or redirected stdin.');
        }
        // Fixed command: password and all user-provided values stay out of the shell command.
        $encoded = shell_exec('powershell.exe -NoProfile -Command "$s=Read-Host -AsSecureString; $p=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($s); try { [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes([Runtime.InteropServices.Marshal]::PtrToStringBSTR($p))) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($p) }"');
        if ($encoded === null || ($password = base64_decode(trim($encoded), true)) === false) {
            throw new RuntimeException('Could not read the password securely.');
        }
        return $password;
    }
    if (!function_exists('shell_exec')) {
        throw new RuntimeException('Secure terminal password input requires shell_exec or redirected stdin.');
    }
    $mode = shell_exec('stty -g');
    if ($mode === null || trim($mode) === '') throw new RuntimeException('Could not configure secure password input.');
    shell_exec('stty -echo');
    try {
        $line = fgets(STDIN);
        if ($line === false) throw new RuntimeException('Password input cancelled.');
        return rtrim($line, "\r\n");
    } finally {
        shell_exec('stty ' . escapeshellarg(trim($mode)));
        fwrite(STDOUT, PHP_EOL);
    }
}

$command = $argv[1] ?? 'help';
try {
    $database = new Database($config);
    switch ($command) {
        case 'check':
            fwrite(STDOUT, 'PHP: ' . PHP_VERSION . PHP_EOL);
            BackupPath::directory($config->get('BACKUP_DIRECTORY'));
            new DateTimeZone($config->get('APP_TIMEZONE', 'Asia/Kolkata'));
            $pdo = $database->connect('master');
            $statement = $pdo->query('SELECT @@VERSION AS version');
            fwrite(STDOUT, (string) $statement->fetchColumn() . PHP_EOL);
            $statement->closeCursor();
            fwrite(STDOUT, 'Connection and local configuration check passed. Folder permissions are tested by a real backup.' . PHP_EOL);
            break;
        case 'install':
            $name = $config->get('DB_DATABASE');
            if (in_array(strtolower($name), ['master', 'model', 'msdb', 'tempdb'], true)) {
                throw new RuntimeException('Metadata must use its own user database.');
            }
            $pdo = $database->connect('master');
            $statement = $pdo->prepare('SELECT DB_ID(?)');
            $statement->execute([$name]);
            $exists = $statement->fetchColumn();
            $statement->closeCursor();
            if ($exists === null || $exists === false) {
                $pdo->exec('CREATE DATABASE ' . Database::identifier($name));
            }
            $pdo = $database->connect();
            foreach (['schema.sql', 'milestone2.sql', 'recovery.sql'] as $file) {
                $sql = file_get_contents($config->root . '/database/' . $file);
                if ($sql === false) throw new RuntimeException('Schema file is missing.');
                foreach (preg_split('/^GO\s*$/mi', $sql) ?: [] as $batch) {
                    if (trim($batch) !== '') $pdo->exec($batch);
                }
            }
            fwrite(STDOUT, 'Metadata schema installed. Existing tables and data were preserved.' . PHP_EOL);
            break;
        case 'create-admin':
            $name = ask('Administrator name: ');
            $email = strtolower(ask('Administrator email: '));
            if ($name === '' || strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                throw new RuntimeException('Enter a name (1–100 bytes) and a valid email address.');
            }
            $password = readPassword('Password (12–72 bytes): ');
            if (!Security::passwordValid($password)) {
                throw new RuntimeException('Password must be between 12 and 72 bytes.');
            }
            $confirmation = readPassword('Confirm password: ');
            if (!hash_equals($password, $confirmation)) throw new RuntimeException('Passwords do not match.');
            $statement = $database->connect()->prepare('INSERT INTO dbo.users (id, name, email, password_hash) VALUES (?, ?, ?, ?)');
            $statement->execute([uuid(), $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $statement->closeCursor();
            unset($password, $confirmation);
            fwrite(STDOUT, 'Administrator created. No password was written to configuration.' . PHP_EOL);
            break;
        case 'worker':
            $once = ($argv[2] ?? '') === '--once';
            $pdo = $database->connect();
            $target = $database->connect('master', true);
            $store = new SqlOperationStore($pdo);
            $settings = new WorkspaceSettings($pdo, $config);
            $nextScheduleCheck = 0;
            fwrite(STDOUT, 'Worker ready. Press Ctrl+C to stop. Interrupted operations require manual review.' . PHP_EOL);
            do {
                $effective = $settings->effective($settings->load());
                if (time() >= $nextScheduleCheck) {
                    (new BackupSchedule($store, new DatabaseCatalog($target, $effective)))->enqueueDue($effective);
                    $nextScheduleCheck = time() + 15;
                }
                $runner = new BackupRunner($store, new SqlServerBackupExecutor($target, $effective, $store), $effective, $logger,
                    new SqlServerRestoreExecutor($target, $effective, $store));
                $worked = $runner->runOnce();
                if ($worked) fwrite(STDOUT, gmdate('c') . ' Processed one operation. Check History for its result.' . PHP_EOL);
                if (!$once && !$worked) sleep(3);
            } while (!$once);
            break;
        case 'recheck-media':
            $id = $argv[2] ?? '';
            if (!Security::uuidValid($id)) {
                throw new RuntimeException('Usage: php scripts/console.php recheck-media BACKUP-UUID');
            }
            $pdo = $database->connect();
            $settings = new WorkspaceSettings($pdo, $config);
            $effective = $settings->effective($settings->load());
            (new SqlServerRestoreExecutor($database->connect('master', true), $effective, new SqlOperationStore($pdo)))->recheck($id);
            fwrite(STDOUT, 'Backup media verified and available for recovery.' . PHP_EOL);
            break;
        case 'close-job':
            $id = $argv[2] ?? '';
            if (!Security::uuidValid($id)) throw new RuntimeException('Usage: php scripts/console.php close-job UUID');
            fwrite(STDOUT, 'First stop all DataResQ workers. Confirm the command has ended in SQL Server and inspect any resulting files or restored database.' . PHP_EOL);
            if (ask('Type CHECKED to mark this operation failed and release the database: ') !== 'CHECKED') {
                throw new RuntimeException('No changes made.');
            }
            $changed = (new SqlOperationStore($database->connect()))->closeInterrupted($id);
            fwrite(STDOUT, $changed ? 'Operation closed as failed. No file was removed or retried.' . PHP_EOL : 'No running or unresolved operation matched.' . PHP_EOL);
            break;
        case 'help':
            fwrite(STDOUT, "DataResQ console\n\n  check                  Check PHP, configuration and SQL connection\n  install                Create metadata database/tables (setup identity)\n  create-admin           Create a password-hashed administrator\n  worker [--once]        Process scheduled and queued backups and restores\n  recheck-media UUID     Verify a catalogued backup after fixing file access\n  close-job UUID         Close a manually checked interrupted job\n");
            break;
        default:
            throw new RuntimeException('Unknown command. Run php scripts/console.php help.');
    }
} catch (Throwable $error) {
    $reference = $logger->error($error, 'console:' . $command);
    // CLI is local administration. Surface actionable SQL errors without tracing credentials or stack frames.
    $message = $error instanceof PDOException
        ? 'SQL Server request failed. Check connectivity, permissions, duplicate admin email, and schema. SQLSTATE: ' . $error->getCode()
        : $error->getMessage();
    fwrite(STDERR, 'Error: ' . $message . ' Reference: ' . $reference . PHP_EOL);
    exit(1);
}
