<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\OrgService;
use App\Service\ProvisioningService;

/**
 * Image Admin Controller — Base Docker image management (portal admin only).
 *
 * The base image (dsc-instance:base) is shared across ALL org containers.
 * This controller provides a global admin page for:
 *   - Viewing base image info (ID, created, size)
 *   - Rebuilding the base image (build-only, no container recreation)
 *   - Applying the new image to all active containers (bulk recreate)
 *
 * Per-org container actions (restart, reprovision, provision, deprovision)
 * remain on the org detail page (/org/{id}).
 *
 * Routes:
 *   GET  /admin/image                — Image dashboard
 *   POST /admin/image/rebuild        — Rebuild base image (build-only)
 *   GET  /admin/image/rebuild-status — Poll rebuild status (HTMX partial)
 *   POST /admin/image/apply          — Apply new image to all active containers
 *   GET  /admin/image/apply-status   — Poll apply status (HTMX partial)
 *   GET  /admin/image/logs           — View rebuild/apply logs (HTMX partial)
 */
class ImageAdminController extends Controller
{
    private ProvisioningService $provisioningService;
    private OrgService $orgService;

    public function __construct(ProvisioningService $provisioningService, OrgService $orgService)
    {
        $this->provisioningService = $provisioningService;
        $this->orgService = $orgService;
    }

    /**
     * GET /admin/image — Base image dashboard.
     */
    public function index(): void
    {
        $this->requirePortalAdmin();

        $imageInfo       = $this->provisioningService->getImageInfo();
        $imageExists     = $this->provisioningService->imageExists();
        $rebuildStatus   = $this->provisioningService->getBaseImageRebuildStatus();
        $applyStatus     = $this->provisioningService->getApplyStatus();

        // Count active orgs (containers that can be recreated)
        $allOrgs = $this->orgService->getAllOrgs();
        $activeSlugs = [];
        foreach ($allOrgs as $org) {
            if (($org['provisioning_state'] ?? '') === 'active' && ($org['status'] ?? '') === 'active') {
                $activeSlugs[] = $org['slug'];
            }
        }

        $this->render('admin/image', [
            'pageTitle'        => trans('admin_image.title'),
            'imageInfo'         => $imageInfo,
            'imageExists'       => $imageExists,
            'rebuildStatus'     => $rebuildStatus['status'],
            'rebuildLog'        => $rebuildStatus['log'],
            'applyStatus'       => $applyStatus['status'],
            'applyLog'          => $applyStatus['log'],
            'activeCount'       => count($activeSlugs),
            'activeSlugs'       => $activeSlugs,
        ]);
    }

    /**
     * POST /admin/image/rebuild — Rebuild the base Docker image (build-only).
     *
     * HTMX-aware: on success renders the polling status partial (which starts
     * polling). Otherwise, falls back to redirect + flash.
     */
    public function rebuild(): void
    {
        $this->requirePortalAdmin();

        $result = $this->provisioningService->rebuildBaseImage();

        if ($result['success']) {
            if ($this->isHtmx()) {
                $rebuildStatus = $this->provisioningService->getBaseImageRebuildStatus();
                $this->renderPartial('admin/_image_rebuild_status', [
                    'status' => $rebuildStatus['status'],
                    'log'    => $rebuildStatus['log'],
                ]);
                return;
            }
            $this->addFlash('success', trans('admin_image.rebuild_started'));
        } else {
            if ($this->isHtmx()) {
                $this->renderPartial('admin/_image_rebuild_status', [
                    'status' => 'failed',
                    'log'    => $result['output'],
                ]);
                return;
            }
            $this->addFlash('error', trans('admin_image.rebuild_failed', ['error' => $result['output']]));
            error_log('Base image rebuild failed: ' . $result['output']);
        }

        $this->redirect('/admin/image');
    }

