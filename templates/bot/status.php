<?php

declare(strict_types=1);

/**
 * Bot status dashboard — GET /bot
 *
 * Shows the production bot container status and management actions.
 *
 * @var string $pageTitle
 * @var array  $status       Bot container status from BotService::getStatus()
 * @var bool   $imageExists  Whether dsc-bot:latest image exists
 */

$running = $status['running'] ?? false;
$healthy = $status['healthy'] ?? null;
$ip = $status['ip'] ?? null;
$uptime = $status['uptime'] ?? '';
$image = $status['image'] ?? '';
$error = $status['error'] ?? null;

// Status badge
if (!$running) {
    $statusBadge = '<span class="badge text-bg-danger">' . htmlspecialchars(trans('bot.status_stopped')) . '</span>';
} elseif ($healthy === false) {
    $statusBadge = '<span class="badge text-bg-warning">' . htmlspecialchars(trans('bot.status_unhealthy')) . '</span>';
} elseif ($healthy === true) {
    $statusBadge = '<span class="badge text-bg-success">' . htmlspecialchars(trans('bot.status_healthy')) . '</span>';
} else {
    $statusBadge = '<span class="badge text-bg-info">' . htmlspecialchars(trans('bot.status_running')) . '</span>';
}
?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0">
        <i class="bi bi-robot text-primary"></i>
        <?= htmlspecialchars(trans('bot.title')) ?>
    </h1>
    <a href="/orgs" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left"></i>
        <?= htmlspecialchars(trans('org.all')) ?>
    </a>
</div>

