<?php
declare(strict_types=1);

namespace DataResQ;

final class OperationReport
{
    public static function csv($output, iterable $operations, string $timezone): void
    {
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['Operation ID', 'Type', 'Source database', 'Restore target', 'Restore mode', "Recovery time ($timezone)", 'Status', 'Requested by',
            "Requested ($timezone)", "Started ($timezone)", "Finished ($timezone)", 'Result', 'Error reference'], escape: '');
        foreach ($operations as $operation) {
            $mode = $operation['operation_type'] !== 'restore' ? ''
                : (($operation['restore_mode'] ?? null) === 'existing' ? 'Overwrite existing' : 'New database');
            $row = [$operation['id'], OperationFilter::TYPES[$operation['operation_type']], $operation['database_name'],
                $operation['restore_target'], $mode, empty($operation['restore_at']) ? '' : timestamp($operation['restore_at'], $timezone),
                $operation['status'], $operation['user_name'],
                $operation['created_at'] ? timestamp($operation['created_at'], $timezone) : '',
                $operation['started_at'] ? timestamp($operation['started_at'], $timezone) : '',
                $operation['finished_at'] ? timestamp($operation['finished_at'], $timezone) : '',
                $operation['message'], $operation['error_reference']];
            fputcsv($output, array_map(self::csvField(...), $row), escape: '');
        }
    }

    public static function csvField(?string $value): string
    {
        $value ??= '';
        return preg_match('/^(?:\s*[=+\-@]|[\t\r\n])/u', $value) === 1 ? "'" . $value : $value;
    }
}
