<?php

declare(strict_types=1);

namespace App\Service;

/**
 * BotService — Manages the production bot Docker container.
 *
 * The production bot is a single multi-guild Discord bot running in its own
 * Docker container (dsc-bot) on the dsc-net network. It serves all orgs by
 * reading the routing table from the portal's Registry API.
 *
 * This service provides:
 *   - Status inspection (running, health, IP, uptime)
 *   - Start / stop / restart
 *   - Log retrieval (tail)
 *   - Image rebuild (git pull + rebuild dsc-bot:latest)
 *
 * All Docker commands require sudo (configured in sudoers.d/dsc-portal).
 */
class BotService
{
    private const CONTAINER_NAME = 'dsc-bot';
    private const COMPOSE_FILE = '/var/www/dsc_new/portal/docker/bot-compose.yml';
    private const IMAGE_NAME = 'dsc-bot:latest';
    private const DOCKERFILE_DIR = '/var/www/dsc_new/portal/docker/';

    /**
     * Get the bot container status.
     *
     * @return array{
     *   running: bool,
     *   healthy: bool|null,
     *   ip: string|null,
     *   status: string,
     *   uptime: string,
     *   image: string,
     *   error: string|null
     * }
     */
    public function getStatus(): array
    {
        $result = $this->executeCommand(
            sprintf(
                'sudo docker inspect --format=%s %s 2>&1',
                escapeshellarg('{{.State.Running}}|{{.State.Health.Status}}|{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}|{{.State.Status}}|{{.State.StartedAt}}|{{.Config.Image}}'),
                escapeshellarg(self::CONTAINER_NAME)
            )
        );

        if (!$result['success']) {
            return [
                'running' => false,
                'healthy' => null,
                'ip'      => null,
                'status'  => 'not_found',
                'uptime'  => '',
                'image'   => '',
                'error'   => trim($result['output']) ?: null,
            ];
        }

        $parts = explode('|', $result['output']);
        $running = ($parts[0] ?? '') === 'true';
        $healthStatus = $parts[1] ?? '';
        $ip = $parts[2] ?? '';
        $status = $parts[3] ?? '';
        $startedAt = $parts[4] ?? '';
        $image = $parts[5] ?? '';

        // Map health status: "healthy" → true, "unhealthy" → false, "" → null (no healthcheck)
        $healthy = match ($healthStatus) {
            'healthy' => true,
            'unhealthy' => false,
            '', '<nil>', 'starting' => null,
            default => null,
        };

        // Compute human-readable uptime
        $uptime = '';
        if ($running && $startedAt !== '') {
            $uptime = $this->computeUptime($startedAt);
        }

        return [
            'running' => $running,
            'healthy' => $healthy,
            'ip'      => $ip !== '' ? $ip : null,
            'status'  => $status,
            'uptime'  => $uptime,
            'image'   => $image,
            'error'   => null,
        ];
    }

    /**
     * Start the bot container (docker compose up -d).
     *
     * @return array{success: bool, output: string}
     */
    public function start(): array
    {
        $cmd = sprintf(
            'cd %s && sudo docker compose -f bot-compose.yml up -d 2>&1',
            escapeshellarg(dirname(self::COMPOSE_FILE))
        );
        $result = $this->executeCommand($cmd);

        return [
            'success' => $result['success'],
            'output'  => $result['output'],
        ];
    }

    /**
     * Stop the bot container (docker compose down).
     *
     * @return array{success: bool, output: string}
     */
    public function stop(): array
    {
        $cmd = sprintf(
            'cd %s && sudo docker compose -f bot-compose.yml down 2>&1',
            escapeshellarg(dirname(self::COMPOSE_FILE))
        );
        $result = $this->executeCommand($cmd);

        return [
            'success' => $result['success'],
            'output'  => $result['output'],
        ];
    }

    /**
     * Restart the bot container (docker compose restart or down+up).
     *
     * @return array{success: bool, output: string}
     */
    public function restart(): array
    {
        // Use docker restart directly (faster than compose down+up)
        $cmd = sprintf('sudo docker restart %s 2>&1', escapeshellarg(self::CONTAINER_NAME));
        $result = $this->executeCommand($cmd);

        return [
            'success' => $result['success'],
            'output'  => $result['output'],
        ];
    }

