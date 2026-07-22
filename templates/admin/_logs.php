<?php

declare(strict_types=1);

/**
 * Admin logs partial — GET /admin/image/logs (HTMX)
 *
 * Used for both base image rebuild logs and apply-to-all logs.
 *
 * @var string      $logs    Log output (pre-formatted text)
 * @var bool        $success Whether the log retrieval succeeded
 * @var string|null $error   Error message
 */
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
<?php elseif ($logs === ''): ?>
    <div class="text-center py-4 text-muted small">
        <i class="bi bi-inbox"></i>
        <?= htmlspecialchars(trans('bot.logs_empty')) ?>
    </div>
<?php else: ?>
    <pre class="p-3 m-0 bg-dark text-light" style="font-size: 0.8rem; max-height: 500px; overflow-y: auto; white-space: pre-wrap; word-wrap: break-word;"><?= htmlspecialchars($logs) ?></pre>
<?php endif; ?>