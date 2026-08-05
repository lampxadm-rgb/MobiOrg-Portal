<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use App\Util\VapidKeyGenerator;

/**
 * ProvisioningService — Orchestrates Docker container provisioning for each org.
 *
 * Flow:
 *   1. Generate docker-compose.{slug}.yml from compose.template.yml
 *   2. Generate .env for the container (bootstrap: DB creds, Discord, bot_secret, …)
 *   3. docker compose up -d → start container dsc-{slug}
 *   4. Wait for container to be healthy
 *   5. Get container IP on dsc-net
 *   6. Update orgs.internal_host, provisioning_state=active
 *   7. certbot --expand to add {slug}.{BASE_DOMAIN} to the SAN cert
 *   8. Generate Apache vhost → a2ensite + systemctl reload apache2
 *   9. Activate org (status=active)
 *
 * Idempotency: re-provisioning an already-active org regenerates docker-compose
 * + docker compose up -d (no duplicates); --force-recreate is used on reprovision.
 *
 * Security note: docker, certbot, a2ensite, a2dissite, systemctl, tee, and rm
 * (on sites-enabled/) require root. The web user must have passwordless sudo
 * for these commands via sudoers (see .github/domains/portal.md §7 "Sudoers").
 */
class ProvisioningService
{
    private ?OrgService $orgService;
    private ?Database $db;
    private ?ScwService $scwService = null;

    public function __construct(?OrgService $orgService = null, ?Database $db = null)
    {
        $this->orgService = $orgService;
        $this->db = $db;
    }

    // =========================================================================
    // Main orchestration
    // =========================================================================

    /**
     * Full provisioning orchestration for an org.
     *
     * @param int $orgId Org ID
     * @return array{success: bool, message: string, steps: array<int, array>}
     */
    public function provision(int $orgId): array
    {
        $org = $this->orgService()->getOrgById($orgId);
        if ($org === null) {
            return [
                'success' => false,
                'message' => trans('org.errors.not_found'),
                'steps'   => [],
            ];
        }

        $isReprovision = ($org['provisioning_state'] ?? '') === 'active';
        $steps = [];

        $this->orgService()->updateProvisioningState($orgId, 'provisioning');
        $steps[] = ['step' => 'state', 'success' => true, 'message' => 'provisioning'];

        // 1. Generate docker-compose.yml
        try {
            $compose = $this->generateDockerCompose($org);
            $composePath = $this->writeInstanceFile($org['slug'], 'docker-compose.yml', $compose);
            $steps[] = ['step' => 'compose', 'success' => true, 'message' => $composePath];
        } catch (\Throwable $e) {
            $this->orgService()->updateProvisioningState($orgId, 'failed');
            $steps[] = ['step' => 'compose', 'success' => false, 'message' => $e->getMessage()];
            return ['success' => false, 'message' => $e->getMessage(), 'steps' => $steps];
        }

        // 2. Generate container .env
        try {
            $env = $this->generateContainerEnv($org);
            $envPath = $this->writeInstanceFile($org['slug'], '.env', $env);
            $steps[] = ['step' => 'env', 'success' => true, 'message' => $envPath];
        } catch (\Throwable $e) {
            $this->orgService()->updateProvisioningState($orgId, 'failed');
            $steps[] = ['step' => 'env', 'success' => false, 'message' => $e->getMessage()];
            return ['success' => false, 'message' => $e->getMessage(), 'steps' => $steps];
        }

        // 3. docker compose up -d
        $upResult = $this->dockerComposeUp($org['slug'], $isReprovision);
        $steps[] = ['step' => 'docker_up', 'success' => $upResult['success'], 'message' => $upResult['output']];
        if (!$upResult['success']) {
            $this->orgService()->updateProvisioningState($orgId, 'failed');
            return ['success' => false, 'message' => $upResult['output'], 'steps' => $steps];
        }

        // 4. Wait for container healthy
        $healthy = $this->waitForContainerHealthy($org['slug']);
        $steps[] = ['step' => 'wait', 'success' => $healthy, 'message' => $healthy ? 'healthy' : 'timeout'];
        if (!$healthy) {
            $this->orgService()->updateProvisioningState($orgId, 'failed');
            return ['success' => false, 'message' => 'Container health check timeout', 'steps' => $steps];
        }

        // 5. Get container IP
        $ip = $this->getContainerIp($org['slug']);
        $steps[] = ['step' => 'ip', 'success' => $ip !== null, 'message' => $ip ?? 'not found'];
        if ($ip === null) {
            $this->orgService()->updateProvisioningState($orgId, 'failed');
            return ['success' => false, 'message' => 'Could not determine container IP', 'steps' => $steps];
        }

        // 6. Update container info + provisioning state
        $this->orgService()->updateContainerInfo($orgId, $ip, 80);
        $this->orgService()->updateProvisioningState($orgId, 'active');
        $steps[] = ['step' => 'container_info', 'success' => true, 'message' => $ip . ':80'];

        // 6b. Apply branding (logo + favicon) from Star Citizen API
        // Best-effort: if the API is down or the download fails, provisioning
        // continues without branding — the container still works.
        $brandingResult = $this->applyBranding($org['slug']);
        $steps[] = ['step' => 'branding', 'success' => $brandingResult['success'], 'message' => $brandingResult['message']];

        // 6c. Propagate Star Citizen (SCW) data (best-effort)
        // Seeds the container's scw_* tables with data from the portal's scw_db.
        // If the portal scw_db is empty (e.g. cron hasn't run yet), the tables
        // stay empty until the daily cron populates them. Does NOT fail
        // provisioning if SCW propagation fails — matches branding behavior.
        $scwResult = $this->scwService()->propagateToContainer($org['slug']);
        $steps[] = ['step' => 'scw', 'success' => $scwResult['success'], 'message' => $scwResult['message']];

        // 7. Expand TLS certificate
        $certResult = $this->expandCertificate($org['slug']);
        $steps[] = ['step' => 'certbot', 'success' => $certResult['success'], 'message' => $certResult['output']];
        if (!$certResult['success']) {
            // Certificate expansion failed — org is running but not reachable via HTTPS.
            // Mark as failed but don't tear down the container.
            $this->orgService()->updateProvisioningState($orgId, 'failed');
            return ['success' => false, 'message' => 'Certificate expansion failed: ' . $certResult['output'], 'steps' => $steps];
        }

        // 8. Generate + 9. enable vhost
        try {
            $vhost = $this->generateVhost($org, $ip);
            $written = $this->writeVhost($org['slug'], $vhost);
            $steps[] = ['step' => 'vhost', 'success' => $written, 'message' => $written ? 'written' : 'write failed'];
            if (!$written) {
                $this->orgService()->updateProvisioningState($orgId, 'failed');
                return ['success' => false, 'message' => 'Failed to write vhost', 'steps' => $steps];
            }
        } catch (\Throwable $e) {
            $this->orgService()->updateProvisioningState($orgId, 'failed');
            $steps[] = ['step' => 'vhost', 'success' => false, 'message' => $e->getMessage()];
            return ['success' => false, 'message' => $e->getMessage(), 'steps' => $steps];
        }

        $enableResult = $this->enableVhost($org['slug']);
        $steps[] = ['step' => 'enable', 'success' => $enableResult['success'], 'message' => $enableResult['output']];
        if (!$enableResult['success']) {
            $this->orgService()->updateProvisioningState($orgId, 'failed');
            return ['success' => false, 'message' => 'Failed to enable vhost: ' . $enableResult['output'], 'steps' => $steps];
        }

        // 10. Activate org
        $this->orgService()->activateOrg($orgId);
        $steps[] = ['step' => 'activate', 'success' => true, 'message' => 'active'];

        return [
            'success' => true,
            'message' => trans('org.provision_success'),
            'steps'   => $steps,
        ];
    }

    /**
     * Deprovision an org: stop+remove container, disable vhost.
     * Org DB data is preserved.
     *
     * @param int $orgId Org ID
     * @return array{success: bool, message: string, steps: array<int, array>}
     */
    public function deprovision(int $orgId): array
    {
        $org = $this->orgService()->getOrgById($orgId);
        if ($org === null) {
            return [
                'success' => false,
                'message' => trans('org.errors.not_found'),
                'steps'   => [],
            ];
        }

        $steps = [];

        // 1. docker compose down -v
        $downResult = $this->dockerComposeDown($org['slug']);
        $steps[] = ['step' => 'docker_down', 'success' => $downResult['success'], 'message' => $downResult['output']];

        // 2. Disable vhost
        $disableResult = $this->disableVhost($org['slug']);
        $steps[] = ['step' => 'disable_vhost', 'success' => $disableResult['success'], 'message' => $disableResult['output']];

        // 3. Update DB state
        $this->orgService()->updateProvisioningState($orgId, 'queued');
        $this->orgService()->updateContainerInfo($orgId, '', 80);
        $steps[] = ['step' => 'state', 'success' => true, 'message' => 'deprovisioned'];

        // 4. Clear stale provision status files so the Provisioning
        //    tab on the detail page no longer shows a leftover "success"
        //    (or "running") alert from the previous provisioning run. Without
        //    this, getProvisionStatus() would keep reading the old status file
        //    and the page would display "Organization provisioned successfully.
        //    Container is running." even after deprovisioning.
        $this->clearProvisionStatus($org['slug']);

        return [
            'success' => true,
            'message' => trans('org.deprovision_success'),
            'steps'   => $steps,
        ];
    }

