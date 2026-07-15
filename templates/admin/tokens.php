<?php

declare(strict_types=1);

/**
 * Token management page — GET /admin/tokens
 *
 * Portal admin only. Shows the token generator form and lists active + expired
 * tokens. Consumed/deleted tokens are physically removed from the DB.
 *
 * @var string $pageTitle
 * @var array  $activeTokens   Tokens where expires_at > NOW()
 * @var array  $expiredTokens  Tokens where expires_at < NOW() (still in DB until cron)
 */
?>
<div class="row justify-content-center">
    <div class="col-12">

        <!-- Generator Form -->
        <div class="card shadow mb-4">
            <div class="card-body p-4">
                <h2 class="mb-4">
                    <i class="bi bi-key text-primary"></i>
                    <?= htmlspecialchars($pageTitle) ?>
                </h2>

                <form action="/admin/tokens/generate" method="POST" class="needs-validation" novalidate>
                    <?= csrf_field() ?>

                    <div class="row g-3">
                        <!-- Guild ID -->
                        <div class="col-md-4">
                            <label for="guild_id" class="form-label">
                                <?= htmlspecialchars(trans('tokens.field.guild_id')) ?>
                            </label>
                            <input type="number" class="form-control" id="guild_id" name="guild_id"
                                placeholder="<?= htmlspecialchars(trans('tokens.field.guild_id_placeholder')) ?>"
                                min="1" required>
                            <div class="form-text"><?= htmlspecialchars(trans('tokens.field.guild_id_help')) ?></div>
                        </div>

                        <!-- Duration -->
                        <div class="col-md-4">
                            <label for="duration_hours" class="form-label">
                                <?= htmlspecialchars(trans('tokens.field.duration')) ?>
                            </label>
                            <select class="form-select" id="duration_hours" name="duration_hours" required>
                                <option value=""><?= htmlspecialchars(trans('tokens.select_duration')) ?></option>
                                <option value="1"><?= htmlspecialchars(trans('tokens.duration_hours', ['n' => 1])) ?></option>
                                <option value="6"><?= htmlspecialchars(trans('tokens.duration_hours', ['n' => 6])) ?></option>
                                <option value="12"><?= htmlspecialchars(trans('tokens.duration_hours', ['n' => 12])) ?></option>
                                <option value="24"><?= htmlspecialchars(trans('tokens.duration_days', ['n' => 1])) ?></option>
                                <option value="72"><?= htmlspecialchars(trans('tokens.duration_days', ['n' => 3])) ?></option>
                                <option value="168"><?= htmlspecialchars(trans('tokens.duration_weeks', ['n' => 1])) ?></option>
                                <option value="720"><?= htmlspecialchars(trans('tokens.duration_days', ['n' => 30])) ?></option>
                            </select>
                        </div>

                        <!-- Notes -->
                        <div class="col-md-4">
                            <label for="notes" class="form-label">
                                <?= htmlspecialchars(trans('tokens.field.notes')) ?>
                            </label>
                            <input type="text" class="form-control" id="notes" name="notes"
                                placeholder="<?= htmlspecialchars(trans('tokens.field.notes_placeholder')) ?>"
                                maxlength="500">
                        </div>
                    </div>

                    <div class="mt-3">
                        <button type="submit" class="btn btn-primary btn-lg">
                            <i class="bi bi-plus-circle me-1"></i>
                            <?= htmlspecialchars(trans('tokens.generate')) ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Active Tokens -->
        <div class="card shadow mb-4">
            <div class="card-body p-4">
                <h3 class="mb-3">
                    <i class="bi bi-check-circle text-success"></i>
                    <?= htmlspecialchars(trans('tokens.list_active')) ?>
                    <span class="badge text-bg-success ms-2"><?= count($activeTokens) ?></span>
                </h3>

                <?php if (count($activeTokens) === 0): ?>
                    <div class="alert alert-info mb-0">
                        <i class="bi bi-info-circle"></i>
                        <?= htmlspecialchars(trans('tokens.no_tokens')) ?>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th><?= htmlspecialchars(trans('tokens.token_label')) ?></th>
                                    <th><?= htmlspecialchars(trans('tokens.field.guild_id')) ?></th>
                                    <th><?= htmlspecialchars(trans('tokens.expires_at')) ?></th>
                                    <th><?= htmlspecialchars(trans('tokens.field.notes')) ?></th>
                                    <th><?= htmlspecialchars(trans('tokens.created_by')) ?></th>
                                    <th class="text-end"><?= htmlspecialchars(trans('common.actions')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($activeTokens as $t): ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <code class="text-truncate d-inline-block" style="max-width: 200px;" id="token-<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['token']) ?></code>
                                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copyToken(<?= (int)$t['id'] ?>)" title="<?= htmlspecialchars(trans('tokens.copy_to_clipboard')) ?>">
                                                    <i class="bi bi-clipboard"></i>
                                                </button>
                                            </div>
                                        </td>
                                        <td><code><?= htmlspecialchars((string)$t['guild_id']) ?></code></td>
                                        <td>
                                            <?php
                                                // time_left_seconds is computed by PostgreSQL
                                                // (EXTRACT(EPOCH FROM (expires_at - NOW()))) to avoid
                                                // PHP↔PG timezone mismatch in the counter.
                                                $diff = (int)($t['time_left_seconds'] ?? 0);
                                                // Display expires_at as the raw PG string (already in PG timezone)
                                                $expiryDisplay = substr((string)$t['expires_at'], 0, 16);
                                            ?>
                                            <span class="badge text-bg-success"><?= htmlspecialchars($expiryDisplay) ?></span>
                                            <?php if ($diff < 3600): ?>
                                                <small class="text-danger ms-1"><?= htmlspecialchars(trans('tokens.expires_soon')) ?></small>
                                            <?php else: ?>
                                                <small class="text-muted ms-1">
                                                    <?= htmlspecialchars(trans('tokens.time_left', ['time' => gmdate('H:i', $diff)])) ?>
                                                </small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($t['notes'] ?? '') ?></td>
                                        <td><?= htmlspecialchars($t['created_by_username'] ?? '') ?></td>
                                        <td class="text-end">
                                            <form method="POST" action="/admin/tokens/<?= (int)$t['id'] ?>/delete" class="d-inline"
                                                onsubmit="return confirm('<?= htmlspecialchars(trans('tokens.confirm_delete')) ?>')">
                                                <?= csrf_field() ?>
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="<?= htmlspecialchars(trans('tokens.delete')) ?>">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Expired Tokens -->
        <?php if (count($expiredTokens) > 0): ?>
        <div class="card shadow mb-4">
            <div class="card-body p-4">
                <h3 class="mb-3">
                    <i class="bi bi-clock text-muted"></i>
                    <?= htmlspecialchars(trans('tokens.list_expired')) ?>
                    <span class="badge text-bg-secondary ms-2"><?= count($expiredTokens) ?></span>
                </h3>
                <div class="alert alert-warning">
                    <i class="bi bi-info-circle"></i>
                    <?= htmlspecialchars(trans('tokens.expired_help')) ?>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th><?= htmlspecialchars(trans('tokens.token_label')) ?></th>
                                <th><?= htmlspecialchars(trans('tokens.field.guild_id')) ?></th>
                                <th><?= htmlspecialchars(trans('tokens.expires_at')) ?></th>
                                <th><?= htmlspecialchars(trans('tokens.field.notes')) ?></th>
                                <th><?= htmlspecialchars(trans('tokens.created_by')) ?></th>
                                <th class="text-end"><?= htmlspecialchars(trans('common.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($expiredTokens as $t): ?>
                                <tr class="table-secondary">
                                    <td>
                                        <code class="text-muted text-truncate d-inline-block" style="max-width: 200px;"><?= htmlspecialchars($t['token']) ?></code>
                                    </td>
                                    <td><code class="text-muted"><?= htmlspecialchars((string)$t['guild_id']) ?></code></td>
                                    <td>
                                        <span class="badge text-bg-secondary"><?= htmlspecialchars(substr((string)$t['expires_at'], 0, 16)) ?></span>
                                        <small class="text-muted ms-1"><?= htmlspecialchars(trans('tokens.expired')) ?></small>
                                    </td>
                                    <td class="text-muted"><?= htmlspecialchars($t['notes'] ?? '') ?></td>
                                    <td class="text-muted"><?= htmlspecialchars($t['created_by_username'] ?? '') ?></td>
                                    <td class="text-end">
                                        <form method="POST" action="/admin/tokens/<?= (int)$t['id'] ?>/delete" class="d-inline"
                                            onsubmit="return confirm('<?= htmlspecialchars(trans('tokens.confirm_delete')) ?>')">
                                            <?= csrf_field() ?>
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="<?= htmlspecialchars(trans('tokens.delete')) ?>">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<script>
function copyToken(id) {
    const el = document.getElementById('token-' + id);
    if (!el) return;
    navigator.clipboard.writeText(el.textContent).then(function() {
        // Brief visual feedback
        const btn = el.nextElementSibling;
        if (btn) {
            const icon = btn.querySelector('i');
            const originalClass = icon.className;
            icon.className = 'bi bi-check-lg text-success';
            setTimeout(function() { icon.className = originalClass; }, 1500);
        }
    });
}
</script>