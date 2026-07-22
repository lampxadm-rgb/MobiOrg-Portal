<?php

declare(strict_types=1);

/**
 * Portal — Main Layout
 *
 * Bootstrap 5 + HTMX + CSRF meta tag + CSS variables for theming.
 * Dark/light mode via data-bs-theme on <html> (Bootstrap 5.3).
 *
 * @var string $content  Page content (from view buffer)
 * @var string $pageTitle Page title
 * @var array  $flash   Flash message [type, message] or null
 */

$portalAdmin = $_SESSION['portal_admin'] ?? null;
$discordUser = $_SESSION['discord_user'] ?? null;
$authed = $portalAdmin !== null || $discordUser !== null;

// Determine display name, avatar, role label, and logout URL based on auth type
if ($portalAdmin !== null) {
    $userName   = $portalAdmin['display_name'] ?? ($portalAdmin['username'] ?? '');
    $userLabel  = trans('auth.portal_admin');
    $avatarUrl  = null;
    $logoutUrl  = '/logout';
} elseif ($discordUser !== null) {
    $userName   = $discordUser['global_name'] !== '' ? $discordUser['global_name'] : $discordUser['username'];
    $userLabel   = trans('auth.discord_user');
    $avatarUrl   = $discordUser['avatar'] !== '' && $discordUser['id'] !== ''
        ? 'https://cdn.discordapp.com/avatars/' . $discordUser['id'] . '/' . $discordUser['avatar'] . '.png'
        : null;
    $logoutUrl  = '/logout/discord';
} else {
    $userName  = '';
    $userLabel  = '';
    $avatarUrl  = null;
    $logoutUrl  = '/logout';
}

$currentLocale = \App\Core\Translator::getLocale();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($currentLocale) ?>" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <title><?= htmlspecialchars($pageTitle ?? trans('app.name')) ?></title>

    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

    <!-- HTMX -->
    <script src="https://unpkg.com/htmx.org@2.0.4"></script>

    <style>
        /* Force spinner-grow only — never spinner-border */
        .spinner-border { display: none !important; }

        /* HTMX loading indicators
         * Use display:none instead of opacity:0+transition to avoid the
         * initial-render blink: an element with opacity:0 + transition still
         * animates from opacity 1 → 0 on first paint, causing a flash of the
         * spinner on page load. display:none is applied immediately with no
         * transition. Inline spinners use inline-block (matches button usage);
         * block-level indicators fall back to block. */
        .htmx-indicator {
            display: none;
        }
        .htmx-request .htmx-indicator,
        .htmx-request.htmx-indicator {
            display: inline-block;
        }
        /* Block-level htmx-indicators (e.g. overlay wrappers) — opt in via
         * the .htmx-indicator-block helper class. */
        .htmx-indicator-block.htmx-request,
        .htmx-request .htmx-indicator-block {
            display: block;
        }

        /* Flash messages — fixed bottom overlay */
        #flash-messages-container {
            position: fixed;
            bottom: 20px;
            left: 50%;
            display: flex;
            flex-direction: column;
            gap: 10px;
            transform: translateX(-50%);
            z-index: 1060;
            width: 90%;
            max-width: 600px;
            pointer-events: none;
        }
        #flash-messages-container .alert {
            pointer-events: auto;
            box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.15);
            margin-bottom: 0;
        }

        /* HTMX config: auto-inject CSRF token */
        [data-bs-theme="dark"] {
            --bs-body-bg: #212529;
            --bs-body-color: #dee2e6;
        }
        [data-bs-theme="light"] {
            --bs-body-bg: #fff;
            --bs-body-color: #212529;
        }
    </style>
