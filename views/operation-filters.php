<form class="operation-filters" method="get" action="/index.php">
    <input type="hidden" name="page" value="<?= e($page) ?>">
    <label for="type">Operation
        <select id="type" name="type">
            <option value="">All operations</option>
            <?php foreach (\DataResQ\OperationFilter::FILTER_TYPES as $value => $label): ?>
                <option value="<?= e($value) ?>" <?= ($filters['type'] ?? '') === $value ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label for="status">Status
        <select id="status" name="status">
            <option value="">All statuses</option>
            <?php foreach (\DataResQ\OperationFilter::STATUSES as $value): ?>
                <option value="<?= e($value) ?>" <?= ($filters['status'] ?? '') === $value ? 'selected' : '' ?>><?= e(operationStatus($value)) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label for="from">Requested from
        <input id="from" type="date" name="from" value="<?= e($filters['from'] ?? '') ?>">
    </label>
    <label for="to">Requested through
        <input id="to" type="date" name="to" value="<?= e($filters['to'] ?? '') ?>">
    </label>
    <div class="page-actions">
        <button class="button primary" type="submit">Apply filters</button>
        <a class="button secondary" href="<?= e(url($page)) ?>">Clear</a>
    </div>
</form>