<div class="row g-4">
    <!-- Status -->
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-activity"></i>
                    <?= htmlspecialchars(trans('bot.status_title')) ?>
                </h5>
            </div>
            <div class="card-body">
                <?php if ($error !== null && !$running): ?>
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-triangle"></i>
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <?php if (!$imageExists && !$running): ?>
                    <div class="alert alert-warning">
                        <i class="bi bi-exclamation-triangle"></i>
                        <?= htmlspecialchars(trans('bot.image_not_found')) ?>
                    </div>
                <?php endif; ?>

                <table class="table table-borderless">
                    <tbody>
                        <tr>
                            <th class="text-muted" style="width: 35%;"><?= htmlspecialchars(trans('bot.field_container')) ?></th>
                            <td><code>dsc-bot</code></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('bot.field_status')) ?></th>
                            <td><?= $statusBadge ?></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('bot.field_image')) ?></th>
                            <td><code><?= htmlspecialchars($image ?: 'dsc-bot:latest') ?></code></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('bot.field_ip')) ?></th>
                            <td>
                                <?php if ($ip): ?>
                                    <code><?= htmlspecialchars($ip) ?>:8081</code>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('bot.field_uptime')) ?></th>
                            <td><?= htmlspecialchars($uptime ?: '—') ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Logs (HTMX lazy load) -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-terminal"></i>
                    <?= htmlspecialchars(trans('bot.logs_title')) ?>
                </h5>
            </div>
            <div class="card-body p-0">
                <!-- Log type tabs + line count -->
                <div class="d-flex justify-content-between align-items-center px-3 pt-3 flex-wrap gap-2">
                    <div class="btn-group btn-group-sm" id="bot-log-type-group">
                        <button type="button" class="btn btn-outline-secondary active"
                            data-type="docker"
                            hx-get="/bot/logs?type=docker&lines=100"
                            hx-target="#bot-logs" hx-swap="innerHTML">Docker</button>
                        <button type="button" class="btn btn-outline-secondary"
                            data-type="rebuild"
                            hx-get="/bot/logs?type=rebuild&lines=100"
                            hx-target="#bot-logs" hx-swap="innerHTML">Rebuild</button>
                    </div>
                    <div class="btn-group btn-group-sm" id="bot-log-lines-group">
                        <button type="button" class="btn btn-outline-secondary" data-lines="50">50</button>
                        <button type="button" class="btn btn-outline-secondary active" data-lines="100">100</button>
                        <button type="button" class="btn btn-outline-secondary" data-lines="500">500</button>
                    </div>
                </div>
                <div id="bot-logs" class="pt-0"
                    hx-get="/bot/logs?type=docker&lines=100"
                    hx-trigger="load"
                    hx-swap="innerHTML">
                    <div class="text-center py-4">
                        <div class="spinner-grow spinner-grow-sm text-primary" role="status"></div>
                        <p class="text-muted small mt-2"><?= htmlspecialchars(trans('common.loading')) ?></p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Actions -->
    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-gear"></i>
                    <?= htmlspecialchars(trans('bot.actions_title')) ?>
                </h5>
            </div>
            <div class="card-body d-grid gap-2" id="bot-actions-area">
                <?php if (!$running): ?>
                    <form method="POST" action="/bot/start"
                        hx-post="/bot/start"
                        hx-target="#bot-actions-area"
                        hx-swap="none"
                        hx-disabled-elt="this">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-success w-100">
                            <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                            <i class="bi bi-play-circle"></i>
                            <?= htmlspecialchars(trans('bot.start')) ?>
                        </button>
                    </form>
                <?php else: ?>
                    <form method="POST" action="/bot/restart"
                        hx-post="/bot/restart"
                        hx-target="#bot-actions-area"
                        hx-swap="none"
                        hx-disabled-elt="this">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-info w-100">
                            <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                            <i class="bi bi-arrow-repeat"></i>
                            <?= htmlspecialchars(trans('bot.restart')) ?>
                        </button>
                    </form>
                    <form method="POST" action="/bot/stop"
                        hx-post="/bot/stop"
                        hx-target="#bot-actions-area"
                        hx-swap="none"
                        hx-disabled-elt="this"
                        onsubmit="return confirm('<?= htmlspecialchars(trans('bot.confirm_stop')) ?>')">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-danger w-100">
                            <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                            <i class="bi bi-stop-circle"></i>
                            <?= htmlspecialchars(trans('bot.stop')) ?>
                        </button>
                    </form>
                <?php endif; ?>

                <hr class="my-2">

                <div id="rebuild-button-area">
                <?php if (($rebuildStatus ?? 'none') === 'running'): ?>
                    <?php (function() use ($rebuildStatus, $rebuildLog) {
                        $status = $rebuildStatus;
                        $log = $rebuildLog ?? '';
                        require __DIR__ . '/_rebuild_status.php';
                    })(); ?>
                <?php else: ?>
                    <form method="POST" action="/bot/rebuild"
                        hx-post="/bot/rebuild"
                        hx-target="#rebuild-button-area"
                        hx-swap="innerHTML"
                        hx-disabled-elt="this"
                        onsubmit="return confirm('<?= htmlspecialchars(trans('bot.confirm_rebuild')) ?>')">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-warning w-100">
                            <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
                            <i class="bi bi-hammer"></i>
                            <?= htmlspecialchars(trans('bot.rebuild')) ?>
                        </button>
                    </form>
                <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Info card -->
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-info-circle"></i>
                    <?= htmlspecialchars(trans('bot.info_title')) ?>
                </h5>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-2">
                    <?= htmlspecialchars(trans('bot.info_description')) ?>
                </p>
                <ul class="text-muted small mb-0">
                    <li><?= htmlspecialchars(trans('bot.info_compose')) ?>: <code>portal/docker/bot-compose.yml</code></li>
                    <li><?= htmlspecialchars(trans('bot.info_image')) ?>: <code>dsc-bot:latest</code></li>
                    <li><?= htmlspecialchars(trans('bot.info_network')) ?>: <code>dsc-net</code></li>
                </ul>
            </div>
        </div>
    </div>
</div>

<script>
// Auto-load logs on page load
(function() {
    var currentType = 'docker';
    var currentLines = 100;

    function reloadLogs() {
        var url = '/bot/logs?type=' + currentType + '&lines=' + currentLines;
        htmx.ajax('GET', url, {target: '#bot-logs', swap: 'innerHTML'});
    }

    // Log type buttons
    document.querySelectorAll('#bot-log-type-group button').forEach(function(btn) {
        btn.addEventListener('click', function() {
            document.querySelectorAll('#bot-log-type-group button').forEach(function(b) { b.classList.remove('active'); });
            this.classList.add('active');
            currentType = this.dataset.type;
        });
    });

    // Line count buttons
    document.querySelectorAll('#bot-log-lines-group button').forEach(function(btn) {
        btn.addEventListener('click', function() {
            document.querySelectorAll('#bot-log-lines-group button').forEach(function(b) { b.classList.remove('active'); });
            this.classList.add('active');
            currentLines = parseInt(this.dataset.lines);
            reloadLogs();
        });
    });
})();
</script>