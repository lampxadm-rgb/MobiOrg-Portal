<?php

declare(strict_types=1);

/**
 * Org provisioning status partial — GET /org/{id}/provision-status (HTMX polling)
 * and POST /org/{id}/provision (HTMX response).
 *
 * States:
 *   running  — spinner + auto-poll every 3s
 *   success  — green alert (stop polling)
 *   failed   — red alert (stop polling)
 *   none     — resting state (no polling)
 *
 * Log output is NOT shown here — it's available in the "Provision" tab of the
 * Container Logs section (GET /org/{id}/logs?type=provision). The polling
 * partial's job is status + spinner only.
 *
 * @var string $status Provision status: running|success|failed|none
 * @var int    $orgId  Org ID
 */
?>
<?php if ($status === 'running'): ?>
    <div hx-get="/org/<?= (int)$orgId ?>/provision-status" hx-trigger="every 3s" hx-swap="outerHTML" hx-target="this">
        <div class="d-flex align-items-center gap-2 mb-2">
            <div class="spinner-grow spinner-grow-sm text-info" role="status"></div>
            <span class="text-info fw-bold"><?= htmlspecialchars(trans('org.provision_in_progress')) ?></span>
        </div>
    </div>
<?php elseif ($status === 'success'): ?>
    <div class="alert alert-success py-2 mb-2">
        <i class="bi bi-check-circle"></i>
        <?= htmlspecialchars(trans('org.provision_success')) ?>
    </div>
    <!-- Restore the reprovision button -->
    <form method="POST" action="/org/<?= (int)$orgId ?>/reprovision"
        hx-post="/org/<?= (int)$orgId ?>/reprovision"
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
<?php elseif ($status === 'failed'): ?>
    <div class="alert alert-danger py-2 mb-2">
        <i class="bi bi-x-circle"></i>
        <?= htmlspecialchars(trans('org.provisioning.failed')) ?>
    </div>
    <!-- Restore the reprovision button -->
    <form method="POST" action="/org/<?= (int)$orgId ?>/reprovision"
        hx-post="/org/<?= (int)$orgId ?>/reprovision"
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
<?php else: ?>
    <!-- Resting state: no status file yet -->
<?php endif; ?>