    // =========================================================================
    // File generation
    // =========================================================================

    /**
     * Generate docker-compose.yml content from the template.
     *
     * @param array $org Org row
     * @return string Compiled YAML
     */
    public function generateDockerCompose(array $org): string
    {
        $templatePath = $this->getDockerDir() . '/compose.template.yml';
        $template = file_get_contents($templatePath);
        if ($template === false) {
            throw new \RuntimeException('compose.template.yml not found at ' . $templatePath);
        }

        $slug = $org['slug'];
        // PostgreSQL identifiers cannot contain hyphens — replace with underscores
        $dbSlug = str_replace('-', '_', $slug);
        $dbName = 'dsc_org_' . $dbSlug;
        $dbUser = 'dsc_' . $dbSlug;
        $dbPassword = bin2hex(random_bytes(16));
        $guildId = (string)($org['discord_guild_id'] ?? '');
        $botSecret = $org['bot_secret'] ?? '';
        $orgTimezone = $org['timezone'] ?? 'Europe/Rome';
        $orgName = $org['name'] ?? '';

        $baseDomain = $_ENV['BASE_DOMAIN'] ?? '';
        $redirectUri = 'https://' . $baseDomain . '/callback';

        $sshKeyPath = $_ENV['SSH_KEY_PORTAL'] ?? '/var/www/.ssh/id_dsc_portal_prod';
        $dscRepoUrl = $_ENV['DSC_REPO_URL'] ?? '';
        $dscRepoBranch = $_ENV['DSC_REPO_BRANCH'] ?? 'main';
        $dockerNetwork = $_ENV['DOCKER_NETWORK'] ?? 'dsc-net';
        $dscImage = $_ENV['DSC_INSTANCE_IMAGE'] ?? 'dsc-instance:base';

        // Store generated DB credentials in the org's instance .env via a sidecar.
        // The compose template uses env vars for repo/Discord (shared) and inline
        // placeholders for per-org values.
        // NOTE: {DSC_REPO_URL} and {DSC_REPO_BRANCH} are NOT in the replacements —
        // the compose template uses ${DSC_REPO_URL} (docker-compose interpolation
        // from the .env file). strtr would corrupt the ${...} syntax.
        $orgBaseDomain = $slug . '.' . $baseDomain;

        $replacements = [
            '{SLUG}'                  => $slug,
            '{DB_NAME}'               => $dbName,
            '{DB_USER}'               => $dbUser,
            '{DB_PASSWORD}'           => $dbPassword,
            '{ORG_DISCORD_GUILD_ID}'  => $guildId,
            '{BOT_SECRET}'            => $botSecret,
            '{ORG_TIMEZONE}'          => $orgTimezone,
            '{ORG_NAME}'              => $orgName,
            '{DISCORD_REDIRECT_URI}'  => $redirectUri,
            '{SSH_KEY_PATH}'          => $sshKeyPath,
            '{DOCKER_NETWORK}'        => $dockerNetwork,
            '{DSC_INSTANCE_IMAGE}'    => $dscImage,
            '{ORG_BASE_DOMAIN}'       => $orgBaseDomain,
        ];

        $compiled = strtr($template, $replacements);

        // Persist generated DB creds so generateContainerEnv can reuse them.
        $this->cacheDbCredentials($slug, $dbUser, $dbPassword, $dbName);

        return $compiled;
    }

    /**
     * Generate the container .env file content.
     *
     * @param array $org Org row
     * @return string .env content
     */
    public function generateContainerEnv(array $org): string
    {
        $slug = $org['slug'];
        // PostgreSQL identifiers cannot contain hyphens — replace with underscores
        $dbSlug = str_replace('-', '_', $slug);
        $baseDomain = $_ENV['BASE_DOMAIN'] ?? '';
        // SSO: redirect URI points to the portal's callback (single callback for all orgs)
        $redirectUri = 'https://' . $baseDomain . '/callback';
        // Portal public URL for SSO login redirects (browser-facing)
        $portalUrl = 'https://' . $baseDomain;

        // Retrieve or generate DB credentials
        $creds = $this->getCachedDbCredentials($slug);
        $dbName = 'dsc_org_' . $dbSlug;
        $dbUser = $creds['user'] ?? ('dsc_' . $dbSlug);
        $dbPassword = $creds['password'] ?? bin2hex(random_bytes(16));

        $guildId = (string)($org['discord_guild_id'] ?? '');
        $botSecret = $org['bot_secret'] ?? '';
        $orgTimezone = $org['timezone'] ?? 'Europe/Rome';
        $orgName = $org['name'] ?? '';

        $discordClientId = $_ENV['DISCORD_CLIENT_ID'] ?? '';
        $discordClientSecret = $_ENV['DISCORD_CLIENT_SECRET'] ?? '';
        $registryApiKey = $_ENV['REGISTRY_API_KEY'] ?? '';
        // Il bot raggiunge il portal localmente via gateway dsc-net, non via internet
        $registryUrl = 'http://' . ($_ENV['PORTAL_INTERNAL_HOST'] ?? '172.18.0.1')
            . ':' . ($_ENV['PORTAL_REGISTRY_PORT'] ?? '82') . '/api/registry';

        // Repo URL + branch (needed by docker-compose ${VAR} interpolation)
        $dscRepoUrl = $_ENV['DSC_REPO_URL'] ?? '';
        $dscRepoBranch = $_ENV['DSC_REPO_BRANCH'] ?? 'main';

        // --- VAPID keys (per-org, for Web Push) ---
        // Read-back existing keys from the instance .env so reprovisioning
        // preserves the same keypair (avoids breaking push subscriptions).
        $vapidPublic = '';
        $vapidPrivate = '';
        $existingEnvPath = $this->getInstancesDir() . '/' . $slug . '/.env';
        if (is_file($existingEnvPath)) {
            $existingLines = file($existingEnvPath, FILE_IGNORE_NEW_LINES);
            if ($existingLines !== false) {
                foreach ($existingLines as $envLine) {
                    if (str_starts_with($envLine, 'VAPID_PUBLIC_KEY=')) {
                        $vapidPublic = trim(substr($envLine, 17));
                    } elseif (str_starts_with($envLine, 'VAPID_PRIVATE_KEY=')) {
                        $vapidPrivate = trim(substr($envLine, 18));
                    }
                }
            }
        }
        // Generate new keypair only if none exists (first provision)
        if ($vapidPublic === '' || $vapidPrivate === '') {
            $vapidKeys = VapidKeyGenerator::generate();
            $vapidPublic = $vapidKeys['publicKey'];
            $vapidPrivate = $vapidKeys['privateKey'];
        }

        $lines = [
            '# Generated by ProvisioningService for org: ' . $slug,
            '# Do not edit manually — regenerated on each provision/reprovision.',
            '',
            '# --- Database (local to container) ---',
            'DB_HOST=127.0.0.1',
            'DB_PORT=5432',
            'DB_NAME=' . $dbName,
            'DB_USER=' . $dbUser,
            'DB_PASSWORD=' . $dbPassword,
            '',
            '# --- Repo GitHub (per docker-compose interpolation) ---',
            'DSC_REPO_URL=' . $dscRepoUrl,
            'DSC_REPO_BRANCH=' . $dscRepoBranch,
            '',
            '# --- Discord OAuth (shared app) ---',
            'DISCORD_CLIENT_ID=' . $discordClientId,
            'DISCORD_CLIENT_SECRET=' . $discordClientSecret,
            'DISCORD_REDIRECT_URI=' . $redirectUri,
            '',
            '# --- Org identity ---',
            'BASE_DOMAIN=' . $slug . '.' . $baseDomain,
            'BOT_SECRET=' . $botSecret,
            'DISCORD_GUILD_ID=' . $guildId,
            'ORG_SLUG=' . $slug,
            'ORG_NAME=' . $orgName,
            'STAR_CITIZEN_API_ID=' . ($_ENV['STAR_CITIZEN_API_ID'] ?? ''),
            '',
            '# --- Bot HTTP API (multi-guild bot on dsc-net) ---',
            'DISCORD_BOT_HOST=' . ($_ENV['BOT_CONTAINER_HOST'] ?? 'bot'),
            'DISCORD_BOT_PORT=' . ($_ENV['BOT_CONTAINER_PORT'] ?? '8081'),
            '',
            '# --- Registry (portal API) ---',
            'REGISTRY_URL=' . $registryUrl,
            'REGISTRY_API_KEY=' . $registryApiKey,
            '',
            '# --- SSO (Centralized OAuth via Portal) ---',
            'PORTAL_URL=' . $portalUrl,
            '',
            '# --- Portal ---',
            'PORTAL_PORT=80',
            '',
            '# --- App ---',
            'APP_ENV=production',
            'APP_LANG=en',
            '',
            '# --- Timezone (per-org, configured at registration) ---',
            'TIMEZONE=' . $orgTimezone,
            '',
            '# --- Web Push (VAPID, per-org) ---',
            'WEB_PUSH_MAIL=' . ($_ENV['WEB_PUSH_MAIL'] ?? 'mailto:admin@dsc.com'),
            'VAPID_PUBLIC_KEY=' . $vapidPublic,
            'VAPID_PRIVATE_KEY=' . $vapidPrivate,
            '',
        ];

        return implode("\n", $lines);
    }

