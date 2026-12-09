<?php if ($pageNumber > 1 || $hasNext): ?>
    <nav class="operation-pagination" aria-label="Operation pages">
        <?php if ($pageNumber > 1): ?>
            <a class="button secondary" href="<?= e(url($page, ['p' => $pageNumber - 1] + $filters)) ?>">Previous</a>
        <?php endif ?>
        <span>Page <?= e($pageNumber) ?></span>
        <?php if ($hasNext): ?>
            <a class="button secondary" href="<?= e(url($page, ['p' => $pageNumber + 1] + $filters)) ?>">Next</a>
        <?php endif ?>
    </nav>
<?php endif ?>
