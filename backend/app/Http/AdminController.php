<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class AdminController
{
    private PDO $pdo;
    private AuthService $auth;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function session(): void
    {
        $admin = $this->requireAdmin('view_dashboard');
        if ($admin === null) return;
        Response::success([
            'admin' => [
                'id' => $admin['id'],
                'username' => $admin['username'],
                'display_name' => $admin['display_name'],
            ],
            'roles' => $admin['roles'],
            'permissions' => $admin['permissions'],
        ]);
    }

    public function overview(): void
    {
        if ($this->requireAdmin('view_dashboard') === null) return;

        $counts = [];
        foreach ([
            'users' => 'SELECT COUNT(*) FROM users',
            'active_users' => 'SELECT COUNT(*) FROM users WHERE banned_at IS NULL OR (ban_expires_at IS NOT NULL AND ban_expires_at <= UTC_TIMESTAMP(6))',
            'banned_users' => 'SELECT COUNT(*) FROM users WHERE banned_at IS NOT NULL AND (ban_expires_at IS NULL OR ban_expires_at > UTC_TIMESTAMP(6))',
            'groups' => "SELECT COUNT(*) FROM chats WHERE type = 'group'",
            'pending_reports' => "SELECT COUNT(*) FROM reports WHERE status = 'pending'",
            'verified_users' => 'SELECT COUNT(*) FROM users WHERE is_verified = 1',
            'verified_groups' => "SELECT COUNT(*) FROM chats WHERE type = 'group' AND is_verified = 1",
        ] as $key => $query) {
            $counts[$key] = (int) $this->pdo->query($query)->fetchColumn();
        }
        Response::success(['counts' => $counts]);
    }

    public function listUsers(): void
    {
        if ($this->requireAdmin('view_users') === null) return;
        $query = trim((string) ($_GET['q'] ?? ''));
        $status = trim((string) ($_GET['status'] ?? 'all'));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $cursor = max(0, (int) ($_GET['offset'] ?? 0));

        $where = [];
        $params = [];
        if ($query !== '') {
            $where[] = '(username LIKE :username OR display_name LIKE :display_name OR id = :exact_id)';
            $like = '%' . addcslashes($query, '%_\\\\') . '%';
            $params['username'] = $like;
            $params['display_name'] = $like;
            $params['exact_id'] = $query;
        }
        if ($status === 'banned') {
            $where[] = 'banned_at IS NOT NULL AND (ban_expires_at IS NULL OR ban_expires_at > UTC_TIMESTAMP(6))';
        } elseif ($status === 'active') {
            $where[] = '(banned_at IS NULL OR (ban_expires_at IS NOT NULL AND ban_expires_at <= UTC_TIMESTAMP(6)))';
        } elseif ($status === 'verified') {
            $where[] = 'is_verified = 1';
        }
        $sql = 'SELECT id, username, display_name, is_verified, banned_at, ban_expires_at, ban_reason, created_at
                FROM users' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') .
                ' ORDER BY created_at DESC LIMIT ' . $limit . ' OFFSET ' . $cursor;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$user) {
            $user['is_verified'] = (bool) $user['is_verified'];
        }
        unset($user);
        Response::success(['users' => $users, 'limit' => $limit, 'offset' => $cursor]);
    }

    public function setUserBan(): void
    {
        $admin = $this->requireAdmin('manage_users');
        if ($admin === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $userId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $banned = is_bool($body['banned'] ?? null) ? $body['banned'] : null;
        $reason = is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        $hours = isset($body['duration_hours']) ? (int) $body['duration_hours'] : 0;
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $userId)
            || $banned === null || ($banned && ($reason === '' || mb_strlen($reason) > 500))
            || $hours < 0 || $hours > 87600) {
            Response::error('VALIDATION_ERROR', 'user_id, banned and a valid reason/duration are required.', 422);
            return;
        }
        if (hash_equals($admin['id'], $userId)) {
            Response::error('SELF_ACTION_FORBIDDEN', 'Administrators cannot ban their own account.', 409);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            // Lock the actor's current role rows and revalidate the permission.
            // This prevents a revoked administrator session snapshot from authorizing a later mutation.
            $actorRolesQuery = $this->pdo->prepare(
                'SELECT role, permissions_json FROM admin_roles
                 WHERE user_id = :id AND revoked_at IS NULL FOR UPDATE'
            );
            $actorRolesQuery->execute(['id' => $admin['id']]);
            $actorRoles = $actorRolesQuery->fetchAll(PDO::FETCH_ASSOC);
            $canManageUsers = false;
            $isSuperAdmin = false;
            foreach ($actorRoles as $actorRole) {
                $defaults = match ($actorRole['role']) {
                    'super_admin' => ['manage_users'],
                    'admin' => ['manage_users'],
                    default => [],
                };
                $custom = $actorRole['permissions_json'] !== null
                    ? json_decode((string) $actorRole['permissions_json'], true)
                    : null;
                if (is_array($custom)) $defaults = array_values(array_intersect($defaults, $custom));
                if (in_array('manage_users', $defaults, true)) $canManageUsers = true;
                if ($actorRole['role'] === 'super_admin' && in_array('manage_users', $defaults, true)) {
                    $isSuperAdmin = true;
                }
            }
            if (!$canManageUsers) {
                $this->pdo->rollBack();
                Response::error('ADMIN_FORBIDDEN', 'Your administrator permission is no longer active.', 403);
                return;
            }

            // setAdminRole locks the target user row before changing admin_roles.
            // Taking the same lock here closes the race where an ordinary user
            // becomes an administrator between the protection check and a ban.
            $targetUser = $this->pdo->prepare('SELECT id FROM users WHERE id = :id LIMIT 1 FOR UPDATE');
            $targetUser->execute(['id' => $userId]);
            if (!$targetUser->fetchColumn()) {
                $this->pdo->rollBack();
                Response::error('USER_NOT_FOUND', 'User not found.', 404);
                return;
            }
            $targetAdmin = $this->pdo->prepare(
                'SELECT role FROM admin_roles
                 WHERE user_id = :id AND revoked_at IS NULL LIMIT 1 FOR UPDATE'
            );
            $targetAdmin->execute(['id' => $userId]);
            if ($targetAdmin->fetchColumn() !== false && !$isSuperAdmin) {
                $this->pdo->rollBack();
                Response::error('ADMIN_TARGET_PROTECTED', 'Only a super administrator can moderate another administrator.', 403);
                return;
            }

            if ($banned) {
                $stmt = $this->pdo->prepare(
                    'UPDATE users SET banned_at = UTC_TIMESTAMP(6),
                     ban_expires_at = CASE WHEN :hours > 0 THEN DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :hours2 HOUR) ELSE NULL END,
                     ban_reason = :reason, banned_by = :admin, updated_at = UTC_TIMESTAMP(6)
                     WHERE id = :id'
                );
                $stmt->execute(['hours' => $hours, 'hours2' => $hours, 'reason' => $reason, 'admin' => $admin['id'], 'id' => $userId]);
                $revoke = $this->pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(6) WHERE user_id = :id AND revoked_at IS NULL');
                $revoke->execute(['id' => $userId]);
                $this->systemMessage($userId, 'Your Teredi account has been suspended. Reason: ' . $reason);
                $this->audit($admin['id'], 'user.banned', 'user', $userId, ['reason' => $reason, 'duration_hours' => $hours]);
            } else {
                $stmt = $this->pdo->prepare(
                    'UPDATE users SET banned_at = NULL, ban_expires_at = NULL, ban_reason = NULL,
                     banned_by = NULL, updated_at = UTC_TIMESTAMP(6) WHERE id = :id'
                );
                $stmt->execute(['id' => $userId]);
                $this->systemMessage($userId, 'Your Teredi account suspension has been lifted.');
                $this->audit($admin['id'], 'user.unbanned', 'user', $userId, []);
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['user_id' => $userId, 'banned' => $banned]);
    }

    public function setUserVerified(): void
    {
        $admin = $this->requireAdmin('verify_accounts');
        if ($admin === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $userId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $verified = is_bool($body['verified'] ?? null) ? $body['verified'] : null;
        if ($userId === '' || $verified === null) {
            Response::error('VALIDATION_ERROR', 'user_id and verified are required.', 422);
            return;
        }
        $exists = $this->pdo->prepare('SELECT id FROM users WHERE id = :id LIMIT 1');
        $exists->execute(['id' => $userId]);
        if (!$exists->fetchColumn()) {
            Response::error('USER_NOT_FOUND', 'User not found.', 404);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('UPDATE users SET is_verified = :verified, updated_at = UTC_TIMESTAMP(6) WHERE id = :id');
            $stmt->execute(['verified' => $verified ? 1 : 0, 'id' => $userId]);
            $this->systemMessage($userId, $verified ? 'Your Teredi account has been verified.' : 'Your Teredi account verification has been removed.');
            $this->audit($admin['id'], $verified ? 'user.verified' : 'user.unverified', 'user', $userId, []);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['user_id' => $userId, 'verified' => $verified]);
    }

    public function listChannels(): void
    {
        if ($this->requireAdmin('view_groups') === null) return;
        $query = trim((string) ($_GET['q'] ?? ''));
        $verified = trim((string) ($_GET['verified'] ?? 'all'));
        $visibility = trim((string) ($_GET['visibility'] ?? 'all'));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $where = ["c.type = 'channel'"];
        $params = [];
        if ($query !== '') {
            $where[] = '(c.title LIKE :title OR c.id = :exact_id OR ch.username LIKE :username)';
            $like = '%' . addcslashes($query, '%_\\\\') . '%';
            $params['title'] = $like;
            $params['exact_id'] = $query;
            $params['username'] = $like;
        }
        if ($verified === 'yes') $where[] = 'c.is_verified = 1';
        if ($verified === 'no') $where[] = 'c.is_verified = 0';
        if (in_array($visibility, ['public', 'private'], true)) $where[] = 'ch.visibility = :visibility';
        if (in_array($visibility, ['public', 'private'], true)) $params['visibility'] = $visibility;
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.title, c.photo_media_id, c.is_verified, c.created_by, c.created_at,
                    ch.username, ch.visibility, u.username AS owner_username, u.display_name AS owner_display_name,
                    (SELECT COUNT(*) FROM chat_members cm WHERE cm.chat_id = c.id) AS member_count
             FROM chats c INNER JOIN channels ch ON ch.chat_id = c.id
             INNER JOIN users u ON u.id = c.created_by
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY c.created_at DESC LIMIT ' . $limit
        );
        $stmt->execute($params);
        $channels = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($channels as &$channel) $channel['is_verified'] = (bool) $channel['is_verified'];
        unset($channel);
        Response::success(['channels' => $channels]);
    }

    public function setChannelVerified(): void
    {
        $admin = $this->requireAdmin('verify_groups');
        if ($admin === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $verified = is_bool($body['verified'] ?? null) ? $body['verified'] : null;
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || $verified === null) {
            Response::error('VALIDATION_ERROR', 'A valid channel chat_id and verified boolean are required.', 422);
            return;
        }
        $owner = $this->pdo->prepare("SELECT created_by FROM chats WHERE id = :id AND type = 'channel' LIMIT 1");
        $owner->execute(['id' => $chatId]);
        $ownerId = $owner->fetchColumn();
        if (!$ownerId) {
            Response::error('CHANNEL_NOT_FOUND', 'Channel not found.', 404);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE chats SET is_verified = :verified,
                 verified_at = CASE WHEN :verified2 = 1 THEN UTC_TIMESTAMP(6) ELSE NULL END,
                 verified_by = CASE WHEN :verified3 = 1 THEN :admin ELSE NULL END,
                 updated_at = UTC_TIMESTAMP(6)
                 WHERE id = :id AND type = 'channel'"
            );
            $stmt->execute([
                'verified' => $verified ? 1 : 0, 'verified2' => $verified ? 1 : 0,
                'verified3' => $verified ? 1 : 0, 'admin' => $admin['id'], 'id' => $chatId,
            ]);
            $this->systemMessage((string) $ownerId, $verified ? 'Your channel has been verified by Teredi.' : 'Your channel verification has been removed.');
            $this->audit($admin['id'], $verified ? 'channel.verified' : 'channel.unverified', 'channel', $chatId, ['owner_id' => $ownerId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'verified' => $verified, 'owner_notified' => true]);
    }

    public function setGroupVerified(): void
    {
        $admin = $this->requireAdmin('verify_groups');
        if ($admin === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $verified = is_bool($body['verified'] ?? null) ? $body['verified'] : null;
        if ($chatId === '' || $verified === null) {
            Response::error('VALIDATION_ERROR', 'chat_id and verified are required.', 422);
            return;
        }
        $owner = $this->pdo->prepare("SELECT created_by FROM chats WHERE id = :id AND type = 'group' LIMIT 1");
        $owner->execute(['id' => $chatId]);
        $ownerId = $owner->fetchColumn();
        if (!$ownerId) {
            Response::error('GROUP_NOT_FOUND', 'Group not found.', 404);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE chats SET is_verified = :verified,
                 verified_at = CASE WHEN :verified2 = 1 THEN UTC_TIMESTAMP(6) ELSE NULL END,
                 verified_by = CASE WHEN :verified3 = 1 THEN :admin ELSE NULL END,
                 updated_at = UTC_TIMESTAMP(6)
                 WHERE id = :id AND type = 'group'"
            );
            $stmt->execute([
                'verified' => $verified ? 1 : 0, 'verified2' => $verified ? 1 : 0,
                'verified3' => $verified ? 1 : 0, 'admin' => $admin['id'], 'id' => $chatId,
            ]);
            $this->systemMessage((string) $ownerId, $verified ? 'Your group has been verified by Teredi.' : 'Your group verification has been removed.');
            $this->audit($admin['id'], $verified ? 'group.verified' : 'group.unverified', 'group', $chatId, ['owner_id' => $ownerId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'verified' => $verified, 'owner_notified' => true]);
    }

    public function listGroups(): void
    {
        if ($this->requireAdmin('view_groups') === null) return;
        $query = trim((string) ($_GET['q'] ?? ''));
        $verified = trim((string) ($_GET['verified'] ?? 'all'));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $where = ["c.type = 'group'"];
        $params = [];
        if ($query !== '') {
            $where[] = '(c.title LIKE :title OR c.id = :exact_id OR u.username LIKE :username)';
            $like = '%' . addcslashes($query, '%_\\\\') . '%';
            $params['title'] = $like;
            $params['exact_id'] = $query;
            $params['username'] = $like;
        }
        if ($verified === 'yes') $where[] = 'c.is_verified = 1';
        if ($verified === 'no') $where[] = 'c.is_verified = 0';
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.title, c.photo_media_id, c.is_verified, c.created_by,
                    c.created_at, u.username AS owner_username, u.display_name AS owner_display_name,
                    (SELECT COUNT(*) FROM chat_members cm WHERE cm.chat_id = c.id) AS member_count
             FROM chats c INNER JOIN users u ON u.id = c.created_by
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY c.created_at DESC LIMIT ' . $limit
        );
        $stmt->execute($params);
        $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($groups as &$group) $group['is_verified'] = (bool) $group['is_verified'];
        unset($group);
        Response::success(['groups' => $groups]);
    }

    public function listAudit(): void
    {
        if ($this->requireAdmin('view_audit') === null) return;
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $stmt = $this->pdo->query(
            'SELECT a.id, a.actor_id, a.action, a.target_type, a.target_id, a.details_json, a.created_at,
                    u.username AS actor_username
             FROM admin_audit_logs a INNER JOIN users u ON u.id = a.actor_id
             ORDER BY a.created_at DESC LIMIT ' . $limit
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['details'] = $row['details_json'] ? json_decode((string) $row['details_json'], true) : [];
            unset($row['details_json']);
        }
        unset($row);
        Response::success(['audit_logs' => $rows]);
    }

    public function listReports(): void
    {
        if ($this->requireAdmin('moderate_reports') === null) return;
        $status = trim((string) ($_GET['status'] ?? 'pending'));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $allowed = ['pending', 'in_review', 'resolved', 'rejected', 'all'];
        if (!in_array($status, $allowed, true)) $status = 'pending';
        $sql = 'SELECT r.id, r.reporter_id, r.target_type, r.target_id, r.message_id, r.reason,
                       r.details, r.status, r.assigned_admin_id, r.resolution_note, r.created_at,
                       u.username AS reporter_username, u.display_name AS reporter_display_name,
                       (SELECT tu.username FROM users tu WHERE tu.id = r.target_id AND r.target_type = \'account\' LIMIT 1) AS target_username,
                       (SELECT tu.display_name FROM users tu WHERE tu.id = r.target_id AND r.target_type = \'account\' LIMIT 1) AS target_display_name,
                       (SELECT tc.title FROM chats tc WHERE tc.id = r.target_id AND r.target_type = \'group\' LIMIT 1) AS target_group_title,
                       (SELECT tm.body FROM messages tm WHERE tm.id = r.message_id LIMIT 1) AS target_message_body,
                       (SELECT tm.message_type FROM messages tm WHERE tm.id = r.message_id LIMIT 1) AS target_message_type,
                       (SELECT tm.chat_id FROM messages tm WHERE tm.id = r.message_id LIMIT 1) AS target_message_chat_id
                FROM reports r INNER JOIN users u ON u.id = r.reporter_id' .
                ($status === 'all' ? '' : ' WHERE r.status = :status') .
                ' ORDER BY r.created_at DESC LIMIT ' . $limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($status === 'all' ? [] : ['status' => $status]);
        Response::success(['reports' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function reviewReport(): void
    {
        $admin = $this->requireAdmin('moderate_reports');
        if ($admin === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $reportId = is_string($body['report_id'] ?? null) ? trim($body['report_id']) : '';
        $status = is_string($body['status'] ?? null) ? trim($body['status']) : '';
        $note = is_string($body['resolution_note'] ?? null) ? trim($body['resolution_note']) : '';
        if ($reportId === '' || !in_array($status, ['in_review', 'resolved', 'rejected'], true) || mb_strlen($note) > 1000) {
            Response::error('VALIDATION_ERROR', 'report_id, valid status and optional resolution_note are required.', 422);
            return;
        }
        $exists = $this->pdo->prepare('SELECT id FROM reports WHERE id = :id LIMIT 1');
        $exists->execute(['id' => $reportId]);
        if (!$exists->fetchColumn()) {
            Response::error('REPORT_NOT_FOUND', 'Report not found.', 404);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE reports SET status = :status, assigned_admin_id = :admin,
                 resolution_note = :note, reviewed_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6)
                 WHERE id = :id'
            );
            $stmt->execute(['status' => $status, 'admin' => $admin['id'], 'note' => $note, 'id' => $reportId]);
            $this->audit($admin['id'], 'report.reviewed', 'report', $reportId, ['status' => $status]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['report_id' => $reportId, 'status' => $status]);
    }

    public function listAdminRoles(): void
    {
        if ($this->requireAdmin('manage_admins') === null) return;
        $stmt = $this->pdo->query(
            'SELECT ar.user_id, u.username, u.display_name, ar.role, ar.granted_by,
                    ar.created_at, ar.updated_at
             FROM admin_roles ar
             INNER JOIN users u ON u.id = ar.user_id
             WHERE ar.revoked_at IS NULL
             ORDER BY ar.role ASC, u.username ASC LIMIT 500'
        );
        Response::success(['administrators' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function setAdminRole(): void
    {
        $admin = $this->requireAdmin('manage_admins');
        if ($admin === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;

        $userId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $role = is_string($body['role'] ?? null) ? trim($body['role']) : '';
        $enabled = is_bool($body['enabled'] ?? null) ? $body['enabled'] : null;
        $allowedRoles = ['admin', 'moderator', 'support', 'super_admin'];
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $userId)
            || !in_array($role, $allowedRoles, true) || $enabled === null) {
            Response::error('VALIDATION_ERROR', 'user_id, a valid role and enabled are required.', 422);
            return;
        }
        if (hash_equals((string) $admin['id'], $userId)) {
            Response::error('SELF_ACTION_FORBIDDEN', 'Administrators cannot change their own roles.', 409);
            return;
        }
        if ($role === 'super_admin' && !in_array('super_admin', $admin['roles'], true)) {
            Response::error('ADMIN_FORBIDDEN', 'Only a super administrator can grant or revoke super administrator access.', 403);
            return;
        }

        $lockName = 'teredi_admin_role_changes';
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
        $lock->execute(['lock_name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            Response::error('ADMIN_ROLE_BUSY', 'Administrator roles are being updated. Try again shortly.', 503);
            return;
        }

        $changed = false;
        try {
            $this->pdo->beginTransaction();
            $userQuery = $this->pdo->prepare(
                'SELECT id, CASE WHEN banned_at IS NOT NULL
                    AND (ban_expires_at IS NULL OR ban_expires_at > UTC_TIMESTAMP(6))
                    THEN 1 ELSE 0 END AS currently_banned
                 FROM users WHERE id = :id LIMIT 1 FOR UPDATE'
            );
            $userQuery->execute(['id' => $userId]);
            $targetUser = $userQuery->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                $this->pdo->rollBack();
                Response::error('USER_NOT_FOUND', 'User not found.', 404);
                return;
            }
            if ($enabled && (int) $targetUser['currently_banned'] === 1) {
                $this->pdo->rollBack();
                Response::error('BANNED_ADMIN_TARGET', 'An actively banned account cannot receive an administrator role.', 409);
                return;
            }

            $current = $this->pdo->prepare(
                'SELECT id, revoked_at FROM admin_roles
                 WHERE user_id = :user AND role = :role LIMIT 1 FOR UPDATE'
            );
            $current->execute(['user' => $userId, 'role' => $role]);
            $existing = $current->fetch(PDO::FETCH_ASSOC);

            if ($enabled) {
                if ($existing) {
                    if ($existing['revoked_at'] !== null) {
                        $update = $this->pdo->prepare(
                            'UPDATE admin_roles SET revoked_at = NULL, granted_by = :admin,
                             updated_at = UTC_TIMESTAMP(6) WHERE id = :id'
                        );
                        $update->execute(['admin' => $admin['id'], 'id' => $existing['id']]);
                        $changed = true;
                    }
                } else {
                    $insert = $this->pdo->prepare(
                        'INSERT INTO admin_roles (user_id, role, permissions_json, granted_by, created_at, updated_at)
                         VALUES (:user, :role, NULL, :admin, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
                    );
                    $insert->execute(['user' => $userId, 'role' => $role, 'admin' => $admin['id']]);
                    $changed = true;
                }
            } elseif ($existing && $existing['revoked_at'] === null) {
                if ($role === 'super_admin') {
                    $count = (int) $this->pdo->query(
                        "SELECT COUNT(*) FROM admin_roles WHERE role = 'super_admin' AND revoked_at IS NULL"
                    )->fetchColumn();
                    if ($count <= 1) {
                        $this->pdo->rollBack();
                        Response::error('LAST_SUPER_ADMIN_PROTECTED', 'The last active super administrator cannot be removed.', 409);
                        return;
                    }
                }
                $revoke = $this->pdo->prepare(
                    'UPDATE admin_roles SET revoked_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6)
                     WHERE id = :id AND revoked_at IS NULL'
                );
                $revoke->execute(['id' => $existing['id']]);
                $changed = $revoke->rowCount() === 1;
            }

            if ($changed) {
                $this->audit($admin['id'], $enabled ? 'admin.role.granted' : 'admin.role.revoked', 'user', $userId, ['role' => $role]);
                $this->systemMessage($userId, $enabled
                    ? 'A Teredi administrator role has been granted to your account: ' . $role . '.'
                    : 'A Teredi administrator role has been removed from your account: ' . $role . '.');
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }

        Response::success(['user_id' => $userId, 'role' => $role, 'enabled' => $enabled, 'changed' => $changed]);
    }

    private function requireAdmin(string $permission): ?array
    {
        $header = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if ($header === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $header = trim((string) ($headers['Authorization'] ?? ''));
        }
        if (!preg_match('/^Bearer\s+([A-Za-z0-9_-]+)$/i', $header, $matches)) {
            Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
            return null;
        }
        $user = $this->auth->authenticateAccessToken($matches[1]);
        if ($user === null) {
            Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT role, permissions_json FROM admin_roles
             WHERE user_id = :id AND revoked_at IS NULL'
        );
        $stmt->execute(['id' => $user['id']]);
        $roles = [];
        $permissions = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $roles[] = $row['role'];
            $rolePermissions = match ($row['role']) {
                'super_admin' => ['view_dashboard', 'view_users', 'view_groups', 'manage_users', 'verify_accounts', 'verify_groups', 'moderate_reports', 'manage_admins', 'view_audit'],
                'admin' => ['view_dashboard', 'view_users', 'view_groups', 'manage_users', 'verify_accounts', 'verify_groups', 'moderate_reports', 'view_audit'],
                'moderator' => ['view_dashboard', 'moderate_reports'],
                'support' => ['view_dashboard', 'view_users'],
                default => [],
            };
            $custom = $row['permissions_json'] !== null
                ? json_decode((string) $row['permissions_json'], true)
                : null;
            // NULL means use the role defaults; an explicit JSON array can only reduce them.
            if (is_array($custom)) {
                $rolePermissions = array_values(array_intersect($rolePermissions, $custom));
            }
            $permissions = array_values(array_unique(array_merge($permissions, $rolePermissions)));
        }
        if (!in_array($permission, $permissions, true)) {
            Response::error('ADMIN_FORBIDDEN', 'You do not have permission to perform this action.', 403);
            return null;
        }
        $user['roles'] = $roles;
        $user['permissions'] = $permissions;
        return $user;
    }

    private function systemMessage(string $userId, string $text): void
    {
        $find = $this->pdo->prepare(
            "SELECT c.id FROM chats c
             INNER JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = :user
             WHERE c.type = 'system' LIMIT 1"
        );
        $find->execute(['user' => $userId]);
        $chatId = $find->fetchColumn();
        if (!$chatId) {
            $chatId = bin2hex(random_bytes(16));
            $create = $this->pdo->prepare(
                "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
                 VALUES (:id, 'system', 'Teredi', :user, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );
            $create->execute(['id' => $chatId, 'user' => $userId]);
            $member = $this->pdo->prepare(
                "INSERT INTO chat_members (chat_id, user_id, role, joined_at)
                 VALUES (:chat, :user, 'owner', UTC_TIMESTAMP(6))"
            );
            $member->execute(['chat' => $chatId, 'user' => $userId]);
        }
        $messageId = bin2hex(random_bytes(16));
        $insert = $this->pdo->prepare(
            "INSERT INTO messages (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
             VALUES (:id, :chat, :sender, :client, 'system', :body, UTC_TIMESTAMP(6))"
        );
        $insert->execute([
            'id' => $messageId, 'chat' => $chatId, 'sender' => $userId,
            'client' => bin2hex(random_bytes(16)), 'body' => $text,
        ]);
        $touchChat = $this->pdo->prepare('UPDATE chats SET updated_at = UTC_TIMESTAMP(6) WHERE id = :chat');
        $touchChat->execute(['chat' => $chatId]);
        $event = $this->pdo->prepare(
            'INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
             VALUES (:event, :user, \'message.created\', :message, :payload, UTC_TIMESTAMP(6))'
        );
        $event->execute([
            'event' => bin2hex(random_bytes(16)), 'user' => $userId, 'message' => $messageId,
            'payload' => json_encode(['chat_id' => $chatId, 'message_id' => $messageId], JSON_THROW_ON_ERROR),
        ]);
    }

    private function audit(string $actorId, string $action, string $targetType, ?string $targetId, array $details): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO admin_audit_logs (actor_id, action, target_type, target_id, details_json, ip_hash, created_at)
             VALUES (:actor, :action, :target_type, :target_id, :details, :ip_hash, UTC_TIMESTAMP(6))'
        );
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $stmt->execute([
            'actor' => $actorId, 'action' => $action, 'target_type' => $targetType,
            'target_id' => $targetId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'ip_hash' => $ip !== '' ? hash('sha256', $ip) : null,
        ]);
    }
}
