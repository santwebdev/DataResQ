<?php
declare(strict_types=1);

namespace DataResQ;

use DomainException;
use Throwable;

final class BackupRunner
{
    public function __construct(private OperationStore $store, private BackupExecutor $executor,
        private Config $config, private Logger $logger) {}

    public function runOnce(): bool
    {
        $this->store->heartbeat();
        $operation = $this->store->claim();
        if ($operation === null) {
            return false;
        }
        $started = false;
        try {
            $expected = BackupPath::forOperation($this->config->get('BACKUP_DIRECTORY'), $operation['id']);
            if ($expected !== $operation['backup_path']) {
                throw new DomainException('Backup folder changed or job path is invalid. Submit a new backup with the current configuration.');
            }
            $this->executor->assertTarget($operation['database_name']);
            $started = true;
            $this->executor->backup($operation['database_name'], $expected);
            $this->executor->verify($expected);
            $this->store->succeed($operation);
        } catch (Throwable $error) {
            $reference = $this->logger->error($error, 'backup:' . $operation['id']);
            $status = $started ? 'needs_review' : 'failed';
            $message = !$started && $error instanceof DomainException ? $error->getMessage()
                : ($started ? 'Backup could not be confirmed. A file or SQL operation may still exist. Check SQL Server before closing this job.'
                    : 'Backup could not start. Check connectivity and database permissions.');
            $this->store->fail($operation['id'], $status, $message, $reference);
        }
        $this->store->heartbeat();
        return true;
    }
}
