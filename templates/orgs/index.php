<?php

declare(strict_types=1);

/**
 * Orgs dashboard — GET /orgs
 *
 * Lists organizations:
 *  - Portal admin: all orgs
 *  - Discord org admin: only orgs where they are an admin
 *
 * @var string $pageTitle
 * @var array  $orgs
 * @var string $titleKey    i18n key for the list title ('org.all' or 'org.your')
 * @var bool   $isPortalAdmin
 */

/**
 * Map status → Bootstrap badge class.
 */
$statusBadgeClass = [
    'pending'   => 'text-bg-warning',
    'active'    => 'text-bg-success',
    'suspended' => 'text-bg-danger',
];
$provisioningBadgeClass = [
    'queued'       => 'text-bg-secondary',
    'provisioning' => 'text-bg-info',
    'active'       => 'text-bg-success',
    'failed'       => 'text-bg-danger',
];
?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0">
        <i class="bi bi-building text-primary"></i>
        <?= htmlspecialchars(trans($titleKey)) ?>
    </h1>
    <?php if (!$isPortalAdmin): ?>
        <a href="/org/register" class="btn btn-primary">
            <i class="bi bi-plus-circle"></i>
            <?= htmlspecialchars(trans('org.register')) ?>
        </a>
    <?php endif; ?>
</div>

<?php if (count($orgs) > 0): ?>
    <div class="row g-3">
        <?php foreach ($orgs as $org): ?>
            <?php
            $status = $org['status'] ?? 'pending';
            $prov = $org['provisioning_state'] ?? 'queued';
            $statusClass = $statusBadgeClass[$status] ?? 'text-bg-secondary';
            $provClass = $provisioningBadgeClass[$prov] ?? 'text-bg-secondary';
            ?>
            <div class="col-md-6 col-lg-4">
                <a href="/org/<?= (int)$org['id'] ?>" class="text-decoration-none">
                    <div class="card h-100">
                        <div class="card-body">
                            <h5 class="card-title text-body">
                                <?= htmlspecialchars($org['name']) ?>
                            </h5>
                            <p class="text-muted small mb-2">
                                <code><?= htmlspecialchars($org['slug']) ?></code>
                            </p>
                            <div class="mb-1">
                                <span class="badge <?= $statusClass ?>">
                                    <?= htmlspecialchars(trans('org.status.' . $status)) ?>
                                </span>
                                <span class="badge <?= $provClass ?>">
                                    <?= htmlspecialchars(trans('org.provisioning.' . $prov)) ?>
                                </span>
                            </div>
                            <?php if (!empty($org['vhost_domain'])): ?>
                                <p class="text-muted small mt-2 mb-0">
                                    <i class="bi bi-globe"></i>
                                    <?= htmlspecialchars($org['vhost_domain']) ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                </a>
            </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="text-center py-5">
        <i class="bi bi-building text-muted" style="font-size: 3rem;"></i>
        <p class="text-muted mt-3 mb-3"><?= htmlspecialchars(trans('org.no_orgs')) ?></p>
        <?php if (!$isPortalAdmin): ?>
            <a href="/org/register" class="btn btn-primary">
                <i class="bi bi-plus-circle"></i>
                <?= htmlspecialchars(trans('org.register')) ?>
            </a>
        <?php endif; ?>
    </div>
<?php endif; ?>