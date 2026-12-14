<?php
$eligible = array_filter($databases, static fn (array $database): bool => $database['state_desc'] === 'ONLINE' && !$database['is_read_only']);
$selected = isset($_GET['database']) && is_string($_GET['database']) ? $_GET['database'] : '';
?>
<div class="page-heading"><div><h1>Create a backup</h1><p class="muted">Queue a SQL Server backup and automatically verify the resulting file.</p></div></div>
<div class="form-grid"><section class="panel form-panel"><h2>Backup details</h2><p class="muted">Choose an approved database. The destination is configured on your SQL Server computer.</p>
    <form method="post" action="<?= e(url('backup')) ?>" class="stack" data-backup-form>
        <input type="hidden" name="csrf" value="<?= e(\DataResQ\Security::csrfToken()) ?>"><input type="hidden" name="action" value="backup"><input type="hidden" name="request_key" value="<?= e($requestKey) ?>">
        <label for="database">Source database</label><select id="database" name="database" required <?= $eligible === [] ? 'disabled' : '' ?>><option value="">Choose a database</option><?php foreach ($eligible as $database): ?><option value="<?= e($database['name']) ?>" <?= $selected === $database['name'] ? 'selected' : '' ?>><?= e($database['name']) ?></option><?php endforeach ?></select>
        <?php if ($eligible === []): ?><p class="field-note">An online, writable database is required. Open <a class="text-link" href="<?= e(url('settings')) ?>">Configuration</a> to approve a source.</p><?php endif ?>
        <label for="backup_type">Backup type</label>
        <select id="backup_type" name="backup_type" required>
            <option value="backup">Full backup (copy only)</option>
            <option value="base" <?= ($_POST['backup_type'] ?? '') === 'base' ? 'selected' : '' ?>>Recovery full backup (.bak)</option>
            <option value="log_backup" <?= ($_POST['backup_type'] ?? '') === 'log_backup' ? 'selected' : '' ?>>Transaction log backup (.trn)</option>
        </select>
        <p class="field-note">Log backups require FULL recovery and a verified recovery full backup. Enable a recurring schedule in <a class="text-link" href="<?= e(url('settings')) ?>">Configuration</a>.</p>
        <label for="destination">Backup folder</label><input id="destination" value="<?= e($config->get('BACKUP_DIRECTORY')) ?>" readonly>
        <div class="alert info">Keep the worker terminal running. The request stays queued until a worker picks it up.</div>
        <button class="button primary" type="submit" <?= $eligible === [] ? 'disabled' : '' ?>>Queue backup <span aria-hidden="true">→</span></button>
    </form>
</section><aside class="panel quick-guide"><h2>Backup verification</h2><p>SQL Server writes a checksummed backup and verifies it. Check <a class="text-link" href="<?= e(url('history')) ?>">History</a> for the result and file path.</p></aside></div>