    /**
     * Generate Apache vhost config from the template.
     *
     * @param array  $org       Org row
     * @param string $containerIp Container IP on dsc-net
     * @return string Compiled vhost config
     */
    public function generateVhost(array $org, string $containerIp): string
    {
        $templatePath = $this->getProjectRoot() . '/config/templates/vhost_org.conf.tpl';
        $template = file_get_contents($templatePath);
        if ($template === false) {
            throw new \RuntimeException('vhost_org.conf.tpl not found at ' . $templatePath);
        }

        $slug = $org['slug'];
        $certPath = $_ENV['CERT_PATH'] ?? '/etc/letsencrypt/live/mlr.mywire.org-0001/fullchain.pem';
        $keyPath = $_ENV['KEY_PATH'] ?? '/etc/letsencrypt/live/mlr.mywire.org-0001/privkey.pem';
        $acmeDir = $_ENV['ACME_CHALLENGE_DIR'] ?? '/var/www/letsencrypt/.well-known/acme-challenge';

        $replacements = [
            '{SLUG}'          => $slug,
            '{VHOST_DOMAIN}'  => $org['vhost_domain'] ?? ($slug . '.' . ($_ENV['BASE_DOMAIN'] ?? '')),
            '{CONTAINER_IP}'  => $containerIp,
            '{CERT_PATH}'     => $certPath,
            '{KEY_PATH}'      => $keyPath,
            '{ACME_CHALLENGE_DIR}' => $acmeDir,
        ];

        return strtr($template, $replacements);
    }

    // =========================================================================
    // Docker operations
    // =========================================================================

    /**
     * Run docker compose up -d for the org's instance.
     *
     * @param string $slug         Org slug
     * @param bool   $forceRecreate Use --force-recreate (for reprovision)
     * @return array{success: bool, output: string}
     */
    public function dockerComposeUp(string $slug, bool $forceRecreate = false): array
    {
        $dir = $this->getInstancesDir() . '/' . $slug;
        if (!is_dir($dir)) {
            return ['success' => false, 'output' => 'Instance directory not found: ' . $dir];
        }

        $flag = $forceRecreate ? ' --force-recreate' : '';
        $cmd = sprintf('cd %s && sudo docker compose up -d%s 2>&1', escapeshellarg($dir), $flag);
        $result = $this->executeCommand($cmd);

        return [
            'success' => $result['success'],
            'output'  => $result['output'],
        ];
    }

    /**
     * Run docker compose down -v for the org's instance.
     *
     * @param string $slug Org slug
     * @return array{success: bool, output: string}
     */
    public function dockerComposeDown(string $slug): array
    {
        $dir = $this->getInstancesDir() . '/' . $slug;
        if (!is_dir($dir)) {
            return ['success' => true, 'output' => 'No instance directory (nothing to down)'];
        }

        $cmd = sprintf('cd %s && sudo docker compose down -v 2>&1', escapeshellarg($dir));
        $result = $this->executeCommand($cmd);

        return [
            'success' => $result['success'],
            'output'  => $result['output'],
        ];
    }

    /**
     * Restart a container (pulls latest code from repo via entrypoint, regenerates .env, runs composer).
     * Lighter than reprovision — doesn't recreate the container, just restarts it.
     * The entrypoint.sh runs git fetch + reset --hard + composer install + write_env_file on every restart.
     *
     * @param string $slug Org slug
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function restartContainer(string $slug): array
    {
        $containerName = 'dsc-' . $slug;
        $cmd = sprintf('sudo docker restart %s 2>&1', escapeshellarg($containerName));
        $result = $this->executeCommand($cmd);

        // Re-apply branding if the logo is missing (e.g. after volume recreation).
        // Best-effort — does not fail the restart if the API is unavailable.
        if ($result['success']) {
            $this->ensureBranding($slug);
        }

        return $result;
    }

    // =========================================================================
    // Base image management (global — image is shared across all org containers)
    // =========================================================================

    /**
     * The shared base image name used by all org containers.
     */
    private const BASE_IMAGE_NAME = 'dsc-instance:base';

    /**
     * Check whether the base Docker image exists.
     *
     * @return bool True if dsc-instance:base exists
     */
    public function imageExists(): bool
    {
        $cmd = sprintf(
            'sudo docker image inspect %s >/dev/null 2>&1',
            escapeshellarg(self::BASE_IMAGE_NAME)
        );
        $result = $this->executeCommand($cmd);
        return $result['success'];
    }

    /**
     * Get information about the base Docker image.
     *
     * Runs `docker image inspect` and returns the image ID (sha256), creation
     * timestamp, and size in bytes.
     *
     * @return array{id: string, created: string, size: int}|null Image info or null if not found
     */
    public function getImageInfo(): ?array
    {
        $cmd = sprintf(
            "sudo docker image inspect --format='{{.Id}}|{{.Created}}|{{.Size}}' %s 2>&1",
            escapeshellarg(self::BASE_IMAGE_NAME)
        );
        $result = $this->executeCommand($cmd);

        if (!$result['success']) {
            return null;
        }

        $output = trim($result['output']);
        if ($output === '') {
            return null;
        }

        $parts = explode('|', $output, 3);
        if (count($parts) < 3) {
            return null;
        }

        return [
            'id'      => $parts[0],
            'created' => $parts[1],
            'size'    => (int)$parts[2],
        ];
    }

