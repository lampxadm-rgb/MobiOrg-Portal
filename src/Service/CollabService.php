<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\CollabDatabase;
use App\Core\Database;
use PDO;
use PDOException;

/**
 * CollabService — Organization collaboration system business logic.
 *
 * Backed by the dedicated collab_db database (CollabDatabase singleton). All
 * writes validate that referenced org ids correspond to active orgs in the
 * portal_db (cross-database validation at the application layer — PostgreSQL
 * does not support FKs across databases).
 *
 * Security: no IP addresses or container connection details are ever stored
 * or returned. Only org ids and resolved slug/name pairs are exposed.
 */
class CollabService
{
    private ?CollabDatabase $collabDb;
    private ?Database $portalDb;
    private ?OrgService $orgService;

    /** Request types allowed in collab_requests. */
    public const REQUEST_TYPES = ['warehouse_share', 'trade_inquiry', 'event_invite', 'general'];

    /** Visibility modes for collab_settings. */
    public const VISIBILITY_OPEN        = 'open';
    public const VISIBILITY_FRIENDS_ONLY = 'friends_only';
    public const VISIBILITY_CLOSED      = 'closed';

    public function __construct(
        ?CollabDatabase $collabDb = null,
        ?Database $portalDb = null,
        ?OrgService $orgService = null
    ) {
        $this->collabDb   = $collabDb;
        $this->portalDb   = $portalDb;
        $this->orgService = $orgService;
    }

    // -------------------------------------------------------------------------
    // Lazy DB getters
    // -------------------------------------------------------------------------

    private function collabDb(): CollabDatabase
    {
        return $this->collabDb ??= CollabDatabase::getInstance();
    }

    private function orgService(): OrgService
    {
        return $this->orgService ??= new OrgService();
    }

    // -------------------------------------------------------------------------
    // Org validation (cross-database check against portal_db.orgs)
    // -------------------------------------------------------------------------

    /**
     * Validate that an org id exists, is active and fully provisioned.
     */
    public function orgIsActive(int $orgId): bool
    {
        $org = $this->orgService()->getOrgById($orgId);
        if ($org === null) {
            return false;
        }
        return $org['status'] === 'active'
            && $org['provisioning_state'] === 'active';
    }

    /**
     * Resolve an org id to a minimal {id, slug, name} array.
     * Returns null if the org does not exist.
     */
    public function resolveOrg(int $orgId): ?array
    {
        $org = $this->orgService()->getOrgById($orgId);
        if ($org === null) {
            return null;
        }
        return [
            'id'   => (int)$org['id'],
            'slug' => $org['slug'],
            'name' => $org['name'],
        ];
    }

    /**
     * Resolve a slug to an org id (for friend invites by slug).
     */
    public function resolveOrgIdBySlug(string $slug): ?int
    {
        $org = $this->orgService()->getOrgBySlug($slug);
        return $org !== null ? (int)$org['id'] : null;
    }

    /**
     * Resolve the org id for a container by its slug and validate it is active.
     * Used by the container client to discover its own portal org id.
     *
     * @return array{org_id: int}|null
     */
    public function resolveOrgBySlug(string $slug): ?array
    {
        $org = $this->orgService()->getOrgBySlug($slug);
        if ($org === null) {
            return null;
        }
        // Return the id regardless of status so the container knows its id;
        // individual operations validate active status separately.
        return ['org_id' => (int)$org['id']];
    }

    /**
     * Resolve multiple org ids to {id, slug, name} arrays (for lists).
     *
     * @param int[] $orgIds
     * @return array<int, array{id: int, slug: string, name: string}>
     */
    private function resolveOrgs(array $orgIds): array
    {
        $orgIds = array_values(array_unique(array_filter($orgIds, 'is_int')));
        if (empty($orgIds)) {
            return [];
        }
        $out = [];
        foreach ($orgIds as $id) {
            $resolved = $this->resolveOrg($id);
            if ($resolved !== null) {
                $out[$id] = $resolved;
            }
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Settings
    // -------------------------------------------------------------------------

    /**
     * Get the collaboration settings for an org (creates defaults if missing).
     */
    public function getSettings(int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT org_id, visibility, share_warehouses, share_trade,
                    share_events, share_starcomms, shared_warehouses, description, updated_at
             FROM collab_settings
             WHERE org_id = :org_id'
        );
        $stmt->execute([':org_id' => $orgId]);
        $row = $stmt->fetch();

        if ($row === false) {
            return [
                'org_id'           => $orgId,
                'visibility'       => self::VISIBILITY_CLOSED,
                'share_warehouses' => false,
                'share_trade'      => false,
                'share_events'     => false,
                'share_starcomms'  => false,
                'shared_warehouses'=> [],
                'description'      => '',
                'updated_at'       => null,
            ];
        }

        return [
            'org_id'           => (int)$row['org_id'],
            'visibility'       => $row['visibility'],
            'share_warehouses' => (bool)$row['share_warehouses'],
            'share_trade'      => (bool)$row['share_trade'],
            'share_events'     => (bool)$row['share_events'],
            'share_starcomms'  => (bool)($row['share_starcomms'] ?? false),
            'shared_warehouses'=> json_decode($row['shared_warehouses'] ?? '[]', true) ?: [],
            'description'      => $row['description'] ?? '',
            'updated_at'       => $row['updated_at'],
        ];
    }

    /**
     * Update (upsert) the collaboration settings for an org.
     *
     * @param array $data visibility, share_warehouses, share_trade,
     *                    share_events, share_starcomms, shared_warehouses, description
     */
    public function updateSettings(int $orgId, array $data): array
    {
        if (!$this->orgIsActive($orgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        $visibility = $data['visibility'] ?? self::VISIBILITY_CLOSED;
        if (!in_array($visibility, [self::VISIBILITY_OPEN, self::VISIBILITY_FRIENDS_ONLY, self::VISIBILITY_CLOSED], true)) {
            throw new \InvalidArgumentException('collab.errors.invalid_visibility');
        }

        $shareWarehouses = (bool)($data['share_warehouses'] ?? false);
        $shareTrade      = (bool)($data['share_trade'] ?? false);
        $shareEvents     = (bool)($data['share_events'] ?? false);
        $shareStarcomms  = (bool)($data['share_starcomms'] ?? false);

        $sharedWarehouses = $data['shared_warehouses'] ?? [];
        if (!is_array($sharedWarehouses)) {
            $sharedWarehouses = [];
        }
        // Sanitize: keep only string values
        $sharedWarehouses = array_values(array_filter($sharedWarehouses, 'is_string'));

        $description = trim((string)($data['description'] ?? ''));
        if (mb_strlen($description) > 500) {
            $description = mb_substr($description, 0, 500);
        }

        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO collab_settings
                (org_id, visibility, share_warehouses, share_trade, share_events,
                 share_starcomms, shared_warehouses, description, updated_at)
             VALUES (:org_id, :visibility, :sw, :st, :se, :ssc, :swh, :desc, NOW())
             ON CONFLICT (org_id) DO UPDATE SET
                visibility       = EXCLUDED.visibility,
                share_warehouses = EXCLUDED.share_warehouses,
                share_trade      = EXCLUDED.share_trade,
                share_events     = EXCLUDED.share_events,
                share_starcomms  = EXCLUDED.share_starcomms,
                shared_warehouses= EXCLUDED.shared_warehouses,
                description     = EXCLUDED.description,
                updated_at      = NOW()'
        );
        $stmt->execute([
            ':org_id'     => $orgId,
            ':visibility' => $visibility,
            // PDO with native prepared statements (EMULATE_PREPARES=false) sends
            // PHP false as an empty string which PostgreSQL rejects for boolean
            // columns. Cast to 't'/'f' PostgreSQL boolean literals.
            ':sw'         => $shareWarehouses ? 't' : 'f',
            ':st'         => $shareTrade ? 't' : 'f',
            ':se'         => $shareEvents ? 't' : 'f',
            ':ssc'        => $shareStarcomms ? 't' : 'f',
            ':swh'        => json_encode($sharedWarehouses),
            ':desc'       => $description,
        ]);

        return $this->getSettings($orgId);
    }

    // -------------------------------------------------------------------------
    // Friends
    // -------------------------------------------------------------------------

    /**
     * List friends of an org (both invited-by and invited-to, all statuses).
     * Returns an array of friend entries with resolved slug/name.
     *
     * For accepted friendships there are two rows (one per direction) — we
     * deduplicate so each friend appears only once in the list. For pending
     * invitations there is only one row (the inviter's), shown with the
     * appropriate direction.
     */
    public function listFriends(int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, org_id, friend_org_id, status, invited_at, accepted_at
             FROM collab_friends
             WHERE org_id = :org_id OR friend_org_id = :org_id2
             ORDER BY updated_at DESC'
        );
        $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
        $rows = $stmt->fetchAll();

        $out = [];
        $seen = []; // dedup by the "other" org id — one entry per friend
        foreach ($rows as $row) {
            $otherId = (int)$row['org_id'] === $orgId
                ? (int)$row['friend_org_id']
                : (int)$row['org_id'];

            if (isset($seen[$otherId])) {
                continue; // already shown this friend (dedup accepted bidirectional rows)
            }
            $seen[$otherId] = true;

            $resolved = $this->resolveOrg($otherId);
            if ($resolved === null) {
                continue; // org deleted — skip
            }

            $out[] = [
                'friendship_id' => (int)$row['id'],
                'friend_org'     => $resolved,
                'status'         => $row['status'],
                'direction'      => (int)$row['org_id'] === $orgId ? 'outgoing' : 'incoming',
                'invited_at'     => $row['invited_at'],
                'accepted_at'    => $row['accepted_at'],
            ];
        }
        return $out;
    }

    /**
     * Invite another org as a friend.
     *
     * Creates a pending row org_id → friend_org_id. If a reverse invitation
     * already exists (friend_org_id → org_id, pending), accepting it instead
     * creates both accepted rows.
     */
    public function inviteFriend(int $orgId, int $friendOrgId): array
    {
        if (!$this->orgIsActive($orgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }
        if ($orgId === $friendOrgId) {
            throw new \InvalidArgumentException('collab.errors.cannot_friend_self');
        }
        if (!$this->orgIsActive($friendOrgId)) {
            throw new \InvalidArgumentException('collab.errors.friend_not_active');
        }

        $pdo = $this->collabDb()->getConnection();

        // Check if already friends (either direction, accepted)
        $existing = $this->getFriendship($orgId, $friendOrgId);
        if ($existing !== null) {
            if ($existing['status'] === 'accepted') {
                throw new \InvalidArgumentException('collab.errors.already_friends');
            }
            if ($existing['org_id'] === $orgId) {
                // Outgoing pending already exists — return it
                return $existing;
            }
            // Incoming pending from friendOrgId → auto-accept on invite
            $this->acceptFriendInvitation($orgId, $friendOrgId);
            return $this->getFriendship($orgId, $friendOrgId);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO collab_friends (org_id, friend_org_id, status, invited_at)
             VALUES (:org_id, :friend_org_id, :pending, NOW())'
        );
        $stmt->execute([
            ':org_id'        => $orgId,
            ':friend_org_id' => $friendOrgId,
            ':pending'       => 'pending',
        ]);

        return $this->getFriendship($orgId, $friendOrgId);
    }

    /**
     * Accept a pending friend invitation from $friendOrgId → $orgId.
     * Creates the reciprocal accepted row org_id → friend_org_id.
     */
    public function acceptFriendInvitation(int $orgId, int $friendOrgId): void
    {
        $pdo = $this->collabDb()->getConnection();

        // Mark the incoming invitation (friendOrgId → orgId) as accepted
        $stmt = $pdo->prepare(
            "UPDATE collab_friends
             SET status = 'accepted', accepted_at = NOW()
             WHERE org_id = :friend_org_id AND friend_org_id = :org_id
               AND status = 'pending'"
        );
        $stmt->execute([':friend_org_id' => $friendOrgId, ':org_id' => $orgId]);

        if ($stmt->rowCount() === 0) {
            throw new \InvalidArgumentException('collab.errors.no_pending_invitation');
        }

        // Create / upgrade the reciprocal row (orgId → friendOrgId) to accepted
        $stmt = $pdo->prepare(
            "INSERT INTO collab_friends (org_id, friend_org_id, status, invited_at, accepted_at)
             VALUES (:org_id, :friend_org_id, 'accepted', NOW(), NOW())
             ON CONFLICT (org_id, friend_org_id) DO UPDATE SET
                status = 'accepted', accepted_at = NOW()"
        );
        $stmt->execute([':org_id' => $orgId, ':friend_org_id' => $friendOrgId]);
    }

    /**
     * Decline a pending friend invitation from $friendOrgId → $orgId.
     * Removes the pending row.
     */
    public function declineFriendInvitation(int $orgId, int $friendOrgId): void
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "DELETE FROM collab_friends
             WHERE org_id = :friend_org_id AND friend_org_id = :org_id
               AND status = 'pending'"
        );
        $stmt->execute([':friend_org_id' => $friendOrgId, ':org_id' => $orgId]);
    }

