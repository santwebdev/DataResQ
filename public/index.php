<?php
declare(strict_types=1);

use DataResQ\{Auth, BackupPath, Config, Database, DatabaseCatalog, Logger, OperationFilter, OperationReport, Security, SqlOperationStore, WorkspaceSettings};

ini_set('display_errors', '0');
header_remove('X-Powered-By');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

/** @var Config $config */
$config = require dirname(__DIR__) . '/src/bootstrap.php';
$logger = new Logger($config->root);
Security::startSession($config);

$page = isset($_GET['page']) && is_string($_GET['page']) ? $_GET['page'] : 'dashboard';
$pages = ['login' => 'Sign in', 'dashboard' => 'Dashboard', 'databases' => 'Databases', 'backup' => 'Create backup',
    'history' => 'Operation history', 'settings' => 'Configuration', 'restore' => 'Restore', 'reports' => 'Reports', 'status' => 'Status'];
$title = $pages[$page] ?? 'Page not found';
$error = null;
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$databases = $operations = $backups = $audit = [];
$approvalCandidates = null;
$settingsData = null;
$summary = array_fill_keys(OperationFilter::STATUSES, 0);
$verifiedCount = 0;
$workerOnline = false;
$filters = [];
$pageNumber = 1;
$hasNext = $print = false;

