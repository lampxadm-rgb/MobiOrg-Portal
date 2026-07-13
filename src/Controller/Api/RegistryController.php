<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Core\Controller;
use App\Service\OrgService;
use App\Service\RegistryService;
use App\Service\SsoService;

/**
 * Registry Controller — Bot API endpoints for guild routing config.
 *
 * Auth: X-REGISTRY-KEY header + localhost check (handled by
 * Middleware::requireRegistryKey() in the router before dispatch).
 *
 * These endpoints are consumed by the single multi-guild bot to read the
 * routing table (guild_id → instance) and to push per-guild config updates
 * (channel IDs, role IDs, verification role) back to the portal.
 *
 * Also handles SSO token consumption: containers call
 * POST /api/registry/sso/consume to validate a one-time SSO token created
 * by the portal after Discord OAuth.
 */
class RegistryController extends Controller
{
    private RegistryService $registryService;
    private SsoService $ssoService;
    private OrgService $orgService;

    public function __construct(RegistryService $registryService)
    {
        $this->registryService = $registryService;
        $this->ssoService = new SsoService();
        $this->orgService = new OrgService();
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

    /**
     * POST /api/registry/sso/consume — Consume a one-time SSO token.
     *
     * Called by container sites after receiving the SSO token via the
     * auto-submitting POST form from the portal.
     *
     * Auth (3 layers):
     *   - X-REGISTRY-KEY header (Middleware::requireRegistryKey — checked in router)
     *   - Per-org bot_secret (body) validated against orgs table (Layer 3)
     *   - Token's org_slug must match request's org_slug (Layer 2, in SsoService)
     *
     * Request body (JSON): { token, org_slug, bot_secret }
     * Response: { success: true, discord_id, username, global_name, avatar, discriminator, return_to }
     */
    public function consumeSsoToken(): void
    {
        $rawBody = file_get_contents('php://input');
        $payload = json_decode($rawBody, true);

        if (!is_array($payload)) {
            $this->jsonResponse(['success' => false, 'error' => trans('api.errors.invalid_json')], 400);
        }

        $token    = (string)($payload['token'] ?? '');
        $orgSlug  = (string)($payload['org_slug'] ?? '');
        $botSecret = (string)($payload['bot_secret'] ?? '');

        if ($token === '' || $orgSlug === '' || $botSecret === '') {
            $this->jsonResponse(['success' => false, 'error' => trans('sso.errors.missing_params')], 400);
        }

        // Layer 3: validate per-org bot_secret
        $org = $this->orgService->getOrgBySlug($orgSlug);
        if ($org === null) {
            $this->jsonResponse(['success' => false, 'error' => trans('sso.errors.org_not_found')], 404);
        }

        $storedSecret = (string)($org['bot_secret'] ?? '');
        if ($storedSecret === '' || !hash_equals($storedSecret, $botSecret)) {
            $this->jsonResponse(['success' => false, 'error' => trans('sso.errors.invalid_secret')], 401);
        }

        // Layer 2: consume token (validates org_slug match + expiry + one-time use)
        $data = $this->ssoService->consumeToken($token, $orgSlug);

        if ($data === null) {
            $this->jsonResponse(['success' => false, 'error' => trans('sso.errors.token_invalid')], 401);
        }

        $this->jsonResponse([
            'success'      => true,
            'discord_id'   => $data['discord_id'],
            'username'     => $data['username'],
            'global_name'  => $data['global_name'],
            'avatar'       => $data['avatar'],
            'discriminator'=> $data['discriminator'],
            'return_to'    => $data['return_to'],
        ]);
    }
}