    /**
     * Remove a friend (delete both directional rows).
     */
    public function removeFriend(int $orgId, int $friendOrgId): void
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'DELETE FROM collab_friends
             WHERE (org_id = :org_id AND friend_org_id = :friend_org_id)
                OR (org_id = :friend_org_id2 AND friend_org_id = :org_id2)'
        );
        $stmt->execute([
            ':org_id'         => $orgId,
            ':friend_org_id'  => $friendOrgId,
            ':friend_org_id2' => $friendOrgId,
            ':org_id2'        => $orgId,
        ]);
    }

    /**
     * Check if two orgs are accepted friends (bidirectional).
     */
    private function areAcceptedFriends(int $orgId, int $friendOrgId): bool
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM collab_friends
             WHERE org_id = :org_id AND friend_org_id = :friend_org_id
               AND status = 'accepted'"
        );
        $stmt->execute([':org_id' => $orgId, ':friend_org_id' => $friendOrgId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Get a single friendship row between two orgs (either direction).
     */
    private function getFriendship(int $orgId, int $friendOrgId): ?array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, org_id, friend_org_id, status, invited_at, accepted_at
             FROM collab_friends
             WHERE (org_id = :org_id AND friend_org_id = :friend_org_id)
                OR (org_id = :friend_org_id2 AND friend_org_id = :org_id2)
             LIMIT 1'
        );
        $stmt->execute([
            ':org_id'         => $orgId,
            ':friend_org_id'  => $friendOrgId,
            ':friend_org_id2' => $friendOrgId,
            ':org_id2'        => $orgId,
        ]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    // -------------------------------------------------------------------------
    // Discovery
    // -------------------------------------------------------------------------

    /**
     * List orgs available for collaboration from the perspective of $orgId.
     *
     * - All orgs with visibility='open' (excluding self)
     * - Orgs with visibility='friends_only' that are accepted friends of $orgId
     * - Orgs with visibility='closed' are never shown
     *
     * Returns only {id, slug, name, share_*} — never IPs.
     */
    public function discovery(int $orgId): array
    {
        if (!$this->orgIsActive($orgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        $pdo = $this->collabDb()->getConnection();

        // 1. All 'open' orgs (excluding self)
        $stmt = $pdo->prepare(
            'SELECT s.org_id, s.share_warehouses, s.share_trade, s.share_events,
                    s.share_starcomms, s.shared_warehouses, s.description
             FROM collab_settings s
             WHERE s.visibility = :open AND s.org_id <> :self
             ORDER BY s.updated_at DESC'
        );
        $stmt->execute([':open' => self::VISIBILITY_OPEN, ':self' => $orgId]);
        $rows = $stmt->fetchAll();

        // 2. Accepted friends with visibility='friends_only'
        $friendIds = $this->getAcceptedFriendOrgIds($orgId);
        if (!empty($friendIds)) {
            $placeholders = implode(',', array_fill(0, count($friendIds), '?'));
            $stmt2 = $pdo->prepare(
                "SELECT s.org_id, s.share_warehouses, s.share_trade, s.share_events,
                        s.share_starcomms, s.shared_warehouses, s.description
                 FROM collab_settings s
                 WHERE s.visibility = 'friends_only' AND s.org_id IN ($placeholders)
                 ORDER BY s.updated_at DESC"
            );
            $stmt2->execute($friendIds);
            foreach ($stmt2->fetchAll() as $fr) {
                $rows[] = $fr;
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $resolved = $this->resolveOrg((int)$row['org_id']);
            if ($resolved === null) {
                continue;
            }
            $out[] = [
                'org'              => $resolved,
                'share_warehouses' => (bool)$row['share_warehouses'],
                'share_trade'      => (bool)$row['share_trade'],
                'share_events'     => (bool)$row['share_events'],
                'share_starcomms'  => (bool)($row['share_starcomms'] ?? false),
                'shared_warehouses'=> json_decode($row['shared_warehouses'] ?? '[]', true) ?: [],
                'description'      => $row['description'] ?? '',
            ];
        }
        return $out;
    }

    /**
     * Get the ids of all orgs that are accepted friends of $orgId.
     *
     * @return int[]
     */
    private function getAcceptedFriendOrgIds(int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT friend_org_id FROM collab_friends
             WHERE org_id = :org_id AND status = 'accepted'
             UNION
             SELECT org_id FROM collab_friends
             WHERE friend_org_id = :org_id2 AND status = 'accepted'"
        );
        $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Get the ids of all orgs that already have a friend relationship with
     * $orgId in EITHER direction and ANY status (pending, accepted, blocked).
     *
     * Used to exclude already-related orgs from the "invite a friend" list.
     *
     * @return int[]
     */
    private function getFriendOrgIds(int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT friend_org_id FROM collab_friends
             WHERE org_id = :org_id
             UNION
             SELECT org_id FROM collab_friends
             WHERE friend_org_id = :org_id2"
        );
        $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * List orgs that can be invited as a friend by $orgId.
     *
     * Filters:
     * - visibility IN ('open', 'friends_only') — closed orgs are never invitable.
     * - NOT already in $orgId's friend list (any direction, any status — a
     *   pending invitation counts as an existing relationship so the org is
     *   not offered again).
     * - Not $orgId itself.
     *
     * Returns only {id, slug, name} — never IPs. Ordered by name for a stable
     * dropdown.
     *
     * @return array<int, array{id: int, slug: string, name: string}>
     */
    public function invitableOrgs(int $orgId): array
    {
        if (!$this->orgIsActive($orgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        $pdo = $this->collabDb()->getConnection();

        // Ids of orgs already related to $orgId (any direction, any status).
        $excludeIds = $this->getFriendOrgIds($orgId);
        $excludeIds[] = $orgId; // never invite self

        // Build the exclusion placeholder list (always at least self).
        $placeholders = implode(',', array_fill(0, count($excludeIds), '?'));

        // Join collab_settings with portal_db.orgs (via resolveOrg) to get
        // only active orgs. We filter visibility IN (open, friends_only) and
        // exclude already-related orgs + self.
        $stmt = $pdo->prepare(
            "SELECT s.org_id
             FROM collab_settings s
             WHERE s.visibility IN ('open', 'friends_only')
               AND s.org_id NOT IN ($placeholders)
             ORDER BY s.updated_at DESC"
        );
        $stmt->execute($excludeIds);
        $rows = $stmt->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $resolved = $this->resolveOrg((int)$row['org_id']);
            if ($resolved === null) {
                continue; // org deleted or inactive — skip
            }
            $out[] = $resolved;
        }

        // Sort by name for a stable, readable dropdown.
        usort($out, function (array $a, array $b): int {
            return strcasecmp($a['name'] ?? '', $b['name'] ?? '');
        });

        return $out;
    }

    // -------------------------------------------------------------------------
    // Requests
    // -------------------------------------------------------------------------

    /**
     * Create a collaboration request (targeted or broadcast).
     *
     * @param array $data from_org_id, to_org_id (nullable), request_type, message
     * @return array The created request
     */
    public function createRequest(array $data): array
    {
        $fromOrgId = (int)($data['from_org_id'] ?? 0);
        if (!$this->orgIsActive($fromOrgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        $toOrgId = isset($data['to_org_id']) && $data['to_org_id'] !== null
            ? (int)$data['to_org_id']
            : null;

        if ($toOrgId !== null) {
            if ($toOrgId === $fromOrgId) {
                throw new \InvalidArgumentException('collab.errors.cannot_request_self');
            }
            if (!$this->orgIsActive($toOrgId)) {
                throw new \InvalidArgumentException('collab.errors.target_not_active');
            }
            // Check the target's visibility allows this request
            $targetSettings = $this->getSettings($toOrgId);
            if ($targetSettings['visibility'] === self::VISIBILITY_CLOSED) {
                throw new \InvalidArgumentException('collab.errors.target_closed');
            }
            if ($targetSettings['visibility'] === self::VISIBILITY_FRIENDS_ONLY
                && !$this->areAcceptedFriends($fromOrgId, $toOrgId)) {
                throw new \InvalidArgumentException('collab.errors.target_friends_only_not_friend');
            }
        }

        $requestType = $data['request_type'] ?? 'general';
        if (!in_array($requestType, self::REQUEST_TYPES, true)) {
            throw new \InvalidArgumentException('collab.errors.invalid_request_type');
        }

        $message = trim((string)($data['message'] ?? ''));
        if (mb_strlen($message) > 2000) {
            $message = mb_substr($message, 0, 2000);
        }

        $expiresAt = null;
        if (!empty($data['expires_at'])) {
            $ts = strtotime($data['expires_at']);
            if ($ts !== false) {
                $expiresAt = date('Y-m-d H:i:s', $ts);
            }
        }

        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO collab_requests
                (from_org_id, to_org_id, request_type, message, status,
                 expires_at, created_at)
             VALUES (:from, :to, :type, :msg, :pending, :exp, NOW())
             RETURNING id, from_org_id, to_org_id, request_type, message,
                       status, expires_at, notified_at, created_at'
        );
        $stmt->execute([
            ':from'    => $fromOrgId,
            ':to'      => $toOrgId,
            ':type'    => $requestType,
            ':msg'     => $message,
            ':pending' => 'pending',
            ':exp'     => $expiresAt,
        ]);
        $request = $stmt->fetch();

        // For broadcast requests, deliver to all 'open' orgs (except sender).
        // The delivery is implicit — recipients poll incoming requests where
        // to_org_id IS NULL OR to_org_id = their org id. No fan-out rows needed.

        return $this->formatRequest($request);
    }

    /**
     * List requests sent by $orgId.
     */
    public function listOutgoingRequests(int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT r.id, r.from_org_id, r.to_org_id, r.request_type, r.message,
                    r.status, r.expires_at, r.notified_at, r.created_at
             FROM collab_requests r
             WHERE r.from_org_id = :org_id
             ORDER BY r.created_at DESC'
        );
        $stmt->execute([':org_id' => $orgId]);
        return $this->formatRequestList($stmt->fetchAll());
    }

    /**
     * List requests received by $orgId (targeted + broadcast).
     *
     * @param bool $markNotified If true, atomically mark unnotified requests
     *                           as notified (notified_at = NOW()) and return
     *                           only the newly-notified ones. If false, return
     *                           all pending requests.
     */
    public function listIncomingRequests(int $orgId, bool $markNotified = false): array
    {
        $pdo = $this->collabDb()->getConnection();

        if ($markNotified) {
            // Atomically mark pending requests as notified and return them.
            // Broadcast (to_org_id IS NULL) delivered to all 'open' orgs — but
            // only if the recipient has visibility open or is an accepted friend.
            // For simplicity, broadcast requests are returned to every active org
            // regardless of the recipient visibility (the sender already chose
            // broadcast = open visibility target audience). The recipient UI
            // can filter further if needed.
            $stmt = $pdo->prepare(
                "UPDATE collab_requests
                 SET notified_at = NOW()
                 WHERE status = 'pending'
                   AND notified_at IS NULL
                   AND (to_org_id = :org_id OR to_org_id IS NULL)
                   AND from_org_id <> :org_id2
                 RETURNING id, from_org_id, to_org_id, request_type, message,
                           status, expires_at, notified_at, created_at"
            );
            $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
            $rows = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                "SELECT r.id, r.from_org_id, r.to_org_id, r.request_type, r.message,
                        r.status, r.expires_at, r.notified_at, r.created_at
                 FROM collab_requests r
                 WHERE r.status = 'pending'
                   AND (r.to_org_id = :org_id OR r.to_org_id IS NULL)
                   AND r.from_org_id <> :org_id2
                 ORDER BY r.created_at DESC"
            );
            $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
            $rows = $stmt->fetchAll();
        }

        return $this->formatRequestList($rows);
    }

    /**
     * Count pending (unnotified) incoming requests for an org.
     */
    public function countPendingRequests(int $orgId): int
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM collab_requests
             WHERE status = 'pending'
               AND notified_at IS NULL
               AND (to_org_id = :org_id OR to_org_id IS NULL)
               AND from_org_id <> :org_id2"
        );
        $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Respond to a request (accept or decline).
     *
     * For targeted requests: updates the request status.
     * For broadcast requests: records a response row (multiple orgs can respond).
     */
    public function respondToRequest(int $requestId, int $orgId, string $response, string $message = ''): array
    {
        if (!in_array($response, ['accepted', 'declined'], true)) {
            throw new \InvalidArgumentException('collab.errors.invalid_response');
        }
        if (!$this->orgIsActive($orgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        $pdo = $this->collabDb()->getConnection();

        // Fetch the request
        $stmt = $pdo->prepare(
            'SELECT id, from_org_id, to_org_id, status
             FROM collab_requests WHERE id = :id'
        );
        $stmt->execute([':id' => $requestId]);
        $request = $stmt->fetch();

        if ($request === false) {
            throw new \InvalidArgumentException('collab.errors.request_not_found');
        }
        if ($request['status'] !== 'pending') {
            throw new \InvalidArgumentException('collab.errors.request_already_responded');
        }

        // Verify the org is a legitimate recipient
        $isTargeted = $request['to_org_id'] !== null;
        if ($isTargeted && (int)$request['to_org_id'] !== $orgId) {
            throw new \InvalidArgumentException('collab.errors.not_request_recipient');
        }
        if ((int)$request['from_org_id'] === $orgId) {
            throw new \InvalidArgumentException('collab.errors.cannot_respond_own_request');
        }

        // Record the response
        $stmt = $pdo->prepare(
            "INSERT INTO collab_request_responses (request_id, org_id, response, message)
             VALUES (:req_id, :org_id, :response, :msg)
             ON CONFLICT (request_id, org_id) DO UPDATE SET
                response = EXCLUDED.response, message = EXCLUDED.message"
        );
        $stmt->execute([
            ':req_id'   => $requestId,
            ':org_id'   => $orgId,
            ':response' => $response,
            ':msg'      => $message,
        ]);

        // For targeted requests, update the request status directly
        if ($isTargeted) {
            $stmt = $pdo->prepare(
                'UPDATE collab_requests SET status = :status WHERE id = :id'
            );
            $stmt->execute([':status' => $response, ':id' => $requestId]);
        }
        // For broadcast requests, the request stays 'pending' (other orgs
        // can still respond). It will be marked 'expired' when expires_at
        // passes (cron job, future) or never if no expiry.

        return [
            'request_id' => $requestId,
            'org_id'     => $orgId,
            'response'   => $response,
            'message'    => $message,
        ];
    }

    // -------------------------------------------------------------------------
    // Formatting helpers
    // -------------------------------------------------------------------------

    /**
     * Format a raw request row, resolving org names (never IPs).
     */
    private function formatRequest(array $row): array
    {
        $fromOrg = $this->resolveOrg((int)$row['from_org_id']);
        $toOrg   = $row['to_org_id'] !== null
            ? $this->resolveOrg((int)$row['to_org_id'])
            : null;

        return [
            'id'           => (int)$row['id'],
            'from_org'     => $fromOrg,
            'to_org'       => $toOrg,
            'is_broadcast' => $row['to_org_id'] === null,
            'request_type' => $row['request_type'],
            'message'      => $row['message'],
            'status'       => $row['status'],
            'expires_at'   => $row['expires_at'],
            'notified_at'  => $row['notified_at'],
            'created_at'   => $row['created_at'],
        ];
    }

    /**
     * Format a list of raw request rows.
     */
    private function formatRequestList(array $rows): array
    {
        return array_map([$this, 'formatRequest'], $rows);
    }

    // -------------------------------------------------------------------------
    // Event Sharing
    // -------------------------------------------------------------------------

    /**
     * Create an event share (targeted or broadcast).
     *
     * For targeted: one row per target org (to_org_ids non-empty).
     * For broadcast: one row with to_org_id=NULL.
     *
     * @param array $data from_org_id, to_org_ids (array, empty=broadcast),
     *                    event_data (JSONB snapshot), message,
     *                    starcomms_available (bool), starcomms_host_org_id (int|null),
     *                    starcomms_host_org_name (string|null)
     * @return array{shares: array} Created share records
     */
    public function createEventShare(array $data): array
    {
        $fromOrgId = (int)($data['from_org_id'] ?? 0);
        if (!$this->orgIsActive($fromOrgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        // Validate sender has event sharing enabled
        if (!$this->orgSharesEvents($fromOrgId)) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_enabled');
        }

        $toOrgIds = $data['to_org_ids'] ?? [];
        if (!is_array($toOrgIds)) {
            $toOrgIds = [];
        }
        $toOrgIds = array_values(array_unique(array_filter(array_map('intval', $toOrgIds), fn($v) => $v > 0)));

        // Validate each target org is in sender's discovery (open or friends_only+friend)
        $discoveryOrgs = $this->discovery($fromOrgId);
        $discoverableIds = array_map(fn($entry) => $entry['org']['id'], $discoveryOrgs);

        foreach ($toOrgIds as $targetId) {
            if ($targetId === $fromOrgId) {
                throw new \InvalidArgumentException('collab.errors.cannot_request_self');
            }
            if (!$this->orgIsActive($targetId)) {
                throw new \InvalidArgumentException('collab.errors.target_not_active');
            }
            if (!in_array($targetId, $discoverableIds, true)) {
                throw new \InvalidArgumentException('collab.errors.target_closed');
            }
        }

        $message = trim((string)($data['message'] ?? ''));
        if (mb_strlen($message) > 2000) {
            $message = mb_substr($message, 0, 2000);
        }

        $eventData = $data['event_data'] ?? [];
        if (!is_array($eventData)) {
            $eventData = [];
        }
        // Ensure starcomms fields are present
        $eventData['starcomms_available'] = (bool)($data['starcomms_available'] ?? false);
        $eventData['starcomms_host_org_id'] = $data['starcomms_host_org_id'] ?? null;
        $eventData['starcomms_host_org_name'] = $data['starcomms_host_org_name'] ?? null;

        $originalEventRef = (string)($data['original_event_ref'] ?? '');

        $pdo = $this->collabDb()->getConnection();
        $shares = [];

        // --- Idempotency: check for existing active shares for this event ---
        $existingShares = $this->getEventSharesForEvent($fromOrgId, $originalEventRef);
        $hasExistingBroadcast = false;
        $existingTargetOrgIds = [];
        $firstShareId = null;

        foreach ($existingShares as $existing) {
            if ($firstShareId === null) {
                $firstShareId = $existing['id'];
            }
            if ($existing['is_broadcast']) {
                $hasExistingBroadcast = true;
            } elseif ($existing['to_org'] !== null) {
                $existingTargetOrgIds[] = $existing['to_org']['id'];
            }
        }

        if (empty($toOrgIds)) {
            // Broadcast requested
            if ($hasExistingBroadcast) {
                // Already broadcast — reject, can't re-broadcast
                throw new \InvalidArgumentException('collab.errors.event_share_already_broadcast');
            }
            // If there are existing targeted shares, adding a broadcast would be
            // contradictory — reject and tell the user to cancel targeted first
            if (!empty($existingTargetOrgIds)) {
                throw new \InvalidArgumentException('collab.errors.event_share_has_targeted');
            }
            // Insert new broadcast row
            $stmt = $pdo->prepare(
                'INSERT INTO collab_event_shares
                    (from_org_id, to_org_id, original_event_ref, status, message,
                     event_data, event_data_updated_at, created_at)
                 VALUES (:from, NULL, :ref, :pending, :msg, :data, NOW(), NOW())
                 RETURNING id, from_org_id, to_org_id, original_event_ref, status,
                           message, event_data, event_data_updated_at, notified_at,
                           expires_at, created_at'
            );
            $stmt->execute([
                ':from'   => $fromOrgId,
                ':ref'    => $originalEventRef,
                ':pending'=> 'pending',
                ':msg'    => $message,
                ':data'   => json_encode($eventData),
            ]);
            $shares[] = $this->formatEventShare($stmt->fetch());
        } else {
            // Targeted: one row per target — skip orgs that already have a share
            if ($hasExistingBroadcast) {
                // Can't add targeted if broadcast already exists
                throw new \InvalidArgumentException('collab.errors.event_share_already_broadcast');
            }
            $newTargetIds = array_diff($toOrgIds, $existingTargetOrgIds);
            
            foreach ($toOrgIds as $targetId) {
                $stmt = $pdo->prepare(
                    'INSERT INTO collab_event_shares
                        (from_org_id, to_org_id, original_event_ref, status, message,
                         event_data, event_data_updated_at, created_at)
                     VALUES (:from, :to, :ref, :pending, :msg, :data, NOW(), NOW())
                     RETURNING id, from_org_id, to_org_id, original_event_ref, status,
                               message, event_data, event_data_updated_at, notified_at,
                               expires_at, created_at'
                );
                $stmt->execute([
                    ':from'   => $fromOrgId,
                    ':to'     => $targetId,
                    ':ref'    => $originalEventRef,
                    ':pending'=> 'pending',
                    ':msg'    => $message,
                    ':data'   => json_encode($eventData),
                ]);
                $shares[] = $this->formatEventShare($stmt->fetch());
            }
        }

        // If no new shares were created (all targets already invited), return
        // the existing shares so the caller gets the current state.
        if (empty($shares) && $firstShareId !== null) {
            $existingRows = $this->getEventSharesForEvent($fromOrgId, $originalEventRef);
            foreach ($existingRows as $existing) {
                $rawRow = $this->getRawEventShare($existing['id']);
                if ($rawRow !== null) {
                    $shares[] = $this->formatEventShare($rawRow);
                }
            }
        }

        return ['shares' => $shares];
    }

    /**
     * List all event shares for a given event (by original_event_ref + from_org_id).
     *
     * Aggregates all share rows (broadcast + targeted) for the same event,
     * attaching responses to each. Used by the container share modal to show
     * the current sharing state.
     *
     * @return array List of formatted shares (with responses)
     */
    public function getEventSharesForEvent(int $fromOrgId, string $originalEventRef): array
    {
        if ($originalEventRef === '') {
            return [];
        }
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT id, from_org_id, to_org_id, original_event_ref, status,
                    message, event_data, event_data_updated_at, notified_at,
                    expires_at, created_at
             FROM collab_event_shares
             WHERE from_org_id = :from AND original_event_ref = :ref
               AND status <> 'cancelled'
             ORDER BY created_at ASC"
        );
        $stmt->execute([':from' => $fromOrgId, ':ref' => $originalEventRef]);
        $shares = [];
        foreach ($stmt->fetchAll() as $row) {
            $share = $this->formatEventShare($row);
            $share['responses'] = $this->getEventShareResponses($share['id']);
            $shares[] = $share;
        }
        return $shares;
    }

    /**
     * Cancel a specific targeted event share for a single recipient org.
     *
     * Only the sender can cancel. Sets the share row status to 'cancelled'.
     * Does NOT affect other share rows for the same event.
     *
     * @param int $shareId The specific share row to cancel
     * @param int $fromOrgId The sender org id (for authorization)
     * @param int $toOrgId The recipient org id (must match the share's to_org_id)
     */
    public function cancelEventShareForOrg(int $shareId, int $fromOrgId, int $toOrgId): array
    {
        $pdo = $this->collabDb()->getConnection();

        $share = $this->getRawEventShare($shareId);
        if ($share === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_found');
        }
        if ((int)$share['from_org_id'] !== $fromOrgId) {
            throw new \InvalidArgumentException('collab.errors.not_event_share_recipient');
        }
        // Only targeted shares can be cancelled per-org
        if ($share['to_org_id'] === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_is_broadcast');
        }
        if ((int)$share['to_org_id'] !== $toOrgId) {
            throw new \InvalidArgumentException('collab.errors.not_event_share_recipient');
        }

        $stmt = $pdo->prepare(
            "UPDATE collab_event_shares SET status = 'cancelled' WHERE id = :id"
        );
        $stmt->execute([':id' => $shareId]);

        return ['success' => true];
    }

    /**
     * Update the event_data snapshot for a share (sender pushes metadata update).
     */
    public function updateEventShareData(int $shareId, int $orgId, array $eventData): array
    {
        $pdo = $this->collabDb()->getConnection();

        // Validate caller is the sender
        $share = $this->getRawEventShare($shareId);
        if ($share === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_found');
        }
        if ((int)$share['from_org_id'] !== $orgId) {
            throw new \InvalidArgumentException('collab.errors.not_event_share_recipient');
        }

        // Preserve starcomms fields from existing data if not provided
        $existingData = json_decode($share['event_data'] ?? '{}', true) ?: [];
        $eventData['starcomms_available'] = $eventData['starcomms_available'] ?? ($existingData['starcomms_available'] ?? false);
        $eventData['starcomms_host_org_id'] = $eventData['starcomms_host_org_id'] ?? ($existingData['starcomms_host_org_id'] ?? null);
        $eventData['starcomms_host_org_name'] = $eventData['starcomms_host_org_name'] ?? ($existingData['starcomms_host_org_name'] ?? null);

        $stmt = $pdo->prepare(
            'UPDATE collab_event_shares
             SET event_data = :data, event_data_updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([
            ':data' => json_encode($eventData),
            ':id'   => $shareId,
        ]);

        return ['success' => true];
    }

    /**
     * Cancel an outgoing event share (sender cancels).
     */
    public function cancelEventShare(int $shareId, int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();

        $share = $this->getRawEventShare($shareId);
        if ($share === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_found');
        }
        if ((int)$share['from_org_id'] !== $orgId) {
            throw new \InvalidArgumentException('collab.errors.not_event_share_recipient');
        }

        $stmt = $pdo->prepare(
            "UPDATE collab_event_shares SET status = 'cancelled' WHERE id = :id"
        );
        $stmt->execute([':id' => $shareId]);

        return ['success' => true];
    }

    /**
     * List incoming event shares for an org.
     *
     * @param bool $markNotified If true, atomically mark as notified and return only new.
     */
    public function listIncomingEventShares(int $orgId, bool $markNotified = false): array
    {
        $pdo = $this->collabDb()->getConnection();

        if ($markNotified) {
            $stmt = $pdo->prepare(
                "UPDATE collab_event_shares
                 SET notified_at = NOW()
                 WHERE status = 'pending'
                   AND notified_at IS NULL
                   AND (to_org_id = :org_id OR to_org_id IS NULL)
                   AND from_org_id <> :org_id2
                 RETURNING id, from_org_id, to_org_id, original_event_ref, status,
                           message, event_data, event_data_updated_at, notified_at,
                           expires_at, created_at"
            );
            $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
            $rows = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                "SELECT id, from_org_id, to_org_id, original_event_ref, status,
                        message, event_data, event_data_updated_at, notified_at,
                        expires_at, created_at
                 FROM collab_event_shares
                 WHERE status = 'pending'
                   AND (to_org_id = :org_id OR to_org_id IS NULL)
                   AND from_org_id <> :org_id2
                 ORDER BY created_at DESC"
            );
            $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
            $rows = $stmt->fetchAll();
        }

        return array_map([$this, 'formatEventShare'], $rows);
    }

    /**
     * List outgoing event shares for an org (with responses).
     */
    public function listOutgoingEventShares(int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();

        $stmt = $pdo->prepare(
            'SELECT id, from_org_id, to_org_id, original_event_ref, status,
                    message, event_data, event_data_updated_at, notified_at,
                    expires_at, created_at
             FROM collab_event_shares
             WHERE from_org_id = :org_id
             ORDER BY created_at DESC'
        );
        $stmt->execute([':org_id' => $orgId]);
        $shares = [];
        foreach ($stmt->fetchAll() as $row) {
            $share = $this->formatEventShare($row);
            // Attach responses + participant counts
            $share['responses'] = $this->getEventShareResponses($share['id']);
            $share['participants'] = $this->getEventShareParticipants($share['id']);
            $shares[] = $share;
        }
        return $shares;
    }

    /**
     * Count pending (unnotified) incoming event shares for an org.
     */
    public function countPendingEventShares(int $orgId): int
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM collab_event_shares
             WHERE status = 'pending'
               AND notified_at IS NULL
               AND (to_org_id = :org_id OR to_org_id IS NULL)
               AND from_org_id <> :org_id2"
        );
        $stmt->execute([':org_id' => $orgId, ':org_id2' => $orgId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Accept an event share. Records the response and returns event_data.
     */
    public function acceptEventShare(int $shareId, int $orgId, string $categoryName, string $localEventRef): array
    {
        if (!$this->orgIsActive($orgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        $pdo = $this->collabDb()->getConnection();

        $share = $this->getRawEventShare($shareId);
        if ($share === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_found');
        }
        if ($share['status'] !== 'pending') {
            throw new \InvalidArgumentException('collab.errors.event_share_already_responded');
        }

        // Verify org is a legitimate recipient
        $isTargeted = $share['to_org_id'] !== null;
        if ($isTargeted && (int)$share['to_org_id'] !== $orgId) {
            throw new \InvalidArgumentException('collab.errors.not_event_share_recipient');
        }
        if ((int)$share['from_org_id'] === $orgId) {
            throw new \InvalidArgumentException('collab.errors.cannot_respond_own_event_share');
        }

        // Check not already responded
        $existing = $this->getEventShareResponse($shareId, $orgId);
        if ($existing !== null && $existing['response'] === 'accepted') {
            throw new \InvalidArgumentException('collab.errors.event_share_already_responded');
        }

        // Record the acceptance
        $stmt = $pdo->prepare(
            "INSERT INTO collab_event_responses
                (event_share_id, org_id, response, local_event_ref, category_name, responded_at)
             VALUES (:share_id, :org_id, 'accepted', :ref, :cat, NOW())
             ON CONFLICT (event_share_id, org_id) DO UPDATE SET
                response = 'accepted', local_event_ref = EXCLUDED.local_event_ref,
                category_name = EXCLUDED.category_name, updated_at = NOW()"
        );
        $stmt->execute([
            ':share_id' => $shareId,
            ':org_id'   => $orgId,
            ':ref'      => $localEventRef,
            ':cat'      => $categoryName,
        ]);

        // For targeted shares, update the share status
        if ($isTargeted) {
            $stmt = $pdo->prepare(
                "UPDATE collab_event_shares SET status = 'accepted' WHERE id = :id"
            );
            $stmt->execute([':id' => $shareId]);
        }

        // Return the event_data for local event creation
        return [
            'success'     => true,
            'event_data'  => json_decode($share['event_data'] ?? '{}', true) ?: [],
            'from_org'    => $this->resolveOrg((int)$share['from_org_id']),
        ];
    }

    /**
     * Update the local_event_ref on an existing accepted response.
     *
     * Called by the container after it creates its local event copy, so the
     * "Accepted Event Shares" card can link back to the local event page.
     * Only updates if the response is 'accepted' for this org.
     */
    public function updateEventShareLocalRef(int $shareId, int $orgId, string $localEventRef): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "UPDATE collab_event_responses
             SET local_event_ref = :ref, updated_at = NOW()
             WHERE event_share_id = :share_id AND org_id = :org_id
               AND response = 'accepted'"
        );
        $stmt->execute([
            ':share_id' => $shareId,
            ':org_id'   => $orgId,
            ':ref'      => $localEventRef,
        ]);
        return ['success' => true];
    }

    /**
     * Decline an event share.
     */
    public function declineEventShare(int $shareId, int $orgId, string $message = ''): array
    {
        $pdo = $this->collabDb()->getConnection();

        $share = $this->getRawEventShare($shareId);
        if ($share === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_found');
        }
        if ($share['status'] !== 'pending') {
            throw new \InvalidArgumentException('collab.errors.event_share_already_responded');
        }

        $isTargeted = $share['to_org_id'] !== null;
        if ($isTargeted && (int)$share['to_org_id'] !== $orgId) {
            throw new \InvalidArgumentException('collab.errors.not_event_share_recipient');
        }
        if ((int)$share['from_org_id'] === $orgId) {
            throw new \InvalidArgumentException('collab.errors.cannot_respond_own_event_share');
        }

        // Record the decline
        $stmt = $pdo->prepare(
            "INSERT INTO collab_event_responses
                (event_share_id, org_id, response, message, responded_at)
             VALUES (:share_id, :org_id, 'declined', :msg, NOW())
             ON CONFLICT (event_share_id, org_id) DO UPDATE SET
                response = 'declined', message = EXCLUDED.message, updated_at = NOW()"
        );
        $stmt->execute([
            ':share_id' => $shareId,
            ':org_id'   => $orgId,
            ':msg'      => $message,
        ]);

        // For targeted shares, update the share status
        if ($isTargeted) {
            $stmt = $pdo->prepare(
                "UPDATE collab_event_shares SET status = 'declined' WHERE id = :id"
            );
            $stmt->execute([':id' => $shareId]);
        }

        return ['success' => true];
    }

    /**
     * Withdraw from an accepted event share.
     *
     * Sets response='withdrawn', deletes participant count + starcomms members.
     * Other orgs see the withdrawal on next poll.
     */
    public function withdrawEventShare(int $shareId, int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();

        // Check that this org previously accepted
        $response = $this->getEventShareResponse($shareId, $orgId);
        if ($response === null || $response['response'] !== 'accepted') {
            throw new \InvalidArgumentException('collab.errors.event_share_not_accepted');
        }

        // Update response to withdrawn
        $stmt = $pdo->prepare(
            "UPDATE collab_event_responses
             SET response = 'withdrawn', updated_at = NOW()
             WHERE event_share_id = :share_id AND org_id = :org_id"
        );
        $stmt->execute([':share_id' => $shareId, ':org_id' => $orgId]);

        // Delete participant count
        $stmt = $pdo->prepare(
            'DELETE FROM collab_event_participants
             WHERE event_share_id = :share_id AND org_id = :org_id'
        );
        $stmt->execute([':share_id' => $shareId, ':org_id' => $orgId]);

        // Delete starcomms members
        $stmt = $pdo->prepare(
            'DELETE FROM collab_event_starcomms_members
             WHERE event_share_id = :share_id AND org_id = :org_id'
        );
        $stmt->execute([':share_id' => $shareId, ':org_id' => $orgId]);

        return ['success' => true];
    }

    /**
     * Update (upsert) the participant count for an org in a share.
     */
    public function updateEventShareParticipants(int $shareId, int $orgId, int $count, array $vehicleList = []): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO collab_event_participants
                (event_share_id, org_id, participant_count, vehicle_list, updated_at)
             VALUES (:share_id, :org_id, :count, :vehicles, NOW())
             ON CONFLICT (event_share_id, org_id) DO UPDATE SET
                participant_count = EXCLUDED.participant_count,
                vehicle_list = EXCLUDED.vehicle_list,
                updated_at = NOW()'
        );
        $stmt->execute([
            ':share_id' => $shareId,
            ':org_id'   => $orgId,
            ':count'    => max(0, $count),
            ':vehicles' => json_encode(array_values($vehicleList)),
        ]);

        return ['success' => true];
    }

    /**
     * Get a single event share detail (share + participants).
     *
     * Returns the formatted share (with from_org/to_org resolved) plus the
     * list of accepted-org participant counts. Used by the container event
     * page and the bot to render cross-org participant info.
     *
     * @return array{share: array|null, participants: array}|null
     */
    public function getEventShareDetail(int $shareId): ?array
    {
        $row = $this->getRawEventShare($shareId);
        if ($row === null) {
            return null;
        }
        return [
            'share'        => $this->formatEventShare($row),
            'responses'    => $this->getEventShareResponses($shareId),
            'participants' => $this->getEventShareParticipants($shareId),
        ];
    }

    /**
     * List incoming event shares already accepted by an org.
     *
     * Queries collab_event_responses WHERE org_id = :org AND response =
     * 'accepted', JOINed with collab_event_shares (status != 'cancelled').
     * Each returned share is enriched with the local_event_ref recorded at
     * accept time so the container can link to its local event copy.
     *
     * @return list<array>
     */
    public function listAcceptedIncomingShares(int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT s.id, s.from_org_id, s.to_org_id, s.original_event_ref,
                    s.status, s.message, s.event_data, s.event_data_updated_at,
                    s.notified_at, s.expires_at, s.created_at,
                    r.local_event_ref, r.category_name, r.responded_at
             FROM collab_event_responses r
             JOIN collab_event_shares s ON s.id = r.event_share_id
             WHERE r.org_id = :org_id
               AND r.response = 'accepted'
               AND s.status <> 'cancelled'
             ORDER BY r.responded_at DESC"
        );
        $stmt->execute([':org_id' => $orgId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $share = $this->formatEventShare($row);
            $share['local_event_ref'] = $row['local_event_ref'];
            $share['category_name']   = $row['category_name'];
            $share['responded_at']    = $row['responded_at'];
            $out[] = $share;
        }
        return $out;
    }

    /**
     * Get participant counts for all accepted orgs in a share.
     */
    public function getEventShareParticipants(int $shareId): array
    {
        $pdo = $this->collabDb()->getConnection();
        // Include both accepted recipient orgs (via collab_event_responses)
        // AND the sender org (from_org_id) which has no response row but
        // pushes its own participant count to collab_event_participants.
        $stmt = $pdo->prepare(
            'SELECT p.org_id, p.participant_count, p.vehicle_list, p.updated_at
             FROM collab_event_participants p
             LEFT JOIN collab_event_responses r
               ON r.event_share_id = p.event_share_id AND r.org_id = p.org_id
             JOIN collab_event_shares s ON s.id = p.event_share_id
             WHERE p.event_share_id = :share_id
               AND (r.response = :accepted OR p.org_id = s.from_org_id)
             ORDER BY p.org_id'
        );
        $stmt->execute([':share_id' => $shareId, ':accepted' => 'accepted']);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $resolved = $this->resolveOrg((int)$row['org_id']);
            if ($resolved === null) {
                continue;
            }
            $out[] = [
                'org'               => $resolved,
                'participant_count' => (int)$row['participant_count'],
                'vehicle_list'      => json_decode($row['vehicle_list'] ?? '[]', true) ?: [],
                'updated_at'        => $row['updated_at'],
            ];
        }
        return $out;
    }

    /**
     * Push per-squad Star Comms member structure for an org.
     *
     * @param array $squads [{squad_name, members: [discord_ids], leader_discord_id}]
     */
    public function pushStarCommsMembers(int $shareId, int $orgId, array $squads): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO collab_event_starcomms_members
                (event_share_id, org_id, squads, updated_at)
             VALUES (:share_id, :org_id, :squads, NOW())
             ON CONFLICT (event_share_id, org_id) DO UPDATE SET
                squads = EXCLUDED.squads, updated_at = NOW()'
        );
        $stmt->execute([
            ':share_id' => $shareId,
            ':org_id'   => $orgId,
            ':squads'   => json_encode($squads),
        ]);

        return ['success' => true];
    }

    /**
     * Get Star Comms member structures for all accepted orgs (excluding one).
     *
     * @param int $excludeOrgId The calling org's id (host excludes itself)
     * @return array [{org: {id,slug,name}, squads: [{squad_name, members, leader_discord_id}]}]
     */
    public function getStarCommsMembers(int $shareId, ?int $excludeOrgId = null): array
    {
        $pdo = $this->collabDb()->getConnection();

        // Return data for orgs that have accepted the share OR the sender
        // (from_org_id). The sender does not have a row in
        // collab_event_responses (only recipients do), but it participates in
        // the relay — it pushes its own squad structure and the host needs it.
        $sql = 'SELECT s.org_id, s.squads, s.updated_at
                FROM collab_event_starcomms_members s
                LEFT JOIN collab_event_shares sh ON sh.id = s.event_share_id
                LEFT JOIN collab_event_responses r
                  ON r.event_share_id = s.event_share_id AND r.org_id = s.org_id
                WHERE s.event_share_id = :share_id
                  AND (r.response = :accepted OR s.org_id = sh.from_org_id)';
        $params = [':share_id' => $shareId, ':accepted' => 'accepted'];
        if ($excludeOrgId !== null) {
            $sql .= ' AND s.org_id <> :exclude';
            $params[':exclude'] = $excludeOrgId;
        }
        $sql .= ' ORDER BY s.org_id';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $resolved = $this->resolveOrg((int)$row['org_id']);
            if ($resolved === null) {
                continue;
            }
            $out[] = [
                'org'    => $resolved,
                'squads' => json_decode($row['squads'] ?? '[]', true) ?: [],
            ];
        }
        return $out;
    }

    /**
     * Push launcher URLs for a partner org (called by the host container).
     *
     * The host mints Star Comms URI launch links per partner net and pushes
     * them here so the partner can fetch and display "Join Star Comms" links.
     * Each launcher entry includes a direct ``starcomms://`` protocol URI
     * (``direct_uri``) and the web launcher page URL (``launcher_url``).
     *
     * @param int   $hostOrgId     The host org pushing (must be the current SC host).
     * @param int   $partnerOrgId  The partner org receiving the links.
     * @param array $launchers     [{squad_name, launcher_url, direct_uri, net_name}]
     */
    public function pushStarCommsLaunchers(int $shareId, int $hostOrgId, int $partnerOrgId, array $launchers): array
    {
        $pdo = $this->collabDb()->getConnection();

        // Verify the pusher is the current Star Comms host for this share
        $share = $this->getRawEventShare($shareId);
        if ($share === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_found');
        }
        $eventData = json_decode($share['event_data'] ?? '{}', true) ?: [];
        $currentHost = $eventData['starcomms_host_org_id'] ?? null;
        if ($currentHost === null || (int)$currentHost !== $hostOrgId) {
            throw new \InvalidArgumentException('collab.errors.starcomms_not_host');
        }

        // Upsert launcher_urls for the partner org row
        $stmt = $pdo->prepare(
            'INSERT INTO collab_event_starcomms_members
                (event_share_id, org_id, squads, launcher_urls, updated_at)
             VALUES (:share_id, :org_id, :squads, :launchers, NOW())
             ON CONFLICT (event_share_id, org_id) DO UPDATE SET
                launcher_urls = EXCLUDED.launcher_urls, updated_at = NOW()'
        );
        $stmt->execute([
            ':share_id'  => $shareId,
            ':org_id'    => $partnerOrgId,
            ':squads'    => '[]',
            ':launchers' => json_encode(array_values($launchers)),
        ]);

        return ['success' => true];
    }

    /**
     * Get launcher URLs for a specific org (called by the partner container).
     *
     * @return array [{squad_name, launcher_url, direct_uri, net_name}]
     */
    public function getStarCommsLaunchers(int $shareId, int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT launcher_urls FROM collab_event_starcomms_members
             WHERE event_share_id = :share_id AND org_id = :org_id'
        );
        $stmt->execute([':share_id' => $shareId, ':org_id' => $orgId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return [];
        }
        return json_decode($row['launcher_urls'] ?? '[]', true) ?: [];
    }

    /**
     * Claim Star Comms hosting for an event share.
     * First-come-first-served: only succeeds if no host is already set.
     * Override defense-in-depth: if the current host has lost
     * share_starcomms eligibility (flag set to false in collab_settings),
     * the claim is allowed to replace them.
     */
    public function claimStarCommsHost(int $shareId, int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();

        $share = $this->getRawEventShare($shareId);
        if ($share === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_found');
        }

        $eventData = json_decode($share['event_data'] ?? '{}', true) ?: [];
        $currentHost = $eventData['starcomms_host_org_id'] ?? null;

        if ($currentHost !== null && (int)$currentHost !== $orgId) {
            // Defense-in-depth override: allow the claim if the current host
            // no longer has share_starcomms enabled in collab_settings.
            if (!$this->orgSharesStarcomms((int)$currentHost)) {
                // Current host lost eligibility — allow takeover
            } else {
                throw new \InvalidArgumentException('collab.errors.starcomms_host_already_claimed');
            }
        }

        // Verify the claiming org is a participant (sender or accepted recipient)
        $fromOrgId = (int)$share['from_org_id'];
        $isSender   = $fromOrgId === $orgId;
        $isAccepted = $this->orgAcceptedShare($shareId, $orgId);
        if (!$isSender && !$isAccepted) {
            throw new \InvalidArgumentException('collab.errors.starcomms_not_eligible');
        }

        // Set this org as host
        $resolved = $this->resolveOrg($orgId);
        $eventData['starcomms_host_org_id'] = $orgId;
        $eventData['starcomms_host_org_name'] = $resolved['name'] ?? '';
        $eventData['starcomms_available'] = true;

        $stmt = $pdo->prepare(
            'UPDATE collab_event_shares
             SET event_data = :data, event_data_updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([
            ':data' => json_encode($eventData),
            ':id'   => $shareId,
        ]);

        return ['success' => true];
    }

    /**
     * Release Star Comms hosting for an event share (internal — called by
     * the host container when Premium is dropped). Only succeeds if the
     * caller is the current host. Clears host fields in event_data.
     */
    public function releaseStarCommsHost(int $shareId, int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();

        $share = $this->getRawEventShare($shareId);
        if ($share === null) {
            throw new \InvalidArgumentException('collab.errors.event_share_not_found');
        }

        $eventData = json_decode($share['event_data'] ?? '{}', true) ?: [];
        $currentHost = $eventData['starcomms_host_org_id'] ?? null;

        if ($currentHost === null) {
            // Already released — idempotent success
            return ['success' => true];
        }
        if ((int)$currentHost !== $orgId) {
            throw new \InvalidArgumentException('collab.errors.starcomms_not_host');
        }

        $eventData['starcomms_host_org_id'] = null;
        $eventData['starcomms_host_org_name'] = null;

        $stmt = $pdo->prepare(
            'UPDATE collab_event_shares
             SET event_data = :data, event_data_updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([
            ':data' => json_encode($eventData),
            ':id'   => $shareId,
        ]);

        return ['success' => true];
    }

    /**
     * Check if an org has share_starcomms enabled in collab_settings.
     */
    private function orgSharesStarcomms(int $orgId): bool
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT share_starcomms FROM collab_settings WHERE org_id = :org_id'
        );
        $stmt->execute([':org_id' => $orgId]);
        $row = $stmt->fetch();
        return $row !== false && (bool)$row['share_starcomms'];
    }

    /**
     * Check if an org has share_events enabled in collab_settings.
     */
    private function orgSharesEvents(int $orgId): bool
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT share_events FROM collab_settings WHERE org_id = :org_id'
        );
        $stmt->execute([':org_id' => $orgId]);
        $row = $stmt->fetch();
        return $row !== false && (bool)$row['share_events'];
    }

    /**
     * Check if an org has accepted a given event share.
     */
    private function orgAcceptedShare(int $shareId, int $orgId): bool
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT 1 FROM collab_event_responses
             WHERE event_share_id = :sid AND org_id = :oid AND response = :accepted'
        );
        $stmt->execute([':sid' => $shareId, ':oid' => $orgId, ':accepted' => 'accepted']);
        return $stmt->fetch() !== false;
    }

    // -------------------------------------------------------------------------
    // Event Share helpers
    // -------------------------------------------------------------------------

    /**
     * Get a raw event share row by id.
     */
    private function getRawEventShare(int $shareId): ?array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, from_org_id, to_org_id, original_event_ref, status,
                    message, event_data, event_data_updated_at, notified_at,
                    expires_at, created_at
             FROM collab_event_shares WHERE id = :id'
        );
        $stmt->execute([':id' => $shareId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Get a single event share response row.
     */
    private function getEventShareResponse(int $shareId, int $orgId): ?array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, event_share_id, org_id, response, local_event_ref,
                    category_name, message, responded_at, updated_at
             FROM collab_event_responses
             WHERE event_share_id = :share_id AND org_id = :org_id'
        );
        $stmt->execute([':share_id' => $shareId, ':org_id' => $orgId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Get all responses for a share.
     */
    private function getEventShareResponses(int $shareId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT org_id, response, local_event_ref, category_name, message,
                    responded_at, updated_at
             FROM collab_event_responses
             WHERE event_share_id = :share_id
             ORDER BY responded_at DESC'
        );
        $stmt->execute([':share_id' => $shareId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $resolved = $this->resolveOrg((int)$row['org_id']);
            if ($resolved === null) {
                continue;
            }
            $out[] = [
                'org'           => $resolved,
                'response'      => $row['response'],
                'category_name' => $row['category_name'],
                'message'       => $row['message'],
                'responded_at'  => $row['responded_at'],
                'updated_at'    => $row['updated_at'],
            ];
        }
        return $out;
    }

    /**
     * Format a raw event share row, resolving org names (never IPs).
     */
    private function formatEventShare(array $row): array
    {
        $fromOrg = $this->resolveOrg((int)$row['from_org_id']);
        $toOrg   = $row['to_org_id'] !== null
            ? $this->resolveOrg((int)$row['to_org_id'])
            : null;

        $eventData = json_decode($row['event_data'] ?? '{}', true) ?: [];

        return [
            'id'                    => (int)$row['id'],
            'from_org'              => $fromOrg,
            'to_org'                => $toOrg,
            'is_broadcast'          => $row['to_org_id'] === null,
            'original_event_ref'    => $row['original_event_ref'],
            'status'                => $row['status'],
            'message'               => $row['message'],
            'event_data'            => $eventData,
            'event_data_updated_at' => $row['event_data_updated_at'],
            'notified_at'           => $row['notified_at'],
            'expires_at'            => $row['expires_at'],
            'created_at'            => $row['created_at'],
        ];
    }

    // -------------------------------------------------------------------------
    // Cross-Org Merchant Trading
    // -------------------------------------------------------------------------
    //
    // Merchants push their asset listings (assets with role_context='merchant'
    // + merchant_price.auec > 0) to the portal. Other orgs browse them and
    // create purchase orders. The workflow is a 3-phase process:
    //   pending → approved → completed
    // (or cancelled/denied at any point).
    // Backward-compat: orders created before 2026-08-23 may still be in the
    // 'receipt_confirmed' intermediate state — that status remains valid in
    // queries and badge maps so those orders can complete normally.
    //
    // All listing data is a JSONB snapshot (names resolved on the container
    // side before push). SC in-game handles are stored on orders so both
    // parties know who to contact in-game.

    /**
     * Push (upsert) all merchant trade listings for an org.
     *
     * Replaces the org's entire listing set: existing rows whose asset_ref is
     * not in the new set are deleted; matching rows are upserted.
     *
     * @param int   $orgId    The seller org id
     * @param array $listings [{asset_ref, asset_snapshot: {name, asset_type, reference_id, quantity, quality, auec_price, location_name, notes}}]
     * @return array{success: bool, count: int}
     */
    public function pushTradeListings(int $orgId, array $listings): array
    {
        if (!$this->orgIsActive($orgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }
        if (!$this->orgSharesTrade($orgId)) {
            throw new \InvalidArgumentException('collab.errors.trade_not_enabled');
        }

        $pdo = $this->collabDb()->getConnection();
        $pdo->beginTransaction();
        try {
            // Collect the set of asset_refs being pushed
            $newRefs = [];
            $upsertStmt = $pdo->prepare(
                'INSERT INTO collab_trade_listings (org_id, asset_ref, asset_snapshot, updated_at)
                 VALUES (:org_id, :asset_ref, :snapshot, NOW())
                 ON CONFLICT (org_id, asset_ref) DO UPDATE SET
                    asset_snapshot = EXCLUDED.asset_snapshot,
                    updated_at = NOW()'
            );

            foreach ($listings as $listing) {
                $ref = trim((string)($listing['asset_ref'] ?? ''));
                if ($ref === '') {
                    continue;
                }
                $snapshot = $listing['asset_snapshot'] ?? [];
                if (!is_array($snapshot)) {
                    $snapshot = [];
                }
                $newRefs[] = $ref;
                $upsertStmt->execute([
                    ':org_id'   => $orgId,
                    ':asset_ref'=> $ref,
                    ':snapshot' => json_encode($snapshot),
                ]);
            }

            // Delete listings whose asset_ref is no longer in the pushed set
            if (!empty($newRefs)) {
                $placeholders = implode(',', array_fill(0, count($newRefs), '?'));
                $delStmt = $pdo->prepare(
                    "DELETE FROM collab_trade_listings
                     WHERE org_id = ? AND asset_ref NOT IN ($placeholders)"
                );
                $delStmt->execute(array_merge([$orgId], $newRefs));
            } else {
                // No listings pushed — delete all for this org
                $delStmt = $pdo->prepare(
                    'DELETE FROM collab_trade_listings WHERE org_id = ?'
                );
                $delStmt->execute([$orgId]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return ['success' => true, 'count' => count($newRefs)];
    }

    /**
     * Get trade listings from all orgs in the caller's discovery list that
     * have share_trade enabled.
     *
     * @param int $orgId The buyer org id (listings from other orgs are returned)
     * @return array [{listing_id, org: {id,slug,name}, asset_ref, asset_snapshot, updated_at}]
     */
    public function getTradeListings(int $orgId): array
    {
        if (!$this->orgIsActive($orgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        // Get the set of orgs visible to the caller (discovery)
        $discoveryOrgs = $this->discovery($orgId);
        $discoverableIds = [];
        foreach ($discoveryOrgs as $entry) {
            // Only include orgs that have share_trade enabled
            if (!empty($entry['share_trade'])) {
                $discoverableIds[] = $entry['org']['id'];
            }
        }

        if (empty($discoverableIds)) {
            return [];
        }

        $pdo = $this->collabDb()->getConnection();
        $placeholders = implode(',', array_fill(0, count($discoverableIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, org_id, asset_ref, asset_snapshot, updated_at
             FROM collab_trade_listings
             WHERE org_id IN ($placeholders)
             ORDER BY updated_at DESC"
        );
        $stmt->execute($discoverableIds);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $resolved = $this->resolveOrg((int)$row['org_id']);
            if ($resolved === null) {
                continue;
            }
            $out[] = [
                'listing_id'     => (int)$row['id'],
                'org'            => $resolved,
                'asset_ref'      => $row['asset_ref'],
                'asset_snapshot' => json_decode($row['asset_snapshot'] ?? '{}', true) ?: [],
                'updated_at'     => $row['updated_at'],
            ];
        }
        return $out;
    }

    /**
     * Get a single trade listing by id.
     *
     * @return array|null
     */
    public function getTradeListing(int $listingId): ?array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, org_id, asset_ref, asset_snapshot, updated_at
             FROM collab_trade_listings WHERE id = :id'
        );
        $stmt->execute([':id' => $listingId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $resolved = $this->resolveOrg((int)$row['org_id']);
        if ($resolved === null) {
            return null;
        }
        return [
            'listing_id'     => (int)$row['id'],
            'org'            => $resolved,
            'asset_ref'      => $row['asset_ref'],
            'asset_snapshot' => json_decode($row['asset_snapshot'] ?? '{}', true) ?: [],
            'updated_at'     => $row['updated_at'],
        ];
    }

    /**
     * Create a trade order (buyer requests to purchase from one seller org).
     *
     * Supports the multi-item (cart) model: $data['items'] is a non-empty
     * array of ['listing_id' => int, 'quantity' => float, 'unit_price' => ?int].
     * All items must belong to the SAME seller org (one cart per org).
     * Each item's asset snapshot is FROZEN at creation time into
     * collab_trade_order_items — later listing re-pushes never mutate it.
     *
     * Legacy single-item callers may omit 'items' and pass the flat
     * listing_id/quantity/auec_unit_price fields (converted to one item).
     *
     * @param array $data from_org_id, items (or legacy listing_id+quantity),
     *                    pay_with_credits, pay_with_auec, notes,
     *                    buyer_sc_handle (string|null), buyer_local_op_id (string)
     * @return array{order_id: int}
     */
    public function createTradeOrder(array $data): array
    {
        $fromOrgId = (int)($data['from_org_id'] ?? 0);
        if (!$this->orgIsActive($fromOrgId)) {
            throw new \InvalidArgumentException('collab.errors.org_not_active');
        }

        // --- Normalize items (cart model with legacy single-item fallback) ---
        $rawItems = $data['items'] ?? null;
        if (!is_array($rawItems) || count($rawItems) === 0) {
            // Legacy single-item payload → synthesize one item
            $legacyListingId = (int)($data['listing_id'] ?? 0);
            $legacyQty = isset($data['quantity']) ? (float)$data['quantity'] : 0.0;
            if ($legacyListingId <= 0 || $legacyQty <= 0) {
                throw new \InvalidArgumentException('collab.errors.trade_items_required');
            }
            $rawItems = [['listing_id' => $legacyListingId, 'quantity' => $legacyQty]];
        }

        // Resolve every listing up-front (also determines the seller org)
        $items = [];
        $toOrgId = 0;
        foreach ($rawItems as $raw) {
            $listingId = (int)($raw['listing_id'] ?? 0);
            $listing = $this->getTradeListing($listingId);
            if ($listing === null) {
                throw new \InvalidArgumentException('collab.errors.trade_listing_not_found');
            }

            $sellerOrgId = $listing['org']['id'];
            if ($sellerOrgId === $fromOrgId) {
                throw new \InvalidArgumentException('collab.errors.cannot_request_self');
            }
            // All items must come from the SAME seller org (one cart per org)
            if ($toOrgId === 0) {
                $toOrgId = $sellerOrgId;
            } elseif ($toOrgId !== $sellerOrgId) {
                throw new \InvalidArgumentException('collab.errors.trade_items_multiple_sellers');
            }

            $quantity = (float)($raw['quantity'] ?? 0);
            if ($quantity <= 0) {
                throw new \InvalidArgumentException('collab.errors.trade_invalid_quantity');
            }

            $snapshot = $listing['asset_snapshot'];
            $availableQty = (float)($snapshot['quantity'] ?? 0);
            if ($quantity > $availableQty) {
                throw new \InvalidArgumentException('collab.errors.trade_quantity_exceeds_available');
            }

            // Unit price: explicit from buyer (frozen cart price) or live listing price
            $unitPrice = (int)($raw['unit_price'] ?? ($snapshot['auec_price'] ?? 0));

            $items[] = [
                'listing_id' => $listingId,
                'asset_ref'  => $listing['asset_ref'] ?? '',
                'snapshot'   => $snapshot,
                'quantity'   => $quantity,
                'unit_price' => $unitPrice,
            ];
        }

        if (count($items) === 0) {
            throw new \InvalidArgumentException('collab.errors.trade_items_required');
        }

        // Validate buyer is in seller's discovery (seller must be visible to buyer)
        $discoveryOrgs = $this->discovery($fromOrgId);
        $discoverableIds = array_map(fn($entry) => $entry['org']['id'], $discoveryOrgs);
        if (!in_array($toOrgId, $discoverableIds, true)) {
            throw new \InvalidArgumentException('collab.errors.target_closed');
        }

        // Validate seller still has share_trade enabled
        if (!$this->orgSharesTrade($toOrgId)) {
            throw new \InvalidArgumentException('collab.errors.trade_not_enabled');
        }

        // Order-level totals (for legacy fields + buyer display)
        $totalQty = 0.0;
        $totalAuec = 0;
        foreach ($items as $item) {
            $totalQty += $item['quantity'];
            $totalAuec += (int)round($item['unit_price'] * $item['quantity']);
        }
        $firstItem = $items[0];

        $payWithCredits = (bool)($data['pay_with_credits'] ?? false);
        $payWithAuec = (bool)($data['pay_with_auec'] ?? false);
        $notes = trim((string)($data['notes'] ?? ''));
        if (mb_strlen($notes) > 2000) {
            $notes = mb_substr($notes, 0, 2000);
        }

        $buyerScHandle = $data['buyer_sc_handle'] ?? null;
        $buyerScHandle = ($buyerScHandle !== null && $buyerScHandle !== '') ? substr(trim((string)$buyerScHandle), 0, 64) : null;

        $buyerLocalOpId = trim((string)($data['buyer_local_op_id'] ?? ''));

        $pdo = $this->collabDb()->getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO collab_trade_orders
                    (listing_id, from_org_id, to_org_id, quantity, auec_unit_price,
                     pay_with_credits, pay_with_auec, notes, status,
                     buyer_local_op_id, buyer_sc_handle, created_at)
                 VALUES (:listing_id, :from, :to, :qty, :auec_price,
                         :pay_credits, :pay_auec, :notes, :pending,
                         :buyer_op, :buyer_handle, NOW())
                 RETURNING id'
            );
            $stmt->execute([
                ':listing_id'   => $firstItem['listing_id'],
                ':from'         => $fromOrgId,
                ':to'           => $toOrgId,
                ':qty'          => $totalQty,
                ':auec_price'   => $firstItem['unit_price'],
                // PDO with native prepared statements (EMULATE_PREPARES=false) sends
                // PHP false as an empty string which PostgreSQL rejects for boolean
                // columns. Cast to 't'/'f' PostgreSQL boolean literals.
                ':pay_credits'  => $payWithCredits ? 't' : 'f',
                ':pay_auec'     => $payWithAuec ? 't' : 'f',
                ':notes'        => $notes,
                ':pending'      => 'pending',
                ':buyer_op'     => $buyerLocalOpId,
                ':buyer_handle' => $buyerScHandle,
            ]);
            $orderId = (int)$stmt->fetchColumn();

            // Insert the per-item rows with FROZEN snapshots
            $itemStmt = $pdo->prepare(
                'INSERT INTO collab_trade_order_items
                    (order_id, listing_id, asset_ref, asset_snapshot,
                     quantity, unit_price, created_at)
                 VALUES (:order_id, :listing_id, :asset_ref, :snapshot,
                         :qty, :unit_price, NOW())'
            );
            foreach ($items as $item) {
                $itemStmt->execute([
                    ':order_id'   => $orderId,
                    ':listing_id' => $item['listing_id'],
                    ':asset_ref'  => $item['asset_ref'],
                    ':snapshot'   => json_encode($item['snapshot']),
                    ':qty'        => $item['quantity'],
                    ':unit_price' => $item['unit_price'],
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return ['order_id' => $orderId];
    }

    /**
     * List incoming trade orders for an org (orders where this org is the seller).
     *
     * @param bool $markNotified If true, atomically mark as notified and return only new.
     * @return array [{order data with listing snapshot + buyer org}]
     */
    public function listIncomingTradeOrders(int $orgId, bool $markNotified = false): array
    {
        $pdo = $this->collabDb()->getConnection();

        if ($markNotified) {
            $stmt = $pdo->prepare(
                "UPDATE collab_trade_orders
                 SET notified_at = NOW()
                 WHERE to_org_id = :org_id
                   AND notified_at IS NULL
                   AND status IN ('pending', 'approved', 'receipt_confirmed', 'auec_confirmed')
                 RETURNING id, listing_id, from_org_id, to_org_id, quantity,
                           auec_unit_price, pay_with_credits, pay_with_auec,
                           notes, status, buyer_local_op_id, seller_local_op_id,
                           buyer_sc_handle, seller_sc_handle, notified_at, created_at,
                           buyer_receipt_confirmed, seller_auec_confirmed"
            );
            $stmt->execute([':org_id' => $orgId]);
            $rows = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                "SELECT id, listing_id, from_org_id, to_org_id, quantity,
                        auec_unit_price, pay_with_credits, pay_with_auec,
                        notes, status, buyer_local_op_id, seller_local_op_id,
                        buyer_sc_handle, seller_sc_handle, notified_at, created_at,
                        buyer_receipt_confirmed, seller_auec_confirmed
                 FROM collab_trade_orders
                 WHERE to_org_id = :org_id
                   AND status IN ('pending', 'approved', 'receipt_confirmed', 'auec_confirmed')
                 ORDER BY created_at DESC"
            );
            $stmt->execute([':org_id' => $orgId]);
            $rows = $stmt->fetchAll();
        }

        return array_map(fn($row) => $this->formatTradeOrder($row), $rows);
    }

    /**
     * List outgoing trade orders for an org (orders where this org is the buyer).
     *
     * @return array [{order data with listing snapshot + seller org}]
     */
    public function listOutgoingTradeOrders(int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT id, listing_id, from_org_id, to_org_id, quantity,
                    auec_unit_price, pay_with_credits, pay_with_auec,
                    notes, status, buyer_local_op_id, seller_local_op_id,
                    buyer_sc_handle, seller_sc_handle, notified_at, created_at,
                    buyer_receipt_confirmed, seller_auec_confirmed
             FROM collab_trade_orders
             WHERE from_org_id = :org_id
             ORDER BY created_at DESC"
        );
        $stmt->execute([':org_id' => $orgId]);
        return array_map(fn($row) => $this->formatTradeOrder($row), $stmt->fetchAll());
    }

    /**
     * Update the status of a trade order.
     *
     * Validates that the calling org is either the buyer or the seller.
     * Optionally sets buyer_local_op_id / seller_local_op_id / seller_sc_handle.
     *
     * @param int         $orderId  The order id
     * @param int         $orgId    The calling org id (buyer or seller)
     * @param string      $status   New status (pending|approved|receipt_confirmed|completed|cancelled|denied)
     * @param string|null $localOpId Optional local operation id to store
     * @param string|null $scHandle  Optional seller SC handle (set on approve)
     * @param array|null  $items     Optional per-item confirmed quantities (on approve)
     * @return array{success: bool}
     */
    public function updateTradeOrderStatus(int $orderId, int $orgId, string $status, ?string $localOpId = null, ?string $scHandle = null, ?array $items = null): array
    {
        $validStatuses = ['pending', 'approved', 'receipt_confirmed', 'auec_confirmed', 'completed', 'cancelled', 'denied'];
        if (!in_array($status, $validStatuses, true)) {
            throw new \InvalidArgumentException('collab.errors.trade_invalid_status');
        }

        $pdo = $this->collabDb()->getConnection();
        $order = $this->getRawTradeOrder($orderId);
        if ($order === null) {
            throw new \InvalidArgumentException('collab.errors.trade_order_not_found');
        }

        $isBuyer  = (int)$order['from_org_id'] === $orgId;
        $isSeller = (int)$order['to_org_id'] === $orgId;
        if (!$isBuyer && !$isSeller) {
            throw new \InvalidArgumentException('collab.errors.trade_not_authorized');
        }

        // Build the UPDATE dynamically based on which optional fields are provided
        $sets = ['status = :status', 'updated_at = NOW()'];
        $params = [':id' => $orderId, ':status' => $status];

        if ($localOpId !== null && $localOpId !== '') {
            if ($isBuyer) {
                $sets[] = 'buyer_local_op_id = :buyer_op';
                $params[':buyer_op'] = $localOpId;
            } else {
                $sets[] = 'seller_local_op_id = :seller_op';
                $params[':seller_op'] = $localOpId;
            }
        }

        if ($scHandle !== null && $isSeller) {
            $sets[] = 'seller_sc_handle = :seller_handle';
            $params[':seller_handle'] = ($scHandle !== '') ? substr(trim($scHandle), 0, 64) : null;
        }

        $sql = 'UPDATE collab_trade_orders SET ' . implode(', ', $sets) . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        // Per-item confirmed quantities (seller approval) — validated against
        // the stored items: each confirmed qty must be > 0 and <= ordered qty.
        if ($items !== null && is_array($items) && $status === 'approved') {
            $currentItems = $this->getTradeOrderItems($orderId);
            $byId = [];
            foreach ($currentItems as $ci) {
                $byId[(int)$ci['id']] = $ci;
            }
            foreach ($items as $itemUpdate) {
                $itemId = (int)($itemUpdate['id'] ?? 0);
                if ($itemId <= 0 || !isset($byId[$itemId])) {
                    throw new \InvalidArgumentException('collab.errors.trade_items_invalid');
                }
                $confirmedQty = (float)($itemUpdate['confirmed_quantity'] ?? 0);
                if ($confirmedQty <= 0 || $confirmedQty > (float)$byId[$itemId]['quantity']) {
                    throw new \InvalidArgumentException('collab.errors.trade_items_invalid');
                }
                $upd = $pdo->prepare(
                    'UPDATE collab_trade_order_items
                     SET confirmed_quantity = :qty, updated_at = NOW()
                     WHERE id = :id AND order_id = :order_id'
                );
                $upd->execute([':qty' => $confirmedQty, ':id' => $itemId, ':order_id' => $orderId]);
            }
        }

        return ['success' => true];
    }

    /**
     * Get the per-item rows of a trade order (id, asset_ref, snapshot,
     * quantity, confirmed_quantity, unit_price).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTradeOrderItems(int $orderId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, order_id, listing_id, asset_ref, asset_snapshot,
                    quantity, confirmed_quantity, unit_price, created_at
             FROM collab_trade_order_items
             WHERE order_id = :order_id
             ORDER BY id ASC'
        );
        $stmt->execute([':order_id' => $orderId]);
        $rows = $stmt->fetchAll();

        return array_map(function (array $row): array {
            $snapshot = json_decode((string)$row['asset_snapshot'], true);
            return [
                'id'                 => (int)$row['id'],
                'order_id'           => (int)$row['order_id'],
                'listing_id'         => $row['listing_id'] !== null ? (int)$row['listing_id'] : null,
                'asset_ref'          => $row['asset_ref'],
                'asset_snapshot'     => is_array($snapshot) ? $snapshot : [],
                'quantity'           => (float)$row['quantity'],
                'confirmed_quantity' => $row['confirmed_quantity'] !== null ? (float)$row['confirmed_quantity'] : null,
                'unit_price'         => (int)$row['unit_price'],
                'created_at'         => $row['created_at'],
            ];
        }, $rows);
    }

    /**
     * Get a single trade order by id.
     *
     * @return array|null
     */
    public function getTradeOrder(int $orderId): ?array
    {
        $row = $this->getRawTradeOrder($orderId);
        if ($row === null) {
            return null;
        }
        return $this->formatTradeOrder($row);
    }

    /**
     * Buyer confirms asset receipt — sets buyer_receipt_confirmed=true.
     *
     * The buyer (from_org_id) calls this after receiving the asset in-game.
     * If the seller has already confirmed aUEC (seller_auec_confirmed=true),
     * the order status becomes 'completed'. Otherwise it becomes
     * 'receipt_confirmed' (buyer confirmed, awaiting seller aUEC).
     *
     * Only valid when the order is in a non-terminal state (approved,
     * receipt_confirmed, or auec_confirmed).
     *
     * @param int $orderId The portal order id
     * @param int $orgId   The calling org id (must be the buyer)
     * @return array{success: bool, status: string}
     */
    public function confirmTradeOrderReceipt(int $orderId, int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $order = $this->getRawTradeOrder($orderId);
        if ($order === null) {
            throw new \InvalidArgumentException('collab.errors.trade_order_not_found');
        }

        $isBuyer = (int)$order['from_org_id'] === $orgId;
        if (!$isBuyer) {
            throw new \InvalidArgumentException('collab.errors.trade_not_authorized');
        }

        $currentStatus = $order['status'];
        $validStatuses = ['approved', 'receipt_confirmed', 'auec_confirmed'];
        if (!in_array($currentStatus, $validStatuses, true)) {
            throw new \InvalidArgumentException('collab.errors.trade_invalid_status');
        }

        $sellerConfirmed = (bool)($order['seller_auec_confirmed'] ?? false);
        $newStatus = $sellerConfirmed ? 'completed' : 'receipt_confirmed';

        $stmt = $pdo->prepare(
            'UPDATE collab_trade_orders
             SET buyer_receipt_confirmed = true,
                 status = :status,
                 updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([':id' => $orderId, ':status' => $newStatus]);

        return ['success' => true, 'status' => $newStatus];
    }

    /**
     * Seller confirms aUEC receipt — sets seller_auec_confirmed=true.
     *
     * The seller (to_org_id) calls this after receiving the aUEC payment
     * in-game. If the buyer has already confirmed asset receipt
     * (buyer_receipt_confirmed=true), the order status becomes 'completed'.
     * Otherwise it becomes 'auec_confirmed' (seller confirmed, awaiting
     * buyer receipt).
     *
     * Only valid when the order is in a non-terminal state (approved,
     * receipt_confirmed, or auec_confirmed).
     *
     * @param int $orderId The portal order id
     * @param int $orgId   The calling org id (must be the seller)
     * @return array{success: bool, status: string}
     */
    public function confirmTradeOrderAuec(int $orderId, int $orgId): array
    {
        $pdo = $this->collabDb()->getConnection();
        $order = $this->getRawTradeOrder($orderId);
        if ($order === null) {
            throw new \InvalidArgumentException('collab.errors.trade_order_not_found');
        }

        $isSeller = (int)$order['to_org_id'] === $orgId;
        if (!$isSeller) {
            throw new \InvalidArgumentException('collab.errors.trade_not_authorized');
        }

        $currentStatus = $order['status'];
        $validStatuses = ['approved', 'receipt_confirmed', 'auec_confirmed'];
        if (!in_array($currentStatus, $validStatuses, true)) {
            throw new \InvalidArgumentException('collab.errors.trade_invalid_status');
        }

        $buyerConfirmed = (bool)($order['buyer_receipt_confirmed'] ?? false);
        $newStatus = $buyerConfirmed ? 'completed' : 'auec_confirmed';

        $stmt = $pdo->prepare(
            'UPDATE collab_trade_orders
             SET seller_auec_confirmed = true,
                 status = :status,
                 updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([':id' => $orderId, ':status' => $newStatus]);

        return ['success' => true, 'status' => $newStatus];
    }

    /**
     * Count incoming (unnotified) trade orders for an org.
     */
    public function countIncomingTradeOrders(int $orgId): int
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM collab_trade_orders
             WHERE to_org_id = :org_id
               AND notified_at IS NULL
               AND status IN ('pending', 'approved', 'receipt_confirmed', 'auec_confirmed')"
        );
        $stmt->execute([':org_id' => $orgId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Check if an org has share_trade enabled in collab_settings.
     */
    private function orgSharesTrade(int $orgId): bool
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT share_trade FROM collab_settings WHERE org_id = :org_id'
        );
        $stmt->execute([':org_id' => $orgId]);
        $row = $stmt->fetch();
        return $row !== false && (bool)$row['share_trade'];
    }

    /**
     * Get a raw trade order row by id.
     */
    private function getRawTradeOrder(int $orderId): ?array
    {
        $pdo = $this->collabDb()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, listing_id, from_org_id, to_org_id, quantity,
                    auec_unit_price, pay_with_credits, pay_with_auec,
                    notes, status, buyer_local_op_id, seller_local_op_id,
                    buyer_sc_handle, seller_sc_handle, notified_at, created_at,
                    buyer_receipt_confirmed, seller_auec_confirmed
             FROM collab_trade_orders WHERE id = :id'
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Format a raw trade order row, resolving org names and item snapshots.
     *
     * The items array (from collab_trade_order_items) is the source of truth
     * for cart orders. Legacy order-level fields (asset_snapshot, quantity,
     * auec_unit_price) are populated from the FIRST item when available,
     * falling back to the LIVE listing for pre-cart orders with no frozen
     * snapshot (backward compatibility).
     */
    private function formatTradeOrder(array $row): array
    {
        $buyerOrg  = $this->resolveOrg((int)$row['from_org_id']);
        $sellerOrg = $this->resolveOrg((int)$row['to_org_id']);

        // Per-item rows (cart model). Empty for pre-cart legacy orders that
        // were never backfilled — the legacy live-listing fallback covers them.
        $items = $this->getTradeOrderItems((int)$row['id']);

        // Legacy order-level fields: prefer the FIRST item's frozen snapshot;
        // fall back to the live listing for legacy orders with empty items.
        if (count($items) > 0) {
            $legacySnapshot = $items[0]['asset_snapshot'];
            $legacyQty = $items[0]['quantity'];
            $legacyUnitPrice = $items[0]['unit_price'];
        } else {
            $listing = $this->getTradeListing((int)$row['listing_id']);
            $legacySnapshot = $listing['asset_snapshot'] ?? [];
            $legacyQty = (float)$row['quantity'];
            $legacyUnitPrice = (int)$row['auec_unit_price'];
        }

        return [
            'id'                 => (int)$row['id'],
            'listing_id'         => (int)$row['listing_id'],
            'buyer_org'          => $buyerOrg,
            'seller_org'         => $sellerOrg,
            'items'              => $items,
            'asset_snapshot'     => $legacySnapshot,
            'quantity'           => $legacyQty,
            'auec_unit_price'    => $legacyUnitPrice,
            'pay_with_credits'   => (bool)$row['pay_with_credits'],
            'pay_with_auec'      => (bool)$row['pay_with_auec'],
            'notes'              => $row['notes'],
            'status'             => $row['status'],
            'buyer_local_op_id'  => $row['buyer_local_op_id'],
            'seller_local_op_id' => $row['seller_local_op_id'],
            'buyer_sc_handle'       => $row['buyer_sc_handle'],
            'seller_sc_handle'      => $row['seller_sc_handle'],
            'notified_at'           => $row['notified_at'],
            'created_at'            => $row['created_at'],
            'buyer_receipt_confirmed' => (bool)($row['buyer_receipt_confirmed'] ?? false),
            'seller_auec_confirmed'   => (bool)($row['seller_auec_confirmed'] ?? false),
        ];
    }
}