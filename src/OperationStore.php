<?php
declare(strict_types=1);

namespace DataResQ;

interface OperationStore
{
    public function heartbeat(): void;
    public function claim(): ?array;
    public function succeed(array $operation): void;
    public function fail(string $id, string $status, string $message, ?string $reference): void;
}
