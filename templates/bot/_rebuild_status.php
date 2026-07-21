<?php

declare(strict_types=1);

/**
 * Bot rebuild status partial — GET /bot/rebuild-status (HTMX polling)
 * and POST /bot/rebuild (HTMX response).
 *
 * States:
 *   running  — spinner + auto-poll every 3s
 *   success  — green alert + restore rebuild button (stop polling)
 *   failed   — red alert + restore rebuild button (stop polling)
 *   none     — just the rebuild button (resting state)
 *
 * Log output is NOT shown here — it's available in the "Rebuild" tab of the
 * Container Logs section (GET /bot/logs?type=rebuild). The polling
 * partial's job is status + spinner only.
 *
 * @var string $status Rebuild status: running|success|failed|none
 * @var string $log    Log tail (last 100 lines) — unused here, kept for BC
 */
?>
<?php if ($status === 'running'): ?>
    <div hx-get="/bot/rebuild-status" hx-trigger="every 3s" hx-swap="outerHTML" hx-target="this">
        <div class="d-flex align-items-center gap-2 mb-2">
            <div class="spinner-grow spinner-grow-sm text-warning" role="status"></div>
            <span class="text-warning fw-bold"><?= htmlspecialchars(trans('bot.rebuild_in_progress')) ?></span>
        </div>
    </div>
<?php elseif ($status === 'success'): ?>
    <div class="alert alert-success py-2 mb-2">
        <i class="bi bi-check-circle"></i>
        <?= htmlspecialchars(trans('bot.rebuilt')) ?>
    </div>
    <!-- Restore the rebuild button -->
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
<?php elseif ($status === 'failed'): ?>
    <div class="alert alert-danger py-2 mb-2">
        <i class="bi bi-x-circle"></i>
        <?= htmlspecialchars(trans('bot.rebuild_failed', ['error' => ''])) ?>
    </div>
    <!-- Restore the rebuild button -->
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
<?php else: ?>
    <!-- Resting state: just the rebuild button -->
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
