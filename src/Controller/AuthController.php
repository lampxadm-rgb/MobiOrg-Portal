<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\AuthService;
use App\Service\DiscordOAuthService;
use App\Service\OrgService;
use App\Service\SsoService;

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
    private SsoService $ssoService;
    private OrgService $orgService;

    /** Default secret admin path if ADMIN_LOGIN_PATH env is unset. */
    private const string DEFAULT_ADMIN_LOGIN_PATH = '/portal-admin-7f3k9x2q';

    public function __construct()
    {
        $this->authService = new AuthService();
        $this->discordOAuth = new DiscordOAuthService();
        $this->ssoService = new SsoService();
        $this->orgService = new OrgService();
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
     *
     * Handles two modes:
     * - Normal mode: full org-admin login (identify + guilds scopes, guild check, portal session)
     * - SSO mode: lightweight identify-only login, creates one-time token for container SSO
     *
     * The mode is determined by whether the state exists in $_SESSION['sso_oauth_states']
     * (SSO) or in $_SESSION['oauth_state'] (normal).
     */
    public function discordCallback(): void
    {
        $code  = $this->getQuery('code');
        $state = $this->getQuery('state');

        // Check if this is an SSO callback (state in the SSO map)
        $ssoEntry = $_SESSION['sso_oauth_states'][$state] ?? null;
        $isSso = $ssoEntry !== null;

        $accessToken = $this->discordOAuth->handleCallback($code, $state, $isSso);

        if ($accessToken === null) {
            if ($isSso) {
                unset($_SESSION['sso_oauth_states'][$state]);
            }
            $isDev = ($_ENV['APP_ENV'] ?? 'production') === 'development';
            $errKey = $this->discordOAuth->getLastError();
            if ($isDev && $errKey !== null && $errKey !== '') {
                $this->addFlash('error', trans('auth.discord_callback_failed_detail', ['error' => $errKey]));
            } else {
                $this->addFlash('error', trans('auth.discord_callback_failed'));
            }
            $this->redirect('/login');
        }

        // SSO mode: create one-time token, render POST form to container
        if ($isSso) {
            $this->handleSsoCallback($accessToken, $ssoEntry, $state);
            return;
        }

        // Normal mode: full org-admin login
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

    // =========================================================================
    // SSO (Cross-Domain Login for Container Sites)
    // =========================================================================

    /**
     * GET /sso/login — Initiate SSO login for a container site.
     *
     * Query params:
     *   - org: the org slug (which container to log into)
     *   - return_to: where to redirect after login (default '/')
     *
     * If the user is already authenticated on the portal (including via
     * remember_discord cookie), skips OAuth and goes directly to token creation.
     */
    public function ssoLogin(): void
    {
        $orgSlug  = (string)$this->getQuery('org', '');
        $returnTo = (string)$this->getQuery('return_to', '/');

        // Validate return_to is a safe internal path
        if ($returnTo === '' || $returnTo[0] !== '/' || str_starts_with($returnTo, '//')) {
            $returnTo = '/';
        }

        if ($orgSlug === '') {
            $this->addFlash('error', trans('sso.errors.missing_org'));
            $this->redirect('/');
        }

        // Validate org exists and is active
        $org = $this->orgService->getOrgBySlug($orgSlug);
        if ($org === null || $org['status'] !== 'active') {
            $this->addFlash('error', trans('sso.errors.org_not_active'));
            $this->redirect('/');
        }

        // Optimization: if already authenticated (portal session or remember-me), skip OAuth
        if ($this->discordOAuth->isAuthenticated()) {
            $userInfo = $this->discordOAuth->getCurrentUser();
            $this->createSsoTokenAndRedirect($userInfo, $orgSlug, $returnTo);
            return;
        }

        // Not authenticated: generate state, store in SSO map, redirect to Discord
        $state = bin2hex(random_bytes(16));
        $_SESSION['sso_oauth_states'][$state] = [
            'slug'      => $orgSlug,
            'return_to' => $returnTo,
            'state'     => $state,
            'expires'   => time() + 300, // 5 min to complete OAuth
        ];

        $url = $this->discordOAuth->getAuthorizationUrl(sso: true, state: $state);
        $this->redirect($url);
    }

    /**
     * Handle the SSO callback after Discord OAuth.
     *
     * Creates a one-time token and renders an auto-submitting POST form
     * to the container's /sso/callback (token in POST body, not URL).
     */
    private function handleSsoCallback(string $accessToken, array $ssoEntry, string $state): void
    {
        // Consume the state map entry
        unset($_SESSION['sso_oauth_states'][$state]);

        $orgSlug  = $ssoEntry['slug'] ?? '';
        $returnTo = $ssoEntry['return_to'] ?? '/';

        if ($orgSlug === '') {
            $this->addFlash('error', trans('sso.errors.invalid_state'));
            $this->redirect('/login');
        }

        $userInfo = $this->discordOAuth->fetchUserInfo($accessToken);

        if ($userInfo['id'] === '') {
            $this->addFlash('error', trans('auth.discord_callback_failed'));
            $this->redirect('/login');
        }

        $this->createSsoTokenAndRedirect($userInfo, $orgSlug, $returnTo);
    }

    /**
     * Create a one-time SSO token and render the auto-submitting POST form
     * to the container's /sso/callback.
     */
    private function createSsoTokenAndRedirect(array $userInfo, string $orgSlug, string $returnTo): void
    {
        $token = $this->ssoService->createToken($userInfo, $orgSlug, $returnTo);

        $baseDomain = $_ENV['BASE_DOMAIN'] ?? 'dsc.mywire.org';
        $callbackUrl = 'https://' . $orgSlug . '.' . $baseDomain . '/sso/callback';

        // Render an auto-submitting POST form (token in body, not URL)
        // This prevents the token from appearing in browser history, URL bar, or Referer headers
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
           . '<title>SSO Redirect</title>'
           . '</head><body>'
           . '<form id="ssoForm" method="POST" action="' . htmlspecialchars($callbackUrl, ENT_QUOTES) . '">'
           . '<input type="hidden" name="token" value="' . htmlspecialchars($token, ENT_QUOTES) . '">'
           . '</form>'
           . '<noscript><p>JavaScript is required for SSO. '
           . '<a href="' . htmlspecialchars($callbackUrl, ENT_QUOTES) . '">Continue</a></p></noscript>'
           . '<script>document.forms["ssoForm"].submit();</script>'
           . '</body></html>';
        exit;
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

    // =========================================================================
    // Admin Profile Management (portal admin only)
    // =========================================================================

    /**
     * GET /admin/profile — Show the profile/account management page.
     */
    public function profile(): void
    {
        $admin = $this->authService->getCurrentAdmin();
        if ($admin === null) {
            $this->addFlash('error', trans('auth.login_required'));
            $this->redirect('/login');
        }

        $this->render('admin_profile', [
            'pageTitle' => trans('auth.profile_title'),
            'admin'     => $admin,
        ]);
    }

    /**
     * POST /admin/profile/password — Change the admin's password.
     */
    public function changePassword(): void
    {
        $adminId = $this->authService->getCurrentAdminId();
        if ($adminId === null) {
            $this->addFlash('error', trans('auth.login_required'));
            $this->redirect('/login');
        }

        $current        = $this->getPostString('current_password');
        $new            = $this->getPostString('new_password');
        $newConfirm     = $this->getPostString('new_password_confirm');

        if ($current === '' || $new === '' || $newConfirm === '') {
            $this->addFlash('error', trans('auth.password_mismatch'));
            $this->redirect('/admin/profile');
        }

        if ($new !== $newConfirm) {
            $this->addFlash('error', trans('auth.password_mismatch'));
            $this->redirect('/admin/profile');
        }

        if (mb_strlen($new) < 6) {
            $this->addFlash('error', trans('auth.password_too_short'));
            $this->redirect('/admin/profile');
        }

        if ($this->authService->updatePassword($adminId, $current, $new)) {
            $this->addFlash('success', trans('auth.password_changed'));
        } else {
            $this->addFlash('error', trans('auth.current_password_wrong'));
        }
        $this->redirect('/admin/profile');
    }

    /**
     * POST /admin/profile/username — Change the admin's username.
     */
    public function changeUsername(): void
    {
        $adminId = $this->authService->getCurrentAdminId();
        if ($adminId === null) {
            $this->addFlash('error', trans('auth.login_required'));
            $this->redirect('/login');
        }

        $newUsername = $this->getPostString('new_username');
        if ($newUsername === '') {
            $this->addFlash('error', trans('auth.username_invalid'));
            $this->redirect('/admin/profile');
        }

        try {
            $this->authService->updateUsername($adminId, $newUsername);
            $this->addFlash('success', trans('auth.username_changed'));
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
        }
        $this->redirect('/admin/profile');
    }
}