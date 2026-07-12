<?php

declare(strict_types=1);

/**
 * Home/Dashboard page — GET /
 *
 * Shows different content based on auth type:
 * - Portal admin: welcome + administration section
 * - Discord user: welcome + manageable guilds list + register button
 * - Guest: welcome + both login buttons
 *
 * @var string $pageTitle
 */

$portalAdmin = $_SESSION['portal_admin'] ?? null;
$discordUser = $_SESSION['discord_user'] ?? null;
$guilds = $discordUser['guilds'] ?? [];
?>
<div class="row justify-content-center">
    <div class="col-md-10 col-lg-8">
        <div class="card">
            <div class="card-body p-5 text-center">
                <h1 class="display-4 mb-3">
                    <i class="bi bi-grid-3x3-gap-fill text-primary"></i>
                    <?php if ($portalAdmin !== null): ?>
                        <?= htmlspecialchars(trans('auth.welcome_user', ['name' => $portalAdmin['display_name'] ?? $portalAdmin['username']])) ?>
                    <?php elseif ($discordUser !== null): ?>
                        <?= htmlspecialchars(trans('auth.welcome_user', ['name' => $discordUser['global_name'] !== '' ? $discordUser['global_name'] : $discordUser['username']])) ?>
                    <?php else: ?>
                        <?= htmlspecialchars(trans('app.welcome')) ?>
                    <?php endif; ?>
                </h1>
                <p class="lead text-muted mb-4">
                    <?= htmlspecialchars(trans('app.name')) ?>
                </p>

                <?php if ($portalAdmin !== null): ?>
                    <!-- Portal admin dashboard -->
                    <span class="badge text-bg-primary mb-3">
                        <i class="bi bi-shield-lock"></i>
                        <?= htmlspecialchars(trans('auth.portal_admin')) ?>
                    </span>
                    <p class="mb-3">
                        <?= htmlspecialchars(trans('app.name')) ?>
                    </p>
                    <p class="text-muted small mb-3">
                        <i class="bi bi-person-check"></i>
                        <?= htmlspecialchars($portalAdmin['display_name'] ?? $portalAdmin['username']) ?>
                    </p>
                    <div class="d-grid gap-2 d-sm-flex justify-content-sm-center">
                        <a href="/orgs" class="btn btn-primary btn-lg">
                            <i class="bi bi-building"></i>
                            <?= htmlspecialchars(trans('org.all')) ?>
                        </a>
                    </div>

                <?php elseif ($discordUser !== null): ?>
                    <!-- Discord user dashboard -->
                    <span class="badge mb-3" style="background-color: #5865F2;">
                        <i class="bi bi-discord"></i>
                        <?= htmlspecialchars(trans('auth.discord_user')) ?>
                    </span>

                    <h5 class="mb-3"><?= htmlspecialchars(trans('org.your_guilds')) ?></h5>

                    <div class="row g-3 mb-3 text-start">
                        <?php if (count($guilds) > 0): ?>
                            <?php foreach ($guilds as $guild): ?>
                                <div class="col-md-6">
                                    <div class="card h-100">
                                        <div class="card-body d-flex align-items-center">
                                            <?php if (!empty($guild['icon'])): ?>
                                                <img src="https://cdn.discordapp.com/icons/<?= htmlspecialchars($guild['id']) ?>/<?= htmlspecialchars($guild['icon']) ?>.png"
                                                     alt="" class="rounded me-3" width="40" height="40">
                                            <?php else: ?>
                                                <div class="rounded d-flex align-items-center justify-content-center me-3 text-white"
                                                     style="width:40px;height:40px;background-color:#5865F2;">
                                                    <?= htmlspecialchars(strtoupper(substr($guild['name'], 0, 1))) ?>
                                                </div>
                                            <?php endif; ?>
                                            <div>
                                                <h6 class="mb-0"><?= htmlspecialchars($guild['name']) ?></h6>
                                                <?php if (!empty($guild['owner'])): ?>
                                                    <small class="text-muted">
                                                        <i class="bi bi-star-fill text-warning"></i> Owner
                                                    </small>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="col-12">
                                <div class="alert alert-info">
                                    <i class="bi bi-info-circle"></i>
                                    <?= htmlspecialchars(trans('auth.discord_no_guilds')) ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="d-grid gap-2 d-sm-flex justify-content-sm-center mt-3">
                        <a href="/orgs" class="btn btn-outline-primary btn-lg">
                            <i class="bi bi-building"></i>
                            <?= htmlspecialchars(trans('org.your')) ?>
                        </a>
                        <a href="/org/register" class="btn btn-primary btn-lg">
                            <i class="bi bi-plus-circle"></i>
                            <?= htmlspecialchars(trans('org.register')) ?>
                        </a>
                    </div>

                <?php else: ?>
                    <!-- Guest: show Discord login only (portal admin login is on a secret URL) -->
                    <div class="d-grid gap-2 d-sm-flex justify-content-sm-center">
                        <a href="/login/discord" class="btn btn-lg" style="background-color: #5865F2; border-color: #5865F2; color: #fff;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" class="bi me-1" viewBox="0 0 16 16">
                                <path d="M13.545 2.907a13.227 13.227 0 0 0-3.257-1.011.05.05 0 0 0-.052.025c-.141.25-.297.577-.406.833a12.19 12.19 0 0 0-3.658 0 8.258 8.258 0 0 0-.412-.833.051.051 0 0 0-.052-.025c-1.125.194-2.22.534-3.257 1.011a.041.041 0 0 0-.021.018C.356 6.024-.213 9.047.066 12.032c.001.014.01.028.021.037a13.276 13.276 0 0 0 3.995 2.02.05.05 0 0 0 .056-.019c.308-.42.582-.864.818-1.329a.05.05 0 0 0-.01-.059.051.051 0 0 0-.018-.011 8.875 8.875 0 0 1-1.248-.595.05.05 0 0 1-.02-.066.051.051 0 0 1 .015-.019c.084-.063.168-.128.247-.194a.05.05 0 0 1 .051-.007c2.619 1.196 5.454 1.196 8.041 0a.05.05 0 0 1 .053.007c.079.066.163.131.248.194a.05.05 0 0 1-.004.085 8.254 8.254 0 0 1-1.249.594.05.05 0 0 0-.03.03.052.052 0 0 0 .003.041c.24.465.514.909.817 1.329a.05.05 0 0 0 .056.019 13.235 13.235 0 0 0 4.001-2.02.049.049 0 0 0 .021-.037c.334-3.451-.557-6.449-2.547-9.107a.041.041 0 0 0-.021-.018zM5.354 10.093c-.79 0-1.441-.724-1.441-1.612 0-.889.639-1.612 1.441-1.612.797 0 1.447.731 1.441 1.612 0 .888-.639 1.612-1.441 1.612zm5.317 0c-.79 0-1.441-.724-1.441-1.612 0-.889.639-1.612 1.441-1.612.797 0 1.447.731 1.441 1.612 0 .888-.638 1.612-1.441 1.612z"/>
                            </svg>
                            <?= htmlspecialchars(trans('auth.discord_login')) ?>
                        </a>
                    </div>
                    <p class="text-muted small mt-3">
                        <?= htmlspecialchars(trans('auth.discord_login_intro')) ?>
                    </p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>