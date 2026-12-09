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
        $kind = ($operation['operation_type'] ?? 'backup') === 'restore' ? 'Restore' : 'Backup';
        try {
            if ($kind === 'Restore') {
                $restore = $this->restore ?? throw new DomainException('This worker cannot process restores.');
                $files = $restore->prepare($operation);
                $started = true;
                $restore->restore($operation, $files);
                $restore->check($operation['restore_target']);
                $operation['restored_files'] = $files;
            } else {
                $expected = BackupPath::forOperation($this->config->get('BACKUP_DIRECTORY'), $operation['id']);
                if ($expected !== $operation['backup_path']) {
                    throw new DomainException('Backup folder changed or job path is invalid. Submit a new backup with the current configuration.');
                }
                $this->executor->assertTarget($operation['database_name']);
                $started = true;
                $this->executor->backup($operation['database_name'], $expected);
                $this->executor->verify($expected);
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
