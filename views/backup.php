<?php
$eligible = array_filter($databases, static fn (array $database): bool => $database['state_desc'] === 'ONLINE' && !$database['is_read_only']);
$selected = isset($_GET['database']) && is_string($_GET['database']) ? $_GET['database'] : '';
?>
<div class="page-heading"><div><span class="eyebrow">BACKUP MANAGEMENT</span><h1>Create a full backup</h1><p class="muted">Queue a database backup and automatically verify the resulting file.</p></div><span class="pill">FULL · COPY ONLY</span></div>
<div class="form-grid"><section class="panel form-panel"><h2>Backup details</h2><p class="muted">Choose an approved database. The destination is configured on your SQL Server computer.</p>
    <form method="post" action="<?= e(url('backup')) ?>" class="stack" data-backup-form>
        <input type="hidden" name="csrf" value="<?= e(\DataResQ\Security::csrfToken()) ?>"><input type="hidden" name="action" value="backup"><input type="hidden" name="request_key" value="<?= e($requestKey) ?>">
        <label for="database">Source database</label><select id="database" name="database" required <?= $eligible === [] ? 'disabled' : '' ?>><option value="">Choose a database</option><?php foreach ($eligible as $database): ?><option value="<?= e($database['name']) ?>" <?= $selected === $database['name'] ? 'selected' : '' ?>><?= e($database['name']) ?></option><?php endforeach ?></select>
        <?php if ($eligible === []): ?><p class="field-note">An online, writable database is required. Open <a class="text-link" href="<?= e(url('settings')) ?>">Configuration</a> to approve a source.</p><?php endif ?>
        <label for="destination">Backup folder</label><input id="destination" value="<?= e($config->get('BACKUP_DIRECTORY')) ?>" readonly><p class="field-note">SQL Server writes the file here. Each operation receives its own unique .bak filename.</p>
        <div class="backup-options"><span>Backup type <strong>Full database</strong></span><span>Mode <strong>Copy only</strong></span><span>Validation <strong>Checksum + VERIFYONLY</strong></span></div>
        <div class="alert info">Keep the worker terminal running. The request stays queued until a worker picks it up.</div>
        <button class="button primary" type="submit" <?= $eligible === [] ? 'disabled' : '' ?>>Queue backup <span aria-hidden="true">→</span></button>
    </form>
</section><aside class="panel quick-guide"><span class="eyebrow">WHAT HAPPENS NEXT</span><h2>From request to result</h2><ol><li><strong>Queued</strong><span>Your request is recorded before execution.</span></li><li><strong>Running</strong><span>SQL Server creates the full backup with checksums.</span></li><li><strong>Verified</strong><span>VERIFYONLY checks backup readability and completeness.</span></li></ol><p class="muted small">Verification is useful evidence, but an actual restore test is still required to demonstrate recovery.</p></aside></div>
