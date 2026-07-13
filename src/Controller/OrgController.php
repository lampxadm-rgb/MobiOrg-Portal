<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\DiscordOAuthService;
use App\Service\OrgService;
use App\Service\ProvisioningService;

/**
 * Org Controller — Organization management.
 *
 * Handles two types of users with different privileges:
 *  - Portal admin (username/password, $_SESSION['portal_admin']):
 *    sees all orgs, can suspend/activate/regenerate/reprovision/delete any org.
 *    CANNOT register new organizations (only manages existing ones).
 *  - Discord org admin (OAuth, $_SESSION['discord_user']):
 *    sees only orgs where they are an admin, can register new orgs (from
 *    manageable guilds), views details. Cannot suspend/reprovision/delete.
 */
class OrgController extends Controller
{
    private OrgService $orgService;
    private DiscordOAuthService $discordOAuth;
    private ?ProvisioningService $provisioningService = null;

    public function __construct()
    {
        $this->orgService = new OrgService();
        $this->discordOAuth = new DiscordOAuthService();
    }

    /**
     * Lazy-load the ProvisioningService (avoids dependency on docker/sudo in tests).
     */
    private function provisioningService(): ProvisioningService
    {
        return $this->provisioningService ??= new ProvisioningService($this->orgService);
    }

    /**
     * GET /orgs — Dashboard: list organizations.
     *
     * Portal admin sees all orgs; Discord org admin sees only their orgs.
     */
    public function index(): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        if ($this->isPortalAdmin()) {
            $orgs = $this->orgService->getAllOrgs();
            $titleKey = 'org.all';
        } else {
            $discordId = (int)($_SESSION['discord_user']['id'] ?? 0);
            $orgs = $this->orgService->getOrgsByAdminDiscordId($discordId);
            $titleKey = 'org.your';
        }

