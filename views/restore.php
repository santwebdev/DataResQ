<?php
$timezone = $config->get('APP_TIMEZONE', 'Asia/Kolkata');
$restoreTargets = $restoreTargets ?? [];
$existingBackups = array_values(array_filter($backups, static fn (array $backup): bool =>
    in_array($backup['database_name'], $restoreTargets, true)));
$openMode = ($_POST['restore_mode'] ?? '') === 'existing' ? 'existing' : 'new';
?>
<div class="page-heading">
    <div><h1>Restore a database</h1><p class="muted">Choose a verified full backup by date and restore it to a new or existing database.</p></div>
    <a class="button secondary" href="<?= e(url('history', ['type' => 'restore'])) ?>">Restore history</a>
</div>
<?php if ($backups === []): ?>
    <section class="panel form-panel">
        <h2>No verified full backups available</h2>
        <a class="button primary" href="<?= e(url('backup')) ?>">Create backup</a>
    </section>
<?php else: ?>
    <?php $forms = ['new' => 'Restore to a new database', 'existing' => 'Restore existing database']; ?>
    <?php foreach ($forms as $mode => $heading): ?>
        <details class="panel form-panel" <?= $mode === $openMode ? 'open' : '' ?>>
            <summary><?= e($heading) ?></summary>
            <?php if ($mode === 'existing' && $existingBackups === []): ?>
                <p>No verified full backup matches an available approved database.</p>
            <?php else: ?>
                <form class="stack" method="post" action="<?= e(url('restore')) ?>">
                    <input type="hidden" name="csrf" value="<?= e(\DataResQ\Security::csrfToken()) ?>">
                    <input type="hidden" name="action" value="restore">
                    <input type="hidden" name="request_key" value="<?= e(uuid()) ?>">
                    <input type="hidden" name="restore_mode" value="<?= e($mode) ?>">
                    <label for="backup-id-<?= e($mode) ?>">Verified full backup (<?= e($timezone) ?>)</label>
                    <select id="backup-id-<?= e($mode) ?>" name="backup_id" required>
                        <option value="">Choose a backup</option>
                        <?php foreach ($mode === 'new' ? $backups : $existingBackups as $backup): ?>
                            <option value="<?= e($backup['id']) ?>" <?= ($_POST['backup_id'] ?? '') === $backup['id'] ? 'selected' : '' ?>>
                                <?= e($backup['database_name']) ?> · <?= e(timestamp($backup['header']['finished'] ?? $backup['verified_at'], $timezone)) ?> · <?= e(substr($backup['id'], 0, 8)) ?>
                            </option>
                        <?php endforeach ?>
                    </select>
                    <?php if ($mode === 'new'): ?>
                        <label for="target">New database name</label>
                        <input id="target" name="target" maxlength="128" pattern="[A-Za-z][A-Za-z0-9_]*" required
                            value="<?= e(is_string($_POST['target'] ?? null) ? $_POST['target'] : '') ?>">
                    <?php else: ?>
                        <p class="alert info">This overwrites the original database and disconnects active users. Changes made after the selected backup will be lost from that database.</p>
                        <label for="confirm-<?= e($mode) ?>">Type the existing database name to confirm</label>
                        <input id="confirm-<?= e($mode) ?>" name="confirm_target" maxlength="128" autocomplete="off" required>
                    <?php endif ?>
                    <button class="button primary" type="submit"><?= $mode === 'new' ? 'Queue restore' : 'Queue overwrite' ?></button>
                </form>
            <?php endif ?>
        </details>
    <?php endforeach ?>
<?php endif ?>
