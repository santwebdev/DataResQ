<?php
$timezone = $config->get('APP_TIMEZONE', 'Asia/Kolkata');
$restoreTargets = $restoreTargets ?? [];
$recoveryWindows = $recoveryWindows ?? [];
$existingBackups = array_values(array_filter($backups, static fn (array $backup): bool =>
    in_array($backup['database_name'], $restoreTargets, true)));
$pointTargets = array_keys(array_filter($recoveryWindows));
?>
<div class="page-heading">
    <div><h1>Restore a database</h1><p class="muted">Restore a verified full backup or recover an existing database to a specific time.</p></div>
    <a class="button secondary" href="<?= e(url('history', ['type' => 'restore'])) ?>">Restore history</a>
</div>
<?php if ($backups === []): ?>
    <section class="panel form-panel">
        <h2>No verified full backups available</h2>
        <a class="button primary" href="<?= e(url('backup')) ?>">Create backup</a>
    </section>
<?php else: ?>
    <?php $forms = ['new' => 'Restore to a new database', 'existing' => 'Restore existing database from a full backup',
        'point' => 'Restore existing database to a specific time']; ?>
    <?php foreach ($forms as $mode => $heading): ?>
        <details class="panel form-panel" <?= ($mode === ($_POST['restore_mode'] ?? 'new')) ? 'open' : '' ?>>
            <summary><?= e($heading) ?></summary>
            <?php if ($mode === 'existing' && $existingBackups === []): ?>
                <p>No verified full backup matches an available approved database.</p>
            <?php elseif ($mode === 'point' && $pointTargets === []): ?>
                <p>No continuous log backup chain covers a recovery point in the last 72 hours.</p>
            <?php else: ?>
                <form class="stack" method="post" action="<?= e(url('restore')) ?>">
                    <input type="hidden" name="csrf" value="<?= e(\DataResQ\Security::csrfToken()) ?>">
                    <input type="hidden" name="action" value="restore">
                    <input type="hidden" name="request_key" value="<?= e(uuid()) ?>">
                    <input type="hidden" name="restore_mode" value="<?= e($mode) ?>">
                    <?php if ($mode === 'point'): ?>
                        <label for="restore-database">Existing database</label>
                        <select id="restore-database" name="database" required>
                            <option value="">Choose a database</option>
                            <?php foreach ($pointTargets as $target): ?>
                                <option value="<?= e($target) ?>" <?= ($_POST['database'] ?? '') === $target ? 'selected' : '' ?>><?= e($target) ?></option>
                            <?php endforeach ?>
                        </select>
                        <label for="restore-at">Recovery time (<?= e($timezone) ?>)</label>
                        <input id="restore-at" name="restore_at" type="datetime-local" step="1" required
                            value="<?= e(is_string($_POST['restore_at'] ?? null) ? $_POST['restore_at'] : '') ?>">
                        <p class="field-note">Choose a time within the recorded coverage shown below.</p>
                    <?php else: ?>
                        <label for="backup-id-<?= e($mode) ?>">Verified full backup</label>
                        <select id="backup-id-<?= e($mode) ?>" name="backup_id" required>
                            <option value="">Choose a backup</option>
                            <?php foreach ($mode === 'new' ? $backups : $existingBackups as $backup): ?>
                                <option value="<?= e($backup['id']) ?>" <?= ($_POST['backup_id'] ?? '') === $backup['id'] ? 'selected' : '' ?>>
                                    <?= e($backup['database_name']) ?> · <?= e(timestamp($backup['header']['finished'] ?? $backup['verified_at'], $timezone)) ?> · <?= e(substr($backup['id'], 0, 8)) ?>
                                </option>
                            <?php endforeach ?>
                        </select>
                    <?php endif ?>
                    <?php if ($mode === 'new'): ?>
                        <label for="target">New database name</label>
                        <input id="target" name="target" maxlength="128" pattern="[A-Za-z][A-Za-z0-9_]*" required
                            value="<?= e(is_string($_POST['target'] ?? null) ? $_POST['target'] : '') ?>">
                    <?php else: ?>
                        <p class="alert info">This overwrites the original database and disconnects active users. Changes after the recovery point will be lost from that database.</p>
                        <label for="confirm-<?= e($mode) ?>">Type the existing database name to confirm</label>
                        <input id="confirm-<?= e($mode) ?>" name="confirm_target" maxlength="128" autocomplete="off" required>
                    <?php endif ?>
                    <button class="button primary" type="submit"><?= $mode === 'new' ? 'Queue restore' : 'Queue overwrite' ?></button>
                </form>
            <?php endif ?>
        </details>
    <?php endforeach ?>
<?php endif ?>
<?php if ($recoveryWindows !== []): ?>
    <section class="panel form-panel">
        <h2>Recorded recovery coverage</h2>
        <p class="muted">Times shown in <?= e($timezone) ?> for the last 72 hours. The worker verifies each required file before starting an overwrite.</p>
        <dl class="settings-list">
            <?php foreach ($recoveryWindows as $name => $windows): ?>
                <dt><?= e($name) ?></dt>
                <dd><?php if ($windows === []): ?>No verified point-in-time coverage<?php endif ?>
                    <?php foreach ($windows as $window): ?>
                        <div><?= e(timestamp($window['from'], $timezone)) ?> until before <?= e(timestamp($window['until'], $timezone)) ?></div>
                    <?php endforeach ?>
                </dd>
            <?php endforeach ?>
        </dl>
    </section>
<?php endif ?>