    /**
     * Rebuild the shared base Docker image (build-only, no container recreation).
     *
     * Runs asynchronously in the background via nohup. The build picks up
     * changes to entrypoint.sh, setup_db.sql, and update_db.sql (files baked
     * into the image). Existing containers continue running with the old image
     * until "Apply to all" is invoked (or individual Reprovision is used).
     *
     * Uses the same /tmp/dsc-build.lock as the bot rebuild — BuildKit allows
     * only one concurrent build connection, so they must serialize.
     *
     * Status files: /tmp/dsc-image-rebuild.{status,log,pid,sh}
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function rebuildBaseImage(): array
    {
        $dockerDir  = $this->getDockerDir();
        $logFile    = '/tmp/dsc-image-rebuild.log';
        $statusFile = '/tmp/dsc-image-rebuild.status';
        $pidFile    = '/tmp/dsc-image-rebuild.pid';
        $scriptFile = '/tmp/dsc-image-rebuild.sh';
        $buildLock  = '/tmp/dsc-build.lock';

        // Clear residual status from a previous rebuild
        $this->clearBaseImageRebuildStatus();

        // Lock guard: reject if a rebuild is already in progress
        $currentStatus = $this->getBaseImageRebuildStatus();
        if ($currentStatus['status'] === 'running') {
            return [
                'success'   => false,
                'output'    => trans('admin_image.rebuild_already_running'),
                'exit_code' => 1,
            ];
        }

        // Build-only script (no docker compose up — that's a separate "apply" action)
        $script = <<<BASH
#!/bin/bash
echo "running" > "{$statusFile}"
echo \$\$ > "{$pidFile}"
echo "=== Base image rebuild started at \$(date) ===" > "{$logFile}"
echo "" >> "{$logFile}"

(
    flock -w 600 9 || { echo "failed" > "{$statusFile}"; exit 1; }

    echo "--- Step 0: docker builder prune (frontend cache safety net) ---" >> "{$logFile}"
    sudo docker builder prune -a --filter type=frontend --force >> "{$logFile}" 2>&1
    echo "" >> "{$logFile}"

    echo "--- Step 1: docker build ---" >> "{$logFile}"
    timeout 600 sudo docker build -t dsc-instance:base {$dockerDir} >> "{$logFile}" 2>&1
    BUILD_EXIT=\$?
    echo "" >> "{$logFile}"

    echo "=== Base image rebuild finished at \$(date) (build_exit=\$BUILD_EXIT) ===" >> "{$logFile}"
    if [ \$BUILD_EXIT -eq 0 ]; then
        echo "success" > "{$statusFile}"
    else
        echo "failed" > "{$statusFile}"
    fi
) 9>"{$buildLock}"
BASH;

        file_put_contents($scriptFile, $script);
        chmod($scriptFile, 0755);

        // Pre-write status synchronously to eliminate the race where the
        // controller's immediate getBaseImageRebuildStatus() read could return
        // 'none' before the bash script writes 'running'.
        file_put_contents($statusFile, "running\n");
        file_put_contents($pidFile, getmypid() . "\n");

        // Launch in background with nohup — detaches from PHP process
        $cmd = sprintf('nohup %s > /dev/null 2>&1 &', escapeshellarg($scriptFile));
        $this->executeCommand($cmd);

        return [
            'success'   => true, // means "started successfully", not "build completed"
            'output'    => "Base image rebuild started in background. Log: {$logFile}",
            'exit_code' => 0,
        ];
    }

    /**
     * Read the base image rebuild status.
     *
     * Checks /tmp/dsc-image-rebuild.status and the PID file. If the status
     * is "running" but the PID process is no longer alive (stale), the status
     * is treated as "failed" and the status file is updated.
     *
     * @return array{status: string, log: string}
     */
    public function getBaseImageRebuildStatus(): array
    {
        $statusFile = '/tmp/dsc-image-rebuild.status';
        $pidFile    = '/tmp/dsc-image-rebuild.pid';
        $logFile    = '/tmp/dsc-image-rebuild.log';

        if (!is_file($statusFile)) {
            return ['status' => 'none', 'log' => ''];
        }

        $status = trim((string)file_get_contents($statusFile));

        // Stale PID check
        if ($status === 'running' && is_file($pidFile)) {
            $pid = (int)trim((string)file_get_contents($pidFile));
            if ($pid > 0) {
                $checkCmd = sprintf('kill -0 %d 2>&1', $pid);
                $checkResult = $this->executeCommand($checkCmd);
                if ($checkResult['exit_code'] !== 0) {
                    file_put_contents($statusFile, "failed\n");
                    $status = 'failed';
                }
            }
        }

        $logTail = '';
        if (is_file($logFile)) {
            $logContent = file_get_contents($logFile);
            if ($logContent !== false) {
                $lines = explode("\n", $logContent);
                $tailLines = array_slice($lines, -100);
                $logTail = implode("\n", $tailLines);
            }
        }

        return ['status' => $status, 'log' => $logTail];
    }

    /**
     * Read the base image rebuild log file (used by the logs tab).
     *
     * @param int $lines Number of lines to tail (default 100, max 500)
     * @return array{success: bool, output: string}
     */
    public function getBaseImageRebuildLog(int $lines = 100): array
    {
        $lines = max(1, min($lines, 500));
        $logFile = '/tmp/dsc-image-rebuild.log';

        if (!is_file($logFile)) {
            return ['success' => true, 'output' => ''];
        }

        $content = file_get_contents($logFile);
        if ($content === false) {
            return ['success' => false, 'output' => 'Failed to read log file'];
        }

        $allLines = explode("\n", $content);
        $tailLines = array_slice($allLines, -$lines);
        return ['success' => true, 'output' => implode("\n", $tailLines)];
    }

