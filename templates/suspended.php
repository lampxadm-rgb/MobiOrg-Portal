<?php

declare(strict_types=1);

/**
 * Suspended org page — GET /suspended
 *
 * Shown to users when they visit a suspended org's domain.
 * The suspended vhost redirects (302) to this page with ?slug={slug}.
 *
 * @var string $pageTitle
 * @var string|null $orgName  Org display name (if found and suspended)
 * @var string|null $slug     Org slug (sanitized)
 */
?>
<div class="row justify-content-center min-vh-100 align-items-center">
    <div class="col-md-8 col-lg-6">
        <div class="card text-center border-warning">
            <div class="card-header bg-warning bg-opacity-10">
                <h2 class="mb-0 text-warning">
                    <i class="bi bi-pause-circle-fill"></i>
                    <?= htmlspecialchars(trans('org.suspended_page_title')) ?>
                </h2>
            </div>
            <div class="card-body p-5">
                <div class="mb-4">
                    <i class="bi bi-exclamation-triangle-fill display-1 text-warning"></i>
                </div>
                <?php if ($orgName !== null): ?>
                    <h3 class="mb-3"><?= htmlspecialchars($orgName) ?></h3>
                <?php endif; ?>
                <p class="lead mb-4">
                    <?= htmlspecialchars(trans('org.suspended_page_message')) ?>
                </p>
                <p class="text-muted mb-0">
                    <i class="bi bi-info-circle"></i>
                    <?= htmlspecialchars(trans('org.suspended_page_contact')) ?>
                </p>
            </div>
        </div>
        <div class="text-center mt-3">
            <a href="/" class="btn btn-outline-secondary">
                <i class="bi bi-house"></i>
                <?= htmlspecialchars(trans('org.suspended_page_home')) ?>
            </a>
        </div>
    </div>
</div>