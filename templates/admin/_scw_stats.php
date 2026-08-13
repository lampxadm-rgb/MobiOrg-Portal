<div class="row" id="scw-stats-content">
    <?php if (!empty($lastSyncInfo)): ?>
        <li class="list-group-item d-flex justify-content-between align-items-center flex-column align-items-stretch">
            <div class="d-flex justify-content-between align-items-center w-100">
                <span><?= trans('admin_scw.api_version') ?></span>
                <span class="badge bg-info rounded-pill"><?= htmlspecialchars($lastSyncInfo['api_version'] ?? '—') ?></span>
            </div>
            <div class="d-flex justify-content-between align-items-center w-100 mt-1">
                <span><?= trans('admin_scw.stored_version') ?></span>
                <span class="badge bg-secondary rounded-pill"><?= htmlspecialchars($lastSyncInfo['stored_version'] !== '' ? $lastSyncInfo['stored_version'] : '—') ?></span>
            </div>
            <?php if (!empty($lastSyncInfo['updated_at'])): ?>
                <small class="text-muted mt-1 w-100 text-end">
                    <?= trans('admin_scw.last_sync_at') ?>: <?= htmlspecialchars($lastSyncInfo['updated_at']) ?>
                </small>
            <?php endif; ?>
        </li>
    <?php endif; ?>
    <?php foreach ([
        'vehicles' => trans('admin_scw.vehicles'),
        'shipmatrix' => trans('admin_scw.shipmatrix'),
        'concept' => trans('admin_scw.concept'),
        'items' => trans('admin_scw.items'),
        'commodities' => trans('admin_scw.commodities'),
        'locations' => trans('admin_scw.locations'),
        'manufacturers' => trans('admin_scw.manufacturers'),
        'loaners' => trans('admin_scw.loaners'),
    ] as $key => $label): ?>
        <li class="list-group-item d-flex justify-content-between align-items-center">
            <?= htmlspecialchars($label) ?>
            <span class="badge bg-primary rounded-pill"><?= (int)($stats[$key] ?? 0) ?></span>
        </li>
    <?php endforeach; ?>
</div>