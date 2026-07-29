<?php

declare(strict_types=1);

/**
 * Org container logs partial — GET /org/{id}/logs (HTMX)
 *
 * @var string      $logs    Log output (pre-formatted text)
 * @var bool        $success Whether the log retrieval succeeded
 * @var string|null $error   Error message (when not provisioned, etc.)
 * @var string|null $pollUrl If set, the <pre> auto-polls this URL every 3s
 *                           (used by the provision log tab while provisioning
 *                           is running, so the log streams live without a
 *                           manual page reload).
 */
$pollUrl = $pollUrl ?? null;
?>
<?php if ($error !== null): ?>
    <div class="alert alert-warning m-3">
        <i class="bi bi-exclamation-triangle"></i>
        <?= htmlspecialchars($error) ?>
    </div>
<?php elseif (!$success): ?>
    <div class="alert alert-danger m-3">
        <i class="bi bi-exclamation-triangle"></i>
        <?= htmlspecialchars(trans('bot.logs_error')) ?>
    </div>
<?php elseif ($logs === '' && $pollUrl === null): ?>
    <div class="text-center py-4 text-muted small">
        <i class="bi bi-inbox"></i>
        <?= htmlspecialchars(trans('bot.logs_empty')) ?>
    </div>
<?php else: ?>
    <div<?php if ($pollUrl !== null): ?> hx-get="<?= htmlspecialchars($pollUrl) ?>" hx-trigger="every 3s" hx-swap="outerHTML" hx-target="this"<?php endif; ?>>
        <pre class="p-3 m-0 bg-dark text-light" style="font-size: 0.8rem; max-height: 500px; overflow-y: auto; white-space: pre-wrap; word-wrap: break-word;"><?= htmlspecialchars($logs) ?></pre>
        <?php if ($pollUrl !== null): ?>
            <div class="text-center py-1 text-info small">
                <div class="spinner-grow spinner-grow-sm" role="status"></div>
                <?= htmlspecialchars(trans('common.loading')) ?>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>