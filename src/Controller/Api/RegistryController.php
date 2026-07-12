<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Core\Controller;
use App\Service\RegistryService;

/**
 * Registry Controller — Bot API endpoints for guild routing config.
 *
 * Auth: X-REGISTRY-KEY header + localhost check (handled by
 * Middleware::requireRegistryKey() in the router before dispatch).
 *
 * These endpoints are consumed by the single multi-guild bot to read the
 * routing table (guild_id → instance) and to push per-guild config updates
 * (channel IDs, role IDs, verification role) back to the portal.
 */
class RegistryController extends Controller
{
    private RegistryService $registryService;

    public function __construct(RegistryService $registryService)
    {
        $this->registryService = $registryService;
    }

    /**
     * GET /api/registry/routing — Full routing dict for the bot.
     *
     * Returns {guild_id → {slug, site_url, bot_secret, config}} for all
     * active + fully-provisioned orgs.
     */
    public function routing(): void
    {
        $table = $this->registryService->getRoutingTable();
        $this->jsonResponse($table);
    }

    /**
     * GET /api/registry/org/{guild_id} — Config for a single org.
     */
    public function getOrg(string $guildId): void
    {
        if (!$this->isValidGuildId($guildId)) {
            $this->jsonResponse(
                ['error' => trans('api.errors.invalid_guild_id')],
                400
            );
        }

        $org = $this->registryService->getOrgByGuildId((int)$guildId);
        if ($org === null) {
            $this->jsonResponse(
                ['error' => trans('api.errors.org_not_found')],
                404
            );
        }

        $this->jsonResponse($org);
    }

    /**
     * POST /api/registry/org/{guild_id}/config — Update per-guild config.
     *
     * The request body is JSON (not form-encoded). The new config is
     * deep-merged with the existing config (keys not present are preserved).
     */
    public function updateConfig(string $guildId): void
    {
        if (!$this->isValidGuildId($guildId)) {
            $this->jsonResponse(
                ['error' => trans('api.errors.invalid_guild_id')],
                400
            );
        }

        $rawBody = file_get_contents('php://input');
        $newConfig = json_decode($rawBody, true);

        if (!is_array($newConfig)) {
            $this->jsonResponse(
                ['error' => trans('api.errors.invalid_json')],
                400
            );
        }

        $mergedConfig = $this->registryService->updateOrgConfig((int)$guildId, $newConfig);
        if ($mergedConfig === null) {
            $this->jsonResponse(
                ['error' => trans('api.errors.org_not_found')],
                404
            );
        }

        $this->jsonResponse([
            'success'  => true,
            'guild_id' => $guildId,
            'config'  => $mergedConfig,
        ]);
    }

    /**
     * Validate that the guild ID is a positive integer string.
     */
    private function isValidGuildId(string $guildId): bool
    {
        return $guildId !== '' && ctype_digit($guildId);
    }
}