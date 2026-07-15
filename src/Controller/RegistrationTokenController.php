<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\OrgService;
use App\Service\RegistrationTokenService;

/**
 * RegistrationTokenController — admin-only token management UI.
 *
 * Portal admins can generate, view, and delete registration tokens.
 * Tokens are bound to a Discord guild_id and have an expiry.
 * There is no status column — active vs expired is derived from expires_at.
 */
class RegistrationTokenController extends Controller
{
    private RegistrationTokenService $tokenService;
    private OrgService $orgService;

    public function __construct()
    {
        $this->tokenService = new RegistrationTokenService();
        $this->orgService   = new OrgService();
    }

    /**
     * GET /admin/tokens — Token management page (list + generator form).
     */
    public function index(): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        if (!$this->isPortalAdmin()) {
            $this->addFlash('error', trans('api.errors.unauthorized'));
            $this->redirect('/orgs');
        }

        $activeTokens  = $this->tokenService->getActiveTokens();
        $expiredTokens = $this->tokenService->getExpiredTokens();

        $this->render('admin/tokens', [
            'pageTitle'     => trans('tokens.title'),
            'activeTokens'  => $activeTokens,
            'expiredTokens' => $expiredTokens,
        ]);
    }

    /**
     * POST /admin/tokens/generate — Generate a new token.
     */
    public function generate(): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        if (!$this->isPortalAdmin()) {
            $this->addFlash('error', trans('api.errors.unauthorized'));
            $this->redirect('/orgs');
        }

        $guildId       = $this->getInt('guild_id', 0);
        $durationHours = $this->getInt('duration_hours', 0);
        $notes         = $this->getPostString('notes');

        if ($guildId <= 0) {
            $this->addFlash('error', trans('tokens.errors.invalid_guild_id'));
            $this->redirect('/admin/tokens');
        }

        // Check if this guild is already registered as an org
        if ($this->orgService->guildIdExists($guildId)) {
            $this->addFlash('error', trans('tokens.errors.guild_already_registered'));
            $this->redirect('/admin/tokens');
        }

        if ($durationHours <= 0) {
            $this->addFlash('error', trans('tokens.errors.invalid_duration'));
            $this->redirect('/admin/tokens');
        }

        $adminId = (int)($_SESSION['portal_admin']['id'] ?? 0);
        if ($adminId <= 0) {
            $this->addFlash('error', trans('api.errors.unauthorized'));
            $this->redirect('/admin/tokens');
        }

        try {
            $result = $this->tokenService->generateToken($guildId, $durationHours, $adminId, $notes);
            $this->addFlash('success', trans('tokens.token_created', ['token' => $result['token']]));
        } catch (\Throwable $e) {
            error_log('Token generation failed: ' . $e->getMessage());
            $this->addFlash('error', trans('tokens.errors.generate_failed'));
        }

        $this->redirect('/admin/tokens');
    }

    /**
     * POST /admin/tokens/{id}/delete — Delete a token (physical DELETE).
     */
    public function delete(int $tokenId): void
    {
        if (!$this->isAuthenticated()) {
            $this->redirect('/login');
        }

        if (!$this->isPortalAdmin()) {
            $this->addFlash('error', trans('api.errors.unauthorized'));
            $this->redirect('/orgs');
        }

        if ($tokenId <= 0) {
            $this->addFlash('error', trans('tokens.errors.invalid_token_id'));
            $this->redirect('/admin/tokens');
        }

        $deleted = $this->tokenService->deleteToken($tokenId);

        if ($deleted) {
            $this->addFlash('success', trans('tokens.deleted_success'));
        } else {
            $this->addFlash('error', trans('tokens.errors.not_found'));
        }

        $this->redirect('/admin/tokens');
    }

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
}