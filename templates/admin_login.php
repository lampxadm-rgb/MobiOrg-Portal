<?php

declare(strict_types=1);

/**
 * Admin login page — GET {ADMIN_LOGIN_PATH}
 *
 * Portal admin login form (username/password ONLY).
 * This page is NOT linked from any public page — it is accessible only via
 * the secret URL configured in ADMIN_LOGIN_PATH (env).
 *
 * @var string $pageTitle
 * @var array  $flash   Flash message [type, message] or null
 */
?>
<div class="row justify-content-center mt-5">
    <div class="col-md-5 col-lg-4">
        <div class="card shadow">
            <div class="card-body p-4">
                <div class="text-center mb-4">
                    <h2 class="mb-2">
                        <i class="bi bi-shield-lock text-primary"></i>
                        <?= htmlspecialchars(trans('auth.admin_login_title')) ?>
                    </h2>
                    <p class="text-muted small mb-0">
                        <?= htmlspecialchars(trans('app.name')) ?>
                    </p>
                </div>

                <form action="<?= htmlspecialchars($adminLoginPath ?? '') ?>" method="POST" class="needs-validation" novalidate>
                    <?= csrf_field() ?>

                    <div class="mb-3">
                        <label for="username" class="form-label">
                            <?= htmlspecialchars(trans('auth.username')) ?>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text">
                                <i class="bi bi-person"></i>
                            </span>
                            <input
                                type="text"
                                class="form-control"
                                id="username"
                                name="username"
                                autocomplete="username"
                                required
                                autofocus
                                value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
                            >
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="password" class="form-label">
                            <?= htmlspecialchars(trans('auth.password')) ?>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text">
                                <i class="bi bi-key"></i>
                            </span>
                            <input
                                type="password"
                                class="form-control"
                                id="password"
                                name="password"
                                autocomplete="current-password"
                                required
                            >
                        </div>
                    </div>

                    <div class="mb-4 form-check">
                        <input type="checkbox" class="form-check-input" id="remember" name="remember">
                        <label class="form-check-label" for="remember">
                            <?= htmlspecialchars(trans('auth.remember_me')) ?>
                        </label>
                    </div>

                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary btn-lg">
                            <span class="btn-label">
                                <i class="bi bi-box-arrow-in-right me-1"></i>
                                <?= htmlspecialchars(trans('auth.login_button')) ?>
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>