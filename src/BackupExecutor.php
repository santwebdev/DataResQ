<?php
declare(strict_types=1);

namespace DataResQ;

interface BackupExecutor
{
    public function assertTarget(string $database, string $type): void;
    public function backup(string $database, string $path, string $type): void;
    public function verify(string $path, string $database, string $type): array;
}
