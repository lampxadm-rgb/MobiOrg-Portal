<?php

declare(strict_types=1);

/**
 * Static org detail page — GET /org/{id}  (config.is_static = true)
 *
 * Simplified page for orgs that are managed manually (no Docker container,
 * no provisioning, no bot-status widget). Shows org info, admins list, and
 * a "managed manually" info banner instead of the action buttons.
 *
 * @var string $pageTitle
 * @var array  $org
 * @var array  $admins
 * @var bool   $isPortalAdmin
 */

$status = $org['status'] ?? 'pending';
$statusClass = [
    'pending'   => 'text-bg-warning',
    'active'    => 'text-bg-success',
    'suspended' => 'text-bg-danger',
][$status] ?? 'text-bg-secondary';

?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0">
        <i class="bi bi-building text-primary"></i>
        <?= htmlspecialchars($org['name']) ?>
    </h1>
    <a href="/orgs" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left"></i>
        <?= htmlspecialchars(trans($isPortalAdmin ? 'org.all' : 'org.your')) ?>
    </a>
</div>

<div class="row g-4">
    <!-- Org info -->
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0"><?= htmlspecialchars(trans('org.detail')) ?></h5>
            </div>
            <div class="card-body">
                <table class="table table-borderless">
                    <tbody>
                        <tr>
                            <th class="text-muted" style="width: 35%;"><?= htmlspecialchars(trans('org.field.name')) ?></th>
                            <td><?= htmlspecialchars($org['name']) ?></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.slug')) ?></th>
                            <td><code><?= htmlspecialchars($org['slug']) ?></code></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.status')) ?></th>
                            <td><span class="badge <?= $statusClass ?>"><?= htmlspecialchars(trans('org.status.' . $status)) ?></span></td>
                        </tr>
                        <?php if (!empty($org['discord_guild_id'])): ?>
                            <tr>
                                <th class="text-muted"><?= htmlspecialchars(trans('org.field.guild')) ?></th>
                                <td><?= htmlspecialchars((string)$org['discord_guild_id']) ?></td>
                            </tr>
                        <?php endif; ?>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.vhost')) ?></th>
                            <td>
                                <?php if ($status === 'active' && !empty($org['vhost_domain'])): ?>
                                    <a href="https://<?= htmlspecialchars($org['vhost_domain']) ?>" target="_blank">
                                        <?= htmlspecialchars($org['vhost_domain']) ?>
                                        <i class="bi bi-box-arrow-up-right small"></i>
                                    </a>
                                <?php else: ?>
                                    <?= htmlspecialchars($org['vhost_domain'] ?? '') ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.created_at')) ?></th>
                            <td><?= htmlspecialchars((string)($org['created_at'] ?? '')) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Static org notice -->
        <div class="alert alert-info" role="alert">
            <i class="bi bi-info-circle-fill"></i>
            <?= htmlspecialchars(trans('org.static_notice')) ?>
        </div>
    </div>

    <!-- Sidebar: managed manually notice -->
    <div class="col-lg-4">
        <?php if ($isPortalAdmin): ?>
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">
                        <i class="bi bi-gear"></i>
                        <?= htmlspecialchars(trans('org.detail')) ?>
                    </h5>
                </div>
                <div class="card-body text-center">
                    <i class="bi bi-tools text-muted" style="font-size: 2.5rem;"></i>
                    <p class="text-muted mt-3 mb-0"><?= htmlspecialchars(trans('org.static_notice')) ?></p>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>