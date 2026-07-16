<?php

declare(strict_types=1);

/**
 * Org rebuild status partial — GET /org/{id}/rebuild-status (HTMX polling)
 * and POST /org/{id}/rebuild (HTMX response).
 *
 * States:
 *   running  — spinner + live log tail + auto-poll every 3s
 *   success  — green alert + restore rebuild button (stop polling)
 *   failed   — red alert + log output + restore rebuild button (stop polling)
 *   none     — just the rebuild button (resting state)
 *
 * @var string $status Rebuild status: running|success|failed|none
 * @var string $log    Log tail (last 100 lines)
 * @var int    $orgId  Org ID
 */
?>
<?php if ($status === 'running'): ?>
    <div hx-get="/org/<?= (int)$orgId ?>/rebuild-status" hx-trigger="every 3s" hx-swap="outerHTML" hx-target="this">
        <div class="d-flex align-items-center gap-2 mb-2">
            <div class="spinner-grow spinner-grow-sm text-warning" role="status"></div>
            <span class="text-warning fw-bold"><?= htmlspecialchars(trans('org.rebuild_in_progress')) ?></span>
        </div>
        <?php if ($log !== ''): ?>
            <pre class="p-2 m-0 bg-dark text-light" style="font-size: 0.75rem; max-height: 300px; overflow-y: auto; white-space: pre-wrap; word-wrap: break-word;"><?= htmlspecialchars($log) ?></pre>
        <?php endif; ?>
    </div>
<?php elseif ($status === 'success'): ?>
    <div class="alert alert-success py-2 mb-2">
        <i class="bi bi-check-circle"></i>
        <?= htmlspecialchars(trans('org.rebuild_success')) ?>
    </div>
    <?php if ($log !== ''): ?>
        <details class="mb-2">
            <summary class="small text-muted cursor-pointer"><?= htmlspecialchars(trans('org.rebuild_log_title')) ?></summary>
            <pre class="p-2 m-0 bg-dark text-light" style="font-size: 0.75rem; max-height: 300px; overflow-y: auto; white-space: pre-wrap; word-wrap: break-word;"><?= htmlspecialchars($log) ?></pre>
        </details>
    <?php endif; ?>
    <!-- Restore the rebuild button -->
    <form method="POST" action="/org/<?= (int)$orgId ?>/rebuild"
        onsubmit="return confirm('<?= htmlspecialchars(trans('org.rebuild_confirm')) ?>')">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-outline-danger w-100">
            <i class="bi bi-hammer"></i>
            <?= htmlspecialchars(trans('org.rebuild')) ?>
        </button>
    </form>
<?php elseif ($status === 'failed'): ?>
    <div class="alert alert-danger py-2 mb-2">
        <i class="bi bi-x-circle"></i>
        <?= htmlspecialchars(trans('org.rebuild_failed', ['error' => ''])) ?>
    </div>
    <?php if ($log !== ''): ?>
        <details class="mb-2">
            <summary class="small text-muted cursor-pointer"><?= htmlspecialchars(trans('org.rebuild_log_title')) ?></summary>
            <pre class="p-2 m-0 bg-dark text-light" style="font-size: 0.75rem; max-height: 300px; overflow-y: auto; white-space: pre-wrap; word-wrap: break-word;"><?= htmlspecialchars($log) ?></pre>
        </details>
    <?php endif; ?>
    <!-- Restore the rebuild button -->
    <form method="POST" action="/org/<?= (int)$orgId ?>/rebuild"
        onsubmit="return confirm('<?= htmlspecialchars(trans('org.rebuild_confirm')) ?>')">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-outline-danger w-100">
            <i class="bi bi-hammer"></i>
            <?= htmlspecialchars(trans('org.rebuild')) ?>
        </button>
    </form>
<?php else: ?>
    <!-- Resting state: just the rebuild button -->
    <form method="POST" action="/org/<?= (int)$orgId ?>/rebuild"
        onsubmit="return confirm('<?= htmlspecialchars(trans('org.rebuild_confirm')) ?>')">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-outline-danger w-100">
            <i class="bi bi-hammer"></i>
            <?= htmlspecialchars(trans('org.rebuild')) ?>
        </button>
    </form>
<?php endif; ?>