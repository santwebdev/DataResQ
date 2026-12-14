<?php
declare(strict_types=1);

namespace DataResQ;

final class BackupSchedule
{
    public function __construct(private SqlOperationStore $store, private DatabaseCatalog $catalog) {}

    public function enqueueDue(Config $config): void
    {
        $scheduled = $config->scheduledDatabases();
        if ($scheduled === []) {
            return;
        }
        foreach ($this->catalog->all() as $database) {
            $name = $database['name'];
            if (!in_array($name, $scheduled, true) || $database['state_desc'] !== 'ONLINE'
                || $database['is_read_only'] || $database['recovery_model_desc'] !== 'FULL') {
                continue;
            }
            $baseline = $this->store->baselineAt($name, $this->catalog->recoveryIdentity($name));
            $needsBase = $baseline === null || strtotime($baseline . ' UTC') <= time() - 86400;
            $this->store->enqueueScheduled($name, $config->get('BACKUP_DIRECTORY'), $needsBase ? 'base' : 'log_backup');
        }
    }
}