</head>
<body hx-headers='{"X-CSRF-Token": "<?= htmlspecialchars(csrf_token()) ?>"}'>

    <!-- Navbar -->
    <nav class="navbar navbar-expand-lg" style="background-color: var(--bs-body-bg);">
        <div class="container-fluid">
            <a class="navbar-brand" href="/">
                <i class="bi bi-grid-3x3-gap-fill"></i>
                <?= htmlspecialchars(trans('app.name')) ?>
            </a>

            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarMain">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="navbarMain">
                <ul class="navbar-nav ms-auto align-items-center">
                    <?php if ($authed): ?>
                        <li class="nav-item">
                            <a class="nav-link" href="/"><?= htmlspecialchars(trans('app.name')) ?></a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/orgs">
                                <i class="bi bi-building"></i>
                                <?= htmlspecialchars(trans('org.title')) ?>
                            </a>
                        </li>
                        <?php if ($portalAdmin !== null): ?>
                            <li class="nav-item">
                                <a class="nav-link" href="/admin/tokens">
                                    <i class="bi bi-key"></i>
                                    <?= htmlspecialchars(trans('tokens.title')) ?>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" href="/bot">
                                    <i class="bi bi-robot"></i>
                                    <?= htmlspecialchars(trans('bot.title')) ?>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" href="/admin/uex">
                                    <i class="bi bi-cloud-arrow-down"></i>
                                    <?= htmlspecialchars(trans('admin_uex.title')) ?>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" href="/admin/image">
                                    <i class="bi bi-stack"></i>
                                    <?= htmlspecialchars(trans('admin_image.title')) ?>
                                </a>
                            </li>
                        <?php endif; ?>
                        <li class="nav-item dropdown">
                            <a class="nav-link dropdown-toggle d-flex align-items-center" href="#" id="userDropdown" role="button" data-bs-toggle="dropdown">
                                <?php if ($avatarUrl !== null): ?>
                                    <img src="<?= htmlspecialchars($avatarUrl) ?>" alt="avatar" class="rounded-circle me-2" width="24" height="24">
                                <?php else: ?>
                                    <i class="bi bi-person-circle me-1"></i>
                                <?php endif; ?>
                                <span class="me-2"><?= htmlspecialchars($userName) ?></span>
                                <span class="badge text-bg-secondary"><?= htmlspecialchars($userLabel) ?></span>
                            </a>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <?php if ($portalAdmin !== null): ?>
                                <li>
                                    <a class="dropdown-item" href="/admin/profile">
                                        <i class="bi bi-person-gear me-1"></i>
                                        <?= htmlspecialchars(trans('auth.profile')) ?>
                                    </a>
                                </li>
                                <li><hr class="dropdown-divider"></li>
                                <?php endif; ?>
                                <li>
                                    <form method="POST" action="<?= htmlspecialchars($logoutUrl) ?>">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="dropdown-item">
                                            <i class="bi bi-box-arrow-right me-1"></i>
                                            <?= htmlspecialchars(trans('auth.logout')) ?>
                                        </button>
                                    </form>
                                </li>
                            </ul>
                        </li>
                    <?php else: ?>
                        <li class="nav-item">
                            <a class="nav-link" href="/login">
                                <i class="bi bi-box-arrow-in-right"></i>
                                <?= htmlspecialchars(trans('auth.login')) ?>
                            </a>
                        </li>
                    <?php endif; ?>

                    <!-- Language selector -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="langDropdown" role="button" data-bs-toggle="dropdown">
                            <?= strtoupper(htmlspecialchars($currentLocale)) ?>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="?lang=en">English</a></li>
                            <li><a class="dropdown-item" href="?lang=it">Italiano</a></li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <!-- Main Content -->
    <div class="container py-4" id="app-content">
        <?= $content ?? '' ?>
    </div>

    <!-- Flash Messages Overlay -->
    <div id="flash-messages-container">
        <?php if (isset($flash)): ?>
            <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible fade show" role="alert">
                <?= htmlspecialchars($flash['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>
    </div>

    <!-- Bootstrap 5 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Global JS -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Auto-dismiss flash messages after 6s
            const initAutoDismiss = (alert) => {
                setTimeout(() => {
                    if (document.body.contains(alert)) {
                        const bsAlert = new bootstrap.Alert(alert);
                        bsAlert.close();
                    }
                }, 6000);
            };
            document.querySelectorAll('#flash-messages-container .alert').forEach(initAutoDismiss);

            // Prevent double submission on non-HTMX forms
            document.querySelectorAll('form').forEach(form => {
                if (form.hasAttribute('hx-post') || form.hasAttribute('hx-get')
                    || form.hasAttribute('hx-put') || form.hasAttribute('hx-delete')
                    || form.classList.contains('no-global-spinner')) {
                    return;
                }
                form.addEventListener('submit', function(e) {
                    if (!this.checkValidity()) return;
                    const submitBtn = this.querySelector('[type="submit"]');
                    if (submitBtn) {
                        const originalText = submitBtn.innerHTML;
                        submitBtn.disabled = true;
                        submitBtn.innerHTML = '<span class="spinner-grow spinner-grow-sm" role="status" aria-hidden="true"></span> <?= trans('common.loading') ?>';
                        setTimeout(() => {
                            submitBtn.disabled = false;
                            submitBtn.innerHTML = originalText;
                        }, 10000);
                    }
                });
            });

            // Centralized flash handler (HTMX HX-Trigger)
            document.body.addEventListener('showMessage', function(evt) {
                const data = evt.detail;
                if (!data || !data.message) return;
                const alertHtml = '<div class="alert alert-' + data.type + ' alert-dismissible fade show" role="alert">'
                    + data.message
                    + '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>'
                    + '</div>';
                const container = document.getElementById('flash-messages-container');
                if (container) {
                    container.insertAdjacentHTML('beforeend', alertHtml);
                    initAutoDismiss(container.lastElementChild);
                }
            });
        });
    </script>
</body>
</html>