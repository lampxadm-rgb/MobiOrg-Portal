<?php

declare(strict_types=1);

/**
 * Partial: Org admins list (with add/remove controls).
 *
 * Rendered by:
 *   - OrgController::show() (initial page render, inside the Admins card)
 *   - OrgController::addAdmin() / removeAdmin() (HTMX response)
 *
 * The partial renders the list of admins plus per-row "Remove" buttons. The
 * "Add Admin" button + modal live in show.php (they are not re-rendered on
 * HTMX swaps — only the list itself is the swap target via #admins-list).
 *
 * Server-side guard: OrgService::removeOrgAdmin() refuses to remove the last
 * owner. Client-side UX: the "Remove" button is hidden for the last owner
 * (when $ownerCount === 1 AND the admin's role === 'owner').
 *
 * @var array      $org
 * @var array      $admins
 * @var int        $ownerCount   Number of admins with role='owner'
 * @var bool       $isPortalAdmin
 */

$orgId = (int)($org['id'] ?? 0);
$currentDiscordId = (int)($_SESSION['discord_user']['id'] ?? 0);
?>
<div id="admins-list">
<?php if (count($admins) > 0): ?>
    <ul class="list-unstyled mb-0">
        <?php foreach ($admins as $admin): ?>
            <?php
                $aid = (int)($admin['discord_id'] ?? 0);
                $isOwner = ($admin['role'] ?? '') === 'owner';
                $isLastOwner = $isOwner && $ownerCount <= 1;
                $isSelf = $aid === $currentDiscordId && !$isPortalAdmin;
                $canRemove = !$isLastOwner && !$isSelf;
                $label = ($admin['discord_name'] ?? '') !== ''
                    ? $admin['discord_name']
                    : (string)$aid;
            ?>
            <li class="d-flex justify-content-between align-items-center py-2 border-bottom">
                <span class="text-truncate me-2">
                    <?= htmlspecialchars($label) ?>
                </span>
                <span class="d-flex align-items-center gap-2 flex-shrink-0">
                    <span class="badge <?= $isOwner ? 'text-bg-primary' : 'text-bg-secondary' ?>">
                        <?= htmlspecialchars(trans($isOwner ? 'org.role_owner' : 'org.role_admin')) ?>
                    </span>
                    <?php if ($canRemove): ?>
                        <button type="button"
                            class="btn btn-sm btn-outline-danger py-0 px-1"
                            title="<?= htmlspecialchars(trans('org.remove_admin')) ?>"
                            hx-post="/org/<?= $orgId ?>/admins/<?= $aid ?>/remove"
                            hx-target="#admins-list"
                            hx-swap="innerHTML"
                            hx-confirm="<?= htmlspecialchars(trans('org.remove_admin_confirm')) ?>">
                            <i class="bi bi-trash"></i>
                        </button>
                    <?php elseif ($isLastOwner): ?>
                        <span class="text-muted small" title="<?= htmlspecialchars(trans('org.cannot_remove_last_owner')) ?>">
                            <i class="bi bi-lock"></i>
                        </span>
                    <?php endif; ?>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php else: ?>
    <p class="text-muted small mb-0"><?= htmlspecialchars(trans('org.no_admins')) ?></p>
<?php endif; ?>
</div>