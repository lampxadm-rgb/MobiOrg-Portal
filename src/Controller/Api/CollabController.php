<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Core\Controller;
use App\Service\CollabService;

/**
 * Collab Controller — Organization collaboration system API endpoints.
 *
 * Auth: X-REGISTRY-KEY header + localhost/CIDR check (handled by
 * Middleware::requireRegistryKey() in the router before dispatch), identical
 * to the existing Registry API endpoints. These routes live under
 * /api/registry/collab/* and are therefore covered by the same router-level
 * port guard (only served on PORTAL_REGISTRY_PORT, default 82).
 *
 * Consumed by each org container's CollabClientService (cURL over the
 * internal dsc-net network). No IP addresses or container connection details
 * are ever returned — only org id + slug + name.
 *
 * All endpoints accept/return strict JSON.
 */
class CollabController extends Controller
{
    private CollabService $collabService;

    public function __construct(CollabService $collabService)
    {
        $this->collabService = $collabService;
    }

    // -------------------------------------------------------------------------
    // Settings
    // -------------------------------------------------------------------------

    /**
     * GET /api/registry/collab/settings/{org_id}
     */
    public function getSettings(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $this->jsonResponse($this->collabService->getSettings($id));
    }

    /**
     * PUT /api/registry/collab/settings/{org_id}
     *
     * Body (JSON): { visibility, share_warehouses, share_trade, share_events,
     *                shared_warehouses, description }
     */
    public function updateSettings(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $body = $this->readJsonBody();

        try {
            $settings = $this->collabService->updateSettings($id, $body);
            $this->jsonResponse(['success' => true, 'settings' => $settings]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    // -------------------------------------------------------------------------
    // Discovery
    // -------------------------------------------------------------------------

    /**
     * GET /api/registry/collab/resolve/{slug}
     *
     * Resolves an org slug to its portal org id. Used by the container client
     * to discover its own org id at startup.
     */
    public function resolveBySlug(string $slug): void
    {
        $slug = trim($slug);
        if ($slug === '') {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $result = $this->collabService->resolveOrgBySlug($slug);
        if ($result === null) {
            $this->jsonResponse(['error' => trans('collab.errors.org_not_found')], 404);
        }
        $this->jsonResponse($result);
    }

    /**
     * GET /api/registry/collab/discovery/{org_id}
     *
     * Returns the list of orgs available for collaboration (open + accepted
     * friends). Never includes IP addresses.
     */
    public function discovery(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);

        try {
            $orgs = $this->collabService->discovery($id);
            $this->jsonResponse(['orgs' => $orgs]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    // -------------------------------------------------------------------------
    // Friends
    // -------------------------------------------------------------------------

    /**
     * GET /api/registry/collab/friends/{org_id}
     */
    public function listFriends(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $this->jsonResponse(['friends' => $this->collabService->listFriends($id)]);
    }

    /**
     * GET /api/registry/collab/friends/{org_id}/invitable
     *
     * Returns orgs that can be invited as a friend: visibility IN (open,
     * friends_only) AND not already in $orgId's friend list (any direction,
     * any status). Used to populate the "Invite an Organization" dropdown on
     * the container admin page. Never includes IP addresses.
     */
    public function invitableOrgs(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);

        try {
            $orgs = $this->collabService->invitableOrgs($id);
            $this->jsonResponse(['orgs' => $orgs]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/friends/{org_id}
     *
     * Body (JSON): { friend_org_id: int } OR { friend_slug: string }
     */
    public function inviteFriend(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $body = $this->readJsonBody();

        $friendOrgId = null;
        if (isset($body['friend_org_id'])) {
            $friendOrgId = (int)$body['friend_org_id'];
        } elseif (isset($body['friend_slug'])) {
            $friendOrgId = $this->collabService->resolveOrgIdBySlug((string)$body['friend_slug']);
            if ($friendOrgId === null) {
                $this->jsonResponse(['error' => trans('collab.errors.org_not_found')], 404);
            }
        } else {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_friend_org_id')], 400);
        }

        try {
            $friendship = $this->collabService->inviteFriend($id, $friendOrgId);
            $this->jsonResponse(['success' => true, 'friendship' => $friendship]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/friends/{org_id}/respond
     *
     * Body (JSON): { friend_org_id: int, action: "accept"|"decline" }
     */
    public function respondToInvitation(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $body = $this->readJsonBody();

        $friendOrgId = (int)($body['friend_org_id'] ?? 0);
        if ($friendOrgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_friend_org_id')], 400);
        }

        $action = $body['action'] ?? '';
        try {
            if ($action === 'accept') {
                $this->collabService->acceptFriendInvitation($id, $friendOrgId);
            } elseif ($action === 'decline') {
                $this->collabService->declineFriendInvitation($id, $friendOrgId);
            } else {
                throw new \InvalidArgumentException('collab.errors.invalid_response');
            }
            $this->jsonResponse(['success' => true]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * DELETE /api/registry/collab/friends/{org_id}/{friend_org_id}
     *
     * Note: PHP's built-in server / Apache does not expose DELETE bodies
     * easily; this endpoint also accepts POST with a JSON body containing
     * { friend_org_id } for compatibility. The router registers it as a
     * dynamic POST route.
     */
    public function removeFriend(string $orgId, string $friendOrgId): void
    {
        $id = $this->parseOrgId($orgId);
        $fid = $this->parseOrgId($friendOrgId);

        $this->collabService->removeFriend($id, $fid);
        $this->jsonResponse(['success' => true]);
    }

    // -------------------------------------------------------------------------
    // Requests
    // -------------------------------------------------------------------------

    /**
     * POST /api/registry/collab/requests
     *
     * Body (JSON): { from_org_id, to_org_id?, request_type, message? }
     * to_org_id omitted/null = broadcast to all open orgs.
     */
    public function createRequest(): void
    {
        $body = $this->readJsonBody();

        try {
            $request = $this->collabService->createRequest($body);
            $this->jsonResponse(['success' => true, 'request' => $request], 201);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * GET /api/registry/collab/requests/incoming/{org_id}?mark_notified=1
     *
     * If mark_notified=1, returns only newly-notified requests and atomically
     * marks them as notified (notified_at = NOW()). Otherwise returns all
     * pending incoming requests.
     */
    public function listIncomingRequests(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $markNotified = ($_GET['mark_notified'] ?? '0') === '1';

        $requests = $this->collabService->listIncomingRequests($id, $markNotified);
        $this->jsonResponse(['requests' => $requests]);
    }

    /**
     * GET /api/registry/collab/requests/outgoing/{org_id}
     */
    public function listOutgoingRequests(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $this->jsonResponse(['requests' => $this->collabService->listOutgoingRequests($id)]);
    }

    /**
     * GET /api/registry/collab/requests/count/{org_id}
     *
     * Lightweight endpoint returning the count of pending (unnotified)
     * incoming requests — used by the dashboard polling widget.
     */
    public function countPendingRequests(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $this->jsonResponse(['count' => $this->collabService->countPendingRequests($id)]);
    }

    /**
     * POST /api/registry/collab/requests/{request_id}/respond
     *
     * Body (JSON): { org_id, response: "accepted"|"declined", message? }
     */
    public function respondToRequest(string $requestId): void
    {
        $rid = (int)$requestId;
        if ($rid <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.request_not_found')], 400);
        }

        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $response = $body['response'] ?? '';
        $message = (string)($body['message'] ?? '');

        try {
            $result = $this->collabService->respondToRequest($rid, $orgId, $response, $message);
            $this->jsonResponse(['success' => true, 'response' => $result]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    // -------------------------------------------------------------------------
    // Event Sharing
    // -------------------------------------------------------------------------

    /**
     * POST /api/registry/collab/events/share
     *
     * Body (JSON): { from_org_id, to_org_ids?, event_data, message?,
     *                starcomms_available, starcomms_host_org_id?,
     *                starcomms_host_org_name?, original_event_ref? }
     * to_org_ids omitted/empty = broadcast.
     */
    public function createEventShare(): void
    {
        $body = $this->readJsonBody();

        try {
            $result = $this->collabService->createEventShare($body);
            $this->jsonResponse($result, 201);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/events/{share_id}/update-data
     *
     * Body (JSON): { org_id, event_data }
     */
    public function updateEventShareData(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $eventData = $body['event_data'] ?? [];

        try {
            $result = $this->collabService->updateEventShareData($sid, $orgId, $eventData);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/events/{share_id}/cancel
     *
     * Body (JSON): { org_id }
     */
    public function cancelEventShare(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }

        try {
            $result = $this->collabService->cancelEventShare($sid, $orgId);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/events/{share_id}/cancel-org
     *
     * Cancel a single targeted share for a specific recipient org (granular cancel).
     * Body (JSON): { from_org_id, to_org_id }
     */
    public function cancelEventShareForOrg(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $fromOrgId = (int)($body['from_org_id'] ?? 0);
        $toOrgId = (int)($body['to_org_id'] ?? 0);
        if ($fromOrgId <= 0 || $toOrgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }

        try {
            $result = $this->collabService->cancelEventShareForOrg($sid, $fromOrgId, $toOrgId);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * GET /api/registry/collab/events/by-event/{org_id}?original_event_ref=...
     *
     * Returns all active shares for a given event (by original_event_ref).
     */
    public function getEventSharesForEvent(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $originalEventRef = trim((string)($_GET['original_event_ref'] ?? ''));
        $shares = $this->collabService->getEventSharesForEvent($id, $originalEventRef);
        $this->jsonResponse(['shares' => $shares]);
    }

    /**
     * GET /api/registry/collab/events/incoming/{org_id}?mark_notified=1
     */
    public function listIncomingEventShares(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $markNotified = ($_GET['mark_notified'] ?? '0') === '1';
        $shares = $this->collabService->listIncomingEventShares($id, $markNotified);
        $this->jsonResponse(['shares' => $shares]);
    }

    /**
     * GET /api/registry/collab/events/outgoing/{org_id}
     */
    public function listOutgoingEventShares(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $shares = $this->collabService->listOutgoingEventShares($id);
        $this->jsonResponse(['shares' => $shares]);
    }

    /**
     * GET /api/registry/collab/events/count/{org_id}
     */
    public function countPendingEventShares(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $this->jsonResponse(['count' => $this->collabService->countPendingEventShares($id)]);
    }

    /**
     * POST /api/registry/collab/events/{share_id}/accept
     *
     * Body (JSON): { org_id, category_name, local_event_ref }
     */
    public function acceptEventShare(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $categoryName = (string)($body['category_name'] ?? '');
        $localEventRef = (string)($body['local_event_ref'] ?? '');

        try {
            $result = $this->collabService->acceptEventShare($sid, $orgId, $categoryName, $localEventRef);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/events/{share_id}/decline
     *
     * Body (JSON): { org_id, message? }
     */
    public function declineEventShare(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $message = (string)($body['message'] ?? '');

        try {
            $result = $this->collabService->declineEventShare($sid, $orgId, $message);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/events/{share_id}/withdraw
     *
     * Body (JSON): { org_id }
     */
    public function withdrawEventShare(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }

        try {
            $result = $this->collabService->withdrawEventShare($sid, $orgId);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/events/{share_id}/participants
     *
     * Body (JSON): { org_id, count, vehicle_list? }
     */
    public function updateEventShareParticipants(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $count = (int)($body['count'] ?? 0);
        $vehicleList = $body['vehicle_list'] ?? [];
        if (!is_array($vehicleList)) {
            $vehicleList = [];
        }

        $result = $this->collabService->updateEventShareParticipants($sid, $orgId, $count, $vehicleList);
        $this->jsonResponse($result);
    }

    /**
     * GET /api/registry/collab/events/{share_id}/participants
     */
    public function getEventShareParticipants(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $participants = $this->collabService->getEventShareParticipants($sid);
        $this->jsonResponse(['participants' => $participants]);
    }

    /**
     * GET /api/registry/collab/events/{share_id}
     *
     * Returns the full share detail (share + participants) for an event share.
     * Used by the container event page and the bot to render cross-org
     * participant info. Does not filter by org — the caller filters its own.
     */
    public function getEventShareDetail(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $detail = $this->collabService->getEventShareDetail($sid);
        if ($detail === null) {
            $this->jsonResponse(['error' => trans('collab.errors.event_share_not_found')], 404);
        }
        $this->jsonResponse($detail);
    }

    /**
     * GET /api/registry/collab/events/accepted/{org_id}
     *
     * Returns the event shares already accepted by an org (with local_event_ref).
     */
    public function listAcceptedIncomingShares(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $shares = $this->collabService->listAcceptedIncomingShares($id);
        $this->jsonResponse(['shares' => $shares]);
    }

    /**
     * POST /api/registry/collab/events/{share_id}/local-ref
     *
     * Body (JSON): { org_id, local_event_ref }
     * Updates the local_event_ref on an accepted response so the container's
     * "Accepted Event Shares" card can link back to the local event page.
     */
    public function updateEventShareLocalRef(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $ref = (string)($body['local_event_ref'] ?? '');
        $result = $this->collabService->updateEventShareLocalRef($sid, $orgId, $ref);
        $this->jsonResponse($result);
    }

    /**
     * POST /api/registry/collab/events/{share_id}/starcomms-members
     *
     * Body (JSON): { org_id, squads: [{squad_name, members, leader_discord_id}] }
     */
    public function pushStarCommsMembers(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $squads = $body['squads'] ?? [];
        if (!is_array($squads)) {
            $squads = [];
        }

        $result = $this->collabService->pushStarCommsMembers($sid, $orgId, $squads);
        $this->jsonResponse($result);
    }

    /**
     * GET /api/registry/collab/events/{share_id}/starcomms-members?exclude={org_id}
     */
    public function getStarCommsMembers(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $excludeOrgId = isset($_GET['exclude'])
            ? (int)$_GET['exclude']
            : null;

        $members = $this->collabService->getStarCommsMembers($sid, $excludeOrgId);
        $this->jsonResponse(['members' => $members]);
    }

    /**
     * POST /api/registry/collab/events/{share_id}/starcomms-launchers
     *
     * Body (JSON): { org_id (host), partner_org_id, launchers: [{squad_name, launcher_url, net_name}] }
     * The host pushes launcher URLs it minted for a partner org's relay nets.
     */
    public function pushStarCommsLaunchers(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $hostOrgId = (int)($body['org_id'] ?? 0);
        $partnerOrgId = (int)($body['partner_org_id'] ?? 0);
        if ($hostOrgId <= 0 || $partnerOrgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $launchers = $body['launchers'] ?? [];
        if (!is_array($launchers)) {
            $launchers = [];
        }

        try {
            $result = $this->collabService->pushStarCommsLaunchers($sid, $hostOrgId, $partnerOrgId, $launchers);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * GET /api/registry/collab/events/{share_id}/starcomms-launchers?org_id={org_id}
     *
     * A partner org fetches the launcher URLs that the host minted for it.
     */
    public function getStarCommsLaunchers(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $orgId = isset($_GET['org_id']) ? (int)$_GET['org_id'] : 0;
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }

        $launchers = $this->collabService->getStarCommsLaunchers($sid, $orgId);
        $this->jsonResponse(['launchers' => $launchers]);
    }

    /**
     * POST /api/registry/collab/events/{share_id}/claim-starcomms-host
     *
     * Body (JSON): { org_id }
     */
    public function claimStarCommsHost(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }

        try {
            $result = $this->collabService->claimStarCommsHost($sid, $orgId);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/events/{share_id}/release-starcomms-host
     *
     * Body (JSON): { org_id } — must be the current host.
     * Internal endpoint (no UI button) called by the host container when
     * Premium is dropped, after archiving relay nets.
     */
    public function releaseStarCommsHost(string $shareId): void
    {
        $sid = $this->parseShareId($shareId);
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }

        try {
            $result = $this->collabService->releaseStarCommsHost($sid, $orgId);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    // -------------------------------------------------------------------------
    // Cross-Org Merchant Trading
    // -------------------------------------------------------------------------

    /**
     * POST /api/registry/collab/trade/listings/{org_id}
     *
     * Body (JSON): { listings: [{asset_ref, asset_snapshot: {...}}] }
     * Replaces the org's entire listing set.
     */
    public function pushTradeListings(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $body = $this->readJsonBody();
        $listings = $body['listings'] ?? [];
        if (!is_array($listings)) {
            $listings = [];
        }

        try {
            $result = $this->collabService->pushTradeListings($id, $listings);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * GET /api/registry/collab/trade/listings/{org_id}
     *
     * Returns listings from all orgs in the caller's discovery list
     * that have share_trade enabled.
     */
    public function getTradeListings(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        try {
            $this->jsonResponse(['listings' => $this->collabService->getTradeListings($id)]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * GET /api/registry/collab/trade/listing/{listing_id}
     */
    public function getTradeListing(string $listingId): void
    {
        if ($listingId === '' || !ctype_digit($listingId)) {
            $this->jsonResponse(['error' => trans('collab.errors.trade_listing_not_found')], 400);
        }
        $listing = $this->collabService->getTradeListing((int)$listingId);
        if ($listing === null) {
            $this->jsonResponse(['error' => trans('collab.errors.trade_listing_not_found')], 404);
        }
        $this->jsonResponse($listing);
    }

    /**
     * POST /api/registry/collab/trade/orders
     *
     * Body (JSON): { from_org_id, listing_id, quantity, auec_unit_price,
     *                pay_with_credits, pay_with_auec, notes,
     *                buyer_sc_handle, buyer_local_op_id, items }
     * items: [{ listing_id: int, quantity: float, unit_price?: int }, ...]
     *        (all items must be from the SAME seller org — one cart per org.
     *         Legacy single-item callers may pass the flat listing_id +
     *         quantity fields instead.)
     */
    public function createTradeOrder(): void
    {
        $body = $this->readJsonBody();
        try {
            $result = $this->collabService->createTradeOrder($body);
            $this->jsonResponse($result, 201);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * GET /api/registry/collab/trade/orders/incoming/{org_id}
     */
    public function listIncomingTradeOrders(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $markNotified = ($_GET['mark_notified'] ?? '0') === '1';
        try {
            $this->jsonResponse(['orders' => $this->collabService->listIncomingTradeOrders($id, $markNotified)]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * GET /api/registry/collab/trade/orders/outgoing/{org_id}
     */
    public function listOutgoingTradeOrders(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        try {
            $this->jsonResponse(['orders' => $this->collabService->listOutgoingTradeOrders($id)]);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/trade/orders/{order_id}/status
     *
     * Body (JSON): { org_id, status, local_op_id?, sc_handle?, items? }
     * items (on approve): [{ id: int, confirmed_quantity: float }, ...]
     */
    public function updateTradeOrderStatus(string $orderId): void
    {
        if ($orderId === '' || !ctype_digit($orderId)) {
            $this->jsonResponse(['error' => trans('collab.errors.trade_order_not_found')], 400);
        }
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        $status = trim((string)($body['status'] ?? ''));
        $localOpId = isset($body['local_op_id']) ? trim((string)$body['local_op_id']) : null;
        $scHandle = isset($body['sc_handle']) ? trim((string)$body['sc_handle']) : null;
        $items = isset($body['items']) && is_array($body['items']) ? $body['items'] : null;
        if ($localOpId === '') {
            $localOpId = null;
        }
        if ($scHandle === '') {
            $scHandle = null;
        }

        try {
            $result = $this->collabService->updateTradeOrderStatus(
                (int)$orderId,
                $orgId,
                $status,
                $localOpId,
                $scHandle,
                $items
            );
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * GET /api/registry/collab/trade/orders/{order_id}
     */
    public function getTradeOrder(string $orderId): void
    {
        if ($orderId === '' || !ctype_digit($orderId)) {
            $this->jsonResponse(['error' => trans('collab.errors.trade_order_not_found')], 400);
        }
        $order = $this->collabService->getTradeOrder((int)$orderId);
        if ($order === null) {
            $this->jsonResponse(['error' => trans('collab.errors.trade_order_not_found')], 404);
        }
        $this->jsonResponse($order);
    }

    /**
     * GET /api/registry/collab/trade/orders/count/{org_id}
     */
    public function countIncomingTradeOrders(string $orgId): void
    {
        $id = $this->parseOrgId($orgId);
        $this->jsonResponse(['count' => $this->collabService->countIncomingTradeOrders($id)]);
    }

    /**
     * POST /api/registry/collab/trade/orders/{order_id}/confirm-receipt
     *
     * Buyer confirms asset receipt. Body (JSON): { org_id }
     * The portal sets buyer_receipt_confirmed=true and determines the final
     * status based on whether the seller has already confirmed aUEC.
     */
    public function confirmTradeOrderReceipt(string $orderId): void
    {
        if ($orderId === '' || !ctype_digit($orderId)) {
            $this->jsonResponse(['error' => trans('collab.errors.trade_order_not_found')], 400);
        }
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        try {
            $result = $this->collabService->confirmTradeOrderReceipt((int)$orderId, $orgId);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    /**
     * POST /api/registry/collab/trade/orders/{order_id}/confirm-auec
     *
     * Seller confirms aUEC receipt. Body (JSON): { org_id }
     * The portal sets seller_auec_confirmed=true and determines the final
     * status based on whether the buyer has already confirmed receipt.
     */
    public function confirmTradeOrderAuec(string $orderId): void
    {
        if ($orderId === '' || !ctype_digit($orderId)) {
            $this->jsonResponse(['error' => trans('collab.errors.trade_order_not_found')], 400);
        }
        $body = $this->readJsonBody();
        $orgId = (int)($body['org_id'] ?? 0);
        if ($orgId <= 0) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        try {
            $result = $this->collabService->confirmTradeOrderAuec((int)$orderId, $orgId);
            $this->jsonResponse($result);
        } catch (\InvalidArgumentException $e) {
            $this->jsonResponse(['error' => trans($e->getMessage())], 400);
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Parse and validate a positive integer org ID from the URL.
     */
    private function parseOrgId(string $orgId): int
    {
        if ($orgId === '' || !ctype_digit($orgId)) {
            $this->jsonResponse(['error' => trans('collab.errors.invalid_org_id')], 400);
        }
        return (int)$orgId;
    }

    /**
     * Parse and validate a positive integer share ID from the URL.
     */
    private function parseShareId(string $shareId): int
    {
        if ($shareId === '' || !ctype_digit($shareId)) {
            $this->jsonResponse(['error' => trans('collab.errors.event_share_not_found')], 400);
        }
        return (int)$shareId;
    }

    /**
     * Read and decode the JSON request body.
     */
    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->jsonResponse(['error' => trans('api.errors.invalid_json')], 400);
        }
        return $data;
    }
}