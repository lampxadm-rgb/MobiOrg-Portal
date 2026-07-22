<?php

declare(strict_types=1);

/**
 * Apply-to-all status partial — GET /admin/image/apply-status (HTMX polling)
 * and POST /admin/image/apply (HTMX response).
 *
 * States:
 *   running  — spinner + auto-poll every 3s
 *   success  — green alert + restore apply button (stop polling)
 *   failed   — red alert + restore apply button (stop polling)
 *   none     — just the apply button (resting state)
 *
 * Progress detail (which org is being recreated) is available in the "Apply Log"
 * tab of the Logs section (GET /admin/image/logs?type=apply). This partial shows
 * only a status badge (simple mode — no log parsing).
 *
 * @var string $status       Apply status: running|success|failed|none
 * @var string $log          Apply log tail (unused in this partial)
 * @var int    $activeCount  Number of active containers (for the button label)
 */
?>
<?php if ($status === 'running'): ?>
    <div hx-get="/admin/image/apply-status" hx-trigger="every 3s" hx-swap="outerHTML" hx-target="this">
        <div class="d-flex align-items-center gap-2 mb-2">
            <div class="spinner-grow spinner-grow-sm text-info" role="status"></div>
            <span class="text-info fw-bold"><?= htmlspecialchars(trans('admin_image.apply_in_progress')) ?></span>
        </div>
    </div>
<?php elseif ($status === 'success'): ?>
    <div class="alert alert-success py-2 mb-2">
        <i class="bi bi-check-circle"></i>
        <?= htmlspecialchars(trans('admin_image.apply_success')) ?>
    </div>
    <!-- Restore the apply button -->
    <form method="POST" action="/admin/image/apply"
        hx-post="/admin/image/apply"
        hx-target="#image-apply-area"
        hx-swap="innerHTML"
        hx-disabled-elt="this"
        onsubmit="return confirm('<?= htmlspecialchars(trans('admin_image.apply_confirm')) ?>')">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-outline-info w-100" <?= $activeCount === 0 ? 'disabled' : '' ?>>
            <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
            <i class="bi bi-arrow-repeat"></i>
            <?= htmlspecialchars(trans('admin_image.apply')) ?>
        </button>
    </form>
<?php elseif ($status === 'failed'): ?>
    <div class="alert alert-danger py-2 mb-2">
        <i class="bi bi-x-circle"></i>
        <?= htmlspecialchars(trans('admin_image.apply_failed', ['error' => ''])) ?>
    </div>
    <!-- Restore the apply button -->
    <form method="POST" action="/admin/image/apply"
        hx-post="/admin/image/apply"
        hx-target="#image-apply-area"
        hx-swap="innerHTML"
        hx-disabled-elt="this"
        onsubmit="return confirm('<?= htmlspecialchars(trans('admin_image.apply_confirm')) ?>')">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-outline-info w-100" <?= $activeCount === 0 ? 'disabled' : '' ?>>
            <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
            <i class="bi bi-arrow-repeat"></i>
            <?= htmlspecialchars(trans('admin_image.apply')) ?>
        </button>
    </form>
<?php else: ?>
    <!-- Resting state: just the apply button -->
    <form method="POST" action="/admin/image/apply"
        hx-post="/admin/image/apply"
        hx-target="#image-apply-area"
        hx-swap="innerHTML"
        hx-disabled-elt="this"
        onsubmit="return confirm('<?= htmlspecialchars(trans('admin_image.apply_confirm')) ?>')">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-outline-info w-100" <?= $activeCount === 0 ? 'disabled' : '' ?>>
            <span class="spinner-grow spinner-grow-sm htmx-indicator" role="status" aria-hidden="true"></span>
            <i class="bi bi-arrow-repeat"></i>
            <?= htmlspecialchars(trans('admin_image.apply')) ?>
        </button>
    </form>
<?php endif; ?>