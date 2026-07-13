<?php

declare(strict_types=1);

/**
 * Org detail page — GET /org/{id}
 *
 * Shows org info, admins list, and action buttons (portal admin only).
 *
 * @var string $pageTitle
 * @var array  $org
 * @var array  $admins
 * @var bool   $isPortalAdmin
 * @var string|null $botInviteUrl
 */

$status = $org['status'] ?? 'pending';
$prov = $org['provisioning_state'] ?? 'queued';
$statusClass = [
    'pending'   => 'text-bg-warning',
    'active'    => 'text-bg-success',
    'suspended' => 'text-bg-danger',
][$status] ?? 'text-bg-secondary';
$provClass = [
    'queued'       => 'text-bg-secondary',
    'provisioning' => 'text-bg-info',
    'active'       => 'text-bg-success',
    'failed'       => 'text-bg-danger',
][$prov] ?? 'text-bg-secondary';

// Mask the bot_secret for org admins (show first 8 chars + •••)
$botSecret = $org['bot_secret'] ?? '';
if ($isPortalAdmin) {
    $secretDisplay = $botSecret;
} else {
    $secretDisplay = strlen($botSecret) > 8
        ? substr($botSecret, 0, 8) . str_repeat('•', 12)
        : trans('org.secret_masked');
}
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
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.provisioning')) ?></th>
                            <td><span class="badge <?= $provClass ?>"><?= htmlspecialchars(trans('org.provisioning.' . $prov)) ?></span></td>
                        </tr>
                        <?php if (!empty($org['discord_guild_id'])): ?>
                            <tr>
                                <th class="text-muted"><?= htmlspecialchars(trans('org.field.guild')) ?></th>
                                <td><?= htmlspecialchars((string)$org['discord_guild_id']) ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php if (!empty($org['timezone'])): ?>
                            <tr>
                                <th class="text-muted"><?= htmlspecialchars(trans('org.field.timezone')) ?></th>
                                <td>
                                    <i class="bi bi-clock"></i>
                                    <?= htmlspecialchars($org['timezone']) ?>
                                </td>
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
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.container')) ?></th>
                            <td>
                                <?= htmlspecialchars($org['container_name'] ?? '') ?>
                                <?php if (!empty($org['internal_host'])): ?>
                                    <span class="text-muted small">
                                        (<?= htmlspecialchars($org['internal_host']) ?>:<?= (int)($org['internal_port'] ?? 80) ?>)
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.db_name')) ?></th>
                            <td><code><?= htmlspecialchars($org['db_name'] ?? '') ?></code></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.bot_secret')) ?></th>
                            <td>
                                <?php if ($isPortalAdmin): ?>
                                    <div class="input-group" style="max-width: 500px;">
                                        <input type="text" class="form-control form-control-sm font-monospace"
                                            id="botSecret" value="<?= htmlspecialchars($botSecret) ?>" readonly>
                                        <button class="btn btn-outline-secondary btn-sm" type="button"
                                            onclick="copySecret()">
                                            <i class="bi bi-clipboard"></i>
                                            <?= htmlspecialchars(trans('org.copy_secret')) ?>
                                        </button>
                                    </div>
                                <?php else: ?>
                                    <code><?= htmlspecialchars($secretDisplay) ?></code>
                                    <span class="text-muted small ms-2"><?= htmlspecialchars(trans('org.secret_masked')) ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.created_at')) ?></th>
                            <td><?= htmlspecialchars((string)($org['created_at'] ?? '')) ?></td>
                        </tr>
                        <tr>
                            <th class="text-muted"><?= htmlspecialchars(trans('org.field.updated_at')) ?></th>
                            <td><?= htmlspecialchars((string)($org['updated_at'] ?? '')) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Bot invite link -->
        <?php if ($botInviteUrl !== null): ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">
                        <i class="bi bi-robot"></i>
                        <?= htmlspecialchars(trans('org.invite_bot')) ?>
                    </h5>
                </div>
                <div class="card-body">
                    <p class="text-muted small mb-2">
                        Invite the DSC bot to your Discord server to activate this organization.
                    </p>
                    <a href="<?= htmlspecialchars($botInviteUrl) ?>" target="_blank" class="btn btn-success">
                        <i class="bi bi-box-arrow-up-right"></i>
                        <?= htmlspecialchars(trans('org.invite_bot')) ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Sidebar: Admins + Actions -->
    <div class="col-lg-4">
        <!-- Admins list -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-people"></i>
                    <?= htmlspecialchars(trans('org.field.admins')) ?>
                </h5>
            </div>
            <div class="card-body">
                <?php if (count($admins) > 0): ?>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($admins as $admin): ?>
                            <li class="d-flex justify-content-between align-items-center py-2 border-bottom">
                                <span>
                                    <?= htmlspecialchars($admin['discord_name'] !== '' ? $admin['discord_name'] : (string)$admin['discord_id']) ?>
                                </span>
                                <span class="badge <?= $admin['role'] === 'owner' ? 'text-bg-primary' : 'text-bg-secondary' ?>">
                                    <?= htmlspecialchars(ucfirst($admin['role'])) ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted small mb-0">No admins registered.</p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Actions (portal admin only) -->
        <?php if ($isPortalAdmin): ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">
                        <i class="bi bi-gear"></i>
                        <?= htmlspecialchars(trans('org.detail')) ?>
                    </h5>
                </div>
                <div class="card-body d-grid gap-2">
                    <?php if ($status === 'active' || $status === 'pending'): ?>
                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/suspend">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-warning w-100">
                                <i class="bi bi-pause-circle"></i>
                                <?= htmlspecialchars(trans('org.status.suspended')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($status === 'suspended'): ?>
                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/activate">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-success w-100">
                                <i class="bi bi-play-circle"></i>
                                <?= htmlspecialchars(trans('org.status.active')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                    <form method="POST" action="/org/<?= (int)$org['id'] ?>/regenerate-secret">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-secondary w-100">
                            <i class="bi bi-arrow-repeat"></i>
                            <?= htmlspecialchars(trans('org.copy_secret')) ?>
                        </button>
                    </form>
                    <?php if ($prov !== 'active'): ?>
                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/provision">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-info w-100"
                                onclick="this.disabled=true; this.form.submit();">
                                <span class="spinner-grow spinner-grow-sm d-none"></span>
                                <i class="bi bi-hdd-network"></i>
                                <?= htmlspecialchars(trans('org.provision')) ?>
                            </button>
                        </form>
                    <?php else: ?>
                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/reprovision">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-info w-100"
                                onclick="this.disabled=true; this.form.submit();">
                                <i class="bi bi-arrow-repeat"></i>
                                <?= htmlspecialchars(trans('org.reprovision')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($prov === 'active'): ?>
                        <form method="POST" action="/org/<?= (int)$org['id'] ?>/deprovision"
                            onsubmit="return confirm('<?= htmlspecialchars(trans('org.provisioning.confirm_deprovision')) ?>')">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-danger w-100">
                                <i class="bi bi-stop-circle"></i>
                                <?= htmlspecialchars(trans('org.deprovision')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($prov === 'failed'): ?>
                        <div class="alert alert-danger small py-1 px-2 mb-0">
                            <i class="bi bi-exclamation-triangle"></i>
                            <?= htmlspecialchars(trans('org.provisioning.failed')) ?>
                        </div>
                    <?php endif; ?>
                    <hr class="my-2">
                    <form method="POST" action="/org/<?= (int)$org['id'] ?>/delete"
                        onsubmit="return confirm('<?= htmlspecialchars(trans('org.delete_confirm')) ?>')">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-danger w-100">
                            <i class="bi bi-trash"></i>
                            <?= htmlspecialchars(trans('org.deleted')) ?>
                        </button>
                    </form>
                </div>
            </div>

            <!-- Container info -->
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">
                        <i class="bi bi-hdd-network"></i>
                        <?= htmlspecialchars(trans('org.container_info')) ?>
                    </h5>
                </div>
                <div class="card-body">
                    <?php if (!empty($org['internal_host'])): ?>
                        <p class="mb-1">
                            <code><?= htmlspecialchars($org['internal_host']) ?>:<?= (int)($org['internal_port'] ?? 80) ?></code>
                        </p>
                        <p class="text-muted small mb-0">
                            <?= htmlspecialchars($org['container_name'] ?? '') ?>
                        </p>
                    <?php else: ?>
                        <p class="text-muted small mb-0">
                            <i class="bi bi-x-circle"></i>
                            <?= htmlspecialchars(trans('org.container_not_running')) ?>
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
function copySecret() {
    const input = document.getElementById('botSecret');
    if (!input) return;
    input.select();
    input.setSelectionRange(0, 99999);
    navigator.clipboard.writeText(input.value).then(function() {
        // Optional: could show a toast here
    });
}
</script>