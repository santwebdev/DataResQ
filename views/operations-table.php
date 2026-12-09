<?php if ($operations === []): ?>
    <div class="empty-state"><h3>No matching operations</h3></div>
<?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>Database / operation</th><th>Status</th><th>Requested</th><th>Result</th></tr></thead>
        <tbody>
        <?php $timezone = $config->get('APP_TIMEZONE', 'Asia/Kolkata'); ?>
        <?php foreach ($operations as $operation): ?>
            <?php $restoredFiles = empty($operation['restored_files']) ? [] : json_decode($operation['restored_files'], true); ?>
            <tr>
                <td>
                    <strong><?= e($operation['database_name']) ?></strong>
                    <?php if ($operation['restore_target'] !== null): ?>
                        <small class="cell-note">Target <?= e($operation['restore_target']) ?></small>
                    <?php endif ?>
                    <small class="cell-note"><?= e(\DataResQ\OperationFilter::TYPES[$operation['operation_type']]) ?> · <?= e($operation['user_name']) ?></small>
                    <?php if (empty($print)): ?>
                        <details>
                            <summary>Operation details</summary>
                            <dl class="operation-details">
                                <dt>ID</dt><dd><?= e($operation['id']) ?></dd>
                                <dt>Backup file</dt><dd><?= e($operation['backup_path']) ?></dd>
                                <dt>Started</dt><dd><?= e(timestamp($operation['started_at'], $timezone)) ?></dd>
                                <dt>Finished</dt><dd><?= e(timestamp($operation['finished_at'], $timezone)) ?></dd>
                                <?php foreach ($restoredFiles ?? [] as $file): ?>
                                    <dt><?= e($file['logical']) ?></dt><dd><?= e($file['path']) ?></dd>
                                <?php endforeach ?>
                            </dl>
                        </details>
                    <?php else: ?>
                        <small class="cell-note">ID <?= e($operation['id']) ?></small>
                    <?php endif ?>
                </td>
                <td><span class="badge <?= e($operation['status']) ?>"><?= e(operationStatus($operation['status'])) ?></span></td>
                <td><?= e(timestamp($operation['created_at'], $timezone)) ?></td>
                <td class="result-cell">
                    <?= e($operation['message'] ?: 'Waiting for a worker.') ?>
                    <?php if ($operation['error_reference']): ?><small class="cell-note">Reference <?= e($operation['error_reference']) ?></small><?php endif ?>
                </td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
<?php endif ?>
