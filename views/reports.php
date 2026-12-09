<div class="page-heading">
    <div><h1>Operation report</h1><p class="muted">Request dates use <?= e($config->get('APP_TIMEZONE', 'Asia/Kolkata')) ?>.</p></div>
    <?php if ($error === null): ?>
        <div class="page-actions no-print">
            <?php if ($print): ?>
                <a class="button secondary" href="<?= e(url('reports', $filters)) ?>">Back to reports</a>
                <button class="button primary" type="button" data-print>Print report</button>
            <?php else: ?>
                <a class="button secondary" href="<?= e(url('reports', ['format' => 'print'] + $filters)) ?>">Print view</a>
                <a class="button primary" href="<?= e(url('reports', ['format' => 'csv'] + $filters)) ?>">Download CSV</a>
            <?php endif ?>
        </div>
    <?php endif ?>
</div>
<section class="panel">
    <?php if (!$print) require __DIR__ . '/operation-filters.php'; ?>
    <?php if ($print): ?>
        <p class="report-scope">Operation <?= e(\DataResQ\OperationFilter::TYPES[$filters['type']] ?? 'All') ?> ·
            Status <?= e($filters['status'] === '' ? 'All' : operationStatus($filters['status'])) ?> ·
            Requested <?= e($filters['from'] ?: 'Any start date') ?> through <?= e($filters['to'] ?: 'Any end date') ?></p>
    <?php endif ?>
    <?php if ($error === null): ?>
        <dl class="report-summary">
            <div><dt>Total operations</dt><dd><?= e(array_sum($summary)) ?></dd></div>
            <?php foreach ($summary as $status => $count): ?>
                <div><dt><?= e(operationStatus($status)) ?></dt><dd><?= e($count) ?></dd></div>
            <?php endforeach ?>
        </dl>
        <?php require __DIR__ . '/operations-table.php'; ?>
        <?php if (!$print) require __DIR__ . '/operation-pagination.php'; ?>
    <?php endif ?>
</section>
