<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\UexService;
use App\Service\OrgService;

/**
 * UexAdminController — Portal admin UI for UEX data management.
 *
 * Routes:
 *   GET  /admin/uex          — config page (stats + sync buttons + propagation)
 *   POST /admin/uex/sync      — sync single endpoint (JSON)
 *   POST /admin/uex/sync-all  — sync all endpoints (JSON)
 *   POST /admin/uex/propagate — propagate to all active containers (JSON)
 *   GET  /admin/uex/status    — HTMX partial with stats + last sync info
 */
class UexAdminController extends Controller
{
    private UexService $uexService;
    private OrgService $orgService;

    public function __construct()
    {
        $this->uexService = new UexService();
        $this->orgService = new OrgService();
    }

    /**
     * GET /admin/uex — UEX config page.
     */
    public function index(): void
    {
        $stats = $this->uexService->getSystemStats();
        $categoriesNames = $this->uexService->getCategoriesNames();
        $orgs = $this->orgService->getAllOrgs();

        // Filter to active + provisioned orgs for propagation display.
        // Also skip static orgs (dev) — they have no container to propagate to.
        $activeOrgs = array_filter($orgs, fn($o) =>
            ($o['status'] ?? '') === 'active'
            && ($o['provisioning_state'] ?? '') === 'active'
            && empty(json_decode($o['config'] ?? '{}', true)['is_static'] ?? false)
        );

        $this->render('admin/uex_config', [
            'pageTitle' => trans('admin_uex.title'),
            'stats' => $stats,
            'categoriesNames' => $categoriesNames,
            'activeOrgs' => $activeOrgs,
        ]);
    }

    /**
     * POST /admin/uex/sync — Sync a single endpoint from UEX API.
     * Returns JSON.
     */
    public function sync(): void
    {
        @set_time_limit(300);

        $endpointKey = $this->getPost('endpoint', '');
        $params = [];

        // Handle params[id_category] for items
        $categoryId = $this->getPost('id_category', '');
        if ($endpointKey === 'items' && $categoryId !== '') {
            $params['id_category'] = (int)$categoryId;
        }

        try {
            $result = $this->uexService->syncEndpoint($endpointKey, $params);
            $this->jsonResponse(['success' => true, 'message' => $result['message']]);
        } catch (\Exception $e) {
            $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * POST /admin/uex/sync-all — Sync ALL endpoints from UEX API.
     * Returns JSON with per-endpoint results.
     */
    public function syncAll(): void
    {
        @set_time_limit(600);

        try {
            $result = $this->uexService->syncAll();
            $this->jsonResponse([
                'success' => true,
                'message' => sprintf(trans('admin_uex.sync_all_success'), $result['total_imported']),
                'results' => $result['results'],
                'total_imported' => $result['total_imported'],
            ]);
        } catch (\Exception $e) {
            $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * POST /admin/uex/propagate — Propagate UEX data to all active containers.
     * Returns JSON with per-org results.
     */
    public function propagate(): void
    {
        @set_time_limit(600);

        try {
            $results = $this->uexService->propagateToContainers();
            $successCount = count(array_filter($results, fn($r) => $r['success']));
            $totalCount = count($results);

            $this->jsonResponse([
                'success' => true,
                'message' => sprintf(trans('admin_uex.propagate_summary'), $successCount, $totalCount),
                'results' => $results,
            ]);
        } catch (\Exception $e) {
            $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * GET /admin/uex/status — HTMX partial with current stats.
     */
    public function status(): void
    {
        $stats = $this->uexService->getSystemStats();
        $this->renderPartial('admin/_uex_stats', ['stats' => $stats]);
    }
}