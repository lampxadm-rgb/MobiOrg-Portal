<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Controller;
use App\Service\BotService;

/**
 * Bot Controller — Production bot management (portal admin only).
 *
 * Routes:
 *   GET  /bot          — Status dashboard
 *   POST /bot/start    — Start the bot container
 *   POST /bot/stop     — Stop the bot container
 *   POST /bot/restart  — Restart the bot container
 *   POST /bot/rebuild  — Rebuild the bot image + recreate container
 *   GET  /bot/logs     — View bot logs (HTMX partial)
 */
class BotController extends Controller
{
    private BotService $botService;

    public function __construct()
    {
        $this->botService = new BotService();
    }

    /**
     * GET /bot — Bot status dashboard.
     */
    public function index(): void
    {
        $this->requirePortalAdmin();

        $status = $this->botService->getStatus();
        $imageExists = $this->botService->imageExists();
        $rebuildStatus = $this->botService->getRebuildStatus();

        $this->render('bot/status', [
            'pageTitle'     => trans('bot.title'),
            'status'        => $status,
            'imageExists'   => $imageExists,
            'rebuildStatus' => $rebuildStatus['status'],
            'rebuildLog'    => $rebuildStatus['log'],
        ]);
    }

    /**
     * POST /bot/start — Start the bot container.
     */
    public function start(): void
    {
        $this->requirePortalAdmin();

        $result = $this->botService->start();

        if ($result['success']) {
            $this->addFlash('success', trans('bot.started'));
        } else {
            $this->addFlash('error', trans('bot.start_failed', ['error' => $result['output']]));
            error_log('Bot start failed: ' . $result['output']);
        }

        $this->redirect('/bot');
    }

    /**
     * POST /bot/stop — Stop the bot container.
     */
    public function stop(): void
    {
        $this->requirePortalAdmin();

        $result = $this->botService->stop();

        if ($result['success']) {
            $this->addFlash('success', trans('bot.stopped'));
        } else {
            $this->addFlash('error', trans('bot.stop_failed', ['error' => $result['output']]));
            error_log('Bot stop failed: ' . $result['output']);
        }

        $this->redirect('/bot');
    }

    /**
     * POST /bot/restart — Restart the bot container.
     */
    public function restart(): void
    {
        $this->requirePortalAdmin();

        $result = $this->botService->restart();

        if ($result['success']) {
            $this->addFlash('success', trans('bot.restarted'));
        } else {
            $this->addFlash('error', trans('bot.restart_failed', ['error' => $result['output']]));
            error_log('Bot restart failed: ' . $result['output']);
        }

        $this->redirect('/bot');
    }

    /**
     * POST /bot/rebuild — Rebuild the bot image + recreate container.
     */
    public function rebuild(): void
    {
        $this->requirePortalAdmin();

        $result = $this->botService->rebuild();

        if ($result['success']) {
            if ($this->isHtmx()) {
                // HTMX: render the polling status partial
                $rebuildStatus = $this->botService->getRebuildStatus();
                $this->renderPartial('bot/_rebuild_status', [
                    'status' => $rebuildStatus['status'],
                    'log'    => $rebuildStatus['log'],
                ]);
                return;
            }
            $this->addFlash('success', trans('bot.rebuild_started'));
        } else {
            if ($this->isHtmx()) {
                // HTMX: render the failed status partial
                $this->renderPartial('bot/_rebuild_status', [
                    'status' => 'failed',
                    'log'    => $result['output'],
                ]);
                return;
            }
            $this->addFlash('error', trans('bot.rebuild_failed', ['error' => $result['output']]));
            error_log('Bot rebuild failed: ' . $result['output']);
        }

        $this->redirect('/bot');
    }

    /**
     * GET /bot/rebuild-status — Poll bot rebuild status (HTMX partial).
     *
     * Returns the current rebuild status + log tail. The partial auto-polls
     * every 3s while status is "running" and stops on "success"/"failed".
     */
    public function rebuildStatus(): void
    {
        $this->requirePortalAdmin();

        $rebuildStatus = $this->botService->getRebuildStatus();

        $this->renderPartial('bot/_rebuild_status', [
            'status' => $rebuildStatus['status'],
            'log'    => $rebuildStatus['log'],
        ]);
    }

    /**
     * GET /bot/logs — View bot logs (HTMX partial).
     */
    public function logs(): void
    {
        $this->requirePortalAdmin();

        $lines = $this->getQueryInt('lines', 100);
        $type = $this->getQuery('type', 'docker');

        if ($type === 'rebuild') {
            $result = $this->botService->getRebuildLog($lines);
        } else {
            $result = $this->botService->getLogs($lines);
        }

        $this->renderPartial('bot/_logs', [
            'logs'    => $result['output'],
            'success' => $result['success'],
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