    /**
     * Get the bot container logs (tail).
     *
     * @param int $lines Number of lines to tail (default 100, max 500)
     * @return array{success: bool, output: string}
     */
    public function getLogs(int $lines = 100): array
    {
        $lines = max(1, min($lines, 500));
        $cmd = sprintf(
            'sudo docker logs --tail %d %s 2>&1',
            $lines,
            escapeshellarg(self::CONTAINER_NAME)
        );
        $result = $this->executeCommand($cmd);

        return [
            'success' => $result['success'],
            'output'  => $result['output'],
        ];
    }

    /**
     * Rebuild the bot Docker image (git pull is handled by entrypoint on restart).
     *
     * Rebuilds dsc-bot:latest from the Dockerfile, then recreates the container.
     * Runs asynchronously in the background via nohup to avoid blocking PHP-FPM
     * workers. Output is logged to /tmp/dsc-bot-rebuild.log.
     * Status is tracked in /tmp/dsc-bot-rebuild.status.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function rebuild(): array
    {
        $dockerDir  = self::DOCKERFILE_DIR;
        $composeDir = dirname(self::COMPOSE_FILE);
        $logFile    = '/tmp/dsc-bot-rebuild.log';
        $statusFile = '/tmp/dsc-bot-rebuild.status';
        $pidFile    = '/tmp/dsc-bot-rebuild.pid';
        $scriptFile = '/tmp/dsc-bot-rebuild.sh';
        $buildLock  = '/tmp/dsc-build.lock';

        // Clear any residual status from a previous rebuild so that the
        // immediate getRebuildStatus() read in the controller (right after
        // this method returns) cannot observe a stale 'success'/'failed'
        // before the background script writes 'running'.
        $this->clearRebuildStatus();

        // Lock guard: reject if a rebuild is already in progress
        $currentStatus = $this->getRebuildStatus();
        if ($currentStatus['status'] === 'running') {
            return [
                'success'   => false,
                'output'    => trans('bot.rebuild_already_running'),
                'exit_code' => 1,
            ];
        }

        // Write a small script that runs build + recreate in the background.
        // flock serializes docker build across orgs/bot (BuildKit single-connection).
        // timeout 600 prevents a stuck build from holding the lock forever.
        // docker builder prune clears stale BuildKit frontend cache (safety net).
        $script = <<<BASH
#!/bin/bash
echo "running" > "{$statusFile}"
echo \$\$ > "{$pidFile}"
echo "=== Bot rebuild started at \$(date) ===" > "{$logFile}"
echo "" >> "{$logFile}"

(
    flock -w 600 9 || { echo "failed" > "{$statusFile}"; exit 1; }

    echo "--- Step 0: docker builder prune (frontend cache safety net) ---" >> "{$logFile}"
    sudo docker builder prune -a --filter type=frontend --force >> "{$logFile}" 2>&1
    echo "" >> "{$logFile}"

    echo "--- Step 1: docker build ---" >> "{$logFile}"
    timeout 600 sudo docker build -t dsc-bot:latest -f {$dockerDir}bot.Dockerfile {$dockerDir} >> "{$logFile}" 2>&1
    BUILD_EXIT=\$?
    echo "" >> "{$logFile}"

    echo "--- Step 2: docker compose up --force-recreate ---" >> "{$logFile}"
    cd {$composeDir} && sudo docker compose -f bot-compose.yml up -d --force-recreate >> "{$logFile}" 2>&1
    COMPOSE_EXIT=\$?
    echo "" >> "{$logFile}"

    echo "=== Bot rebuild finished at \$(date) (build_exit=\$BUILD_EXIT, compose_exit=\$COMPOSE_EXIT) ===" >> "{$logFile}"
    if [ \$BUILD_EXIT -eq 0 ] && [ \$COMPOSE_EXIT -eq 0 ]; then
        echo "success" > "{$statusFile}"
    else
        echo "failed" > "{$statusFile}"
    fi
) 9>"{$buildLock}"
BASH;

        file_put_contents($scriptFile, $script);
        chmod($scriptFile, 0755);

        // Pre-write the status synchronously BEFORE launching the background
        // script. This eliminates the race where the controller's immediate
        // getRebuildStatus() read could return 'none' (or a stale terminal
        // state) before the bash script's first `echo "running"` ran. The
        // script will overwrite both files with the real bash PID ($$)
        // almost immediately, which is more accurate for the stale-PID check.
        file_put_contents($statusFile, "running\n");
        file_put_contents($pidFile, getmypid() . "\n");

        // Launch in background with nohup — detaches from PHP process
        $cmd = sprintf('nohup %s > /dev/null 2>&1 &', escapeshellarg($scriptFile));
        $this->executeCommand($cmd);

        return [
            'success'   => true, // means "started successfully", not "build completed"
            'output'    => "Bot rebuild started in background. Log: {$logFile}",
            'exit_code' => 0,
        ];
    }

    /**
     * Read the bot rebuild status.
     *
     * Checks /tmp/dsc-bot-rebuild.status and the PID file. If the status
     * is "running" but the PID process is no longer alive (stale), the status
     * is treated as "failed" and the status file is updated.
     *
     * @return array{status: string, log: string}
     */
    public function getRebuildStatus(): array
    {
        $statusFile = '/tmp/dsc-bot-rebuild.status';
        $pidFile    = '/tmp/dsc-bot-rebuild.pid';
        $logFile    = '/tmp/dsc-bot-rebuild.log';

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
     * Read the bot rebuild log file (used by the logs tab).
     *
     * @param int $lines Number of lines to tail (default 100, max 500)
     * @return array{success: bool, output: string}
     */
    public function getRebuildLog(int $lines = 100): array
    {
        $lines = max(1, min($lines, 500));
        $logFile = '/tmp/dsc-bot-rebuild.log';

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
     * Clear bot rebuild status files (cleanup after completion).
     *
     * @return void
     */
    public function clearRebuildStatus(): void
    {
        $files = [
            '/tmp/dsc-bot-rebuild.status',
            '/tmp/dsc-bot-rebuild.log',
            '/tmp/dsc-bot-rebuild.pid',
            '/tmp/dsc-bot-rebuild.sh',
        ];
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Check if the bot container image exists.
     *
     * @return bool
     */
    public function imageExists(): bool
    {
        $cmd = sprintf('sudo docker image inspect %s >/dev/null 2>&1', escapeshellarg(self::IMAGE_NAME));
        $result = $this->executeCommand($cmd);
        return $result['success'];
    }

    /**
     * Ask the bot to immediately reload its routing table from the portal registry.
     *
     * Calls the bot's POST /portal/reload-routing endpoint (X-PORTAL-SECRET auth),
     * which triggers an immediate refresh_routing() — re-pulling the routing_cache
     * view from the portal DB. This makes suspend/activate take effect immediately
     * instead of waiting for the bot's periodic 300s refresh cycle.
     *
     * Best-effort: if the bot is unreachable, the periodic refresh will still
     * pick up the change within ~5 minutes.
     *
     * @return array{success: bool, output: string}
     */
    public function reloadRouting(): array
    {
        $status = $this->getStatus();
        if (!$status['running'] || empty($status['ip'])) {
            return ['success' => false, 'output' => 'Bot container not running'];
        }

        $secret = $_ENV['PORTAL_BOT_SECRET'] ?? '';
        if ($secret === '') {
            return ['success' => false, 'output' => 'PORTAL_BOT_SECRET not configured'];
        }

        $url = 'http://' . $status['ip'] . ':8081/portal/reload-routing';

        $ch = curl_init($url);
        if ($ch === false) {
            return ['success' => false, 'output' => 'curl_init failed'];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-PORTAL-SECRET: ' . $secret],
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FAILONERROR    => false,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return ['success' => false, 'output' => 'HTTP ' . $httpCode . ': ' . ($response ?: 'no response')];
        }

        return ['success' => true, 'output' => (string)$response];
    }

    /**
     * Check whether the bot is present in a specific Discord guild.
     *
     * Calls the bot's /portal/status endpoint (X-PORTAL-SECRET auth) to get
     * the list of guilds the bot is currently in, then checks if $guildId
     * is among them. Uses the container IP from getStatus() (docker inspect).
     *
     * @param int $guildId Discord guild ID to check
     * @return array{present: bool, reachable: bool, ready: bool}
     */
    public function getGuildPresence(int $guildId): array
    {
        $notReachable = ['present' => false, 'reachable' => false, 'ready' => false];

        $status = $this->getStatus();
        if (!$status['running'] || empty($status['ip'])) {
            return $notReachable;
        }

        $secret = $_ENV['PORTAL_BOT_SECRET'] ?? '';
        if ($secret === '') {
            return $notReachable;
        }

        $url = 'http://' . $status['ip'] . ':8081/portal/status';

        $ch = curl_init($url);
        if ($ch === false) {
            return $notReachable;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-PORTAL-SECRET: ' . $secret],
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FAILONERROR    => false,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return $notReachable;
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            return $notReachable;
        }

        $ready = (bool)($data['ready'] ?? false);
        $guilds = $data['guilds'] ?? [];
        if (!is_array($guilds)) {
            $guilds = [];
        }

        $present = false;
        foreach ($guilds as $guild) {
            if ((string)($guild['guild_id'] ?? '') === (string)$guildId) {
                $present = true;
                break;
            }
        }

        return [
            'present'   => $present,
            'reachable' => true,
            'ready'     => $ready,
        ];
    }

    /**
     * Fetch a single Discord guild member from the bot (portal auth).
     *
     * Calls the bot's `GET /portal/members/{guild_id}/{user_id}` endpoint
     * with the global `X-PORTAL-SECRET` header (NOT the org's `X-BOT-SECRET`).
     * The bot verifies the shared portal secret, resolves the guild via
     * `routing_manager.get(guild_id)` from the path parameter, and returns
     * the member info including `is_owner` and `is_admin` booleans.
     *
     * Why not `/members/{user_id}`? That endpoint uses `X-BOT-SECRET` plus
     * an IP check vs `guild_config.internal_host` (the org container's IP,
     * e.g. `172.18.0.2`). The portal app has a different IP on `dsc-net`
     * (`172.18.0.1`), so the IP check would 403. The portal-authed endpoint
     * bypasses the IP check — the `X-PORTAL-SECRET` is a shared cross-guild
     * secret known only to the portal and bot.
     *
     * Used by OrgController::addAdmin() to verify that a target Discord user
     * is actually an owner/admin of the org's Discord guild before granting
     * them portal org_admin privileges.
     *
     * @param int $orgId      Org ID (used to fetch the org's discord_guild_id)
     * @param int $discordId  Discord user ID to look up
     * @return array|null Member data ({id, name, display_name, is_owner, is_admin, ...})
     *                    or null if the bot is unreachable, the portal secret
     *                    is missing, the org has no discord_guild_id, the member
     *                    is not in the guild, or the request fails.
     */
    public function getGuildMember(int $orgId, int $discordId): ?array
    {
        $org = $this->orgServiceById($orgId);
        if ($org === null) {
            return null;
        }

        $guildId = $org['discord_guild_id'] ?? null;
        if ($guildId === null || $guildId === '') {
            return null;
        }

        $portalSecret = $_ENV['PORTAL_BOT_SECRET'] ?? '';
        if ($portalSecret === '') {
            return null;
        }

        $status = $this->getStatus();
        if (!$status['running'] || empty($status['ip'])) {
            return null;
        }

        $url = 'http://' . $status['ip'] . ':8081/portal/members/' . (int)$guildId . '/' . (int)$discordId;

        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-PORTAL-SECRET: ' . $portalSecret],
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FAILONERROR    => false,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return null;
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            return null;
        }

        return $data;
    }

    /**
     * Search a Discord guild's member list for a name (portal auth).
     *
     * Calls the bot's `GET /portal/members/{guild_id}` endpoint (returns ALL
     * members of the guild) with the global `X-PORTAL-SECRET` header (NOT the
     * org's `X-BOT-SECRET`), then filters client-side for members whose `name`
     * or `display_name` matches the query (case-insensitive exact match).
     * Used by OrgController::addAdmin() to resolve a textual Discord name to a
     * discord_id before verifying owner/admin status.
     *
     * Why not `/members`? Same reason as getGuildMember(): the org-authed
     * endpoint requires `X-BOT-SECRET` + IP check vs `guild_config.internal_host`,
     * and the portal app's IP (`172.18.0.1`) doesn't match the org container's
     * IP — so the IP check would 403. The portal-authed endpoint bypasses the
     * IP check using the shared `X-PORTAL-SECRET`. The bot resolves the guild
     * via `routing_manager.get(guild_id)` from the path parameter.
     *
     * Note: this downloads the full member list on each call. Guilds can be
     * large; consider caching if used heavily. For occasional admin
     * operations the cost is acceptable.
     *
     * @param int    $orgId Org ID (used to fetch the org's discord_guild_id)
     * @param string $query Name to search (exact, case-insensitive)
     * @return array<int, array{discord_id: int, name: string, display_name: string, is_owner: bool, is_admin: bool}>
     *               Matching members (may be empty). Empty array also on
     *               unreachable bot / missing portal secret / no guild linked.
     */
    public function searchGuildMembers(int $orgId, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $org = $this->orgServiceById($orgId);
        if ($org === null) {
            return [];
        }

        $guildId = $org['discord_guild_id'] ?? null;
        if ($guildId === null || $guildId === '') {
            return [];
        }

        $portalSecret = $_ENV['PORTAL_BOT_SECRET'] ?? '';
        if ($portalSecret === '') {
            return [];
        }

        $status = $this->getStatus();
        if (!$status['running'] || empty($status['ip'])) {
            return [];
        }

        $url = 'http://' . $status['ip'] . ':8081/portal/members/' . (int)$guildId;

        $ch = curl_init($url);
        if ($ch === false) {
            return [];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-PORTAL-SECRET: ' . $portalSecret],
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FAILONERROR    => false,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return [];
        }

        $members = json_decode($response, true);
        if (!is_array($members)) {
            return [];
        }

        $queryLower = mb_strtolower($query);
        $matches = [];
        foreach ($members as $member) {
            if (!is_array($member)) {
                continue;
            }
            $name = (string)($member['name'] ?? '');
            $displayName = (string)($member['display_name'] ?? '');
            if ($name === '' && $displayName === '') {
                continue;
            }
            $nameMatch = $name !== '' && mb_strtolower($name) === $queryLower;
            $displayMatch = $displayName !== '' && mb_strtolower($displayName) === $queryLower;
            if (!$nameMatch && !$displayMatch) {
                continue;
            }
            $matches[] = [
                'discord_id'   => (int)($member['id'] ?? 0),
                'name'         => $name,
                'display_name' => $displayName,
                'is_owner'     => (bool)($member['is_owner'] ?? false),
                'is_admin'     => (bool)($member['is_admin'] ?? false),
            ];
        }

        return $matches;
    }

    /**
     * Lazy-load an OrgService and fetch an org by ID.
     *
     * BotService historically had no per-org context (it only used the global
     * PORTAL_BOT_SECRET). The member-lookup methods need the org's
     * discord_guild_id (to build the portal-authed bot URL path), so this
     * helper fetches the org row on demand without making OrgService a
     * constructor dependency (keeps the service usable in tests / bot-only
     * contexts).
     *
     * @return array|null
     */
    private function orgServiceById(int $orgId): ?array
    {
        return (new OrgService())->getOrgById($orgId);
    }

    /**
     * Compute human-readable uptime from a Docker ISO timestamp.
     *
     * @param string $startedAt ISO 8601 timestamp (e.g. "2026-07-10T12:30:00.123456789Z")
     * @return string Human-readable uptime (e.g. "2h 15m")
     */
    private function computeUptime(string $startedAt): string
    {
        $start = strtotime($startedAt);
        if ($start === false) {
            return '';
        }

        $diff = time() - $start;
        if ($diff < 0) {
            return '';
        }

        $days = (int)floor($diff / 86400);
        $hours = (int)floor(($diff % 86400) / 3600);
        $minutes = (int)floor(($diff % 3600) / 60);

        if ($days > 0) {
            return $days . 'd ' . $hours . 'h';
        }
        if ($hours > 0) {
            return $hours . 'h ' . $minutes . 'm';
        }
        return $minutes . 'm';
    }

    /**
     * Execute a shell command via proc_open, capturing stdout+stderr+exit code.
     *
     * @param string $cmd Shell command (already escaped)
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function executeCommand(string $cmd): array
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

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = (int)proc_close($proc);
        $output = $stdout . $stderr;

        // Log to a dedicated file (type 3) instead of Apache's error_log,
        // so successful commands don't appear in /var/log/apache2/*_error.log
        $logLine = sprintf('[%s] [BotService] exit=%d cmd=%s out=%s', date('Y-m-d H:i:s'), $exitCode, $cmd, substr($output, 0, 500));
        @error_log($logLine . "\n", 3, '/var/log/dsc-portal-bot.log');

        return [
            'success'   => $exitCode === 0,
            'output'    => trim($output),
            'exit_code' => $exitCode,
        ];
    }
}