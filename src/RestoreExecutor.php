<?php
declare(strict_types=1);

namespace DataResQ;

interface RestoreExecutor
{
    public function prepare(array $operation): array;
    public function restore(array $operation, array $files): void;
    public function check(string $database): void;
}
