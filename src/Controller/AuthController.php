<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\AuthService;
use App\Service\DiscordOAuthService;

/**
 * Auth Controller — handles both authentication systems.
 *
 * 1. Portal admin (username/password) — login(), authenticate(), logout()
 *    Accessed ONLY via the secret ADMIN_LOGIN_PATH URL (not linked publicly).
 * 2. Discord OAuth (org admins)       — discordLoginPage(), discordLogin(),
 *    discordCallback(), discordLogout(). Public /login page shows only Discord.
 *
 * The two systems use separate session namespaces:
 *   - $_SESSION['portal_admin']  (portal operators)
 *   - $_SESSION['discord_user']   (org admins via Discord OAuth)
 */
class AuthController extends Controller
{
    private AuthService $authService;
    private DiscordOAuthService $discordOAuth;

    /** Default secret admin path if ADMIN_LOGIN_PATH env is unset. */
    private const string DEFAULT_ADMIN_LOGIN_PATH = '/portal-admin-7f3k9x2q';

    public function __construct()
    {
        $this->authService = new AuthService();
        $this->discordOAuth = new DiscordOAuthService();
    }

    /**
     * Get the configured admin login path (from env, with fallback default).
     */
    private function adminLoginPath(): string
    {
        $path = $_ENV['ADMIN_LOGIN_PATH'] ?? '';
        if ($path === '') {
            $path = self::DEFAULT_ADMIN_LOGIN_PATH;
        }
        // Normalize: ensure leading slash, strip trailing slash
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        $path = rtrim($path, '/');
        return $path;
    }

    /**
     * GET {ADMIN_LOGIN_PATH} — Show the portal admin login form (username/password).
     * NOT linked from any public page. If already authenticated, redirect to /.
     */
    public function login(): void
    {
        if ($this->isAuthenticated()) {
            $this->redirect('/');
        }

        $this->render('admin_login', [
            'pageTitle'      => trans('auth.admin_login_title'),
            'adminLoginPath' => $this->adminLoginPath(),
        ]);
    }

    /**
     * POST {ADMIN_LOGIN_PATH} — Authenticate portal admin with username/password.
     * CSRF is validated globally by the router before this method is called.
     * Brute-force protected via AuthService rate limiting (login_attempts table).
     * Supports "Remember me" checkbox — creates a persistent login token when checked.
     */
    public function authenticate(): void
    {
        $username = $this->getPostString('username');
        $password = (string)($_POST['password'] ?? '');
        $remember = isset($_POST['remember']);
        $adminPath = $this->adminLoginPath();

        if ($username === '' || $password === '') {
            $this->addFlash('error', trans('auth.login_failed'));
            $this->redirect($adminPath);
        }

        if ($this->authService->attemptLogin($username, $password, $remember)) {
            $this->addFlash('success', trans('auth.login_success'));

            // Resume to the originally requested URL if set
            $redirect = $_SESSION['redirect_after_login'] ?? '/';
            unset($_SESSION['redirect_after_login']);

            // Safety: only allow internal redirects
            if (!str_starts_with($redirect, '/') || str_starts_with($redirect, '//')) {
                $redirect = '/';
            }

            $this->redirect($redirect);
        }

        // Authentication failed — pick the right flash message
        $reason = $this->authService->getLastBlockReason();
        if ($reason === 'rate_limited') {
            $this->addFlash('error', trans('auth.rate_limited'));
        } elseif ($reason === 'inactive') {
            $this->addFlash('error', trans('auth.account_disabled'));
        } else {
            $this->addFlash('error', trans('auth.login_failed'));
        }
        $this->redirect($adminPath);
    }

    /**
     * GET /logout — Destroy session and redirect home.
     */
    public function logout(): void
    {
        $this->authService->logout();
        $this->addFlash('success', trans('auth.logout_success'));
        $this->redirect('/');
    }

    /**
     * Override isAuthenticated() to accept either auth system.
     * Portal admin OR Discord OAuth user is considered authenticated.
     */
    protected function isAuthenticated(): bool
    {
        return $this->authService->isAuthenticated()
            || $this->discordOAuth->isAuthenticated();
    }

    // =========================================================================
    // Discord OAuth (org admins)
    // =========================================================================

    /**
     * GET /login — Public Discord login page (org admins only).
     * Shows only the "Login with Discord" button. The portal admin login is
     * on a separate secret URL and is NOT linked here.
     */
    public function discordLoginPage(): void
    {
        if ($this->isAuthenticated()) {
            $this->redirect('/');
        }

        $this->render('discord_login', [
            'pageTitle' => trans('auth.discord_login_title'),
        ]);
    }

    /**
     * GET /login/discord — Redirect to Discord OAuth authorization URL.
     */
    public function discordLogin(): void
    {
        if ($this->discordOAuth->isAuthenticated()) {
            $this->redirect('/');
        }

        $url = $this->discordOAuth->getAuthorizationUrl();
        $this->redirect($url);
    }

    /**
     * GET /callback — Discord OAuth callback handler.
     * Reads code + state from query params, exchanges for token, fetches user
     * info + guilds, and saves session ONLY if the user owns or administers at
     * least one Discord guild. Users with no manageable guild are rejected.
     */
    public function discordCallback(): void
    {
        $code  = $this->getQuery('code');
        $state = $this->getQuery('state');

        $accessToken = $this->discordOAuth->handleCallback($code, $state);

        if ($accessToken === null) {
            $isDev = ($_ENV['APP_ENV'] ?? 'production') === 'development';
            $errKey = $this->discordOAuth->getLastError();
            if ($isDev && $errKey !== null && $errKey !== '') {
                $this->addFlash('error', trans('auth.discord_callback_failed_detail', ['error' => $errKey]));
            } else {
                $this->addFlash('error', trans('auth.discord_callback_failed'));
            }
            $this->redirect('/login');
        }

        $userInfo = $this->discordOAuth->fetchUserInfo($accessToken);
        $guilds   = $this->discordOAuth->fetchUserGuilds($accessToken);

        // Reject users who do not own or administer any Discord guild
        if (!$this->discordOAuth->hasManageableGuilds($guilds)) {
            $this->addFlash('error', trans('auth.discord_no_guild'));
            $this->redirect('/login');
        }

        $this->discordOAuth->setSession($userInfo, $guilds);

        $name = $userInfo['global_name'] !== '' ? $userInfo['global_name'] : $userInfo['username'];

        $this->addFlash('success', trans('auth.discord_callback_success', ['name' => $name]));
        $this->redirect('/');
    }

    /**
     * POST /logout/discord — Clear Discord OAuth session and redirect home.
     */
    public function discordLogout(): void
    {
        $this->discordOAuth->clearSession();
        $this->addFlash('success', trans('auth.discord_logout_success'));
        $this->redirect('/');
    }
}