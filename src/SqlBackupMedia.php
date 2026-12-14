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

        $hasRecoveryTime = array_key_exists('LastValidRestoreTime', $row);
        $times = $hasRecoveryTime ? $this->read("SELECT
            CONVERT(varchar(23), SWITCHOFFSET(CAST(? AS datetime2(3)) AT TIME ZONE CURRENT_TIMEZONE_ID(), '+00:00'), 121) AS finished,
            CONVERT(varchar(23), SWITCHOFFSET(CAST(? AS datetime2(3)) AT TIME ZONE CURRENT_TIMEZONE_ID(), '+00:00'), 121) AS last_valid",
            [$row['BackupFinishDate'], $row['LastValidRestoreTime']])[0] : ['finished' => null, 'last_valid' => null];
        return [
            'set' => self::guid($row['BackupSetGUID']),
            'family' => self::guid($row['FamilyGUID']),
            'first_fork' => self::guid($row['FirstRecoveryForkID']),
            'fork' => self::guid($row['RecoveryForkID']),
            'fork_point_lsn' => $row['ForkPointLSN'] === null ? null : self::lsn((string) $row['ForkPointLSN']),
            'first_lsn' => self::lsn((string) $row['FirstLSN']),
            'last_lsn' => self::lsn((string) $row['LastLSN']),
            'finished' => $times['finished'],
            'last_valid' => $times['last_valid'],
            'point_in_time' => $hasRecoveryTime && ($row['RecoveryModel'] ?? '') === 'FULL' && empty($row['HasBulkLoggedData']),
        ];
    }

    public function stopAt(string $utc): string
    {
        $row = $this->read("SELECT CONVERT(varchar(23), CAST(t.local_time AS datetime2(3)), 126) AS stop_at,
            DATEPART(TZOFFSET, t.local_time) AS current_offset,
            DATEPART(TZOFFSET, DATEADD(day, -1, t.utc_time) AT TIME ZONE CURRENT_TIMEZONE_ID()) AS earlier_offset,
            DATEPART(TZOFFSET, DATEADD(day, 1, t.utc_time) AT TIME ZONE CURRENT_TIMEZONE_ID()) AS later_offset
            FROM (SELECT u.utc_time, u.utc_time AT TIME ZONE CURRENT_TIMEZONE_ID() AS local_time
                FROM (SELECT CAST(? AS datetime2(3)) AT TIME ZONE 'UTC' AS utc_time) u) t", [$utc])[0];
        foreach (array_unique([$row['earlier_offset'], $row['later_offset']]) as $offset) {
            if ($offset === $row['current_offset']) {
                continue;
            }
            $alternate = $this->read('SELECT CONVERT(varchar(23), CAST(TODATETIMEOFFSET(CAST(? AS datetime2(3)), CAST(? AS int))
                AT TIME ZONE CURRENT_TIMEZONE_ID() AS datetime2(3)), 126) AS local_time', [$row['stop_at'], $offset])[0];
            if ($alternate['local_time'] === $row['stop_at']) {
                throw new DomainException('Choose a recovery time outside the SQL Server daylight-saving transition.');
            }
        }
        return $row['stop_at'];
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
