<div class="page-heading">
    <div><h1>Configuration</h1><p class="muted">Manage approvals, backup storage, and display preferences.</p></div>
</div>
<div class="form-grid">
    <?php if ($settingsData !== null && $approvalCandidates !== null): ?>
        <section class="panel form-panel">
            <h2>Workspace settings</h2>
            <form method="post" action="<?= e(url('settings')) ?>" class="stack">
                <input type="hidden" name="csrf" value="<?= e(\DataResQ\Security::csrfToken()) ?>">
                <input type="hidden" name="action" value="save-settings">
                <input type="hidden" name="revision" value="<?= e($settingsData['revision']) ?>">
                <fieldset class="approval-list">
                    <legend>Approved source databases</legend>
                    <p class="field-note">Approve databases discovered on this SQL Server for backup and restore. <a class="text-link" href="<?= e(url('settings')) ?>">Refresh database list</a></p>
                    <?php foreach ($approvalCandidates as $database): ?>
                        <?php $name = $database['name']; ?>
                        <label>
                            <input type="checkbox" name="approved[]" value="<?= e($name) ?>"
                                <?= in_array($name, $settingsData['approved_databases'], true) ? 'checked' : '' ?>>
                            <span><?= e($name) ?>
                                <small class="cell-note"><?= e($database['state_desc'] === null ? 'Unavailable on this connection'
                                    : operationStatus(strtolower($database['state_desc'])) . ($database['is_read_only'] ? ' · Read only' : '')) ?></small>
                            </span>
                        </label>
                    <?php endforeach ?>
                    <?php if ($approvalCandidates === []): ?><p>No user databases are visible on this SQL Server.</p><?php endif ?>
                </fieldset>
                <fieldset class="approval-list">
                    <legend>Scheduled database protection</legend>
                    <p class="field-note">Enable a daily recovery full backup and a transaction log backup every 15 minutes on approved databases that use FULL recovery.</p>
                    <?php foreach ($approvalCandidates as $database): ?>
                        <?php $name = $database['name']; $enabled = in_array($name, $settingsData['scheduled_databases'] ?? [], true); ?>
                        <?php if (($database['recovery_model_desc'] ?? null) !== 'FULL' && !$enabled) continue; ?>
                        <label><input type="checkbox" name="scheduled[]" value="<?= e($name) ?>" <?= $enabled ? 'checked' : '' ?>>
                            <span><?= e($name) ?></span></label>
                    <?php endforeach ?>
                </fieldset>
                <label for="backup_directory">Backup directory on the SQL Server host</label>
                <input id="backup_directory" name="backup_directory" maxlength="180" required value="<?= e($settingsData['backup_directory']) ?>">
                <label for="display_timezone">Display timezone</label>
                <select id="display_timezone" name="display_timezone" required>
                    <?php foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC) as $name): ?>
                        <option value="<?= e($name) ?>" <?= $name === $settingsData['display_timezone'] ? 'selected' : '' ?>><?= e($name) ?></option>
                    <?php endforeach ?>
                </select>
                <input type="hidden" name="approval_list" value="present">
                <button class="button primary" type="submit">Save configuration</button>
            </form>
        </section>
    <?php endif ?>
    <div>
        <section class="panel form-panel">
            <h2>SQL Server connection</h2>
            <dl class="settings-list">
                <dt>Instance</dt><dd><?= e($config->get('DB_SERVER')) ?></dd>
                <dt>Metadata database</dt><dd><?= e($config->get('DB_DATABASE')) ?></dd>
                <dt>Authentication</dt><dd><?= $config->get('DB_USERNAME') === '' ? 'Windows identity' : 'SQL Server login' ?></dd>
                <dt>Encryption requested</dt><dd><?= e($config->get('DB_ENCRYPT', 'yes')) ?></dd>
                <dt>Trust server certificate</dt><dd><?= e($config->get('DB_TRUST_SERVER_CERTIFICATE', 'no')) ?></dd>
            </dl>
        </section>
        <section class="panel form-panel">
            <h2>Worker connection</h2>
            <p><span class="status-dot <?= $workerOnline ? 'online' : '' ?>"></span> <?= $workerOnline ? 'Recent worker heartbeat' : 'No recent worker heartbeat' ?></p>
            <code>php scripts/console.php worker</code>
        </section>
    </div>
</div>
<?php if ($settingsData !== null): ?>
    <section class="panel">
        <div class="panel-heading"><div><h2>Configuration changes</h2><p>Latest 50 changes with the administrator and time.</p></div></div>
        <?php if ($audit === []): ?><div class="empty-state"><h3>No configuration changes recorded</h3></div>
        <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Changed by</th><th>Time</th><th>Setting</th><th>Previous value</th><th>New value</th></tr></thead>
                <tbody>
                <?php $labels = ['approved_databases' => 'Approved databases', 'scheduled_databases' => 'Scheduled protection', 'backup_directory' => 'Backup directory', 'display_timezone' => 'Display timezone']; ?>
                <?php foreach ($audit as $change): ?>
                    <?php foreach ($labels as $key => $label): ?>
                        <?php $before = $change['previous_values'][$key] ?? []; $after = $change['new_values'][$key] ?? []; ?>
                        <?php if ($before === $after) continue; ?>
                        <tr>
                            <td><?= e($change['user_name']) ?></td>
                            <td><?= e(timestamp($change['changed_at'], $settingsData['display_timezone'])) ?></td>
                            <td><?= e($label) ?></td>
                            <td><?= e(is_array($before) ? (implode(', ', $before) ?: 'None') : $before) ?></td>
                            <td><?= e(is_array($after) ? (implode(', ', $after) ?: 'None') : $after) ?></td>
                        </tr>
                    <?php endforeach ?>
                <?php endforeach ?>
                </tbody>
            </table></div>
        <?php endif ?>
    </section>
<?php endif ?>