    /**
     * Clear base image rebuild status files.
     *
     * @return void
     */
    public function clearBaseImageRebuildStatus(): void
    {
        $files = [
            '/tmp/dsc-image-rebuild.status',
            '/tmp/dsc-image-rebuild.log',
            '/tmp/dsc-image-rebuild.pid',
            '/tmp/dsc-image-rebuild.sh',
        ];
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Apply the current base image to all active org containers.
     *
     * Runs asynchronously in the background. Iterates the given org slugs and
     * recreates each container with `docker compose up -d --force-recreate`.
     * Volumes (DB + code) are preserved — only the container is recreated,
     * picking up the new base image.
     *
     * Uses a dedicated /tmp/dsc-apply.lock (separate from the build lock).
     * Status files: /tmp/dsc-image-apply.{status,log,pid,sh}
     *
     * @param array<int, string> $slugs List of org slugs to recreate
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function applyImageToAll(array $slugs): array
    {
        $instancesDir = $this->getInstancesDir();
        $logFile      = '/tmp/dsc-image-apply.log';
        $statusFile   = '/tmp/dsc-image-apply.status';
        $pidFile      = '/tmp/dsc-image-apply.pid';
        $scriptFile   = '/tmp/dsc-image-apply.sh';
        $applyLock    = '/tmp/dsc-apply.lock';

        // Clear residual status
        $this->clearApplyStatus();

        // Lock guard: reject if an apply is already in progress
        $currentStatus = $this->getApplyStatus();
        if ($currentStatus['status'] === 'running') {
            return [
                'success'   => false,
                'output'    => trans('admin_image.apply_already_running'),
                'exit_code' => 1,
            ];
        }

        if (empty($slugs)) {
            return [
                'success'   => false,
                'output'    => trans('admin_image.apply_no_active'),
                'exit_code' => 1,
            ];
        }

        // Build the per-org recreate commands
        $total = count($slugs);
        $recreateCommands = '';
        $i = 0;
        foreach ($slugs as $slug) {
            $i++;
            $slugSafe = escapeshellarg($slug);
            $dirSafe   = escapeshellarg($instancesDir . '/' . $slug);
            $recreateCommands .= <<<BASH
echo "--- Recreating {$slug} ({$i}/{$total}) ---" >> "{$logFile}"
cd {$dirSafe} && sudo docker compose up -d --force-recreate >> "{$logFile}" 2>&1
RECREATE_EXIT=\$?
echo "" >> "{$logFile}"
if [ \$RECREATE_EXIT -ne 0 ]; then
    echo "WARNING: Recreate failed for {$slug} (exit=\$RECREATE_EXIT), continuing..." >> "{$logFile}"
fi

BASH;
        }

        $script = <<<BASH
#!/bin/bash
echo "running" > "{$statusFile}"
echo \$\$ > "{$pidFile}"
echo "=== Apply to all started at \$(date) ({$total} containers) ===" > "{$logFile}"
echo "" >> "{$logFile}"

(
    flock -w 600 9 || { echo "failed" > "{$statusFile}"; exit 1; }

{$recreateCommands}
    echo "=== Apply to all finished at \$(date) ===" >> "{$logFile}"
    echo "success" > "{$statusFile}"
) 9>"{$applyLock}"
BASH;

        file_put_contents($scriptFile, $script);
        chmod($scriptFile, 0755);

        // Pre-write status synchronously
        file_put_contents($statusFile, "running\n");
        file_put_contents($pidFile, getmypid() . "\n");

        // Launch in background
        $cmd = sprintf('nohup %s > /dev/null 2>&1 &', escapeshellarg($scriptFile));
        $this->executeCommand($cmd);

        return [
            'success'   => true, // means "started successfully", not "completed"
            'output'    => "Apply started in background. Log: {$logFile}",
            'exit_code' => 0,
        ];
    }

    /**
     * Read the apply-to-all status.
     *
     * Checks /tmp/dsc-image-apply.status and the PID file. If the status
     * is "running" but the PID process is no longer alive (stale), the status
     * is treated as "failed" and the status file is updated.
     *
     * @return array{status: string, log: string}
     */
    public function getApplyStatus(): array
    {
        $statusFile = '/tmp/dsc-image-apply.status';
        $pidFile    = '/tmp/dsc-image-apply.pid';
        $logFile    = '/tmp/dsc-image-apply.log';

        if (!is_file($statusFile)) {
            return ['status' => 'none', 'log' => ''];
        }

        $status = trim((string)file_get_contents($statusFile));

        // Stale PID check
        if ($status === 'running' && is_file($pidFile)) {
            $pid = (int)trim((string)file_get_contents($pidFile));
            if ($pid > 0) {
                $checkCmd = sprintf('kill -0 %d 2>&1', $pid);
                $checkResult = $this->executeCommand($checkCmd);
                if ($checkResult['exit_code'] !== 0) {
                    file_put_contents($statusFile, "failed\n");
                    $status = 'failed';
                }
            }
        }

        $logTail = '';
        if (is_file($logFile)) {
            $logContent = file_get_contents($logFile);
            if ($logContent !== false) {
                $lines = explode("\n", $logContent);
                $tailLines = array_slice($lines, -100);
                $logTail = implode("\n", $tailLines);
            }
        }

        return ['status' => $status, 'log' => $logTail];
    }

    /**
     * Read the apply-to-all log file (used by the logs tab).
     *
     * @param int $lines Number of lines to tail (default 100, max 500)
     * @return array{success: bool, output: string}
     */
    public function getApplyLog(int $lines = 100): array
    {
        $lines = max(1, min($lines, 500));
        $logFile = '/tmp/dsc-image-apply.log';

        if (!is_file($logFile)) {
            return ['success' => true, 'output' => ''];
        }

        $content = file_get_contents($logFile);
        if ($content === false) {
            return ['success' => false, 'output' => 'Failed to read log file'];
        }

        $allLines = explode("\n", $content);
        $tailLines = array_slice($allLines, -$lines);
        return ['success' => true, 'output' => implode("\n", $tailLines)];
    }

    /**
     * Clear apply-to-all status files.
     *
     * @return void
     */
    public function clearApplyStatus(): void
    {
        $files = [
            '/tmp/dsc-image-apply.status',
            '/tmp/dsc-image-apply.log',
            '/tmp/dsc-image-apply.pid',
            '/tmp/dsc-image-apply.sh',
        ];
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    // =========================================================================
    // Async provisioning (mirrors rebuildBaseImage() pattern)
    // =========================================================================

    /**
     * Launch provisioning asynchronously for an org.
     *
     * Mirrors rebuildBaseImage(): writes a background shell script that calls
     * the PHP CLI entry point (bin/provision_org.php), launches it via nohup,
     * and returns immediately. The background process runs the full
     * synchronous provision() flow and writes status to
     * /tmp/dsc-provision-{slug}.status.
     *
     * Lock guard: rejects if provisioning is already running for this org.
     *
     * @param int $orgId Org ID
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function provisionAsync(int $orgId): array
    {
        $org = $this->orgService()->getOrgById($orgId);
        if ($org === null) {
            return [
                'success'   => false,
                'output'    => trans('org.errors.not_found'),
                'exit_code' => 1,
            ];
        }

        $slug     = $org['slug'];
        $binPath  = $this->getProjectRoot() . '/bin/provision_org.php';
        $logFile  = "/tmp/dsc-provision-{$slug}.log";
        $statusFile = "/tmp/dsc-provision-{$slug}.status";
        $pidFile  = "/tmp/dsc-provision-{$slug}.pid";
        $scriptFile = "/tmp/dsc-provision-{$slug}.sh";

        // Lock guard: reject if provisioning is already in progress
        $currentStatus = $this->getProvisionStatus($slug);
        if ($currentStatus['status'] === 'running') {
            return [
                'success'   => false,
                'output'    => trans('org.provision_already_running'),
                'exit_code' => 1,
            ];
        }

        // Write a small wrapper script that runs the PHP CLI entry point
        $script = <<<BASH
#!/bin/bash
echo "running" > "{$statusFile}"
echo \$\$ > "{$pidFile}"
echo "=== Provisioning started at \$(date) for org {$slug} (ID {$orgId}) ===" > "{$logFile}"
echo "" >> "{$logFile}"

php {$binPath} {$orgId} >> "{$logFile}" 2>&1
PROVISION_EXIT=\$?

echo "" >> "{$logFile}"
echo "=== Provisioning finished at \$(date) (exit_code=\$PROVISION_EXIT) ===" >> "{$logFile}"
if [ \$PROVISION_EXIT -eq 0 ]; then
    echo "success" > "{$statusFile}"
else
    echo "failed" > "{$statusFile}"
fi
BASH;

        file_put_contents($scriptFile, $script);
        chmod($scriptFile, 0755);

        // Launch in background with nohup — detaches from PHP process
        $cmd = sprintf('nohup %s > /dev/null 2>&1 &', escapeshellarg($scriptFile));
        $this->executeCommand($cmd);

        return [
            'success'   => true, // means "started successfully", not "provisioning completed"
            'output'    => "Provisioning started in background. Log: {$logFile}",
            'exit_code' => 0,
        ];
    }

    /**
     * Read the provisioning status for an org.
     *
     * Checks /tmp/dsc-provision-{slug}.status and the PID file. If the status
     * is "running" but the PID process is no longer alive (stale), the status
     * is treated as "failed" and the status file is updated.
     *
     * @param string $slug Org slug
     * @return array{status: string, log: string}
     */
    public function getProvisionStatus(string $slug): array
    {
        $statusFile = "/tmp/dsc-provision-{$slug}.status";
        $pidFile    = "/tmp/dsc-provision-{$slug}.pid";
        $logFile    = "/tmp/dsc-provision-{$slug}.log";

        if (!is_file($statusFile)) {
            return ['status' => 'none', 'log' => ''];
        }

        $status = trim((string)file_get_contents($statusFile));

        // Stale PID check: if status is "running" but the process is dead, mark as failed
        if ($status === 'running' && is_file($pidFile)) {
            $pid = (int)trim((string)file_get_contents($pidFile));
            if ($pid > 0) {
                $checkCmd = sprintf('kill -0 %d 2>&1', $pid);
                $checkResult = $this->executeCommand($checkCmd);
                if ($checkResult['exit_code'] !== 0) {
                    file_put_contents($statusFile, "failed\n");
                    $status = 'failed';
                }
            }
        }

        $logTail = '';
        if (is_file($logFile)) {
            $logContent = file_get_contents($logFile);
            if ($logContent !== false) {
                $lines = explode("\n", $logContent);
                $tailLines = array_slice($lines, -100);
                $logTail = implode("\n", $tailLines);
            }
        }

        return ['status' => $status, 'log' => $logTail];
    }

    /**
     * Read the provisioning log file for an org (used by the logs tab).
     *
     * @param string $slug Org slug
     * @param int $lines Number of lines to tail (default 100, max 500)
     * @return array{success: bool, output: string}
     */
    public function getProvisionLog(string $slug, int $lines = 100): array
    {
        $lines = max(1, min($lines, 500));
        $logFile = "/tmp/dsc-provision-{$slug}.log";

        if (!is_file($logFile)) {
            return ['success' => true, 'output' => ''];
        }

        $content = file_get_contents($logFile);
        if ($content === false) {
            return ['success' => false, 'output' => 'Failed to read log file'];
        }

        $allLines = explode("\n", $content);
        $tailLines = array_slice($allLines, -$lines);
        return ['success' => true, 'output' => implode("\n", $tailLines)];
    }

    /**
     * Clear provisioning status files for an org (cleanup after completion).
     *
     * @param string $slug Org slug
     * @return void
     */
    public function clearProvisionStatus(string $slug): void
    {
        $files = [
            "/tmp/dsc-provision-{$slug}.status",
            "/tmp/dsc-provision-{$slug}.log",
            "/tmp/dsc-provision-{$slug}.pid",
            "/tmp/dsc-provision-{$slug}.sh",
        ];
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Poll docker inspect for container health status.
     *
     * @param string $slug    Org slug
     * @param int    $timeout Max seconds to wait
     * @return bool True if healthy within timeout
     */
    public function waitForContainerHealthy(string $slug, int $timeout = 120): bool
    {
        $containerName = 'dsc-' . $slug;
        $deadline = time() + $timeout;
        $interval = 2;

        while (time() < $deadline) {
            $cmd = sprintf(
                "sudo docker inspect --format='{{.State.Health.Status}}' %s 2>&1",
                escapeshellarg($containerName)
            );
            $result = $this->executeCommand($cmd);

            if ($result['success'] && trim($result['output']) === 'healthy') {
                return true;
            }

            // If no health check configured, fall back to "running" state
            if ($result['success'] && trim($result['output']) === '') {
                $runningCmd = sprintf(
                    "sudo docker inspect --format='{{.State.Running}}' %s 2>&1",
                    escapeshellarg($containerName)
                );
                $runningResult = $this->executeCommand($runningCmd);
                if ($runningResult['success'] && trim($runningResult['output']) === 'true') {
                    return true;
                }
            }

            sleep($interval);
        }

        return false;
    }

    /**
     * Get the container IP on the dsc-net network.
     *
     * @param string $slug Org slug
     * @return string|null IP address or null if not found
     */
    public function getContainerIp(string $slug): ?string
    {
        $containerName = 'dsc-' . $slug;

        // Try docker inspect first (most reliable)
        $cmd = sprintf(
            "sudo docker inspect --format='{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' %s 2>&1",
            escapeshellarg($containerName)
        );
        $result = $this->executeCommand($cmd);

        if ($result['success']) {
            $ip = trim($result['output']);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        // Fallback: docker network inspect dsc-net
        $network = $_ENV['DOCKER_NETWORK'] ?? 'dsc-net';
        $netCmd = sprintf(
            "sudo docker network inspect %s --format='{{range .Containers}}{{.Name}} {{.IPv4Address}}{{end}}' 2>&1",
            escapeshellarg($network)
        );
        $netResult = $this->executeCommand($netCmd);

        if ($netResult['success']) {
            // Output: "container1 172.18.0.2/16 container2 172.18.0.3/16"
            $pairs = explode(' ', trim($netResult['output']));
            for ($i = 0; $i < count($pairs) - 1; $i += 2) {
                if ($pairs[$i] === $containerName) {
                    $ipWithMask = $pairs[$i + 1] ?? '';
                    $ip = explode('/', $ipWithMask)[0];
                    if (filter_var($ip, FILTER_VALIDATE_IP)) {
                        return $ip;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Get the container creation timestamp (last time the container was
     * (re)created by a rebuild or reprovision).
     *
     * Reads the Docker `{{.Created}}` field (ISO 8601 / RFC 3339 with
     * nanoseconds and a trailing Z, e.g. `2026-07-13T15:42:19.123456789Z`).
     *
     * @param string $slug Org slug
     * @return string|null Timestamp string as returned by Docker, or null on failure
     */
    public function getContainerCreatedAt(string $slug): ?string
    {
        $containerName = 'dsc-' . $slug;

        $cmd = sprintf(
            "sudo docker inspect --format='{{.Created}}' %s 2>&1",
            escapeshellarg($containerName)
        );
        $result = $this->executeCommand($cmd);

        if (!$result['success']) {
            return null;
        }

        $created = trim($result['output']);
        if ($created === '') {
            return null;
        }

        return $created;
    }

    /**
     * Get the container last start/restart timestamp.
     *
     * Reads the Docker `{{.State.StartedAt}}` field (ISO 8601 / RFC 3339 with
     * nanoseconds and a trailing Z, e.g. `2026-07-13T15:42:19.123456789Z`).
     *
     * @param string $slug Org slug
     * @return string|null Timestamp string as returned by Docker, or null on failure
     */
    public function getContainerStartedAt(string $slug): ?string
    {
        $containerName = 'dsc-' . $slug;

        $cmd = sprintf(
            "sudo docker inspect --format='{{.State.StartedAt}}' %s 2>&1",
            escapeshellarg($containerName)
        );
        $result = $this->executeCommand($cmd);

        if (!$result['success']) {
            return null;
        }

        $started = trim($result['output']);
        if ($started === '') {
            return null;
        }

        return $started;
    }

    /**
     * Get the docker container logs (tail) for an org container.
     *
     * @param string $slug Org slug
     * @param int $lines Number of lines to tail (default 100, max 500)
     * @return array{success: bool, output: string}
     */
    public function getContainerLogs(string $slug, int $lines = 100): array
    {
        $lines = max(1, min($lines, 500));
        $containerName = 'dsc-' . $slug;
        $cmd = sprintf('sudo docker logs --tail %d %s 2>&1', $lines, escapeshellarg($containerName));
        $result = $this->executeCommand($cmd);
        return ['success' => $result['success'], 'output' => $result['output']];
    }

    /**
     * Get Apache logs from inside an org container (error.log or access.log).
     *
     * @param string $slug Org slug
     * @param string $type 'error' or 'access'
     * @param int $lines Number of lines to tail (default 100, max 500)
     * @return array{success: bool, output: string}
     */
    public function getContainerApacheLogs(string $slug, string $type = 'error', int $lines = 100): array
    {
        $lines = max(1, min($lines, 500));
        $type = ($type === 'access') ? 'access' : 'error'; // whitelist
        $containerName = 'dsc-' . $slug;
        $logPath = '/var/log/apache2/' . $type . '.log';
        $cmd = sprintf(
            'sudo docker exec %s tail -n %d %s 2>&1',
            escapeshellarg($containerName),
            $lines,
            escapeshellarg($logPath)
        );
        $result = $this->executeCommand($cmd);
        return ['success' => $result['success'], 'output' => $result['output']];
    }

    // =========================================================================
    // TLS certificate
    // =========================================================================

    /**
     * Get the list of domains currently in the SAN certificate.
     *
     * @return array<int, string>
     */
    public function getExistingCertDomains(): array
    {
        $certName = $_ENV['CERTBOT_CERT_NAME'] ?? '';
        if ($certName === '') {
            return [];
        }

        $cmd = sprintf('sudo certbot certificates --cert-name %s 2>&1', escapeshellarg($certName));
        $result = $this->executeCommand($cmd);

        if (!$result['success']) {
            return [];
        }

        $domains = [];
        // Parse output for "Domains: domain1 domain2 ..."
        if (preg_match_all('/^\s*Domains:\s*(.+)$/m', $result['output'], $matches)) {
            foreach ($matches[1] as $line) {
                foreach (preg_split('/\s+/', trim($line)) as $d) {
                    $d = trim($d);
                    if ($d !== '') {
                        $domains[] = $d;
                    }
                }
            }
        }

        return array_values(array_unique($domains));
    }

    /**
     * Expand the TLS certificate to include the org's domain.
     *
     * @param string $slug Org slug
     * @return array{success: bool, output: string}
     */
    public function expandCertificate(string $slug): array
    {
        $certName = $_ENV['CERTBOT_CERT_NAME'] ?? '';
        if ($certName === '') {
            return ['success' => false, 'output' => 'CERTBOT_CERT_NAME not configured'];
        }

        $baseDomain = $_ENV['BASE_DOMAIN'] ?? '';
        $newDomain = $slug . '.' . $baseDomain;

        $existing = $this->getExistingCertDomains();
        $allDomains = array_unique(array_merge($existing, [$newDomain]));

        if (count($allDomains) === count($existing)) {
            // Domain already in cert — nothing to do
            return ['success' => true, 'output' => 'Domain already in certificate'];
        }

        $domainArgs = implode(' ', array_map('escapeshellarg', $allDomains));
        $cmd = sprintf(
            'sudo certbot --expand --apache --cert-name %s %s --non-interactive --agree-tos 2>&1',
            escapeshellarg($certName),
            '-d ' . implode(' -d ', array_map('escapeshellarg', $allDomains))
        );
        $result = $this->executeCommand($cmd);

        // Certbot may fail to install the certificate into a vhost that doesn't
        // exist yet (the vhost is created in the next step). The certificate itself
        // was saved successfully — that's what matters. Treat "Could not install
        // certificate" / "vhost ambiguity" as non-fatal.
        $output = $result['output'];
        $certObtained = $result['success']
            || str_contains($output, 'Successfully received certificate')
            || str_contains($output, 'Certificate is saved at');
        $installFailed = str_contains($output, 'Could not install certificate')
            || str_contains($output, 'vhost ambiguity');

        return [
            'success' => $certObtained,
            'output'  => $certObtained
                ? ($installFailed
                    ? 'Certificate obtained for ' . $newDomain . ' (vhost install deferred — will be created next)'
                    : 'Certificate expanded with ' . $newDomain)
                : $output,
        ];
    }

    // =========================================================================
    // Apache vhost
    // =========================================================================

    /**
     * Write the vhost config to /etc/apache2/sites-available/{slug}.conf.
     *
     * @param string $slug   Org slug
     * @param string $config Vhost config content
     * @return bool True on success
     */
    public function writeVhost(string $slug, string $config): bool
    {
        $path = '/etc/apache2/sites-available/' . $slug . '.conf';

        // Write via sudo tee (web user can't write to /etc/apache2 directly)
        $cmd = sprintf("sudo tee %s > /dev/null 2>&1", escapeshellarg($path));
        $result = $this->executeCommandWithInput($cmd, $config);

        return $result['success'];
    }

    /**
     * Enable a vhost: a2ensite + systemctl reload apache2.
     *
     * If a stale real file (not a symlink) exists in sites-enabled/ (e.g. left
     * behind by a manual copy or an older provisioning run), a2ensite refuses
     * to touch it with "ERROR: Site {slug} not properly enabled: ... is a real
     * file, not touching it". We detect and remove such real files first, then
     * re-run a2ensite so it can create the proper symlink.
     *
     * @param string $slug Org slug
     * @return array{success: bool, output: string}
     */
    public function enableVhost(string $slug): array
    {
        $enabledPath = '/etc/apache2/sites-enabled/' . $slug . '.conf';

        // a2ensite only creates symlinks. If a real file (not symlink) already
        // occupies the target path, a2ensite aborts with an error. Remove it
        // first so a2ensite can create the proper symlink.
        if (is_file($enabledPath) && !is_link($enabledPath)) {
            $rmCmd = sprintf('sudo rm -f %s 2>&1', escapeshellarg($enabledPath));
            $this->executeCommand($rmCmd);
        }

        $cmd = sprintf('sudo a2ensite %s && sudo systemctl reload apache2 2>&1', escapeshellarg($slug));
        $result = $this->executeCommand($cmd);

        return [
            'success' => $result['success'],
            'output'  => $result['output'],
        ];
    }

    /**
     * Disable a vhost: a2dissite + systemctl reload apache2.
     *
     * @param string $slug Org slug
     * @return array{success: bool, output: string}
     */
    public function disableVhost(string $slug): array
    {
        $cmd = sprintf('sudo a2dissite %s && sudo systemctl reload apache2 2>&1', escapeshellarg($slug));
        $result = $this->executeCommand($cmd);

        return [
            'success' => $result['success'],
            'output'  => $result['output'],
        ];
    }

    // -------------------------------------------------------------------------
    // Suspend / Activate — full enforcement (vhost swap + docker stop/start)
    // -------------------------------------------------------------------------

    /**
     * Generate the suspended-state Apache vhost config from the template.
     *
     * The suspended vhost redirects all traffic to the portal's "Service
     * Suspended" page instead of proxying to the container.
     *
     * @param array $org Org row
     * @return string Compiled vhost config
     */
    public function generateSuspendedVhost(array $org): string
    {
        $templatePath = $this->getProjectRoot() . '/config/templates/vhost_suspended.conf.tpl';
        $template = file_get_contents($templatePath);
        if ($template === false) {
            throw new \RuntimeException('vhost_suspended.conf.tpl not found at ' . $templatePath);
        }

        $slug = $org['slug'];
        $certPath = $_ENV['CERT_PATH'] ?? '/etc/letsencrypt/live/mlr.mywire.org-0001/fullchain.pem';
        $keyPath = $_ENV['KEY_PATH'] ?? '/etc/letsencrypt/live/mlr.mywire.org-0001/privkey.pem';

        // PORTAL_BASE_URL is the externally-reachable portal URL (e.g. https://dsc.mywire.org).
        // Fall back to BASE_DOMAIN if not explicitly set.
        $portalBaseUrl = $_ENV['PORTAL_BASE_URL'] ?? ('https://' . ($_ENV['BASE_DOMAIN'] ?? ''));

        $replacements = [
            '{SLUG}'            => $slug,
            '{VHOST_DOMAIN}'    => $org['vhost_domain'] ?? ($slug . '.' . ($_ENV['BASE_DOMAIN'] ?? '')),
            '{PORTAL_BASE_URL}' => rtrim($portalBaseUrl, '/'),
            '{CERT_PATH}'       => $certPath,
            '{KEY_PATH}'        => $keyPath,
        ];

        return strtr($template, $replacements);
    }

    /**
     * Write the suspended vhost config to sites-available/{slug}-suspended.conf.
     *
     * @param string $slug   Org slug
     * @param string $config Vhost config content
     * @return bool True on success
     */
    public function writeSuspendedVhost(string $slug, string $config): bool
    {
        $path = '/etc/apache2/sites-available/' . $slug . '-suspended.conf';

        $cmd = sprintf("sudo tee %s > /dev/null 2>&1", escapeshellarg($path));
        $result = $this->executeCommandWithInput($cmd, $config);

        return $result['success'];
    }

    /**
     * Suspend a container: swap vhost to suspended redirect + docker stop.
     *
     * Ordered steps (best-effort with graceful degradation):
     *  1. Generate + write suspended vhost (separate file: {slug}-suspended.conf)
     *  2. Disable normal vhost + enable suspended vhost + reload apache
     *  3. docker stop dsc-{slug} (graceful, 10s timeout)
     *
     * If docker stop fails, the vhost redirect already blocks web access —
     * the operation is still considered successful (web access is blocked).
     *
     * @param string $slug        Org slug
     * @param array  $org         Org row (for vhost generation)
     * @return array{success: bool, steps: array<int, array>}
     */
    public function suspendContainer(string $slug, array $org): array
    {
        $steps = [];

        // 1. Generate + write suspended vhost
        try {
            $suspendedVhost = $this->generateSuspendedVhost($org);
            $written = $this->writeSuspendedVhost($slug, $suspendedVhost);
            $steps[] = ['step' => 'suspended_vhost', 'success' => $written, 'message' => $written ? 'written' : 'write failed'];
            if (!$written) {
                return ['success' => false, 'steps' => $steps];
            }
        } catch (\Throwable $e) {
            $steps[] = ['step' => 'suspended_vhost', 'success' => false, 'message' => $e->getMessage()];
            return ['success' => false, 'steps' => $steps];
        }

        // 2. Disable normal vhost + enable suspended vhost + reload apache
        $disableResult = $this->disableVhost($slug);
        $steps[] = ['step' => 'disable_vhost', 'success' => $disableResult['success'], 'message' => $disableResult['output']];

        $enableSuspended = sprintf(
            'sudo a2ensite %s && sudo systemctl reload apache2 2>&1',
            escapeshellarg($slug . '-suspended')
        );
        $enableResult = $this->executeCommand($enableSuspended);
        $steps[] = ['step' => 'enable_suspended_vhost', 'success' => $enableResult['success'], 'message' => $enableResult['output']];

        // 3. docker stop (best-effort — web access is already blocked by the redirect)
        $containerName = 'dsc-' . $slug;
        $stopCmd = sprintf('sudo docker stop -t 10 %s 2>&1', escapeshellarg($containerName));
        $stopResult = $this->executeCommand($stopCmd);
        $steps[] = ['step' => 'docker_stop', 'success' => $stopResult['success'], 'message' => $stopResult['output']];

        // Success if vhost swap succeeded (docker stop is best-effort)
        $vhostOk = $disableResult['success'] && $enableResult['success'];

        return ['success' => $vhostOk, 'steps' => $steps];
    }

    /**
     * Activate a suspended container: docker start + wait healthy + regenerate vhost + swap back.
     *
     * Ordered steps (must succeed before DB status is flipped to 'active'):
     *  1. docker start dsc-{slug}
     *  2. Wait for container healthy (up to 60s)
     *  3. Get fresh container IP (may have changed on dsc-net)
     *  4. Regenerate normal vhost with new IP + write
     *  5. Disable suspended vhost + enable normal vhost + reload apache
     *  6. Best-effort: re-apply branding
     *
     * @param string $slug Org slug
     * @param array  $org  Org row (for vhost generation)
     * @return array{success: bool, container_ip: string|null, steps: array<int, array>}
     */
    public function activateContainer(string $slug, array $org): array
    {
        $steps = [];
        $containerName = 'dsc-' . $slug;

        // 1. docker start
        $startCmd = sprintf('sudo docker start %s 2>&1', escapeshellarg($containerName));
        $startResult = $this->executeCommand($startCmd);
        $steps[] = ['step' => 'docker_start', 'success' => $startResult['success'], 'message' => $startResult['output']];
        if (!$startResult['success']) {
            return ['success' => false, 'container_ip' => null, 'steps' => $steps];
        }

        // 2. Wait for container healthy (shorter timeout for reactivation —
        //    the container already has its DB and code, just needs to boot)
        $healthy = $this->waitForContainerHealthy($slug, 60);
        $steps[] = ['step' => 'wait_healthy', 'success' => $healthy, 'message' => $healthy ? 'healthy' : 'timeout'];
        if (!$healthy) {
            return ['success' => false, 'container_ip' => null, 'steps' => $steps];
        }

        // 3. Get fresh container IP
        $ip = $this->getContainerIp($slug);
        $steps[] = ['step' => 'container_ip', 'success' => $ip !== null, 'message' => $ip ?? 'not found'];
        if ($ip === null) {
            return ['success' => false, 'container_ip' => null, 'steps' => $steps];
        }

        // 4. Regenerate normal vhost with new IP
        try {
            $vhost = $this->generateVhost($org, $ip);
            $written = $this->writeVhost($slug, $vhost);
            $steps[] = ['step' => 'vhost_regenerate', 'success' => $written, 'message' => $written ? 'written' : 'write failed'];
            if (!$written) {
                return ['success' => false, 'container_ip' => $ip, 'steps' => $steps];
            }
        } catch (\Throwable $e) {
            $steps[] = ['step' => 'vhost_regenerate', 'success' => false, 'message' => $e->getMessage()];
            return ['success' => false, 'container_ip' => $ip, 'steps' => $steps];
        }

        // 5. Disable suspended vhost + enable normal vhost + reload apache
        $disableSuspended = sprintf(
            'sudo a2dissite %s 2>&1',
            escapeshellarg($slug . '-suspended')
        );
        $disableResult = $this->executeCommand($disableSuspended);
        $steps[] = ['step' => 'disable_suspended_vhost', 'success' => $disableResult['success'], 'message' => $disableResult['output']];

        $enableResult = $this->enableVhost($slug);
        $steps[] = ['step' => 'enable_vhost', 'success' => $enableResult['success'], 'message' => $enableResult['output']];

        // 6. Best-effort: re-apply branding (logo may need refresh)
        $this->ensureBranding($slug);
        $steps[] = ['step' => 'branding', 'success' => true, 'message' => 'best-effort'];

        $vhostOk = $disableResult['success'] && $enableResult['success'];

        return ['success' => $vhostOk, 'container_ip' => $ip, 'steps' => $steps];
    }

    // =========================================================================
    // Command execution helpers
    // =========================================================================

    /**
     * Execute a shell command via proc_open, capturing stdout+stderr+exit code.
     *
     * @param string $cmd Shell command (already escaped)
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function executeCommand(string $cmd): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],  // stdin
            1 => ['pipe', 'w'],  // stdout
            2 => ['pipe', 'w'],  // stderr
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return ['success' => false, 'output' => 'Failed to execute command', 'exit_code' => -1];
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = (int)proc_close($proc);
        $output = $stdout . $stderr;

        // Log to a dedicated file (type 3) instead of Apache's error_log,
        // so successful commands don't appear in /var/log/apache2/*_error.log
        $logLine = sprintf('[%s] [Provisioning] exit=%d cmd=%s out=%s', date('Y-m-d H:i:s'), $exitCode, $cmd, substr($output, 0, 500));
        @error_log($logLine . "\n", 3, '/var/log/dsc-portal-provisioning.log');

        return [
            'success'   => $exitCode === 0,
            'output'    => trim($output),
            'exit_code' => $exitCode,
        ];
    }

    /**
     * Execute a shell command with stdin input.
     *
     * @param string $cmd    Shell command
     * @param string $stdin  Input to write to stdin
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function executeCommandWithInput(string $cmd, string $stdin): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return ['success' => false, 'output' => 'Failed to execute command', 'exit_code' => -1];
        }

        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = (int)proc_close($proc);

        return [
            'success'   => $exitCode === 0,
            'output'    => trim($stdout . $stderr),
            'exit_code' => $exitCode,
        ];
    }

    // =========================================================================
    // File helpers
    // =========================================================================

    /**
     * Write a file in the org's instance directory.
     *
     * @param string $slug    Org slug
     * @param string $filename Filename
     * @param string $content  File content
     * @return string Absolute path written
     */
    private function writeInstanceFile(string $slug, string $filename, string $content): string
    {
        $dir = $this->getInstancesDir() . '/' . $slug;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir . '/' . $filename;
        file_put_contents($path, $content);

        return $path;
    }

    // =========================================================================
    // Branding (Star Citizen org logo + favicon)
    // =========================================================================

    /**
     * Download org branding from the Star Citizen API and copy it into the
     * container's public/uploads/ directory.
     *
     * Best-effort: returns a result array with success=false on any failure,
     * but never throws — provisioning continues even if branding fails.
     *
     * Public so it can be called from restartContainer() to re-apply branding
     * if the container volume was recreated.
     *
     * @param string $slug Org slug
     * @return array{success: bool, message: string}
     */
    public function applyBranding(string $slug): array
    {
        $scService = new \App\Service\StarCitizenService();
        $branding = $scService->downloadAndPrepareBranding($slug);

        if ($branding['logo_path'] === null) {
            return ['success' => false, 'message' => 'No logo downloaded (API unavailable or no image)'];
        }

        $containerName = 'dsc-' . $slug;
        $results = [];

        // Ensure the uploads directory exists inside the container
        $mkdirCmd = sprintf(
            'sudo docker exec %s mkdir -p /var/www/html/public/uploads/org 2>&1',
            escapeshellarg($containerName)
        );
        $this->executeCommand($mkdirCmd);

        // Copy logo as org_logo_{slug}.png
        $logoRemotePath = '/var/www/html/public/uploads/org/org_logo_' . strtolower($slug) . '.png';
        $logoCopy = $this->copyFileToContainer($slug, $branding['logo_path'], $logoRemotePath);
        $results[] = 'logo:' . ($logoCopy['success'] ? 'ok' : 'fail');
        @unlink($branding['logo_path']);

        // Copy favicon.ico (if generated)
        if ($branding['favicon_path'] !== null) {
            $faviconRemotePath = '/var/www/html/public/favicon.ico';
            $favCopy = $this->copyFileToContainer($slug, $branding['favicon_path'], $faviconRemotePath);
            $results[] = 'favicon:' . ($favCopy['success'] ? 'ok' : 'fail');
            @unlink($branding['favicon_path']);
        }

        return [
            'success' => $logoCopy['success'],
            'message' => implode(', ', $results),
        ];
    }

    /**
     * Ensure the container has its branding (logo + favicon).
     *
     * Checks if the logo file exists inside the container; if missing,
     * re-downloads and copies it via applyBranding(). Best-effort: silently
     * ignores failures (API down, container stopped, etc.).
     *
     * Called from restartContainer() to recover branding after volume
     * recreation or if the initial provisioning branding step failed.
     *
     * @param string $slug Org slug
     */
    private function ensureBranding(string $slug): void
    {
        $containerName = 'dsc-' . $slug;
        $logoPath = '/var/www/html/public/uploads/org/org_logo_' . strtolower($slug) . '.png';

        // Check if the logo already exists in the container
        $checkCmd = sprintf(
            'sudo docker exec %s test -f %s 2>&1',
            escapeshellarg($containerName),
            escapeshellarg($logoPath)
        );
        $checkResult = $this->executeCommand($checkCmd);

        if ($checkResult['success']) {
            // Logo exists — nothing to do
            return;
        }

        // Logo missing — re-apply branding (best-effort, ignore failures)
        try {
            $this->applyBranding($slug);
        } catch (\Throwable $e) {
            error_log('ensureBranding failed for ' . $slug . ': ' . $e->getMessage());
        }
    }

    /**
     * Copy a file from the portal host into a running container via docker cp.
     *
     * Uses the proven pattern from ScwService: sudo docker cp + docker exec
     * chown/chmod. The web user already has passwordless sudo docker access.
     *
     * @param string $slug       Org slug (container name = dsc-{slug})
     * @param string $localPath  Local file path on the portal host
     * @param string $remotePath Destination path inside the container
     * @return array{success: bool, output: string}
     */
    private function copyFileToContainer(string $slug, string $localPath, string $remotePath): array
    {
        $containerName = 'dsc-' . $slug;

        // 1. docker cp <local> <container>:<remote>
        $copyCmd = sprintf(
            'sudo docker cp %s %s:%s 2>&1',
            escapeshellarg($localPath),
            escapeshellarg($containerName),
            escapeshellarg($remotePath)
        );
        $copyResult = $this->executeCommand($copyCmd);
        if (!$copyResult['success']) {
            return ['success' => false, 'output' => $copyResult['output']];
        }

        // 2. Fix ownership and permissions
        $chownCmd = sprintf(
            'sudo docker exec %s chown dsc:www-data %s 2>&1',
            escapeshellarg($containerName),
            escapeshellarg($remotePath)
        );
        $this->executeCommand($chownCmd);

        $chmodCmd = sprintf(
            'sudo docker exec %s chmod 664 %s 2>&1',
            escapeshellarg($containerName),
            escapeshellarg($remotePath)
        );
        $this->executeCommand($chmodCmd);

        return ['success' => true, 'output' => 'copied'];
    }

    // =========================================================================
    // DB credential caching (in-memory per request)
    // =========================================================================

    /** @var array<string, array{user: string, password: string, db: string}> */
    private array $dbCredCache = [];

    private function cacheDbCredentials(string $slug, string $user, string $password, string $db): void
    {
        $this->dbCredCache[$slug] = ['user' => $user, 'password' => $password, 'db' => $db];
    }

    /**
     * @return array{user: ?string, password: ?string, db: ?string}
     */
    private function getCachedDbCredentials(string $slug): array
    {
        return $this->dbCredCache[$slug] ?? ['user' => null, 'password' => null, 'db' => null];
    }

    // =========================================================================
    // Path helpers
    // =========================================================================

    private function getInstancesDir(): string
    {
        return $_ENV['INSTANCES_DIR'] ?? ($this->getProjectRoot() . '/instances');
    }

    private function getDockerDir(): string
    {
        return $this->getProjectRoot() . '/docker';
    }

    private function getProjectRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    // =========================================================================
    // Service resolution
    // =========================================================================

    private function orgService(): OrgService
    {
        return $this->orgService ??= new OrgService($this->db());
    }

    /**
     * Lazy-load the ScwService (avoids SCW DB dependency in tests).
     */
    private function scwService(): ScwService
    {
        return $this->scwService ??= new ScwService();
    }

    private function db(): Database
    {
        return $this->db ??= Database::getInstance();
    }
}