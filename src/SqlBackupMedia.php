<?php
declare(strict_types=1);

namespace DataResQ;

use DomainException;
use PDO;
use PDOStatement;

final class SqlBackupMedia
{
    public function __construct(private PDO $pdo, private Config $config) {}

    public function execute(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT,
            $this->config->integer('BACKUP_QUERY_TIMEOUT_SECONDS', 3600, 30, 86400));
        $statement->execute($parameters);
        return $statement;
    }

    public function read(string $sql, array $parameters): array
    {
        $statement = $this->execute($sql, $parameters);
        $rows = [];
        try {
            do {
                if ($statement->columnCount() > 0) {
                    array_push($rows, ...$statement->fetchAll());
                }
            } while ($statement->nextRowset());
        } finally {
            $statement->closeCursor();
        }
        return $rows;
    }

    public function verify(string $path, string $options = ''): void
    {
        Database::consume($this->execute('RESTORE VERIFYONLY FROM DISK = ? WITH FILE = 1, CHECKSUM, STOP_ON_ERROR'
            . $options, [$path]));
    }

    public function header(string $path, string $database, string $type): array
    {
        $rows = $this->read('RESTORE HEADERONLY FROM DISK = ?', [$path]);
        $row = $rows[0] ?? [];
        $isLog = $type === 'log_backup';
        if (count($rows) !== 1 || ($row['DatabaseName'] ?? null) !== $database || (int) $row['Position'] !== 1
            || (int) $row['BackupType'] !== ($isLog ? 2 : 1) || (bool) $row['IsCopyOnly'] !== ($type === 'backup')
            || empty($row['HasBackupChecksums']) || !empty($row['IsDamaged']) || !empty($row['HasIncompleteMetaData'])) {
            throw new DomainException('The file does not contain the expected verified DataResQ backup set.');
        }

        $finished = array_key_exists('TimeZone', $row) ? $this->read("SELECT
            CONVERT(varchar(23), SWITCHOFFSET(CAST(? AS datetime2(3)) AT TIME ZONE CURRENT_TIMEZONE_ID(), '+00:00'), 121) AS finished",
            [$row['BackupFinishDate']])[0]['finished'] : null;
        return [
            'set' => self::guid($row['BackupSetGUID']),
            'family' => self::guid($row['FamilyGUID']),
            'first_fork' => self::guid($row['FirstRecoveryForkID']),
            'fork' => self::guid($row['RecoveryForkID']),
            'first_lsn' => self::lsn((string) $row['FirstLSN']),
            'last_lsn' => self::lsn((string) $row['LastLSN']),
            'finished' => $finished,
            'recovery_model' => $row['RecoveryModel'],
        ];
    }

    private static function guid(mixed $value): string
    {
        $value = strtolower((string) $value);
        if (!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $value)) {
            throw new DomainException('Backup identity metadata is incomplete.');
        }
        return $value;
    }

    private static function lsn(string $value): string
    {
        if (!preg_match('/^[0-9]{1,25}$/D', $value)) {
            throw new DomainException('Backup log sequence metadata is incomplete.');
        }
        return str_pad($value, 25, '0', STR_PAD_LEFT);
    }
}
