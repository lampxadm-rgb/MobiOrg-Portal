<?php

declare(strict_types=1);

/**
 * Org rebuild status partial — GET /org/{id}/rebuild-status (HTMX polling)
 * and POST /org/{id}/rebuild (HTMX response).
 *
 * States:
 *   running  — spinner + auto-poll every 3s
 *   success  — green alert + restore rebuild button (stop polling)
 *   failed   — red alert + restore rebuild button (stop polling)
 *   none     — just the rebuild button (resting state)
 *
 * Log output is NOT shown here — it's available in the "Rebuild" tab of the
 * Container Logs section (GET /org/{id}/logs?type=rebuild). The polling
 * partial's job is status + spinner only.
 *
 * @var string $status Rebuild status: running|success|failed|none
 * @var int    $orgId  Org ID
 */
?>
<?php if ($status === 'running'): ?>
    <div hx-get="/org/<?= (int)$orgId ?>/rebuild-status" hx-trigger="every 3s" hx-swap="outerHTML" hx-target="this">
        <div class="d-flex align-items-center gap-2 mb-2">
            <div class="spinner-grow spinner-grow-sm text-warning" role="status"></div>
            <span class="text-warning fw-bold"><?= htmlspecialchars(trans('org.rebuild_in_progress')) ?></span>
        </div>
    </div>
<?php elseif ($status === 'success'): ?>
    <div class="alert alert-success py-2 mb-2">
        <i class="bi bi-check-circle"></i>
        <?= htmlspecialchars(trans('org.rebuild_success')) ?>
    </div>
    <!-- Restore the rebuild button -->
    <form method="POST" action="/org/<?= (int)$orgId ?>/rebuild"
        hx-post="/org/<?= (int)$orgId ?>/rebuild"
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
<?php elseif ($status === 'failed'): ?>
    <div class="alert alert-danger py-2 mb-2">
        <i class="bi bi-x-circle"></i>
        <?= htmlspecialchars(trans('org.rebuild_failed', ['error' => ''])) ?>
    </div>
    <!-- Restore the rebuild button -->
    <form method="POST" action="/org/<?= (int)$orgId ?>/rebuild"
        hx-post="/org/<?= (int)$orgId ?>/rebuild"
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
<?php else: ?>
    <!-- Resting state: just the rebuild button -->
    <form method="POST" action="/org/<?= (int)$orgId ?>/rebuild"
        hx-post="/org/<?= (int)$orgId ?>/rebuild"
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