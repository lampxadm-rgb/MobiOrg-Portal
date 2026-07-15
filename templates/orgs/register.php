<?php

declare(strict_types=1);

/**
 * Org registration form — GET /org/register
 *
 * Only Discord org admins can register new organizations.
 * Portal admins are redirected away before reaching this template.
 *
 * @var string $pageTitle
 * @var bool   $isPortalAdmin  Always false here (kept for template compatibility)
 * @var array  $guilds         Available manageable guilds (not already registered)
 */
?>
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
        <div class="card shadow">
            <div class="card-body p-4">
                <h2 class="mb-4">
                    <i class="bi bi-building-add text-primary"></i>
                    <?= htmlspecialchars(trans('org.register')) ?>
                </h2>

                <form action="/org/register" method="POST" class="needs-validation" novalidate>
                    <?= csrf_field() ?>

                    <!-- Discord org admin: select a manageable guild -->
                    <div class="mb-3">
                        <label for="guild_id" class="form-label">
                            <?= htmlspecialchars(trans('org.field.guild')) ?>
                        </label>
                        <?php if (count($guilds) > 0): ?>
                            <select class="form-select" id="guild_id" name="guild_id" required>
                                <option value=""><?= htmlspecialchars(trans('org.select_guild')) ?></option>
                                <?php foreach ($guilds as $guild): ?>
                                    <option value="<?= htmlspecialchars((string)$guild['id']) ?>"
                                        data-guild-name="<?= htmlspecialchars($guild['name']) ?>">
                                        <?= htmlspecialchars($guild['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle"></i>
                                <?= htmlspecialchars(trans('auth.discord_no_guilds')) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Registration token (required) -->
                    <div class="mb-3">
                        <label for="registration_token" class="form-label">
                            <?= htmlspecialchars(trans('tokens.token_label')) ?>
                        </label>
                        <input type="text" class="form-control" id="registration_token"
                            name="registration_token"
                            placeholder="<?= htmlspecialchars(trans('tokens.token_placeholder')) ?>"
                            pattern="[a-fA-F0-9]{64}"
                            title="<?= htmlspecialchars(trans('tokens.help')) ?>"
                            required>
                        <div class="form-text"><?= htmlspecialchars(trans('tokens.help')) ?></div>
                    </div>

                    <div class="mb-3">
                        <label for="slug" class="form-label">
                            <?= htmlspecialchars(trans('org.field.slug')) ?>
                        </label>
                        <input type="text" class="form-control" id="slug" name="slug"
                            pattern="[a-z0-9][a-z0-9-]{1,48}[a-z0-9]"
                            title="<?= htmlspecialchars(trans('org.slug_help')) ?>"
                            required
                            style="text-transform: lowercase;"
                            oninput="this.value = this.value.toLowerCase();">
                        <div class="form-text"><?= htmlspecialchars(trans('org.slug_help')) ?></div>
                    </div>

                    <div class="mb-4">
                        <label for="name" class="form-label">
                            <?= htmlspecialchars(trans('org.field.name')) ?>
                        </label>
                        <input type="text" class="form-control" id="name" name="name" required>
                    </div>

                    <div class="mb-4">
                        <label for="timezone" class="form-label">
                            <?= htmlspecialchars(trans('org.field.timezone')) ?>
                        </label>
                        <select class="form-select" id="timezone" name="timezone" required>
                            <?php
                                $timezones = DateTimeZone::listIdentifiers();
                                $regions = [];
                                foreach ($timezones as $tz) {
                                    $parts = explode('/', $tz, 2);
                                    $region = $parts[0];
                                    if (!isset($regions[$region])) {
                                        $regions[$region] = [];
                                    }
                                    $regions[$region][] = $tz;
                                }
                                foreach ($regions as $region => $tzs):
                            ?>
                                <optgroup label="<?= htmlspecialchars($region) ?>">
                                    <?php foreach ($tzs as $tz): ?>
                                        <option value="<?= htmlspecialchars($tz) ?>" <?= $tz === 'Europe/Rome' ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(str_replace('_', ' ', $tz)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text"><?= htmlspecialchars(trans('org.timezone_help')) ?></div>
                    </div>

                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary btn-lg">
                            <i class="bi bi-check-circle me-1"></i>
                            <?= htmlspecialchars(trans('org.register')) ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Auto-fill name from selected guild (Discord admin mode)
    const guildSelect = document.getElementById('guild_id');
    const nameInput = document.getElementById('name');
    if (guildSelect && guildSelect.tagName === 'SELECT' && nameInput) {
        guildSelect.addEventListener('change', function() {
            if (nameInput.value === '') {
                const selected = this.options[this.selectedIndex];
                const guildName = selected ? selected.getAttribute('data-guild-name') : '';
                if (guildName) {
                    nameInput.value = guildName;
                }
            }
        });
    }
});
</script>