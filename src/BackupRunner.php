<?php
declare(strict_types=1);

namespace DataResQ;

use DomainException;
use Throwable;

final class BackupRunner
{
    public function __construct(private OperationStore $store, private BackupExecutor $executor,
        private Config $config, private Logger $logger, private ?RestoreExecutor $restore = null) {}

    public function runOnce(): bool
    {
        $this->store->heartbeat();
        $operation = $this->store->claim();
        if ($operation === null) {
            return false;
        }
        $started = false;
        $type = $operation['operation_type'] ?? 'backup';
        $kind = $type === 'restore' ? 'Restore' : 'Backup';
        try {
            if ($kind === 'Restore') {
                $restore = $this->restore ?? throw new DomainException('This worker cannot process restores.');
                $plan = $restore->prepare($operation);
                $started = true;
                $restore->restore($operation, $plan);
                $restore->check($operation['restore_target'], $plan);
                $operation['restored_files'] = $plan['files'];
            } else {
                $expected = BackupPath::forOperation($this->config->get('BACKUP_DIRECTORY'), $operation['id'], $type);
                if ($expected !== $operation['backup_path']) {
                    throw new DomainException('Backup folder changed or job path is invalid. Submit a new backup with the current configuration.');
                }
                if (array_key_exists('created_by', $operation) && $operation['created_by'] === null
                    && !in_array($operation['database_name'], $this->config->scheduledDatabases(), true)) {
                    throw new DomainException('The scheduled backup was disabled before execution.');
                }
                $this->executor->assertTarget($operation['database_name'], $type);
                $started = true;
                $this->executor->backup($operation['database_name'], $expected, $type);
                $operation['media_header'] = $this->executor->verify($expected, $operation['database_name'], $type);
            }
            $this->store->succeed($operation);
        } catch (Throwable $error) {
            $reference = $this->logger->error($error, strtolower($kind) . ':' . $operation['id']);
            $status = $started ? 'needs_review' : 'failed';
            $message = !$started && $error instanceof DomainException ? $error->getMessage()
                : ($started ? $kind . ' could not be confirmed. Check SQL Server and any resulting files before closing this job.'
                    : $kind . ' could not start. Check SQL Server connectivity, permissions, and file access.');
            $this->store->fail($operation['id'], $status, $message, $reference);
        }
        $this->store->heartbeat();
        return true;
    }
}