    /**
     * GET /admin/image/rebuild-status — Poll base image rebuild status (HTMX partial).
     */
    public function rebuildStatus(): void
    {
        $this->requirePortalAdmin();

        $rebuildStatus = $this->provisioningService->getBaseImageRebuildStatus();

        $this->renderPartial('admin/_image_rebuild_status', [
            'status' => $rebuildStatus['status'],
            'log'    => $rebuildStatus['log'],
        ]);
    }

    /**
     * POST /admin/image/apply — Apply the current base image to all active containers.
     *
     * HTMX-aware: on success renders the polling status partial.
     */
    public function apply(): void
    {
        $this->requirePortalAdmin();

        // Get active org slugs
        $allOrgs = $this->orgService->getAllOrgs();
        $slugs = [];
        foreach ($allOrgs as $org) {
            if (($org['provisioning_state'] ?? '') === 'active' && ($org['status'] ?? '') === 'active') {
                $slugs[] = $org['slug'];
            }
        }

        if (empty($slugs)) {
            if ($this->isHtmx()) {
                $this->renderPartial('admin/_image_apply_status', [
                    'status' => 'failed',
                    'log'    => trans('admin_image.apply_no_active'),
                    'activeCount' => 0,
                ]);
                return;
            }
            $this->addFlash('error', trans('admin_image.apply_no_active'));
            $this->redirect('/admin/image');
        }

        $result = $this->provisioningService->applyImageToAll($slugs);

        if ($result['success']) {
            if ($this->isHtmx()) {
                $applyStatus = $this->provisioningService->getApplyStatus();
                $this->renderPartial('admin/_image_apply_status', [
                    'status'      => $applyStatus['status'],
                    'log'         => $applyStatus['log'],
                    'activeCount' => count($slugs),
                ]);
                return;
            }
            $this->addFlash('success', trans('admin_image.apply_started'));
        } else {
            if ($this->isHtmx()) {
                $this->renderPartial('admin/_image_apply_status', [
                    'status'      => 'failed',
                    'log'         => $result['output'],
                    'activeCount' => count($slugs),
                ]);
                return;
            }
            $this->addFlash('error', trans('admin_image.apply_failed', ['error' => $result['output']]));
            error_log('Apply to all failed: ' . $result['output']);
        }

        $this->redirect('/admin/image');
    }

    /**
     * GET /admin/image/apply-status — Poll apply-to-all status (HTMX partial).
     */
    public function applyStatus(): void
    {
        $this->requirePortalAdmin();

        $applyStatus = $this->provisioningService->getApplyStatus();

        // Count active orgs for the partial
        $allOrgs = $this->orgService->getAllOrgs();
        $activeCount = 0;
        foreach ($allOrgs as $org) {
            if (($org['provisioning_state'] ?? '') === 'active' && ($org['status'] ?? '') === 'active') {
                $activeCount++;
            }
        }

        $this->renderPartial('admin/_image_apply_status', [
            'status'      => $applyStatus['status'],
            'log'         => $applyStatus['log'],
            'activeCount' => $activeCount,
        ]);
    }

    /**
     * GET /admin/image/logs — View rebuild or apply logs (HTMX partial).
     *
     * Query param `type` = 'rebuild' (default) or 'apply'.
     * Query param `lines` = number of lines to tail (default 100, max 500).
     */
    public function logs(): void
    {
        $this->requirePortalAdmin();

        $lines = $this->getQueryInt('lines', 100);
        $type  = $this->getQuery('type', 'rebuild');

        if ($type === 'apply') {
            $result = $this->provisioningService->getApplyLog($lines);
        } else {
            $result = $this->provisioningService->getBaseImageRebuildLog($lines);
        }

        $this->renderPartial('admin/_logs', [
            'logs'    => $result['output'],
            'success' => $result['success'],
            'error'   => null,
        ]);
    }

    // =========================================================================
    // Authorization
    // =========================================================================

    /**
     * Require portal admin — redirect with flash if not.
     */
    private function requirePortalAdmin(): void
    {
        if (!isset($_SESSION['portal_admin'])) {
            $this->addFlash('error', trans('api.errors.unauthorized'));
            $this->redirect('/orgs');
        }
    }
}