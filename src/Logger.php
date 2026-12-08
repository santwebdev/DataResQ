<?php
declare(strict_types=1);

namespace DataResQ;

use Throwable;

final class Logger
{
    public function __construct(private string $root) {}

    public function error(Throwable $error, string $context = ''): string
    {
        $reference = bin2hex(random_bytes(6));
        // Do not include exception messages: PDO errors can contain connection details.
        $line = json_encode(['time' => gmdate('c'), 'reference' => $reference,
            'context' => $context, 'type' => get_class($error), 'code' => (string) $error->getCode(),
            'sql_native_code' => $error instanceof \PDOException ? ($error->errorInfo[1] ?? null) : null], JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($this->root . '/storage/app.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            error_log('DataResQ error reference ' . $reference);
        }
        return $reference;
    }
}
