<div class="row">
    <!-- Status Card -->
    <div class="col-12 col-md-4 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0"><?= trans('admin_uex.stats') ?></h5>
                <button class="btn btn-sm btn-outline-secondary" hx-get="/admin/uex/status"
                        hx-target="#uex-stats-list" hx-swap="innerHTML"
                        title="<?= trans('admin_uex.refresh_stats') ?>">
                    <i class="bi bi-arrow-clockwise"></i>
                </button>
            </div>
            <div class="card-body">
                <ul class="list-group list-group-flush" id="uex-stats-list">
                    <?php include __DIR__ . '/_uex_stats.php'; ?>
                </ul>
            </div>
        </div>
    </div>

    <!-- Sync Interface -->
    <div class="col-12 col-md-8 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header">
                <h5 class="card-title mb-0"><?= trans('admin_uex.sync_actions') ?></h5>
            </div>
            <div class="card-body">
                <div id="sync-alerts"></div>

                <!-- Sync All -->
                <div class="d-grid gap-2 mb-4">
                    <button class="btn btn-primary btn-sync-all" id="btn-sync-all">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_all_btn') ?>
                    </button>
                </div>

                <hr>

                <!-- Individual Sync Buttons -->
                <div class="d-grid gap-2 mb-4">
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="star_systems">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_star_systems') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="orbits">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_orbits') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="planets">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_planets') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="moons">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_moons') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="cities">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_cities') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="space_stations">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_space_stations') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="outposts">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_outposts') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="factions">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_factions') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="jurisdictions">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_jurisdictions') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="vehicles">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_vehicles') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="commodities">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_commodities') ?>
                    </button>
                    <button class="btn btn-outline-primary btn-sync" data-endpoint="categories">
                        <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_categories') ?>
                    </button>
                </div>

                <hr>

                <!-- Items by Category -->
                <h6 class="mt-3"><?= trans('admin_uex.sync_items_by_category') ?></h6>
                <form id="items-sync-form" class="mt-2 text-start">
                    <div class="input-group mb-3">
                        <input class="form-control" list="categories_list" id="category_search_input" required
                               placeholder="<?= trans('admin_uex.category_search_placeholder') ?>" autocomplete="off">
                        <datalist id="categories_list">
                            <?php foreach ($categoriesNames as $cat): ?>
                                <option data-id="<?= htmlspecialchars((string)$cat->id) ?>"
                                        value="<?= htmlspecialchars($cat->name) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <button class="btn btn-primary" type="submit" id="btn-sync-items">
                            <i class="bi bi-cloud-download"></i> <?= trans('admin_uex.sync_items_btn') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Propagation Section -->
    <div class="col-12 mb-4">
        <div class="card shadow-sm">
            <div class="card-header">
                <h5 class="card-title mb-0"><?= trans('admin_uex.propagation_title') ?></h5>
            </div>
            <div class="card-body">
                <p class="text-muted small"><?= trans('admin_uex.propagation_desc') ?></p>

                <div id="propagate-alerts"></div>

                <div class="d-grid gap-2 mb-3">
                    <button class="btn btn-warning btn-propagate" id="btn-propagate">
                        <i class="bi bi-broadcast"></i> <?= trans('admin_uex.propagate_btn') ?>
                    </button>
                </div>

                <?php if (!empty($activeOrgs)): ?>
                    <h6 class="mt-3"><?= trans('admin_uex.active_containers') ?></h6>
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
                                    <?= trans('admin_uex.propagate_pending') ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted"><?= trans('admin_uex.no_active_containers') ?></p>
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

    async function performSync(endpoint, params = {}) {
        const formData = new FormData();
        formData.append('endpoint', endpoint);
        for (let key in params) {
            formData.append(key, params[key]);
        }

        const response = await fetch('/admin/uex/sync', {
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
            this.innerHTML = '<span class="spinner-grow spinner-grow-sm" role="status" aria-hidden="true"></span> <?= trans('admin_uex.syncing_in_progress') ?>';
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
        this.innerHTML = '<span class="spinner-grow spinner-grow-sm" role="status" aria-hidden="true"></span> <?= trans('admin_uex.syncing_in_progress') ?>';
        this.disabled = true;

        try {
            const formData = new FormData();
            const response = await fetch('/admin/uex/sync-all', {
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

    // Items by category form
    document.getElementById('items-sync-form').addEventListener('submit', async function(e) {
        e.preventDefault();
        const input = document.getElementById('category_search_input');
        const selectedOption = document.querySelector(`#categories_list option[value="${input.value}"]`);

        if (!selectedOption) {
            setAlert('sync-alerts', '<?= trans('admin_uex.select_valid_category') ?>', 'warning');
            return;
        }

        const categoryId = selectedOption.getAttribute('data-id');
        const btn = document.getElementById('btn-sync-items');
        const originalText = btn.innerHTML;
        btn.innerHTML = '<span class="spinner-grow spinner-grow-sm"></span>';
        btn.disabled = true;

        try {
            const data = await performSync('items', { id_category: categoryId });
            setAlert('sync-alerts', data.message || 'Error', data.success ? 'success' : 'danger');
        } catch (err) {
            setAlert('sync-alerts', 'Connection error', 'danger');
        }

        btn.innerHTML = originalText;
        btn.disabled = false;
    });

    // Propagate button
    document.getElementById('btn-propagate').addEventListener('click', async function() {
        const originalText = this.innerHTML;
        this.innerHTML = '<span class="spinner-grow spinner-grow-sm"></span> <?= trans('admin_uex.propagating') ?>';
        this.disabled = true;

        // Reset status badges
        document.querySelectorAll('.propagate-status').forEach(badge => {
            badge.className = 'badge bg-info rounded-pill propagate-status';
            badge.textContent = '<?= trans('admin_uex.propagate_in_progress') ?>';
        });

        try {
            const formData = new FormData();
            const response = await fetch('/admin/uex/propagate', {
                method: 'POST',
                body: formData,
                headers: { 'X-CSRF-Token': csrfToken }
            });
            const data = await response.json();
            setAlert('propagate-alerts', data.message || 'Error', data.success ? 'success' : 'danger');

            // Update per-org badges
            if (data.results) {
                for (const [slug, result] of Object.entries(data.results)) {
                    const badge = document.querySelector(`.propagate-status[data-slug="${slug}"]`);
                    if (badge) {
                        badge.className = `badge bg-${result.success ? 'success' : 'danger'} rounded-pill propagate-status`;
                        badge.textContent = result.success ? result.message : result.message;
                    }
                }
            }
        } catch (err) {
            setAlert('propagate-alerts', 'Connection error', 'danger');
        }

        this.innerHTML = originalText;
        this.disabled = false;
    });
});
</script>