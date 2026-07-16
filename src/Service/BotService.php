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
     *
     * @return array{success: bool, output: string}
     */
    public function rebuild(): array
    {
        // 1. Build the image
        $buildCmd = sprintf(
            'sudo docker build -t %s -f %s %s 2>&1',
            escapeshellarg(self::IMAGE_NAME),
            escapeshellarg(self::DOCKERFILE_DIR . 'bot.Dockerfile'),
            escapeshellarg(self::DOCKERFILE_DIR)
        );
        $buildResult = $this->executeCommand($buildCmd);

        if (!$buildResult['success']) {
            return [
                'success' => false,
                'output'  => 'Build failed: ' . $buildResult['output'],
            ];
        }

        // 2. Recreate the container with the new image
        $upCmd = sprintf(
            'cd %s && sudo docker compose -f bot-compose.yml up -d --force-recreate 2>&1',
            escapeshellarg(dirname(self::COMPOSE_FILE))
        );
        $upResult = $this->executeCommand($upCmd);

        return [
            'success' => $upResult['success'],
            'output'  => $buildResult['output'] . "\n---\n" . $upResult['output'],
        ];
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