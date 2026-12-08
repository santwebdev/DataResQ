<?php
declare(strict_types=1);

namespace DataResQ;

interface BackupExecutor
{
    public function assertTarget(string $database): void;
    public function backup(string $database, string $path): void;
    public function verify(string $path): void;
}
