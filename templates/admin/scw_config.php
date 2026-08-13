<div class="row">
    <!-- Status Card -->
    <div class="col-12 col-md-4 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0"><?= trans('admin_scw.stats') ?></h5>
                <button class="btn btn-sm btn-outline-secondary" hx-get="/admin/scw/status"
                        hx-target="#scw-stats-list" hx-swap="innerHTML"
                        title="<?= trans('admin_scw.refresh_stats') ?>">
                    <i class="bi bi-arrow-clockwise"></i>
                </button>
            </div>
            <div class="card-body">
                <ul class="list-group list-group-flush" id="scw-stats-list">
                    <?php include __DIR__ . '/_scw_stats.php'; ?>
                </ul>
            </div>
        </div>
    </div>

    <!-- Sync Interface -->
    <div class="col-12 col-md-8 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header">
                <h5 class="card-title mb-0"><?= trans('admin_scw.sync_actions') ?></h5>
            </div>
            <div class="card-body">
                <p class="text-muted small"><?= trans('admin_scw.description') ?></p>

                <div id="sync-alerts"></div>

                <!-- Sync All -->
                <div class="d-grid gap-2 mb-2">
                    <button class="btn btn-primary btn-sync-all" id="btn-sync-all">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_scw.sync_all_btn') ?>
                    </button>
                </div>
                <p class="text-muted small mb-4"><?= trans('admin_scw.auto_skip_note') ?></p>

                <hr>

                <!-- Individual Sync Buttons -->
                <div class="d-grid gap-2 mb-4">
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="vehicles">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_scw.sync_vehicles') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="ship_matrix_vehicles">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_scw.sync_shipmatrix') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="items">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_scw.sync_items') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="commodities">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_scw.sync_commodities') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="locations">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_scw.sync_locations') ?>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Propagation Section -->
    <div class="col-12 mb-4">
        <div class="card shadow-sm">
            <div class="card-header">
                <h5 class="card-title mb-0"><?= trans('admin_scw.propagation_title') ?></h5>
            </div>
            <div class="card-body">
                <p class="text-muted small"><?= trans('admin_scw.propagation_desc') ?></p>

                <div id="propagate-alerts"></div>

                <div class="d-grid gap-2 mb-3">
                    <button class="btn btn-warning btn-propagate" id="btn-propagate">
                        <i class="bi bi-broadcast"></i> <?= trans('admin_scw.propagate_btn') ?>
                    </button>
                </div>

                <?php if (!empty($activeOrgs)): ?>
                    <h6 class="mt-3"><?= trans('admin_scw.active_containers') ?></h6>
                    <ul class="list-group list-group-flush" id="propagate-results">
                        <?php foreach ($activeOrgs as $org): ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center"
                                data-slug="<?= htmlspecialchars($org['slug']) ?>">
                                <span>
                                    <strong><?= htmlspecialchars($org['name']) ?></strong>
                                    <small class="text-muted">(dsc-<?= htmlspecialchars($org['slug']) ?>)</small>
                                </span>
                                <span class="badge bg-secondary rounded-pill propagate-status"
                                      data-slug="<?= htmlspecialchars($org['slug']) ?>">
                                    <?= trans('admin_scw.propagate_pending') ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted"><?= trans('admin_scw.no_active_containers') ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

    function setAlert(containerId, message, type) {
        const wrap = document.getElementById(containerId);
        wrap.innerHTML = `<div class="alert alert-${type} alert-dismissible fade show" role="alert">
            ${message}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>`;
    }

    async function performSync(endpoint) {
        const formData = new FormData();
        formData.append('endpoint', endpoint);

        const response = await fetch('/admin/scw/sync', {
            method: 'POST',
            body: formData,
            headers: { 'X-CSRF-Token': csrfToken }
        });
        return response.json();
    }

    // Individual sync buttons
    document.querySelectorAll('.btn-sync').forEach(btn => {
        btn.addEventListener('click', async function() {
            const endpoint = this.getAttribute('data-endpoint');
            const originalText = this.innerHTML;
            this.innerHTML = '<span class="spinner-grow spinner-grow-sm" role="status" aria-hidden="true"></span> <?= trans('admin_scw.syncing_in_progress') ?>';
            this.disabled = true;

            try {
                const data = await performSync(endpoint);
                setAlert('sync-alerts', data.message || 'Error', data.success ? 'success' : 'danger');
            } catch (err) {
                setAlert('sync-alerts', 'Connection error', 'danger');
            }

            this.innerHTML = originalText;
            this.disabled = false;
        });
    });

    // Sync All button
    document.getElementById('btn-sync-all').addEventListener('click', async function() {
        const originalText = this.innerHTML;
        this.innerHTML = '<span class="spinner-grow spinner-grow-sm" role="status" aria-hidden="true"></span> <?= trans('admin_scw.syncing_in_progress') ?>';
        this.disabled = true;

        try {
            const formData = new FormData();
            const response = await fetch('/admin/scw/sync-all', {
                method: 'POST',
                body: formData,
                headers: { 'X-CSRF-Token': csrfToken }
            });
            const data = await response.json();
            setAlert('sync-alerts', data.message || 'Error', data.success ? 'success' : 'danger');
        } catch (err) {
            setAlert('sync-alerts', 'Connection error', 'danger');
        }

        this.innerHTML = originalText;
        this.disabled = false;
    });

    // Propagate button
    document.getElementById('btn-propagate').addEventListener('click', async function() {
        const originalText = this.innerHTML;
        this.innerHTML = '<span class="spinner-grow spinner-grow-sm"></span> <?= trans('admin_scw.propagating') ?>';
        this.disabled = true;

        document.querySelectorAll('.propagate-status').forEach(badge => {
            badge.className = 'badge bg-info rounded-pill propagate-status';
            badge.textContent = '<?= trans('admin_scw.propagate_in_progress') ?>';
        });

        // Timeout slightly below the PHP set_time_limit(600) so the browser
        // reports a timeout instead of hanging indefinitely.
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 590000);

        try {
            const formData = new FormData();
            const response = await fetch('/admin/scw/propagate', {
                method: 'POST',
                body: formData,
                headers: { 'X-CSRF-Token': csrfToken },
                signal: controller.signal
            });
            clearTimeout(timeoutId);

            if (!response.ok) {
                const text = await response.text().catch(() => '');
                setAlert('propagate-alerts',
                    `HTTP ${response.status} ${response.statusText}${text ? ': ' + text.substring(0, 500) : ''}`,
                    'danger');
                return;
            }

            let data;
            try {
                data = await response.json();
            } catch (parseErr) {
                const text = await response.text().catch(() => '');
                setAlert('propagate-alerts',
                    `Invalid response from server${text ? ': ' + text.substring(0, 500) : ''}`,
                    'danger');
                return;
            }

            setAlert('propagate-alerts', data.message || 'Error', data.success ? 'success' : 'danger');

            if (data.results) {
                for (const [slug, result] of Object.entries(data.results)) {
                    const badge = document.querySelector(`.propagate-status[data-slug="${slug}"]`);
                    if (badge) {
                        badge.className = `badge bg-${result.success ? 'success' : 'danger'} rounded-pill propagate-status`;
                        badge.textContent = result.message;
                    }
                }
            }
        } catch (err) {
            clearTimeout(timeoutId);
            if (err.name === 'AbortError') {
                setAlert('propagate-alerts', 'Request timed out (590s). The operation may still be running on the server — check container tables after a few minutes.', 'warning');
            } else {
                setAlert('propagate-alerts', `Connection error: ${err.message}`, 'danger');
            }
        }

        this.innerHTML = originalText;
        this.disabled = false;
    });
});
</script>