try {
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        throw new DomainException('This request method is not supported.');
    }
    if (!isset($pages[$page])) {
        http_response_code(404);
        throw new DomainException('This page does not exist.');
    }
    $action = '';
    if ($method === 'POST') {
        if (!Security::validCsrf($_POST['csrf'] ?? null)) {
            http_response_code(403);
            throw new DomainException('Your form expired. Refresh this page and try again.');
        }
        $action = Security::postString($_POST, 'action');
    }

    $database = new Database($config);
    if (empty($_SESSION['user'])) {
        if ($action === 'login' && $page === 'login') {
            $auth = new Auth($database->connect());
            if ($auth->login(Security::postString($_POST, 'email'), Security::postString($_POST, 'password'))) {
                redirect('dashboard');
            }
            http_response_code(401);
            $error = 'Sign-in failed. Check your details. After five failed attempts, wait 15 minutes.';
        } elseif ($method === 'POST') {
            http_response_code(401);
            throw new DomainException('Sign in and use the appropriate form.');
        } elseif ($page === 'status') {
            http_response_code(401);
            throw new DomainException('Session expired. Sign in again.');
        } elseif ($page !== 'login') {
            redirect('login');
        }
    } else {
        if ($action === 'logout') {
            Auth::logout();
            redirect('login');
        }
        if ($page === 'login' && $method === 'GET') {
            redirect('dashboard');
        }

        $pdo = $database->connect();
        $store = new SqlOperationStore($pdo);
        $settings = new WorkspaceSettings($pdo, $config);
        $settingsData = $settings->load();
        $config = $settings->effective($settingsData);
        $catalog = new DatabaseCatalog($pdo, $config);
        $timezone = $config->get('APP_TIMEZONE', 'Asia/Kolkata');

        if ($method === 'POST') {
            try {
                $userId = $_SESSION['user']['id'];
                if ($action === $page && in_array($action, ['backup', 'restore'], true)) {
                    $requestKey = Security::postString($_POST, 'request_key');
                    if (!Security::uuidValid($requestKey)) {
                        throw new DomainException('Invalid operation request. Refresh the form.');
                    }
                    $id = $store->byRequestKey($requestKey, $userId, $action);
                    if ($id === null && $action === 'backup') {
                        $source = Security::postString($_POST, 'database');
                        $catalog->requireBackupTarget($source);
                        $id = uuid();
                        $path = BackupPath::forOperation($config->get('BACKUP_DIRECTORY'), $id);
                        $id = $store->enqueue($source, $path, $userId, $requestKey, $id);
                    } elseif ($id === null) {
                        $backupId = Security::postString($_POST, 'backup_id');
                        $target = trim(Security::postString($_POST, 'target'));
                        $backup = Security::uuidValid($backupId) ? $store->verifiedBackup($backupId) : null;
                        if ($backup === null || !DatabaseCatalog::permitted($backup['database_name'], $config->approvedDatabases(),
                            $config->get('DB_DATABASE'))) {
                            throw new DomainException('Choose a verified backup from an approved database.');
                        }
                        $catalog->requireNewRestoreTarget($target, $backup['database_name']);
                        $id = $store->enqueueRestore($backup, $target, $userId, $requestKey, uuid());
                    }
                    $_SESSION['flash'] = ucfirst($action) . ' request recorded. Operation ID ' . $id;
                    redirect('history');
                }
                if ($action === 'save-settings' && $page === 'settings') {
                    // A sentinel distinguishes an empty checklist from an incomplete form.
                    $approved = $_POST['approved'] ?? [];
                    if (!is_array($approved) || Security::postString($_POST, 'approval_list') !== 'present') {
                        throw new DomainException('Invalid approved database selection.');
                    }
                    $changed = $settings->save($approved, Security::postString($_POST, 'backup_directory'),
                        Security::postString($_POST, 'display_timezone'), Security::postString($_POST, 'revision'), $userId);
                    $_SESSION['flash'] = $changed ? 'Configuration saved.' : 'Configuration is already up to date.';
                    redirect('settings');
                }
                http_response_code(400);
                throw new DomainException('This action is not available. Use the appropriate form.');
            } catch (DomainException $exception) {
                if (http_response_code() < 400) {
                    http_response_code(422);
                }
                $error = $exception->getMessage();
            }
        }

        if (in_array($page, ['dashboard', 'databases', 'backup'], true)) {
            $databases = $catalog->all();
        }
        if (in_array($page, ['dashboard', 'status'], true)) {
            $summary = $store->summary(new OperationFilter());
            $verifiedCount = $store->verifiedCount();
        }
        if (in_array($page, ['dashboard', 'settings', 'status'], true)) {
            $workerOnline = $store->workerOnline();
        }
        if ($page === 'status' && $error === null) {
            header('Content-Type: application/json');
            echo json_encode(['summary' => $summary, 'verified_count' => $verifiedCount, 'worker_online' => $workerOnline]);
            exit;
        }
        if ($page === 'dashboard') {
            $operations = iterator_to_array($store->matching(new OperationFilter(), 5));
        }
        if ($page === 'restore') {
            $backups = $store->verifiedBackups($config->approvedDatabases());
        }
        if ($page === 'settings') {
            $approvalCandidates = $settings->approvalCandidates($settingsData['approved_databases']);
            $audit = $settings->audit();
        }
        if (in_array($page, ['history', 'reports'], true) && $error === null) {
            $filter = new OperationFilter($_GET, $timezone);
            $filters = $filter->values;
            $format = $page === 'reports' ? ($_GET['format'] ?? '') : '';
            if (!in_array($format, ['', 'csv', 'print'], true)) {
                throw new DomainException('Choose a valid report format.');
            }
            if ($format === 'csv') {
                session_write_close();
                $csv = fopen('php://temp', 'w+b');
                OperationReport::csv($csv, $store->matching($filter), $timezone);
                rewind($csv);
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="dataresq-operations.csv"');
                fpassthru($csv);
                fclose($csv);
                exit;
            }
            if ($page === 'reports') {
                $summary = $store->summary($filter);
            }
            if ($format === 'print') {
                $operations = iterator_to_array($store->matching($filter));
                $print = true;
            } else {
                $pageNumber = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
                if ($pageNumber === false) {
                    $pageNumber = 1;
                    throw new DomainException('Choose a valid page number.');
                }
                $operations = iterator_to_array($store->matching($filter, 51, ($pageNumber - 1) * 50));
                $hasNext = count($operations) > 50;
                if ($hasNext) {
                    array_pop($operations);
                }
            }
        }
    }
} catch (DomainException $exception) {
    if (http_response_code() < 400) {
        http_response_code(422);
    }
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    http_response_code(503);
    $reference = $logger->error($exception, 'web:' . $page);
    $error = 'The request could not be completed. Check SQL Server and confirm the metadata schema is installed. Reference ' . $reference;
}

if ($page === 'status') {
    header('Content-Type: application/json');
    echo json_encode(['error' => $error ?? 'Status is unavailable.']);
    exit;
}

$view = isset($pages[$page]) ? $page : 'not-found';
if (empty($_SESSION['user']) || $page === 'login') {
    $view = $page = 'login';
}
$requestKey = uuid();
ob_start();
require $config->root . '/views/' . $view . '.php';
$content = (string) ob_get_clean();
require $config->root . '/views/layout.php';
