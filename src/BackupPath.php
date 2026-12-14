<?php
declare(strict_types=1);

namespace DataResQ;

use DomainException;

final class BackupPath
{
    public static function directory(string $directory): string
    {
        $directory = str_replace('/', '\\', trim($directory));
        // MVP supports only a drive-qualified folder on SQL Server's Windows host.
        if (!preg_match('/^[A-Za-z]:\\\\/', $directory) || preg_match('/[\x00-\x1f<>"|?*]/', $directory)
            || str_contains(substr($directory, 2), ':')) {
            throw new DomainException('BACKUP_DIRECTORY must be an absolute Windows folder such as C:\\DataResQ\\Backups.');
        }
        $segments = explode('\\', substr($directory, 3));
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..' || ($segment !== '' && preg_match('/[. ]$/D', $segment))) {
                throw new DomainException('BACKUP_DIRECTORY contains an invalid folder segment.');
            }
        }
        if (strlen($directory) > 180) {
            throw new DomainException('Use a backup directory no longer than 180 characters.');
        }
        return rtrim($directory, '\\');
    }

    public static function forOperation(string $directory, string $operationId, string $type = 'backup'): string
    {
        if (!Security::uuidValid($operationId)) {
            throw new DomainException('Invalid backup operation identifier.');
        }
        // A database name is never used as a filesystem path.
        $extension = $type === 'log_backup' ? '.trn' : '.bak';
        return self::directory($directory) . '\\dataresq_' . strtolower($operationId) . $extension;
    }
}
