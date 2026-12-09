<div class="page-heading">
    <div><h1>Operation history</h1><p class="muted">Track backup and restore requests and their results.</p></div>
    <a class="button secondary" href="<?= e(url('history', ['p' => $pageNumber] + $filters)) ?>">Refresh history</a>
</div>
<section class="panel">
    <?php require __DIR__ . '/operation-filters.php'; ?>
    <?php require __DIR__ . '/operations-table.php'; ?>
    <?php require __DIR__ . '/operation-pagination.php'; ?>
</section>
<p class="alert info">Before closing a job that needs review, check SQL Server activity and any files or databases the job created.</p>
