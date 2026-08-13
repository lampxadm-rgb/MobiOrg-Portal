<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\ScwService;
use App\Service\OrgService;

/**
 * ScwAdminController — Portal admin UI for Star Citizen data management.
 *
 * Routes:
 *   GET  /admin/scw           — config page (stats + sync buttons + propagation)
 *   POST /admin/scw/sync       — sync single endpoint (JSON)
 *   POST /admin/scw/sync-all   — sync all endpoints (JSON)
 *   POST /admin/scw/propagate  — propagate to all active containers (JSON)
 *   GET  /admin/scw/status     — HTMX partial with stats
 */
class ScwAdminController extends Controller
{
    private ScwService $scwService;
    private OrgService $orgService;

    public function __construct()
    {
        $this->scwService = new ScwService();
        $this->orgService = new OrgService();
    }

    /**
     * GET /admin/scw — Star Citizen data config page.
     */
    public function index(): void
    {
        $stats = $this->scwService->getSystemStats();
        $itemTypes = $this->scwService->getItemTypes();
        $orgs = $this->orgService->getAllOrgs();

        $activeOrgs = array_filter($orgs, function ($o) {
            if (($o['status'] ?? '') !== 'active') {
                return false;
            }
            if (($o['provisioning_state'] ?? '') !== 'active') {
                return false;
            }
            $config = json_decode($o['config'] ?? '{}', true);
            return empty($config['is_static'] ?? false);
        });

        $this->render('admin/scw_config', [
            'pageTitle' => trans('admin_scw.title'),
            'stats' => $stats,
            'itemTypes' => $itemTypes,
            'activeOrgs' => $activeOrgs,
            'lastSyncInfo' => $this->scwService->getLastSyncInfo(),
        ]);
    }

    /**
     * POST /admin/scw/sync — Sync a single endpoint from the wiki API.
     * Returns JSON.
     */
    public function sync(): void
    {
        @set_time_limit(300);

        $endpointKey = $this->getPost('endpoint', '');

        try {
            $result = $this->scwService->syncEndpoint($endpointKey);
            $this->jsonResponse(['success' => true, 'message' => $result['message']]);
        } catch (\Exception $e) {
            $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * POST /admin/scw/sync-all — Sync ALL endpoints from the wiki API.
     * Returns JSON with per-endpoint results.
     *
     * Admin-initiated sync forces the version gate ($force = true) — the
     * admin explicitly requested a full sync regardless of the SC live
     * version. The version stored in scw_meta is updated after the sync.
     */
    public function syncAll(): void
    {
        @set_time_limit(900);

        try {
            $result = $this->scwService->syncAll(true);
            $this->jsonResponse([
                'success' => true,
                'message' => sprintf(trans('admin_scw.sync_all_success'), $result['total_imported']),
                'results' => $result['results'],
                'total_imported' => $result['total_imported'],
            ]);
        } catch (\Exception $e) {
            $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * POST /admin/scw/sync-amenities — Sync amenities for landable locations only.
     * Fetches detail pages for ~50 landable locations (LandingZone, Manmade, Outpost).
     * Returns JSON.
     */
    public function syncAmenities(): void
    {
        @set_time_limit(300);

        try {
            $result = $this->scwService->syncLocationAmenities();
            $this->jsonResponse(['success' => true, 'message' => $result['message']]);
        } catch (\Exception $e) {
            $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * POST /admin/scw/propagate — Propagate SCW data to all active containers.
     * Returns JSON with per-org results.
     */
    public function propagate(): void
    {
        @set_time_limit(600);

        try {
            $results = $this->scwService->propagateToContainers();
            $successCount = count(array_filter($results, fn($r) => $r['success']));
            $totalCount = count($results);

            $this->jsonResponse([
                'success' => true,
                'message' => sprintf(trans('admin_scw.propagate_summary'), $successCount, $totalCount),
                'results' => $results,
            ]);
        } catch (\Exception $e) {
            $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * GET /admin/scw/status — HTMX partial with current stats.
     */
    public function status(): void
    {
        $stats = $this->scwService->getSystemStats();
        $this->renderPartial('admin/_scw_stats', [
            'stats' => $stats,
            'lastSyncInfo' => $this->scwService->getLastSyncInfo(),
        ]);
    }
}