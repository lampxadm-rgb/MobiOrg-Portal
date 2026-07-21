<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\BotService;
use App\Service\DiscordOAuthService;
use App\Service\OrgService;
use App\Service\ProvisioningService;
use App\Service\RegistrationTokenService;
use App\Service\StarCitizenService;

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
    private ?RegistrationTokenService $tokenService = null;
    private ?BotService $botService = null;
    private ?StarCitizenService $starCitizenService = null;

    public function __construct()
    {
        $this->orgService = new OrgService();
        $this->discordOAuth = new DiscordOAuthService();
    }

    /**
     * Lazy-load the BotService (avoids docker/sudo dependency in tests).
     */
    private function botService(): BotService
    {
        return $this->botService ??= new BotService();
    }

    /**
     * Lazy-load the RegistrationTokenService.
     */
    private function tokenService(): RegistrationTokenService
    {
        return $this->tokenService ??= new RegistrationTokenService();
    }

    /**
     * Lazy-load the ProvisioningService (avoids dependency on docker/sudo in tests).
     */
    private function provisioningService(): ProvisioningService
    {
        return $this->provisioningService ??= new ProvisioningService($this->orgService);
    }

    /**
     * Lazy-load the StarCitizenService (Star Citizen API client).
     */
    private function starCitizenService(): StarCitizenService
    {
        return $this->starCitizenService ??= new StarCitizenService();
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
     * GET /api/org/check-slug — AJAX endpoint to verify a Star Citizen org slug.
     *
     * Checks both the Star Citizen API (does the org exist?) and the portal DB
     * (is the slug already registered?). Returns JSON for the registration form's
     * dynamic validation.
     *
     * Auth required (called from the registration page by an authenticated user).
     */
    public function checkSlug(): void
    {
        if (!$this->isAuthenticated()) {
            $this->jsonResponse(['error' => 'unauthorized'], 401);
        }

        $slug = strtolower(trim((string)$this->getQuery('slug', '')));

        if (!$this->orgService->validateSlug($slug)) {
            $this->jsonResponse([
                'exists'     => false,
                'registered' => false,
                'valid'      => false,
                'name'       => null,
            ]);
        }

        $registered = $this->orgService->slugExists($slug);

        // Query the Star Citizen API to verify the org exists
        $scCheck = $this->starCitizenService()->checkSlug($slug);

        $this->jsonResponse([
            'exists'     => $scCheck['exists'],
            'registered' => $registered,
            'valid'      => true,
            'name'       => $scCheck['name'],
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

        // Validate slug format
        if (!$this->orgService->validateSlug($slug)) {
            $this->addFlash('error', trans('org.slug_invalid'));
            $this->redirect('/org/register');
        }

        if ($this->orgService->slugExists($slug)) {
            $this->addFlash('error', trans('org.slug_exists'));
            $this->redirect('/org/register');
        }

        // Verify the org exists in the Star Citizen API
        $scCheck = $this->starCitizenService()->checkSlug($slug);
        if (!$scCheck['exists']) {
            $this->addFlash('error', trans('org.slug_not_found'));
            $this->redirect('/org/register');
        }

        // Use the org name from the Star Citizen API if the form field is empty
        if ($name === '' && $scCheck['name'] !== null && $scCheck['name'] !== '') {
            $name = $scCheck['name'];
        }
        if ($name === '') {
            $name = $slug; // fallback: use slug as name if still empty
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

        // Validate registration token (required — token must match the selected guild)
        $registrationToken = $this->getPostString('registration_token');
        if ($registrationToken === '') {
            $this->addFlash('error', trans('tokens.required'));
            $this->redirect('/org/register');
        }

        $tokenRow = $this->tokenService()->validateToken($registrationToken, (int)$guildId);
        if ($tokenRow === null) {
            $this->addFlash('error', trans('tokens.invalid_or_expired'));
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

            // Consume the token (physically delete it). If this fails due to a
            // race condition (another request consumed it first), the org is
            // already created — log a warning but don't fail the registration.
            $consumed = $this->tokenService()->consumeToken($registrationToken, (int)$guildId);
            if (!$consumed) {
                error_log(
                    'Token consumption failed (race condition?) for org ' . $orgId .
                    ', guild ' . $guildId
                );
            }

            // Auto-provision: launch provisioning asynchronously in the background.
            // The user is redirected to the org detail page where they can see
            // the provisioning progress via HTMX polling.
            $provResult = $this->provisioningService()->provisionAsync($orgId);
            if ($provResult['success']) {
                $this->addFlash('success', trans('org.created', ['name' => $guildName]));
                $this->addFlash('info', trans('org.provision_started'));
            } else {
                // Registration succeeded but auto-provisioning failed to start.
                // The org is created — a portal admin can provision manually.
                $this->addFlash('success', trans('org.created', ['name' => $guildName]));
                $this->addFlash('warning', trans('org.provision_failed', ['error' => $provResult['output']]));
                error_log('Auto-provisioning failed to start for org ' . $orgId . ': ' . $provResult['output']);
            }

            $this->redirect('/org/' . $orgId);
        } catch (\Throwable $e) {
            error_log('Org registration failed (discord user): ' . $e->getMessage());

            // Detect unique-constraint violation on discord_guild_id (race condition
            // between the application-level check and the INSERT). PostgreSQL SQLSTATE
            // 23505 = unique_violation.
            $isDuplicateGuild = false;
            $prev = $e->getPrevious();
            if ($prev instanceof \PDOException && $prev->getCode() === '23505') {
                $isDuplicateGuild = true;
            } elseif ($e->getCode() === '23505') {
                $isDuplicateGuild = true;
            }

            if ($isDuplicateGuild) {
                $this->addFlash('error', trans('org.guild_exists'));
            } else {
                $this->addFlash('error', trans('org.errors.register_failed'));
            }
            $this->redirect('/org/register');
        }
    }

    /**
     * GET /org/{id} — Show org details.
     *
     * Portal admin: full access; sees Container Info card (Container/Last Build/Last Restart/Database).
     * Discord org admin: access only if they are an admin of this org; sees only general org info.
     * (Fase 9b) bot_secret is no longer displayed to anyone — neither org admin (was masked) nor portal admin (was full).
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

        // Count owners so the template can hide the "Remove" button for the
        // last owner (OrgService also enforces this server-side, but hiding
        // the button improves UX).
        $ownerCount = 0;
        foreach ($admins as $a) {
            if ($a['role'] === 'owner') {
                $ownerCount++;
            }
        }

        // Check rebuild status for auto-resume polling on page load
        $rebuildStatus = $this->provisioningService()->getRebuildStatus($org['slug'] ?? '');

        // Check provision status for auto-resume polling on page load
        $provisionStatus = $this->provisioningService()->getProvisionStatus($org['slug'] ?? '');

        // Container creation timestamp (last time the container was recreated)
        $containerCreatedAt = $this->provisioningService()->getContainerCreatedAt($org['slug'] ?? '');

        // Container last start/restart timestamp (dynamic Docker read)
        $containerStartedAt = $this->provisioningService()->getContainerStartedAt($org['slug'] ?? '');

        $this->render('orgs/show', [
            'pageTitle'         => trans('org.detail'),
            'org'                => $org,
            'admins'             => $admins,
            'ownerCount'         => $ownerCount,
            'isPortalAdmin'      => $isPortal,
            'rebuildStatus'      => $rebuildStatus['status'],
            'rebuildLog'         => $rebuildStatus['log'],
            'provisionStatus'    => $provisionStatus['status'],
            'containerCreatedAt' => $containerCreatedAt,
            'containerStartedAt' => $containerStartedAt,
        ]);
    }

    /**
     * GET /org/{id}/bot-status — HTMX partial: real-time bot presence.
     *
     * Calls the bot's /portal/status endpoint to check if the bot is in the
     * org's Discord guild. Returns a partial with a status badge (online /
     * starting / unreachable) or the "Invite Bot" button when the bot is not
     * in the guild.
     *
     * Visible to both portal admins and org admins (same auth as show()).
     */
    public function botStatus(int $id): void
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
        if (!$isPortal && !$this->isOrgAdmin($id)) {
            $this->addFlash('error', trans('org.errors.no_access'));
            $this->redirect('/orgs');
        }

        $guildId = $org['discord_guild_id'] ?? null;

        // No guild registered — can't check presence
        if ($guildId === null || $guildId === '') {
            $this->renderPartial('orgs/_bot_status', [
                'state'        => 'no_guild',
                'botInviteUrl' => null,
                'isPortalAdmin' => $isPortal,
            ]);
            return;
        }

        // Build the invite URL (needed if bot is NOT in the guild)
        $botInviteUrl = null;
        $botClientId = $_ENV['DISCORD_CLIENT_ID'] ?? '';
        if ($botClientId !== '') {
            $botInviteUrl = 'https://discord.com/oauth2/authorize?client_id='
                . urlencode($botClientId)
                . '&guild_id=' . urlencode((string)$guildId)
                . '&scope=bot+applications.commands'
                . '&permissions=0';
        }

        // Real-time presence check via bot HTTP API
        $presence = $this->botService()->getGuildPresence((int)$guildId);

        // Determine display state
        $state = 'offline';
        if (!$presence['reachable']) {
            $state = 'unreachable';
        } elseif (!$presence['ready']) {
            $state = 'starting';
        } elseif ($presence['present']) {
            $state = 'online';
        }

        $this->renderPartial('orgs/_bot_status', [
            'state'             => $state,
            'botInviteUrl'      => $botInviteUrl,
            'isPortalAdmin'     => $isPortal,
            'provisioningState' => $org['provisioning_state'] ?? 'queued',
        ]);
    }

    /**
     * POST /org/{id}/suspend — Suspend an org (portal admin only).
     *
     * Full enforcement: DB status flip → vhost swap to suspended redirect →
     * docker stop container → immediate bot routing reload.
     *
     * Ordering: DB flip first (so routing_cache drops the org immediately even
     * if the bot reload fails), then vhost swap (blocks web access), then docker
     * stop (frees resources). If docker stop fails, web access is still blocked
     * by the vhost redirect.
     */
    public function suspend(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $status = $org['status'] ?? 'pending';
        $provState = $org['provisioning_state'] ?? 'queued';

        // Guard: only suspend active orgs
        if ($status === 'suspended') {
            $this->addFlash('error', trans('org.errors.already_suspended'));
            $this->redirect('/org/' . $id);
        }

        // Guard: don't suspend while provisioning is in progress
        if ($provState === 'provisioning') {
            $this->addFlash('error', trans('org.errors.suspend_while_provisioning'));
            $this->redirect('/org/' . $id);
        }

        // Admin label for audit trail
        $adminLabel = $_SESSION['portal_admin']['display_name']
            ?? ($_SESSION['portal_admin']['username'] ?? 'portal-admin');

        // 1. DB status flip (routing_cache drops the org immediately)
        $this->orgService->suspendOrg($id, $adminLabel);

        // 2. Vhost swap + docker stop (best-effort container lifecycle)
        $containerOk = true;
        $containerSteps = [];
        if ($provState === 'active') {
            $result = $this->provisioningService()->suspendContainer($org['slug'], $org);
            $containerOk = $result['success'];
            $containerSteps = $result['steps'];
        }

        // 3. Immediate bot routing reload (best-effort — periodic refresh is fallback)
        $botOk = true;
        try {
            $botResult = $this->botService()->reloadRouting();
            $botOk = $botResult['success'];
        } catch (\Throwable $e) {
            $botOk = false;
        }

        // Clear stale provision/rebuild status files so the detail page's
        // Provisioning tab does not keep showing a "success" alert from a
        // previous provisioning run after the org is suspended.
        $this->provisioningService()->clearProvisionStatus($org['slug'] ?? '');
        $this->provisioningService()->clearRebuildStatus($org['slug'] ?? '');

        // Flash appropriate message
        if ($containerOk && $botOk) {
            $this->addFlash('success', trans('org.suspended'));
        } else {
            $warnings = [];
            if (!$containerOk) {
                $warnings[] = trans('org.suspend_partial_container');
            }
            if (!$botOk) {
                $warnings[] = trans('org.suspend_partial_bot');
            }
            $this->addFlash('warning', trans('org.suspended') . ' ' . implode(' ', $warnings));
        }

        $this->redirect('/org/' . $id);
    }

    /**
     * POST /org/{id}/activate — Activate a suspended org (portal admin only).
     *
     * Full enforcement: docker start + wait healthy + regenerate vhost →
     * swap vhost back to normal → DB status flip → immediate bot routing reload.
     *
     * Ordering: container must be healthy and vhost regenerated BEFORE the DB
     * status is flipped to 'active' — this prevents the bot from routing Discord
     * events to a container that isn't ready yet. If the container can't start,
     * the org stays suspended and the admin sees an error.
     */
    public function activate(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $status = $org['status'] ?? 'pending';
        $provState = $org['provisioning_state'] ?? 'queued';

        // Guard: only activate suspended orgs
        if ($status !== 'suspended') {
            $this->addFlash('error', trans('org.errors.already_active'));
            $this->redirect('/org/' . $id);
        }

        // If the org was never provisioned (provisioning_state != 'active'),
        // there's no container to restart — just flip the DB status back.
        // The admin can provision separately.
        if ($provState !== 'active') {
            $this->orgService->activateOrg($id);
            $this->addFlash('success', trans('org.activated'));
            $this->redirect('/org/' . $id);
        }

        // 1. Start container + wait healthy + regenerate vhost + swap back
        //    (must succeed before DB flip)
        $containerResult = $this->provisioningService()->activateContainer($org['slug'], $org);
        if (!$containerResult['success']) {
            $stepMessages = [];
            foreach ($containerResult['steps'] as $step) {
                if (!$step['success']) {
                    $stepMessages[] = $step['step'] . ': ' . $step['message'];
                }
            }
            $this->addFlash('error', trans('org.activate_failed') . ' ' . implode('; ', $stepMessages));
            $this->redirect('/org/' . $id);
        }

        // Update container info with fresh IP
        if ($containerResult['container_ip'] !== null) {
            $this->orgService->updateContainerInfo($id, $containerResult['container_ip'], 80);
        }

        // 2. DB status flip (now that the container is ready)
        $this->orgService->activateOrg($id);

        // 3. Immediate bot routing reload (best-effort)
        $botOk = true;
        try {
            $botResult = $this->botService()->reloadRouting();
            $botOk = $botResult['success'];
        } catch (\Throwable $e) {
            $botOk = false;
        }

        if ($botOk) {
            $this->addFlash('success', trans('org.activated'));
        } else {
            $this->addFlash('warning', trans('org.activated') . ' ' . trans('org.suspend_partial_bot'));
        }

        $this->redirect('/org/' . $id);
    }

    /**
     * GET /suspended — Public "Service Suspended" page.
     *
     * Shown to users when they visit a suspended org's domain (the suspended
     * vhost redirects here). Reads the `slug` query parameter to display the
     * org name if the org is found and actually suspended.
     */
    public function suspendedPage(): void
    {
        $slug = isset($_GET['slug']) ? preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['slug']) : '';
        $orgName = null;

        if ($slug !== '') {
            $org = $this->orgService->getOrgBySlug($slug);
            if ($org !== null && ($org['status'] ?? '') === 'suspended') {
                $orgName = $org['name'] ?? null;
            }
        }

        $this->render('suspended', [
            'pageTitle' => trans('org.suspended_page_title'),
            'orgName'   => $orgName,
            'slug'      => $slug !== '' ? $slug : null,
        ]);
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

        // Launch provisioning asynchronously (mirrors rebuild() pattern)
        $result = $this->provisioningService()->provisionAsync($id);

        if ($result['success']) {
            if ($this->isHtmx()) {
                // HTMX: render the polling status partial (replaces the button area)
                $provStatus = $this->provisioningService()->getProvisionStatus($org['slug']);
                $this->renderPartial('orgs/_provision_status', [
                    'status' => $provStatus['status'],
                    'orgId'  => $id,
                ]);
                return;
            }
            $this->addFlash('success', trans('org.provision_started'));
        } else {
            if ($this->isHtmx()) {
                $this->renderPartial('orgs/_provision_status', [
                    'status' => 'failed',
                    'orgId'  => $id,
                ]);
                return;
            }
            $this->addFlash('error', trans('org.provision_failed', ['error' => $result['output']]));
            error_log('Provisioning failed to start for org ' . $id . ': ' . $result['output']);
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
     * GET /org/{id}/logs — View container logs (HTMX partial, portal admin only).
     *
     * Supported types: docker (container stdout), error (Apache error log),
     * access (Apache access log), rebuild (rebuild output from /tmp/dsc-rebuild-{slug}.log),
     * provision (provisioning output from /tmp/dsc-provision-{slug}.log).
     */
    public function logs(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $lines = $this->getQueryInt('lines', 100);
        $type = $this->getQuery('type', 'docker');
        $slug = $org['slug'] ?? '';

        // Rebuild logs are available even if container is not currently active
        // (the rebuild log file persists in /tmp/)
        if ($type === 'rebuild') {
            $result = $this->provisioningService()->getRebuildLog($slug, $lines);
            $this->renderPartial('orgs/_logs', [
                'logs'    => $result['output'],
                'success' => $result['success'],
                'error'   => null,
            ]);
            return;
        }

        // Provision logs are available even if container is not currently active
        // (the provision log file persists in /tmp/)
        if ($type === 'provision') {
            $result = $this->provisioningService()->getProvisionLog($slug, $lines);
            $this->renderPartial('orgs/_logs', [
                'logs'    => $result['output'],
                'success' => $result['success'],
                'error'   => null,
            ]);
            return;
        }

        // Only allow log retrieval for provisioned containers
        if (($org['provisioning_state'] ?? '') !== 'active') {
            $this->renderPartial('orgs/_logs', [
                'logs'    => '',
                'success' => false,
                'error'   => trans('org.logs_not_provisioned'),
            ]);
            return;
        }

        $prov = $this->provisioningService();

        if ($type === 'error' || $type === 'access') {
            $result = $prov->getContainerApacheLogs($slug, $type, $lines);
        } else {
            $result = $prov->getContainerLogs($slug, $lines);
        }

        $this->renderPartial('orgs/_logs', [
            'logs'    => $result['output'],
            'success' => $result['success'],
            'error'   => null,
        ]);
    }

    /**
     * POST /org/{id}/restart — Restart the org's container (portal admin only).
     *
     * Updates code from repo + regenerates .env + runs composer via entrypoint.
     * Lighter than reprovision — doesn't recreate the container.
     */
    public function restart(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        if (($org['provisioning_state'] ?? '') !== 'active') {
            $this->addFlash('error', trans('org.restart_not_provisioned'));
            $this->redirect('/org/' . $id);
        }

        $result = $this->provisioningService()->restartContainer($org['slug']);

        if ($result['success']) {
            $this->addFlash('success', trans('org.restart_success'));
        } else {
            $this->addFlash('error', trans('org.restart_failed', ['error' => $result['output']]));
            error_log('Container restart failed for org ' . $id . ': ' . $result['output']);
        }

        $this->redirect('/org/' . $id);
    }

    /**
     * POST /org/{id}/rebuild — Rebuild the Docker image and recreate the container (portal admin only).
     *
     * Rebuilds the base image (dsc-instance:base) from portal/docker/ files,
     * then recreates the container with the new image. Volumes (DB + code) are preserved.
     * Needed when entrypoint.sh, setup_db.sql, or update_db.sql change.
     *
     * HTMX-aware: if the request is from HTMX, renders the rebuild status partial
     * (which starts polling). Otherwise, falls back to redirect + flash.
     */
    public function rebuild(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        if (($org['provisioning_state'] ?? '') !== 'active') {
            $this->addFlash('error', trans('org.rebuild_not_provisioned'));
            $this->redirect('/org/' . $id);
        }

        $result = $this->provisioningService()->rebuildImage($org['slug']);

        if ($result['success']) {
            if ($this->isHtmx()) {
                // HTMX: render the polling status partial (replaces the button area)
                $rebuildStatus = $this->provisioningService()->getRebuildStatus($org['slug']);
                $this->renderPartial('orgs/_rebuild_status', [
                    'status' => $rebuildStatus['status'],
                    'log'    => $rebuildStatus['log'],
                    'orgId'  => $id,
                ]);
                return;
            }
            $this->addFlash('success', trans('org.rebuild_started'));
        } else {
            if ($this->isHtmx()) {
                // HTMX: render the failed status partial
                $this->renderPartial('orgs/_rebuild_status', [
                    'status' => 'failed',
                    'log'    => $result['output'],
                    'orgId'  => $id,
                ]);
                return;
            }
            $this->addFlash('error', trans('org.rebuild_failed', ['error' => $result['output']]));
            error_log('Image rebuild failed for org ' . $id . ': ' . $result['output']);
        }

        $this->redirect('/org/' . $id);
    }

    /**
     * GET /org/{id}/rebuild-status — Poll rebuild status (HTMX partial, portal admin only).
     *
     * Returns the current rebuild status. The partial auto-polls every 3s
     * while status is "running" and stops when it becomes "success" or "failed".
     * Log output is available via the "Rebuild" tab in the Container Logs section.
     */
    public function rebuildStatus(int $id): void
    {
        $this->requirePortalAdmin();

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $rebuildStatus = $this->provisioningService()->getRebuildStatus($org['slug']);

        $this->renderPartial('orgs/_rebuild_status', [
            'status' => $rebuildStatus['status'],
            'orgId'  => $id,
            'orgId'  => $id,
        ]);
    }

    /**
     * GET /org/{id}/provision-status — Poll provisioning status (HTMX partial).
     *
     * Returns the current provisioning status. The partial auto-polls every 3s
     * while status is "running" and stops when it becomes "success" or "failed".
     *
     * Visible to both portal admins and org admins (same auth as show()).
     */
    public function provisionStatus(int $id): void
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
        if (!$isPortal && !$this->isOrgAdmin($id)) {
            $this->addFlash('error', trans('org.errors.no_access'));
            $this->redirect('/orgs');
        }

        $provStatus = $this->provisioningService()->getProvisionStatus($org['slug']);

        $this->renderPartial('orgs/_provision_status', [
            'status' => $provStatus['status'],
            'orgId'  => $id,
        ]);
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

    /**
     * POST /org/{id}/admins/add — Add a new org admin (org admin or portal admin).
     *
     * Accepts a single "query" field that is either:
     *   - a numeric Discord user ID (used directly), OR
     *   - a textual Discord name (resolved against the guild member list via
     *     the bot's GET /members endpoint).
     *
     * The target Discord user MUST be an owner or an admin of the org's
     * Discord guild — verified by calling the bot's GET /members/{user_id}
     * endpoint with the org's bot_secret. If the bot is unreachable, the
     * operation is refused (fail-closed).
     *
     * The role ('owner' or 'admin') is chosen via a select field. If the
     * target is already an org_admin, their role/name is updated (upsert).
     *
     * HTMX-aware: renders the _admins partial on success; redirects with a
     * flash on error or for non-HTMX clients.
     */
    public function addAdmin(int $id): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $this->requireOrgAccess($id);

        $query = trim($this->getPostString('query'));
        $role = $this->getPostString('role', 'admin');
        if (!in_array($role, ['owner', 'admin'], true)) {
            $role = 'admin';
        }

        if ($query === '') {
            $this->flashAndReturn($id, 'error', trans('org.add_admin_empty_query'));
            return;
        }

        // A guild must be registered for the bot to verify membership.
        $guildId = $org['discord_guild_id'] ?? null;
        if ($guildId === null || $guildId === '') {
            $this->flashAndReturn($id, 'error', trans('org.add_admin_no_guild'));
            return;
        }

        // Resolve the query to a discord_id (and the member's display name).
        $discordId = 0;
        $discordName = '';

        if (preg_match('/^\d+$/', $query)) {
            // Numeric → treat as a Discord user ID directly.
            $discordId = (int)$query;
        } else {
            // Textual → search the guild member list via the bot.
            $matches = $this->botService()->searchGuildMembers($id, $query);
            if (count($matches) === 0) {
                $this->flashAndReturn($id, 'error', trans('org.add_admin_not_found'));
                return;
            }
            if (count($matches) > 1) {
                $names = array_map(static function (array $m): string {
                    $label = $m['display_name'] !== '' ? $m['display_name'] : $m['name'];
                    return $label . ' (' . $m['discord_id'] . ')';
                }, $matches);
                $this->flashAndReturn(
                    $id,
                    'error',
                    trans('org.add_admin_ambiguous', ['names' => implode(', ', $names)])
                );
                return;
            }
            $match = $matches[0];
            $discordId = (int)$match['discord_id'];
        }

        if ($discordId <= 0) {
            $this->flashAndReturn($id, 'error', trans('org.add_admin_invalid_id'));
            return;
        }

        // Verify the target is an owner/admin of the org's Discord guild.
        $member = $this->botService()->getGuildMember($id, $discordId);
        if ($member === null) {
            $this->flashAndReturn($id, 'error', trans('org.add_admin_bot_unreachable'));
            return;
        }
        $isOwner = (bool)($member['is_owner'] ?? false);
        $isAdmin = (bool)($member['is_admin'] ?? false);
        if (!$isOwner && !$isAdmin) {
            $this->flashAndReturn($id, 'error', trans('org.add_admin_not_owner_admin'));
            return;
        }

        // Use the name returned by the bot (prefer display_name, then name).
        $discordName = (string)($member['display_name'] ?? '');
        if ($discordName === '') {
            $discordName = (string)($member['name'] ?? '');
        }
        // Enforce the VARCHAR(32) column limit.
        if (mb_strlen($discordName) > 32) {
            $discordName = mb_substr($discordName, 0, 32);
        }

        $alreadyAdmin = $this->orgService->getOrgAdmin($id, $discordId) !== null;

        try {
            $this->orgService->addOrgAdmin($id, $discordId, $discordName, $role);
        } catch (\Throwable $e) {
            error_log('addOrgAdmin failed for org ' . $id . ', discord ' . $discordId . ': ' . $e->getMessage());
            $this->flashAndReturn($id, 'error', trans('org.add_admin_failed'));
            return;
        }

        $successKey = $alreadyAdmin ? 'org.add_admin_updated' : 'org.add_admin_success';
        $this->flashAndReturn($id, 'success', trans($successKey, ['name' => $discordName !== '' ? $discordName : (string)$discordId]));
    }

    /**
     * POST /org/{id}/admins/{discordId}/remove — Remove an org admin.
     *
     * The last owner of an org cannot be removed (OrgService throws a
     * RuntimeException which is caught and surfaced as a flash error).
     * Self-removal is blocked to prevent a user locking themselves out.
     *
     * HTMX-aware: renders the _admins partial on success; redirects with a
     * flash on error or for non-HTMX clients.
     *
     * @param int $id         Org ID
     * @param int $discordId  Discord user ID of the admin to remove
     */
    public function removeAdmin(int $id, int $discordId): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        $org = $this->orgService->getOrgById($id);
        if ($org === null) {
            $this->addFlash('error', trans('org.errors.not_found'));
            $this->redirect('/orgs');
        }

        $this->requireOrgAccess($id);

        // Block self-removal (a user should not lock themselves out).
        $currentDiscordId = (int)($_SESSION['discord_user']['id'] ?? 0);
        if (!$this->isPortalAdmin() && $currentDiscordId === $discordId) {
            $this->flashAndReturn($id, 'error', trans('org.cannot_remove_self'));
            return;
        }

        try {
            $this->orgService->removeOrgAdmin($id, $discordId);
        } catch (\RuntimeException $e) {
            // Last-owner guard triggered.
            $this->flashAndReturn($id, 'error', trans('org.cannot_remove_last_owner'));
            return;
        } catch (\Throwable $e) {
            error_log('removeOrgAdmin failed for org ' . $id . ', discord ' . $discordId . ': ' . $e->getMessage());
            $this->flashAndReturn($id, 'error', trans('org.remove_admin_failed'));
            return;
        }

        $this->flashAndReturn($id, 'success', trans('org.remove_admin_success'));
    }

    /**
     * Render the _admins partial (HTMX) or redirect with a flash (classic).
     *
     * Centralizes the post-action response for addAdmin/removeAdmin so both
     * methods share the same HTMX-vs-redirect behavior. After an action the
     * admin list is reloaded (fresh data) and a flash is set; HTMX clients
     * receive the partial + an HX-Redirect trigger so the flash shows on the
     * next page load, while classic clients get a redirect.
     *
     * @param int    $orgId   Org ID
     * @param string $type    Flash type ('success' or 'error')
     * @param string $message Flash message
     */
    private function flashAndReturn(int $orgId, string $type, string $message): void
    {
        $this->addFlash($type, $message);

        if ($this->isHtmx()) {
            // Re-render the admins partial with fresh data. The layout's HTMX
            // global config handles the flash via the HX-Redirect: /org/{id}
            // header so the browser does a full reload (showing the flash).
            header('HX-Redirect: /org/' . $orgId);
            $admins = $this->orgService->getOrgAdmins($orgId);
            $ownerCount = 0;
            foreach ($admins as $a) {
                if ($a['role'] === 'owner') {
                    $ownerCount++;
                }
            }
            $this->renderPartial('orgs/_admins', [
                'org'         => $this->orgService->getOrgById($orgId),
                'admins'      => $admins,
                'ownerCount'  => $ownerCount,
                'isPortalAdmin' => $this->isPortalAdmin(),
            ]);
            return;
        }

        $this->redirect('/org/' . $orgId);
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