        $this->render('orgs/index', [
            'pageTitle' => trans('org.title'),
            'orgs'      => $orgs,
            'titleKey'  => $titleKey,
            'isPortalAdmin' => $this->isPortalAdmin(),
        ]);
    }

    /**
     * GET /org/register — Show the org registration form.
     *
     * Only Discord OAuth users can register new organizations.
     * Portal admins manage existing orgs and are redirected away.
     */
    public function register(): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        if ($this->isPortalAdmin()) {
            $this->addFlash('error', trans('org.admin_cannot_register'));
            $this->redirect('/orgs');
        }

        // Discord org admin: select from manageable guilds
        $guilds = $this->discordOAuth->getManageableGuilds();

        // Filter out guilds already registered as orgs
        $availableGuilds = [];
        foreach ($guilds as $guild) {
            $guildId = (int)($guild['id'] ?? 0);
            if ($guildId === 0) {
                continue;
            }
            if (!$this->orgService->guildIdExists($guildId)) {
                $availableGuilds[] = $guild;
            }
        }

        $this->render('orgs/register', [
            'pageTitle'     => trans('org.register'),
            'isPortalAdmin' => false,
            'guilds'        => $availableGuilds,
        ]);
    }

    /**
     * POST /org/register — Process org registration.
     *
     * Only Discord OAuth users can submit. Portal admins are redirected away.
     * CSRF is validated globally by the router (defense-in-depth).
     */
    public function store(): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        if ($this->isPortalAdmin()) {
            $this->addFlash('error', trans('org.admin_cannot_register'));
            $this->redirect('/orgs');
        }

        $slug = strtolower(trim($this->getPostString('slug')));
        $name = $this->getPostString('name');

        // Validate slug
        if (!$this->orgService->validateSlug($slug)) {
            $this->addFlash('error', trans('org.slug_invalid'));
            $this->redirect('/org/register');
        }

        if ($this->orgService->slugExists($slug)) {
            $this->addFlash('error', trans('org.slug_exists'));
            $this->redirect('/org/register');
        }

        if ($name === '') {
            $name = $slug; // fallback: use slug as name if empty
        }

        $this->storeFromDiscordUser($slug, $name);
    }

    /**
     * Handle registration from a Discord org admin.
     */
    private function storeFromDiscordUser(string $slug, string $name): void
    {
        $guildId = $this->getPostString('guild_id');
        $user = $this->discordOAuth->getCurrentUser();

        if ($user === null) {
            $this->redirect('/login');
        }

        $discordId = (int)($user['id'] ?? 0);
        $discordName = $user['global_name'] !== '' ? $user['global_name'] : $user['username'];

        // Validate that the guild is manageable by this user
        $manageableGuilds = $this->discordOAuth->getManageableGuilds();
        $isManageable = false;
        $guildName = $name;
        foreach ($manageableGuilds as $guild) {
            if ((int)($guild['id'] ?? 0) === (int)$guildId) {
                $isManageable = true;
                if ($name === '') {
                    $guildName = $guild['name'];
                }
                break;
            }
        }

        if (!$isManageable) {
            $this->addFlash('error', trans('org.errors.guild_not_manageable'));
            $this->redirect('/org/register');
        }

        if ($guildId !== '' && $this->orgService->guildIdExists((int)$guildId)) {
            $this->addFlash('error', trans('org.guild_exists'));
            $this->redirect('/org/register');
        }

        $data = [
            'slug'               => $slug,
            'name'               => $guildName,
            'discord_guild_id'   => $guildId !== '' ? (int)$guildId : null,
            'discord_owner_id'   => $discordId,
            'owner_discord_name' => $discordName,
            'timezone'           => $this->getPostString('timezone'),
        ];

        try {
            $orgId = $this->orgService->registerOrg($data);
            $this->addFlash('success', trans('org.created', ['name' => $guildName]));
            $this->redirect('/org/' . $orgId);
        } catch (\Throwable $e) {
            error_log('Org registration failed (discord user): ' . $e->getMessage());
            $this->addFlash('error', trans('org.errors.register_failed'));
            $this->redirect('/org/register');
        }
    }

    /**
     * GET /org/{id} — Show org details.
     *
     * Portal admin: full access, sees complete bot_secret.
     * Discord org admin: access only if they are an admin of this org; sees masked bot_secret.
     */
    public function show(int $id): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $isPortal = $this->isPortalAdmin();

        // Authorization: portal admin OR org admin of this org
        if (!$isPortal && !$this->isOrgAdmin($id)) {
            $this->addFlash('error', trans('org.errors.no_access'));
            $this->redirect('/orgs');
        }

        $admins = $this->orgService->getOrgAdmins($id);

        // Bot invite URL — only shown to Discord org admins (not portal admins).
        // Portal admins manage existing orgs; they don't need to invite the bot.
        $botInviteUrl = null;
        if (!$isPortal) {
            $botClientId = $_ENV['DISCORD_CLIENT_ID'] ?? '';
            $guildId = $org['discord_guild_id'] ?? null;
            if ($botClientId !== '' && $guildId !== null) {
                $botInviteUrl = 'https://discord.com/oauth2/authorize?client_id='
                    . urlencode($botClientId)
                    . '&guild_id=' . urlencode((string)$guildId)
                    . '&scope=bot&permissions=0';
            }
        }

        $this->render('orgs/show', [
            'pageTitle'      => trans('org.detail'),
            'org'             => $org,
            'admins'          => $admins,
            'isPortalAdmin'   => $isPortal,
            'botInviteUrl'   => $botInviteUrl,
        ]);
    }

    /**
     * POST /org/{id}/suspend — Suspend an org (portal admin only).
     */
    public function suspend(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $this->orgService->suspendOrg($id);
        $this->addFlash('success', trans('org.suspended'));
        $this->redirect('/org/' . $id);
    }

    /**
     * POST /org/{id}/activate — Activate an org (portal admin only).
     */
    public function activate(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $this->orgService->activateOrg($id);
        $this->addFlash('success', trans('org.activated'));
        $this->redirect('/org/' . $id);
    }

    /**
     * POST /org/{id}/regenerate-secret — Regenerate bot_secret (portal admin only).
     */
    public function regenerateSecret(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $newSecret = $this->orgService->regenerateBotSecret($id);
        $this->addFlash('success', trans('org.secret_regenerated', ['secret' => $newSecret]));
        $this->redirect('/org/' . $id);
    }

    /**
     * POST /org/{id}/provision — Provision the container (portal admin only).
     *
     * Orchestrates the full provisioning flow via ProvisioningService.
     */
    public function provision(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $result = $this->provisioningService()->provision($id);

        if ($result['success']) {
            $this->addFlash('success', trans('org.provision_success'));
        } else {
            $this->addFlash('error', trans('org.provision_failed', ['error' => $result['message']]));
            error_log('Provisioning failed for org ' . $id . ': ' . $result['message']);
        }

        $this->redirect('/org/' . $id);
    }

    /**
     * POST /org/{id}/reprovision — Reprovision the container (portal admin only).
     *
     * Alias for provision() — idempotent (regenerates compose + force-recreate).
     */
    public function reprovision(int $id): void
    {
        $this->provision($id);
    }

    /**
     * POST /org/{id}/deprovision — Stop and remove the container (portal admin only).
     *
     * Stops the container, removes volumes, disables the vhost.
     * Org DB data in the portal is preserved.
     */
    public function deprovision(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $result = $this->provisioningService()->deprovision($id);

        if ($result['success']) {
            $this->addFlash('success', trans('org.deprovision_success'));
        } else {
            $this->addFlash('error', trans('org.deprovision_failed', ['error' => $result['message']]));
            error_log('Deprovisioning failed for org ' . $id . ': ' . $result['message']);
        }

        $this->redirect('/org/' . $id);
    }

    /**
     * POST /org/{id}/delete — Delete an org (portal admin / super_admin only).
     */
    public function delete(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $this->orgService->deleteOrg($id);
        $this->addFlash('success', trans('org.deleted'));
        $this->redirect('/orgs');
    }

    // =========================================================================
    // Authorization helpers
    // =========================================================================

    /**
     * Override isAuthenticated() to accept either auth system.
     */
    protected function isAuthenticated(): bool
    {
        return isset($_SESSION['portal_admin']) || isset($_SESSION['discord_user']);
    }

    /**
     * Check if the current user is a portal admin.
     */
    private function isPortalAdmin(): bool
    {
        return isset($_SESSION['portal_admin']['id']);
    }

    /**
     * Check if the current Discord user is an admin of the given org.
     *
     * @param int $orgId Org ID
     * @return bool True if the Discord user is an admin of this org
     */
    private function isOrgAdmin(int $orgId): bool
    {
        $discordId = (int)($_SESSION['discord_user']['id'] ?? 0);
        if ($discordId === 0) {
            return false;
        }

        $admins = $this->orgService->getOrgAdmins($orgId);
        foreach ($admins as $admin) {
            if ((int)$admin['discord_id'] === $discordId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Require portal admin — redirect with flash if not.
     */
    private function requirePortalAdmin(): void
    {
        if (!$this->isPortalAdmin()) {
            $this->addFlash('error', trans('api.errors.unauthorized'));
            $this->redirect('/orgs');
        }
    }

    /**
     * Require access to an org — redirect if not portal admin and not org admin.
     *
     * @param int $orgId Org ID
     */
    private function requireOrgAccess(int $orgId): void
    {
        if ($this->isPortalAdmin()) {
            return;
        }

        if (!$this->isOrgAdmin($orgId)) {
            $this->addFlash('error', trans('org.errors.no_access'));
            $this->redirect('/orgs');
        }
    }
}