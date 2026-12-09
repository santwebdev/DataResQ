<?php
declare(strict_types=1);

namespace DataResQ;

use PDO;
use RuntimeException;

final class Database
{
    public function __construct(private Config $config) {}

    public function connect(?string $database = null, bool $worker = false): PDO
    {
        if (!extension_loaded('pdo_sqlsrv')) {
            throw new RuntimeException('The pdo_sqlsrv PHP extension is missing. Follow README.md to install it.');
        }
        if (!$this->config->configured()) {
            throw new RuntimeException('Copy .env.example to .env and configure SQL Server first.');
        }
        $server = $this->config->get('DB_SERVER');
        $database ??= $this->config->get('DB_DATABASE');
        foreach ([$server, $database] as $part) {
            if ($part === '' || preg_match('/[;{}\x00-\x1f]/', $part)) {
                throw new RuntimeException('Invalid database connection configuration.');
            }
        }
        $encrypt = $this->config->get('DB_ENCRYPT', 'yes');
        $trust = $this->config->get('DB_TRUST_SERVER_CERTIFICATE', 'no');
        if (!in_array($encrypt, ['yes', 'no'], true) || !in_array($trust, ['yes', 'no'], true)) {
            throw new RuntimeException('Database encryption settings must be yes or no.');
        }
        $username = $this->config->get('DB_USERNAME');
        $password = $this->config->get('DB_PASSWORD');
        if ($worker && $this->config->get('WORKER_DB_USERNAME') !== '') {
            $username = $this->config->get('WORKER_DB_USERNAME');
            $password = $this->config->get('WORKER_DB_PASSWORD');
        }
        return new PDO("sqlsrv:Server={$server};Database={$database};Encrypt={$encrypt};TrustServerCertificate={$trust};LoginTimeout=5",
            $username === '' ? null : $username, $username === '' ? null : $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
    }

    public static function identifier(string $value): string
    {
        if ($value === '' || strlen($value) > 128 || preg_match('/[\x00-\x1f]/', $value)) {
            throw new RuntimeException('Invalid SQL identifier.');
        }
        return '[' . str_replace(']', ']]', $value) . ']';
    }

    public static function literal(string $value): string
    {
        return "N'" . str_replace("'", "''", $value) . "'";
    }

    public static function consume(\PDOStatement $statement): void
    {
        // BACKUP may return several informational/result sets. Consume all of them
        // before reporting success so late server errors cannot be missed.
        do {
            if ($statement->columnCount() > 0) {
                while ($statement->fetch() !== false) {}
            }
        } while ($statement->nextRowset());
        $statement->closeCursor();
    }
}
