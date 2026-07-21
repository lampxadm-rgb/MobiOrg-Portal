<?php

declare(strict_types=1);

/**
 * Org detail page — GET /org/{id}
 *
 * Shows org info, admins list, and action buttons (portal admin only).
 *
 * @var string $pageTitle
 * @var array  $org
 * @var array  $admins
 * @var bool   $isPortalAdmin
 */

$status = $org['status'] ?? 'pending';
$prov = $org['provisioning_state'] ?? 'queued';
$statusClass = [
    'pending'   => 'text-bg-warning',
    'active'    => 'text-bg-success',
    'suspended' => 'text-bg-danger',
][$status] ?? 'text-bg-secondary';
$provClass = [
    'queued'       => 'text-bg-secondary',
    'provisioning' => 'text-bg-info',
    'active'       => 'text-bg-success',
    'failed'       => 'text-bg-danger',
][$prov] ?? 'text-bg-secondary';

?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0">
        <i class="bi bi-building text-primary"></i>
        <?= htmlspecialchars($org['name']) ?>
    </h1>
    <a href="/orgs" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left"></i>
        <?= htmlspecialchars(trans($isPortalAdmin ? 'org.all' : 'org.your')) ?>
    </a>
</div>

<div class="row g-4">
    <!-- Org info -->
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0"><?= htmlspecialchars(trans('org.detail')) ?></h5>
            </div>
            <div class="card-body">
                <table class="table table-borderless">
                    <tbody>
                        <tr>
                            <th class="text-muted" style="width: 35%;"><?= htmlspecialchars(trans('org.field.name')) ?></th>
                            <td><?= htmlspecialchars($org['name']) ?></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.slug')) ?></th>
                            <td><code><?= htmlspecialchars($org['slug']) ?></code></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.status')) ?></th>
                            <td><span class="badge <?= $statusClass ?>"><?= htmlspecialchars(trans('org.status.' . $status)) ?></span></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.provisioning')) ?></th>
                            <td><span class="badge <?= $provClass ?>"><?= htmlspecialchars(trans('org.provisioning.' . $prov)) ?></span></td>
                        </tr>
                        <?php if (!empty($org['discord_guild_id'])): ?>
                            <tr>
                                <th class="text-muted"><?= htmlspecialchars(trans('org.field.guild')) ?></th>
                                <td><?= htmlspecialchars((string)$org['discord_guild_id']) ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php if (!empty($org['timezone'])): ?>
                            <tr>
                                <th class="text-muted"><?= htmlspecialchars(trans('org.field.timezone')) ?></th>
                                <td>
                                    <i class="bi bi-clock"></i>
                                    <?= htmlspecialchars($org['timezone']) ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.vhost')) ?></th>
                            <td>
                                <?php if ($status === 'active' && !empty($org['vhost_domain'])): ?>
                                    <a href="https://<?= htmlspecialchars($org['vhost_domain']) ?>" target="_blank">
                                        <?= htmlspecialchars($org['vhost_domain']) ?>
                                        <i class="bi bi-box-arrow-up-right small"></i>
                                    </a>
                                <?php else: ?>
                                    <?= htmlspecialchars($org['vhost_domain'] ?? '') ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.created_at')) ?></th>
                            <td><?= htmlspecialchars((string)($org['created_at'] ?? '')) ?></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.updated_at')) ?></th>
                            <td><?= htmlspecialchars((string)($org['updated_at'] ?? '')) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if ($prov === 'queued' || $prov === 'provisioning' || ($provisionStatus ?? 'none') === 'running'): ?>
        <!-- Provisioning status (visible to all — portal admin + org admin) -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-hdd-network"></i>
                    <?= htmlspecialchars(trans('org.field.provisioning')) ?>
                </h5>
            </div>
            <div class="card-body">
                <?php if (($provisionStatus ?? 'none') === 'running'): ?>
                    <?php (function() use ($provisionStatus, $org) {
                        $status = $provisionStatus;
                        $orgId = (int)$org['id'];
                        require __DIR__ . '/_provision_status.php';
                    })(); ?>
                <?php else: ?>
                    <div hx-get="/org/<?= (int)$org['id'] ?>/provision-status" hx-trigger="load" hx-swap="innerHTML">
                        <div class="text-center py-3">
                            <div class="spinner-grow spinner-grow-sm text-primary" role="status"></div>
                            <p class="text-muted small mt-2"><?= htmlspecialchars(trans('common.loading')) ?></p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($isPortalAdmin && $prov === 'active'): ?>
            <!-- Container Logs (HTMX lazy load) -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">
                        <i class="bi bi-terminal"></i>
                        <?= htmlspecialchars(trans('org.logs_title')) ?>
                    </h5>
                </div>
                <div class="card-body p-0">
                    <!-- Log type tabs + line count -->
                    <div class="d-flex justify-content-between align-items-center px-3 pt-3 flex-wrap gap-2">
                        <div class="btn-group btn-group-sm" id="log-type-group">
                            <button type="button" class="btn btn-outline-secondary active"
                                data-type="docker"
                                hx-get="/org/<?= (int)$org['id'] ?>/logs?type=docker&lines=100"
                                hx-target="#org-logs" hx-swap="innerHTML">
                                Docker
                            </button>
                            <button type="button" class="btn btn-outline-secondary"
                                data-type="error"
                                hx-get="/org/<?= (int)$org['id'] ?>/logs?type=error&lines=100"
                                hx-target="#org-logs" hx-swap="innerHTML">
                                Apache Error
                            </button>
                            <button type="button" class="btn btn-outline-secondary"
                                data-type="access"
                                hx-get="/org/<?= (int)$org['id'] ?>/logs?type=access&lines=100"
                                hx-target="#org-logs" hx-swap="innerHTML">
                                Apache Access
                            </button>
                            <button type="button" class="btn btn-outline-secondary"
                                data-type="rebuild"
                                hx-get="/org/<?= (int)$org['id'] ?>/logs?type=rebuild&lines=100"
                                hx-target="#org-logs" hx-swap="innerHTML">
                                Rebuild
                            </button>
                            <button type="button" class="btn btn-outline-secondary"
                                data-type="provision"
                                hx-get="/org/<?= (int)$org['id'] ?>/logs?type=provision&lines=100"
                                hx-target="#org-logs" hx-swap="innerHTML">
                                Provision
                            </button>
                        </div>
                        <div class="btn-group btn-group-sm" id="log-lines-group">
                            <button type="button" class="btn btn-outline-secondary" data-lines="50">50</button>
                            <button type="button" class="btn btn-outline-secondary active" data-lines="100">100</button>
                            <button type="button" class="btn btn-outline-secondary" data-lines="500">500</button>
                        </div>
                    </div>
                    <!-- Log output -->
                    <div id="org-logs" class="pt-0"
                        hx-get="/org/<?= (int)$org['id'] ?>/logs?type=docker&lines=100"
                        hx-trigger="load"
                        hx-swap="innerHTML">
                        <div class="text-center py-4">
                            <div class="spinner-grow spinner-grow-sm text-primary" role="status"></div>
                            <p class="text-muted small mt-2"><?= htmlspecialchars(trans('common.loading')) ?></p>
                        </div>
                    </div>
                </div>
            </div>
            <script>
            (function() {
                var currentType = 'docker';
                var currentLines = 100;
                var orgId = <?= (int)$org['id'] ?>;

                function reloadLogs() {
                    var url = '/org/' + orgId + '/logs?type=' + currentType + '&lines=' + currentLines;
                    htmx.ajax('GET', url, { target: '#org-logs', swap: 'innerHTML' });
                }

                // Log type buttons — update currentType and let HTMX handle the request
                document.querySelectorAll('#log-type-group button').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        document.querySelectorAll('#log-type-group button').forEach(function(b) { b.classList.remove('active'); });
                        this.classList.add('active');
                        currentType = this.dataset.type;
                    });
                });

                // Line count buttons — reload with the current type + new line count
                document.querySelectorAll('#log-lines-group button').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        document.querySelectorAll('#log-lines-group button').forEach(function(b) { b.classList.remove('active'); });
                        this.classList.add('active');
                        currentLines = parseInt(this.dataset.lines);
                        reloadLogs();
                    });
                });
            })();
            </script>
        <?php endif; ?>
    </div>

    <!-- Sidebar: Admins + Bot Status + Actions -->
    <div class="col-lg-4">
        <!-- Admins list -->
        <div class="card mb-4">
            <div class="card-header d-flex align-items-center">
                <h5 class="mb-0">
                    <i class="bi bi-people"></i>
                    <?= htmlspecialchars(trans('org.field.admins')) ?>
                </h5>
                <button type="button"
                    class="btn btn-sm btn-outline-primary ms-auto"
                    data-bs-toggle="modal"
                    data-bs-target="#addAdminModal">
                    <i class="bi bi-person-plus"></i>
                    <?= htmlspecialchars(trans('org.add_admin')) ?>
                </button>
            </div>
            <div class="card-body">
                <?php
                    $admins = $admins ?? [];
                    $ownerCount = $ownerCount ?? 0;
                    require __DIR__ . '/_admins.php';
                ?>
            </div>
        </div>

        <!-- Add Admin modal -->
        <div class="modal fade" id="addAdminModal" tabindex="-1" aria-labelledby="addAdminModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST"
                        action="/org/<?= (int)$org['id'] ?>/admins/add"
                        hx-post="/org/<?= (int)$org['id'] ?>/admins/add"
                        hx-target="#admins-list"
                        hx-swap="innerHTML">
                        <?= csrf_field() ?>
                        <div class="modal-header">
                            <h5 class="modal-title" id="addAdminModalLabel">
                                <i class="bi bi-person-plus"></i>
                                <?= htmlspecialchars(trans('org.add_admin')) ?>
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="adminQuery" class="form-label">
                                    <?= htmlspecialchars(trans('org.add_admin_query')) ?>
                                </label>
                                <input type="text"
                                    class="form-control"
                                    id="adminQuery"
                                    name="query"
                                    required
                                    autocomplete="off"
                                    placeholder="<?= htmlspecialchars(trans('org.add_admin_query_placeholder')) ?>">
                                <div class="form-text">
                                    <?= htmlspecialchars(trans('org.add_admin_query_help')) ?>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="adminRole" class="form-label">
                                    <?= htmlspecialchars(trans('org.add_admin_role')) ?>
                                </label>
                                <select class="form-select" id="adminRole" name="role">
                                    <option value="admin"><?= htmlspecialchars(trans('org.role_admin')) ?></option>
                                    <option value="owner"><?= htmlspecialchars(trans('org.role_owner')) ?></option>
                                </select>
                                <div class="form-text">
                                    <?= htmlspecialchars(trans('org.add_admin_role_help')) ?>
                                </div>
                            </div>
                            <div class="alert alert-info small mb-0" role="alert">
                                <i class="bi bi-info-circle"></i>
                                <?= htmlspecialchars(trans('org.add_admin_verification_help')) ?>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                                <?= htmlspecialchars(trans('common.cancel')) ?>
                            </button>
                            <button type="submit" class="btn btn-primary">
                                <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                                <i class="bi bi-person-check"></i>
                                <?= htmlspecialchars(trans('org.add_admin_submit')) ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Bot status (HTMX lazy load — real-time presence, per-org guild_id) -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-robot"></i>
                    <?= htmlspecialchars(trans('org.bot_status')) ?>
                </h5>
            </div>
            <div class="card-body" id="bot-status-container"
                hx-get="/org/<?= (int)$org['id'] ?>/bot-status"
                hx-trigger="load"
                hx-swap="innerHTML">
                <div class="text-center py-3">
                    <div class="spinner-grow spinner-grow-sm text-primary" role="status"></div>
                    <p class="text-muted small mt-2"><?= htmlspecialchars(trans('common.loading')) ?></p>
                </div>
            </div>
        </div>

        <!-- Actions (portal admin only) -->
        <?php if ($isPortalAdmin): ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">
                        <i class="bi bi-gear"></i>
                        <?= htmlspecialchars(trans('org.detail')) ?>
                    </h5>
                </div>
                <div class="card-body d-grid gap-2" id="org-actions-area">
                    <?php if ($status === 'active' || $status === 'pending'): ?>
                        <button type="button" class="btn btn-outline-warning w-100" data-bs-toggle="modal" data-bs-target="#suspendConfirmModal">
                            <i class="bi bi-pause-circle"></i>
                            <?= htmlspecialchars(trans('org.status.suspend')) ?>
                        </button>
                        <!-- Suspend confirmation modal -->
                        <div class="modal fade" id="suspendConfirmModal" tabindex="-1" aria-labelledby="suspendConfirmModalLabel" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title" id="suspendConfirmModalLabel">
                                            <i class="bi bi-exclamation-triangle text-warning"></i>
                                            <?= htmlspecialchars(trans('org.suspend_confirm_title')) ?>
                                        </h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">
                                        <p class="mb-0"><?= htmlspecialchars(trans('org.suspend_confirm_body')) ?></p>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                                            <?= htmlspecialchars(trans('common.cancel')) ?>
                                        </button>
                                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/suspend" class="d-inline">
                                            <?= csrf_field() ?>
                                            <button type="submit" class="btn btn-warning">
                                                <i class="bi bi-pause-circle"></i>
                                                <?= htmlspecialchars(trans('org.suspend_confirm_btn')) ?>
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($status === 'suspended'): ?>
                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/activate">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-success w-100">
                                <i class="bi bi-play-circle"></i>
                                <?= htmlspecialchars(trans('org.status.activate')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                    <form method="POST" action="/org/<?= (int)$org['id'] ?>/regenerate-secret">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-secondary w-100">
                            <i class="bi bi-arrow-repeat"></i>
                            <?= htmlspecialchars(trans('org.copy_secret')) ?>
                        </button>
                    </form>
                    <?php if ($prov !== 'active'): ?>
                        <div id="provision-button-area">
                        <?php if (($provisionStatus ?? 'none') === 'running'): ?>
                            <?php (function() use ($provisionStatus, $org) {
                                $status = $provisionStatus;
                                $orgId = (int)$org['id'];
                                require __DIR__ . '/_provision_status.php';
                            })(); ?>
                        <?php else: ?>
                            <form method="POST" action="/org/<?= (int)$org['id'] ?>/provision"
                                hx-post="/org/<?= (int)$org['id'] ?>/provision"
                                hx-target="#provision-button-area"
                                hx-swap="innerHTML"
                                hx-disabled-elt="this">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-outline-info w-100">
                                    <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                                    <i class="bi bi-hdd-network"></i>
                                    <?= htmlspecialchars(trans('org.provision')) ?>
                                </button>
                            </form>
                        <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div id="provision-button-area">
                        <?php if (($provisionStatus ?? 'none') === 'running'): ?>
                            <?php (function() use ($provisionStatus, $org) {
                                $status = $provisionStatus;
                                $orgId = (int)$org['id'];
                                require __DIR__ . '/_provision_status.php';
                            })(); ?>
                        <?php else: ?>
                            <form method="POST" action="/org/<?= (int)$org['id'] ?>/reprovision"
                                hx-post="/org/<?= (int)$org['id'] ?>/reprovision"
                                hx-target="#provision-button-area"
                                hx-swap="innerHTML"
                                hx-disabled-elt="this">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-outline-info w-100">
                                    <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                                    <i class="bi bi-arrow-repeat"></i>
                                    <?= htmlspecialchars(trans('org.reprovision')) ?>
                                </button>
                            </form>
                        <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($prov === 'active'): ?>
                        <!-- Restart Container (lighter than reprovision: git pull + .env + composer, no recreate) -->
                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/restart"
                            hx-post="/org/<?= (int)$org['id'] ?>/restart"
                            hx-target="#org-actions-area"
                            hx-swap="none"
                            hx-disabled-elt="this"
                            onsubmit="return confirm('<?= htmlspecialchars(trans('org.restart_confirm')) ?>')">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-warning w-100">
                                <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                                <i class="bi bi-arrow-clockwise"></i>
                                <?= htmlspecialchars(trans('org.restart')) ?>
                            </button>
                        </form>
                        <!-- Rebuild Image (rebuilds Docker image + recreates container; volumes preserved) -->
                        <div id="rebuild-button-area">
                        <?php if (($rebuildStatus ?? 'none') === 'running'): ?>
                            <?php (function() use ($rebuildStatus, $org) {
                                $status = $rebuildStatus;
                                $orgId = (int)$org['id'];
                                require __DIR__ . '/_rebuild_status.php';
                            })(); ?>
                        <?php else: ?>
                            <form method="POST" action="/org/<?= (int)$org['id'] ?>/rebuild"
                                hx-post="/org/<?= (int)$org['id'] ?>/rebuild"
                                hx-target="#rebuild-button-area"
                                hx-swap="innerHTML"
                                hx-disabled-elt="this"
                                onsubmit="return confirm('<?= htmlspecialchars(trans('org.rebuild_confirm')) ?>')">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-outline-danger w-100">
                                    <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                                    <i class="bi bi-hammer"></i>
                                    <?= htmlspecialchars(trans('org.rebuild')) ?>
                                </button>
                            </form>
                        <?php endif; ?>
                        </div>
                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/deprovision"
                            hx-post="/org/<?= (int)$org['id'] ?>/deprovision"
                            hx-target="#org-actions-area"
                            hx-swap="none"
                            hx-disabled-elt="this"
                            onsubmit="return confirm('<?= htmlspecialchars(trans('org.provisioning.confirm_deprovision')) ?>')">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-danger w-100">
                                <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                                <i class="bi bi-stop-circle"></i>
                                <?= htmlspecialchars(trans('org.deprovision')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($prov === 'failed'): ?>
                        <div class="alert alert-danger small py-1 px-2 mb-0">
                            <i class="bi bi-exclamation-triangle"></i>
                            <?= htmlspecialchars(trans('org.provisioning.failed')) ?>
                        </div>
                    <?php endif; ?>
                    <hr class="my-2">
                    <form method="POST" action="/org/<?= (int)$org['id'] ?>/delete"
                        hx-post="/org/<?= (int)$org['id'] ?>/delete"
                        hx-target="#org-actions-area"
                        hx-swap="none"
                        hx-disabled-elt="this"
                        onsubmit="return confirm('<?= htmlspecialchars(trans('org.delete_confirm')) ?>')">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-danger w-100">
                            <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                            <i class="bi bi-trash"></i>
                            <?= htmlspecialchars(trans('org.deleted')) ?>
                        </button>
                    </form>
                </div>
            </div>

            <!-- Container info -->
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">
                        <i class="bi bi-hdd-network"></i>
                        <?= htmlspecialchars(trans('org.container_info')) ?>
                    </h5>
                </div>
                <div class="card-body">
                    <?php if (!empty($org['internal_host'])): ?>
                        <table class="table table-borderless table-sm mb-0">
                            <tbody>
                                <tr>
                                    <th class="text-muted" style="width: 45%;"><?= htmlspecialchars(trans('org.field.container')) ?></th>
                                    <td>
                                        <?= htmlspecialchars($org['container_name'] ?? '') ?>
                                        <span class="text-muted small d-block">
                                            <?= htmlspecialchars($org['internal_host']) ?>:<?= (int)($org['internal_port'] ?? 80) ?>
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <th class="text-muted">
                                        <i class="bi bi-hammer"></i>
                                        <?= htmlspecialchars(trans('org.field.last_build')) ?>
                                    </th>
                                    <td>
                                        <?php
                                        $lastBuildDisplay = trans('org.not_available');
                                        if (!empty($containerCreatedAt)) {
                                            try {
                                                // Docker {{.Created}} is ISO 8601 with nanoseconds
                                                // and a trailing Z (e.g. 2026-07-13T15:42:19.123456789Z).
                                                // Strip the fractional seconds to get a parseable RFC 3339 timestamp.
                                                $normalized = preg_replace('/\.\d+/', '', $containerCreatedAt);
                                                $dt = new \DateTimeImmutable($normalized);
                                                $lastBuildDisplay = $dt->format('Y-m-d H:i:s');
                                            } catch (\Throwable $e) {
                                                $lastBuildDisplay = (string) $containerCreatedAt;
                                            }
                                        }
                                        ?>
                                        <?php if (!empty($containerCreatedAt)): ?>
                                            <?= htmlspecialchars($lastBuildDisplay) ?>
                                        <?php else: ?>
                                            <span class="text-muted"><?= htmlspecialchars($lastBuildDisplay) ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th class="text-muted">
                                        <i class="bi bi-arrow-clockwise"></i>
                                        <?= htmlspecialchars(trans('org.field.last_restart')) ?>
                                    </th>
                                    <td>
                                        <?php
                                        $lastRestartDisplay = trans('org.not_available');
                                        if (!empty($containerStartedAt)) {
                                            try {
                                                // Docker {{.State.StartedAt}} is ISO 8601 with nanoseconds
                                                // and a trailing Z (e.g. 2026-07-13T15:42:19.123456789Z).
                                                // Strip the fractional seconds to get a parseable RFC 3339 timestamp.
                                                $normalized = preg_replace('/\.\d+/', '', $containerStartedAt);
                                                $dt = new \DateTimeImmutable($normalized);
                                                $lastRestartDisplay = $dt->format('Y-m-d H:i:s');
                                            } catch (\Throwable $e) {
                                                $lastRestartDisplay = (string) $containerStartedAt;
                                            }
                                        }
                                        ?>
                                        <?php if (!empty($containerStartedAt)): ?>
                                            <?= htmlspecialchars($lastRestartDisplay) ?>
                                        <?php else: ?>
                                            <span class="text-muted"><?= htmlspecialchars($lastRestartDisplay) ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th class="text-muted"><?= htmlspecialchars(trans('org.field.db_name')) ?></th>
                                    <td><code><?= htmlspecialchars($org['db_name'] ?? '') ?></code></td>
                                </tr>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p class="text-muted small mb-0">
                            <i class="bi bi-x-circle"></i>
                            <?= htmlspecialchars(trans('org.container_not_running')) ?>
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

