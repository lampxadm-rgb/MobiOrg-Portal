<?php

declare(strict_types=1);

/**
 * Partial: Bot presence status (HTMX response).
 *
 * Rendered by OrgController::botStatus() via renderPartial().
 *
 * States:
 *   - online      → green badge "Bot Online"
 *   - starting    → yellow badge "Bot Starting..."
 *   - unreachable → orange badge "Bot Unreachable"
 *   - offline     → "Invite Bot" button (bot reachable, not in guild, AND provisioning_state=active)
 *                  → "waiting for provisioning" hint (bot reachable, not in guild, provisioning_state≠active)
 *   - no_guild    → muted message (org has no discord_guild_id)
 *
 * @var string      $state
 * @var string|null $botInviteUrl
 * @var bool        $isPortalAdmin
 * @var string      $provisioningState  Org provisioning_state: queued|provisioning|active|failed
 */

$badges = [
    'online'      => '<span class="badge text-bg-success fs-6"><i class="bi bi-check-circle-fill"></i> ' . htmlspecialchars(trans('org.bot_online')) . '</span>',
    'starting'    => '<span class="badge text-bg-warning fs-6"><i class="bi bi-hourglass-split"></i> ' . htmlspecialchars(trans('org.bot_starting')) . '</span>',
    'unreachable' => '<span class="badge text-bg-secondary fs-6"><i class="bi bi-exclamation-triangle-fill"></i> ' . htmlspecialchars(trans('org.bot_unreachable')) . '</span>',
];
?>
<?php if (isset($badges[$state])): ?>
    <div class="d-flex align-items-center gap-2">
        <?= $badges[$state] ?>
    </div>
<?php elseif ($state === 'offline'): ?>
    <?php if ($botInviteUrl !== null && !$isPortalAdmin && ($provisioningState ?? 'queued') === 'active'): ?>
        <p class="text-muted small mb-2">
            <?= htmlspecialchars(trans('org.bot_invite_hint')) ?>
        </p>
        <a href="<?= htmlspecialchars($botInviteUrl) ?>" target="_blank" class="btn btn-success">
            <i class="bi bi-box-arrow-up-right"></i>
            <?= htmlspecialchars(trans('org.invite_bot')) ?>
        </a>
    <?php elseif ($botInviteUrl !== null && !$isPortalAdmin && ($provisioningState ?? 'queued') !== 'active'): ?>
        <p class="text-muted small mb-0">
            <i class="bi bi-hourglass-split"></i>
            <?= htmlspecialchars(trans('org.provisioning.waiting')) ?>
        </p>
    <?php else: ?>
        <span class="badge text-bg-secondary fs-6">
            <i class="bi bi-x-circle"></i>
            <?= htmlspecialchars(trans('org.bot_offline')) ?>
        </span>
    <?php endif; ?>
<?php elseif ($state === 'no_guild'): ?>
    <p class="text-muted small mb-0">
        <i class="bi bi-info-circle"></i>
        <?= htmlspecialchars(trans('org.bot_no_guild')) ?>
    </p>
<?php else: ?>
    <span class="badge text-bg-secondary fs-6">
        <i class="bi bi-x-circle"></i>
        <?= htmlspecialchars(trans('org.bot_offline')) ?>
    </span>
<?php endif; ?>