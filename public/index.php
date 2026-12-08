<?php
declare(strict_types=1);

use DataResQ\{Auth, BackupPath, Config, Database, DatabaseCatalog, Logger, Security, SqlOperationStore};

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
$content = '';
$databases = [];
$operations = [];
$summary = array_fill_keys(['queued', 'running', 'succeeded', 'failed', 'needs_review'], 0);
$workerOnline = false;
$store = null;

try {
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        throw new DomainException('This request method is not supported.');
    }
    if (!isset($pages[$page])) {
        http_response_code(404);
        throw new DomainException('This page does not exist.');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!Security::validCsrf($_POST['csrf'] ?? null)) {
            http_response_code(403);
            throw new DomainException('Your form expired. Refresh this page and try again.');
        }
        $action = Security::postString($_POST, 'action');
        if ($action === 'login' && $page === 'login' && empty($_SESSION['user'])) {
            $auth = new Auth((new Database($config))->connect());
            if ($auth->login(Security::postString($_POST, 'email'), Security::postString($_POST, 'password'))) {
                redirect('dashboard');
            }
            http_response_code(401);
            $error = 'Sign-in failed. Check your details. After five failed attempts, wait 15 minutes.';
        } elseif ($action === 'logout' && !empty($_SESSION['user'])) {
            Auth::logout();
            redirect('login');
        } elseif ($action === 'backup' && $page === 'backup' && !empty($_SESSION['user'])) {
            $database = Security::postString($_POST, 'database');
            $requestKey = Security::postString($_POST, 'request_key');
            if (!Security::uuidValid($requestKey)) {
                throw new DomainException('Invalid backup request. Refresh the form.');
            }
            $pdo = (new Database($config))->connect();
            (new DatabaseCatalog($pdo, $config))->requireBackupTarget($database);
            $id = uuid();
            $path = BackupPath::forOperation($config->get('BACKUP_DIRECTORY'), $id);
            $id = (new SqlOperationStore($pdo))->enqueue($database, $path, $_SESSION['user']['id'], $requestKey, $id);
            $_SESSION['flash'] = 'Backup queued. Start the worker terminal if it is not already running. Operation: ' . $id;
            redirect('history');
        } else {
            http_response_code(empty($_SESSION['user']) ? 401 : 400);
            throw new DomainException('This action is not available. Sign in and use the appropriate form.');
        }
    }

    if (empty($_SESSION['user'])) {
        if ($page === 'status') {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Session expired. Sign in again.']);
            exit;
        }
        if ($page !== 'login' && $error === null) {
            redirect('login');
        }
        $page = 'login';
        $title = 'Sign in';
    } else {
        if ($page === 'login') {
            redirect('dashboard');
        }
        $pdo = (new Database($config))->connect();
        $store = new SqlOperationStore($pdo);
        $summary = $store->summary();
        $workerOnline = $store->workerOnline();
        if ($page === 'status') {
            header('Content-Type: application/json');
            echo json_encode(['summary' => $summary, 'worker_online' => $workerOnline]);
            exit;
        }
        if (in_array($page, ['dashboard', 'databases', 'backup'], true)) {
            $databases = (new DatabaseCatalog($pdo, $config))->all();
        }
        if (in_array($page, ['dashboard', 'history'], true)) {
            $filter = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : '';
            $operations = $store->recent($page === 'history' ? $filter : '', $page === 'dashboard' ? 5 : 50);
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
    $error = 'SQL Server is unavailable or setup is incomplete. Follow the setup guide or run the connection check. Reference: ' . $reference;
}

if ($page === 'status') {
    header('Content-Type: application/json');
    echo json_encode(['error' => $error ?? 'Status is unavailable.']);
    exit;
}

$view = match ($page) {
    'login' => 'login',
    'dashboard' => 'dashboard',
    'databases' => 'databases',
    'backup' => 'backup',
    'history' => 'history',
    'settings' => 'settings',
    'restore', 'reports' => 'planned',
    default => 'not-found',
};
// Never render authenticated data/templates to an unauthenticated request after an error.
if (empty($_SESSION['user'])) {
    $view = 'login';
    $page = 'login';
}
$requestKey = uuid();
ob_start();
require $config->root . '/views/' . $view . '.php';
$content = (string) ob_get_clean();
require $config->root . '/views/layout.php';
