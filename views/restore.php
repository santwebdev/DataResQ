<div class="page-heading">
    <div><h1>Restore a backup</h1><p class="muted">Create a new SQL Server database from a verified DataResQ backup.</p></div>
    <a class="button secondary" href="<?= e(url('history', ['type' => 'restore'])) ?>">Restore history</a>
</div>
<section class="panel form-panel">
    <?php if ($backups === []): ?>
        <h2>No verified backups available</h2>
        <p class="muted">Restore becomes available after a backup from an approved database passes verification.</p>
        <a class="button primary" href="<?= e(url('backup')) ?>">Create backup</a>
    <?php else: ?>
        <h2>Restore details</h2>
        <form class="stack" method="post" action="<?= e(url('restore')) ?>">
            <input type="hidden" name="csrf" value="<?= e(\DataResQ\Security::csrfToken()) ?>">
            <input type="hidden" name="action" value="restore">
            <input type="hidden" name="request_key" value="<?= e($requestKey) ?>">
            <label for="backup_id">Verified backup</label>
            <select id="backup_id" name="backup_id" required>
                <option value="">Choose a backup</option>
                <?php foreach ($backups as $backup): ?>
                    <option value="<?= e($backup['id']) ?>" <?= is_string($_POST['backup_id'] ?? null) && strcasecmp($_POST['backup_id'], $backup['id']) === 0 ? 'selected' : '' ?>>
                        <?= e($backup['database_name']) ?> · <?= e(timestamp($backup['verified_at'], $config->get('APP_TIMEZONE', 'Asia/Kolkata'))) ?> · <?= e(substr($backup['id'], 0, 8)) ?>
                    </option>
                <?php endforeach ?>
            </select>
            <label for="target">New database name</label>
            <input id="target" name="target" maxlength="128" pattern="[A-Za-z][A-Za-z0-9_]*" required
                value="<?= e(is_string($_POST['target'] ?? null) ? $_POST['target'] : '') ?>" aria-describedby="target-hint">
            <p class="field-note" id="target-hint">Start with a letter. Use letters, numbers, and underscores.</p>
            <p class="alert info">The worker creates new files in SQL Server’s default data and log folders and checks the restored database for consistency.</p>
            <button class="button primary" type="submit">Queue restore</button>
        </form>
    <?php endif ?>
</section>
