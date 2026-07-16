<?php

declare(strict_types=1);

/** @var array $admin */
?>
<div class="container mt-4">
    <h2><?= htmlspecialchars(trans('auth.profile_title')) ?></h2>
    <p class="text-muted mb-4">
        <?= htmlspecialchars(trans('auth.profile_welcome', ['name' => $admin['display_name'] ?? $admin['username']])) ?>
    </p>

    <div class="row g-4">
        <!-- Change Username -->
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="bi bi-person-badge me-1"></i> <?= htmlspecialchars(trans('auth.change_username')) ?></h5>
                </div>
                <div class="card-body">
                    <form method="POST" action="/admin/profile/username">
                        <?= csrf_field() ?>
                        <div class="mb-3">
                            <label class="form-label"><?= htmlspecialchars(trans('auth.current_username')) ?></label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($admin['username']) ?>" readonly>
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><?= htmlspecialchars(trans('auth.new_username')) ?></label>
                            <input type="text" class="form-control" name="new_username" required maxlength="50" minlength="3">
                        </div>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i> <?= htmlspecialchars(trans('auth.save')) ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Change Password -->
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="bi bi-key me-1"></i> <?= htmlspecialchars(trans('auth.change_password')) ?></h5>
                </div>
                <div class="card-body">
                    <form method="POST" action="/admin/profile/password">
                        <?= csrf_field() ?>
                        <div class="mb-3">
                            <label class="form-label"><?= htmlspecialchars(trans('auth.current_password')) ?></label>
                            <input type="password" class="form-control" name="current_password" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><?= htmlspecialchars(trans('auth.new_password')) ?></label>
                            <input type="password" class="form-control" name="new_password" required minlength="6">
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><?= htmlspecialchars(trans('auth.confirm_new_password')) ?></label>
                            <input type="password" class="form-control" name="new_password_confirm" required minlength="6">
                        </div>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i> <?= htmlspecialchars(trans('auth.save')) ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>