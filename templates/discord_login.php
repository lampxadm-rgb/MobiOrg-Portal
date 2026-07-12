<?php

declare(strict_types=1);

/**
 * Discord login page — GET /login
 *
 * Public login page for org admins (Discord OAuth ONLY).
 * The portal admin login is on a separate, secret URL (ADMIN_LOGIN_PATH)
 * and is NOT linked here.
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
                        <i class="bi bi-discord text-primary"></i>
                        <?= htmlspecialchars(trans('auth.discord_login_title')) ?>
                    </h2>
                    <p class="text-muted small mb-0">
                        <?= htmlspecialchars(trans('app.name')) ?>
                    </p>
                </div>

                <div class="text-center mb-4">
                    <p class="text-muted">
                        <?= htmlspecialchars(trans('auth.discord_login_intro')) ?>
                    </p>
                </div>

                <div class="d-grid">
                    <a href="/login/discord" class="btn btn-lg"
                       style="background-color: #5865F2; border-color: #5865F2; color: #fff;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" class="bi me-1" viewBox="0 0 16 16">
                            <path d="M13.545 2.907a13.227 13.227 0 0 0-3.257-1.011.05.05 0 0 0-.052.025c-.141.25-.297.577-.406.833a12.19 12.19 0 0 0-3.658 0 8.258 8.258 0 0 0-.412-.833.051.051 0 0 0-.052-.025c-1.125.194-2.22.534-3.257 1.011a.041.041 0 0 0-.021.018C.356 6.024-.213 9.047.066 12.032c.001.014.01.028.021.037a13.276 13.276 0 0 0 3.995 2.02.05.05 0 0 0 .056-.019c.308-.42.582-.864.818-1.329a.05.05 0 0 0-.01-.059.051.051 0 0 0-.018-.011 8.875 8.875 0 0 1-1.248-.595.05.05 0 0 1-.02-.066.051.051 0 0 1 .015-.019c.084-.063.168-.128.247-.194a.05.05 0 0 1 .051-.007c2.619 1.196 5.454 1.196 8.041 0a.05.05 0 0 1 .053.007c.079.066.163.131.248.194a.05.05 0 0 1-.004.085 8.254 8.254 0 0 1-1.249.594.05.05 0 0 0-.03.03.052.052 0 0 0 .003.041c.24.465.514.909.817 1.329a.05.05 0 0 0 .056.019 13.235 13.235 0 0 0 4.001-2.02.049.049 0 0 0 .021-.037c.334-3.451-.557-6.449-2.547-9.107a.041.041 0 0 0-.021-.018zM5.354 10.093c-.79 0-1.441-.724-1.441-1.612 0-.889.639-1.612 1.441-1.612.797 0 1.447.731 1.441 1.612 0 .888-.639 1.612-1.441 1.612zm5.317 0c-.79 0-1.441-.724-1.441-1.612 0-.889.639-1.612 1.441-1.612.797 0 1.447.731 1.441 1.612 0 .888-.638 1.612-1.441 1.612z"/>
                        </svg>
                        <?= htmlspecialchars(trans('auth.discord_login')) ?>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>