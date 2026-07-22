<?php

declare(strict_types=1);

/**
 * Base image admin dashboard — GET /admin/image
 *
 * Shows the shared base Docker image (dsc-instance:base) info, rebuild button
 * (build-only), and apply-to-all button (recreate all active containers).
 *
 * @var string      $pageTitle
 * @var array|null  $imageInfo       ['id' => sha256:..., 'created' => ISO8601, 'size' => bytes] or null
 * @var bool        $imageExists      Whether dsc-instance:base exists
 * @var string      $rebuildStatus    running|success|failed|none
 * @var string      $rebuildLog       Rebuild log tail (for initial display)
 * @var string      $applyStatus      running|success|failed|none
 * @var string      $applyLog          Apply log tail
 * @var int         $activeCount       Number of active org containers
 * @var array       $activeSlugs       List of active org slugs
 */
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0">
        <i class="bi bi-stack text-primary"></i>
        <?= htmlspecialchars(trans('admin_image.title')) ?>
    </h1>
    <a href="/orgs" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left"></i>
        <?= htmlspecialchars(trans('org.all')) ?>
    </a>
</div>

<div class="row g-4">
    <!-- Main content -->
    <div class="col-lg-8">
        <!-- Image Information -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-info-circle"></i>
                    <?= htmlspecialchars(trans('admin_image.image_info')) ?>
                </h5>
            </div>
            <div class="card-body">
                <?php if (!$imageExists): ?>
                    <div class="alert alert-warning">
                        <i class="bi bi-exclamation-triangle"></i>
                        <?= htmlspecialchars(trans('admin_image.image_not_found')) ?>
                    </div>
                <?php else: ?>
                    <?php
                    // Format image ID (truncate sha256:... to first 19 chars)
                    $imageIdShort = $imageInfo['id'] ?? '';
                    if (strlen($imageIdShort) > 19) {
                        $imageIdShort = substr($imageIdShort, 0, 19) . '...';
                    }

                    // Format creation date
                    $createdDisplay = $imageInfo['created'] ?? '';
                    if ($createdDisplay !== '') {
                        try {
                            $normalized = preg_replace('/\.\d+/', '', $createdDisplay);
                            $dt = new \DateTimeImmutable($normalized);
                            $createdDisplay = $dt->format('Y-m-d H:i:s');
                        } catch (\Throwable $e) {
                            // Keep raw value
                        }
                    }

                    // Format size (bytes → human-readable)
                    $sizeBytes = (int)($imageInfo['size'] ?? 0);
                    $sizeDisplay = '';
                    if ($sizeBytes > 0) {
                        if ($sizeBytes >= 1073741824) {
                            $sizeDisplay = number_format($sizeBytes / 1073741824, 2) . ' GB';
                        } elseif ($sizeBytes >= 1048576) {
                            $sizeDisplay = number_format($sizeBytes / 1048576, 2) . ' MB';
                        } elseif ($sizeBytes >= 1024) {
                            $sizeDisplay = number_format($sizeBytes / 1024, 2) . ' KB';
                        } else {
                            $sizeDisplay = $sizeBytes . ' B';
                        }
                    }
                    ?>
                    <table class="table table-borderless">
                        <tbody>
                            <tr>
                                <th class="text-muted" style="width: 35%;"><?= htmlspecialchars(trans('admin_image.image_name')) ?></th>
                                <td><code>dsc-instance:base</code></td>
                            </tr>
                            <tr>
                                <th class="text-muted"><?= htmlspecialchars(trans('admin_image.image_id')) ?></th>
                                <td><code><?= htmlspecialchars($imageIdShort) ?></code></td>
                            </tr>
                            <tr>
                                <th class="text-muted"><?= htmlspecialchars(trans('admin_image.image_created')) ?></th>
                                <td><?= htmlspecialchars($createdDisplay) ?></td>
                            </tr>
                            <tr>
                                <th class="text-muted"><?= htmlspecialchars(trans('admin_image.image_size')) ?></th>
                                <td><?= htmlspecialchars($sizeDisplay) ?></td>
                            </tr>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

        <!-- Logs (HTMX lazy load) -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-terminal"></i>
                    <?= htmlspecialchars(trans('admin_image.logs_title')) ?>
                </h5>
            </div>
            <div class="card-body p-0">
                <!-- Log type tabs + line count -->
                <div class="d-flex justify-content-between align-items-center px-3 pt-3 flex-wrap gap-2">
                    <div class="btn-group btn-group-sm" id="image-log-type-group">
                        <button type="button" class="btn btn-outline-secondary active"
                            data-type="rebuild"
                            hx-get="/admin/image/logs?type=rebuild&lines=100"
                            hx-target="#image-logs" hx-swap="innerHTML">
                            <?= htmlspecialchars(trans('admin_image.rebuild_log_title')) ?>
                        </button>
                        <button type="button" class="btn btn-outline-secondary"
                            data-type="apply"
                            hx-get="/admin/image/logs?type=apply&lines=100"
                            hx-target="#image-logs" hx-swap="innerHTML">
                            <?= htmlspecialchars(trans('admin_image.apply_log_title')) ?>
                        </button>
                    </div>
                    <div class="btn-group btn-group-sm" id="image-log-lines-group">
                        <button type="button" class="btn btn-outline-secondary" data-lines="50">50</button>
                        <button type="button" class="btn btn-outline-secondary active" data-lines="100">100</button>
                        <button type="button" class="btn btn-outline-secondary" data-lines="500">500</button>
                    </div>
                </div>
                <!-- Log output -->
                <div id="image-logs" class="pt-0"
                    hx-get="/admin/image/logs?type=rebuild&lines=100"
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
            var currentType = 'rebuild';
            var currentLines = 100;

            function reloadLogs() {
                var url = '/admin/image/logs?type=' + currentType + '&lines=' + currentLines;
                htmx.ajax('GET', url, { target: '#image-logs', swap: 'innerHTML' });
            }

            document.querySelectorAll('#image-log-type-group button').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    document.querySelectorAll('#image-log-type-group button').forEach(function(b) { b.classList.remove('active'); });
                    this.classList.add('active');
                    currentType = this.dataset.type;
                });
            });

            document.querySelectorAll('#image-log-lines-group button').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    document.querySelectorAll('#image-log-lines-group button').forEach(function(b) { b.classList.remove('active'); });
                    this.classList.add('active');
                    currentLines = parseInt(this.dataset.lines);
                    reloadLogs();
                });
            });
        })();
        </script>
    </div>

    <!-- Sidebar: Rebuild + Apply actions -->
    <div class="col-lg-4">
        <!-- Rebuild Image -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-hammer"></i>
                    <?= htmlspecialchars(trans('admin_image.rebuild')) ?>
                </h5>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    <?= htmlspecialchars(trans('admin_image.rebuild_help')) ?>
                </p>
                <div id="image-rebuild-area">
                <?php if (($rebuildStatus ?? 'none') === 'running'): ?>
                    <?php (function() use ($rebuildStatus, $rebuildLog) {
                        $status = $rebuildStatus;
                        $log = $rebuildLog ?? '';
                        require __DIR__ . '/_image_rebuild_status.php';
                    })(); ?>
                <?php else: ?>
                    <?php
                    $status = $rebuildStatus ?? 'none';
                    $log = $rebuildLog ?? '';
                    require __DIR__ . '/_image_rebuild_status.php';
                    ?>
                <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Apply to All Containers -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-arrow-repeat"></i>
                    <?= htmlspecialchars(trans('admin_image.apply')) ?>
                </h5>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-2">
                    <?= htmlspecialchars(trans('admin_image.active_count', ['count' => $activeCount])) ?>
                </p>
                <p class="text-muted small mb-3">
                    <?= htmlspecialchars(trans('admin_image.apply_help')) ?>
                </p>
                <div id="image-apply-area">
                <?php if (($applyStatus ?? 'none') === 'running'): ?>
                    <?php (function() use ($applyStatus, $applyLog, $activeCount) {
                        $status = $applyStatus;
                        $log = $applyLog ?? '';
                        require __DIR__ . '/_image_apply_status.php';
                    })(); ?>
                <?php else: ?>
                    <?php
                    $status = $applyStatus ?? 'none';
                    $log = $applyLog ?? '';
                    require __DIR__ . '/_image_apply_status.php';
                    ?>
                <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>