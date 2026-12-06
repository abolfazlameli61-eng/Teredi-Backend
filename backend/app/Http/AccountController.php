<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use PDO;

final class AccountController
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    public function sessions(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $query = $this->pdo->prepare(
            'SELECT s.id, s.device_id, s.created_at, s.last_used_at, s.access_expires_at,
                    d.platform, d.device_name
             FROM user_sessions s
             LEFT JOIN user_devices d ON d.id = s.device_id
             WHERE s.user_id = :user AND s.revoked_at IS NULL
               AND s.refresh_expires_at > UTC_TIMESTAMP(6)
             ORDER BY COALESCE(s.last_used_at, s.created_at) DESC LIMIT 50'
        );
        $query->execute(['user' => $auth['user_id']]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['is_current'] = hash_equals((string) $auth['session_id'], (string) $row['id']);
        }
        unset($row);
        Response::success(['sessions' => $rows]);
    }

    public function revokeSession(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $sessionId = is_string($body['session_id'] ?? null) ? trim($body['session_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $sessionId)) {
            Response::error('VALIDATION_ERROR', 'A valid session_id is required.', 422);
            return;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(6)
             WHERE id = :id AND user_id = :user AND revoked_at IS NULL'
        );
        $stmt->execute(['id' => $sessionId, 'user' => $auth['user_id']]);
        Response::success(['revoked' => $stmt->rowCount() === 1]);
    }

    public function revokeOtherSessions(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $stmt = $this->pdo->prepare(
            'UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(6)
             WHERE user_id = :user AND id <> :current AND revoked_at IS NULL'
        );
        $stmt->execute(['user' => $auth['user_id'], 'current' => $auth['session_id']]);
        Response::success(['revoked_count' => $stmt->rowCount()]);
    }

    public function getPrivacy(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $this->ensurePrivacy((string) $auth['user_id']);
        $stmt = $this->pdo->prepare(
            'SELECT last_seen_visibility, online_visibility, read_receipts_enabled
             FROM user_privacy_settings WHERE user_id = :user LIMIT 1'
        );
        $stmt->execute(['user' => $auth['user_id']]);
        Response::success(['privacy' => $stmt->fetch(PDO::FETCH_ASSOC)]);
    }

    public function updatePrivacy(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $allowed = ['everyone', 'contacts', 'nobody'];
        $lastSeen = $body['last_seen_visibility'] ?? null;
        $online = $body['online_visibility'] ?? null;
        $receipts = $body['read_receipts_enabled'] ?? null;
        if (($lastSeen !== null && !in_array($lastSeen, $allowed, true))
            || ($online !== null && !in_array($online, $allowed, true))
            || ($receipts !== null && !is_bool($receipts))
            || ($lastSeen === null && $online === null && $receipts === null)) {
            Response::error('VALIDATION_ERROR', 'Privacy settings contain invalid or missing values.', 422);
            return;
        }
        $this->ensurePrivacy((string) $auth['user_id']);
        $sets = [];
        $params = ['user' => $auth['user_id']];
        if ($lastSeen !== null) { $sets[] = 'last_seen_visibility = :last_seen'; $params['last_seen'] = $lastSeen; }
        if ($online !== null) { $sets[] = 'online_visibility = :online'; $params['online'] = $online; }
        if ($receipts !== null) { $sets[] = 'read_receipts_enabled = :receipts'; $params['receipts'] = $receipts ? 1 : 0; }
        $sets[] = 'updated_at = UTC_TIMESTAMP(6)';
        $stmt = $this->pdo->prepare('UPDATE user_privacy_settings SET ' . implode(', ', $sets) . ' WHERE user_id = :user');
        $stmt->execute($params);
        $this->getPrivacy();
    }

    public function updatePresence(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $body = RequestValidationMiddleware::jsonBody(2048);
        if ($body === null) return;
        $online = $body['online'] ?? true;
        if (!is_bool($online)) {
            Response::error('VALIDATION_ERROR', 'online must be a boolean.', 422);
            return;
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_presence (user_id, last_seen_at, online_until, updated_at)
             VALUES (:user, IF(:online = 1, NULL, UTC_TIMESTAMP(6)),
                     IF(:online2 = 1, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 45 SECOND), NULL), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE
               last_seen_at = IF(:online3 = 1, last_seen_at, UTC_TIMESTAMP(6)),
               online_until = IF(:online4 = 1, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 45 SECOND), NULL),
               updated_at = UTC_TIMESTAMP(6)'
        );
        $value = $online ? 1 : 0;
        $stmt->execute(['user' => $auth['user_id'], 'online' => $value, 'online2' => $value, 'online3' => $value, 'online4' => $value]);
        Response::success(['online' => $online, 'heartbeat_ttl_seconds' => $online ? 45 : 0]);
    }

    public function getPresence(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $raw = (string) ($_GET['user_ids'] ?? '');
        $ids = array_values(array_unique(array_filter(explode(',', $raw), static fn($v) => preg_match('/^[a-f0-9]{32}$/', $v))));
        if (count($ids) < 1 || count($ids) > 50) {
            Response::error('VALIDATION_ERROR', 'Provide between 1 and 50 user_ids.', 422);
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT u.id, p.last_seen_at, p.online_until,
                       CASE WHEN p.online_until > UTC_TIMESTAMP(6) THEN 1 ELSE 0 END AS is_online,
                       COALESCE(ps.last_seen_visibility, \'everyone\') AS last_seen_visibility,
                       COALESCE(ps.online_visibility, \'everyone\') AS online_visibility,
                       CASE WHEN EXISTS (
                           SELECT 1 FROM user_contacts uc
                           WHERE uc.owner_id = u.id AND uc.contact_user_id = ?
                       ) THEN 1 ELSE 0 END AS viewer_is_contact,
                       CASE WHEN EXISTS (
                           SELECT 1 FROM user_blocks ub
                           WHERE (ub.blocker_id = u.id AND ub.blocked_id = ?)
                              OR (ub.blocker_id = ? AND ub.blocked_id = u.id)
                       ) THEN 1 ELSE 0 END AS blocked_pair
                FROM users u
                LEFT JOIN user_presence p ON p.user_id = u.id
                LEFT JOIN user_privacy_settings ps ON ps.user_id = u.id
                WHERE u.id IN (' . $placeholders . ')';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([
            $auth['user_id'],
            $auth['user_id'],
            $auth['user_id'],
        ], $ids));
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['id'] === $auth['user_id']) continue;
            $isContact = (int) $row['viewer_is_contact'] === 1;
            $isBlocked = (int) $row['blocked_pair'] === 1;
            $canSeeOnline = !$isBlocked && ($row['online_visibility'] === 'everyone'
                || ($row['online_visibility'] === 'contacts' && $isContact));
            $canSeeLast = !$isBlocked && ($row['last_seen_visibility'] === 'everyone'
                || ($row['last_seen_visibility'] === 'contacts' && $isContact));
            $isActuallyOnline = (int) $row['is_online'] === 1;
            $lastSeenAt = $row['last_seen_at'] ?? ($isActuallyOnline ? null : $row['online_until']);
            $result[] = [
                'user_id' => $row['id'],
                'online' => $canSeeOnline && $isActuallyOnline,
                'last_seen_at' => $canSeeLast ? $lastSeenAt : null,
            ];
        }
        Response::success(['presence' => $result]);
    }

    public function setTyping(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $body = RequestValidationMiddleware::jsonBody(2048);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? $body['chat_id'] : '';
        $typing = $body['typing'] ?? true;
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || !is_bool($typing)) {
            Response::error('VALIDATION_ERROR', 'chat_id and typing are invalid.', 422);
            return;
        }
        $member = $this->pdo->prepare('SELECT 1 FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1');
        $member->execute(['chat' => $chatId, 'user' => $auth['user_id']]);
        if (!$member->fetchColumn()) {
            Response::error('FORBIDDEN', 'Chat membership is required.', 403);
            return;
        }
        $this->pdo->exec('DELETE FROM chat_typing WHERE expires_at < UTC_TIMESTAMP(6) LIMIT 200');
        if ($typing) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO chat_typing (chat_id, user_id, expires_at, updated_at)
                 VALUES (:chat, :user, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 8 SECOND), UTC_TIMESTAMP(6))
                 ON DUPLICATE KEY UPDATE expires_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 8 SECOND), updated_at = UTC_TIMESTAMP(6)'
            );
            $stmt->execute(['chat' => $chatId, 'user' => $auth['user_id']]);
        } else {
            $stmt = $this->pdo->prepare('DELETE FROM chat_typing WHERE chat_id = :chat AND user_id = :user');
            $stmt->execute(['chat' => $chatId, 'user' => $auth['user_id']]);
        }
        Response::success(['typing' => $typing, 'expires_in_seconds' => $typing ? 8 : 0]);
    }

    public function getTyping(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $chatId = (string) ($_GET['chat_id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId)) {
            Response::error('VALIDATION_ERROR', 'A valid chat_id is required.', 422);
            return;
        }
        $member = $this->pdo->prepare('SELECT 1 FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1');
        $member->execute(['chat' => $chatId, 'user' => $auth['user_id']]);
        if (!$member->fetchColumn()) {
            Response::error('FORBIDDEN', 'Chat membership is required.', 403);
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT t.user_id, u.display_name
             FROM chat_typing t INNER JOIN users u ON u.id = t.user_id
             WHERE t.chat_id = :chat AND t.user_id <> :user AND t.expires_at > UTC_TIMESTAMP(6)
             ORDER BY t.updated_at DESC LIMIT 100'
        );
        $stmt->execute(['chat' => $chatId, 'user' => $auth['user_id']]);
        Response::success(['typing_users' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function exportData(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        if ((int) ($auth['is_recently_authenticated'] ?? 0) !== 1) {
            Response::error('REAUTHENTICATION_REQUIRED', 'Please sign in again before exporting account data.', 401);
            return;
        }
        $userId = (string) $auth['user_id'];

        $profile = $this->pdo->prepare(
            'SELECT id, username, display_name, email, phone, bio, avatar_media_id, is_verified, created_at, updated_at
             FROM users WHERE id = :user AND deleted_at IS NULL LIMIT 1'
        );
        $profile->execute(['user' => $userId]);
        $profileRow = $profile->fetch(PDO::FETCH_ASSOC);
        if (!$profileRow) {
            Response::error('ACCOUNT_NOT_FOUND', 'Account not found.', 404);
            return;
        }

        $queries = [
            'chats' => [
                'SELECT c.id, c.type, c.title, c.created_at, cm.role, cm.joined_at
                 FROM chat_members cm INNER JOIN chats c ON c.id = cm.chat_id
                 WHERE cm.user_id = :user ORDER BY c.created_at DESC LIMIT 2000',
                ['user' => $userId],
            ],
            'messages' => [
                'SELECT m.id, m.chat_id, m.sender_id, m.message_type, m.body, m.media_id,
                        m.reply_to_message_id, m.forwarded_from_message_id, m.created_at, m.edited_at, m.deleted_at
                 FROM messages m
                 WHERE m.sender_id = :sender OR EXISTS (
                    SELECT 1 FROM chat_members cm WHERE cm.chat_id = m.chat_id AND cm.user_id = :member
                 ) ORDER BY m.created_at DESC, m.id DESC LIMIT 10000',
                ['sender' => $userId, 'member' => $userId],
            ],
            'contacts' => [
                'SELECT contact_user_id, created_at FROM user_contacts WHERE owner_id = :user ORDER BY created_at DESC LIMIT 5000',
                ['user' => $userId],
            ],
            'media' => [
                'SELECT id, file_name, mime_type, media_type, size_bytes, width, height, duration_ms, created_at
                 FROM media_files WHERE owner_id = :user ORDER BY created_at DESC LIMIT 10000',
                ['user' => $userId],
            ],
            'drafts' => [
                'SELECT chat_id, body, reply_to_message_id, updated_at
                 FROM chat_drafts WHERE user_id = :user ORDER BY updated_at DESC LIMIT 2000',
                ['user' => $userId],
            ],
            'chat_preferences' => [
                'SELECT chat_id, archived_at, pinned_at, muted_until
                 FROM chat_members WHERE user_id = :user ORDER BY joined_at DESC LIMIT 2000',
                ['user' => $userId],
            ],
            'polls' => [
                'SELECT p.id, p.message_id, p.question, p.is_anonymous, p.allows_multiple, p.closes_at, p.created_at, m.chat_id
                 FROM polls p INNER JOIN messages m ON m.id = p.message_id
                 INNER JOIN chat_members cm ON cm.chat_id = m.chat_id
                 WHERE cm.user_id = :user OR m.sender_id = :sender ORDER BY p.created_at DESC LIMIT 5000',
                ['user' => $userId, 'sender' => $userId],
            ],
            'poll_options' => [
                'SELECT o.id, o.poll_id, o.option_text, o.position
                 FROM poll_options o INNER JOIN polls p ON p.id = o.poll_id
                 INNER JOIN messages m ON m.id = p.message_id
                 INNER JOIN chat_members cm ON cm.chat_id = m.chat_id
                 WHERE cm.user_id = :user OR m.sender_id = :sender ORDER BY p.created_at DESC, o.position ASC LIMIT 50000',
                ['user' => $userId, 'sender' => $userId],
            ],
            'devices' => [
                'SELECT id, platform, device_name, created_at, last_seen_at
                 FROM user_devices WHERE user_id = :user ORDER BY last_seen_at DESC LIMIT 100',
                ['user' => $userId],
            ],
            'poll_votes' => [
                'SELECT v.poll_id, v.option_id, v.created_at
                 FROM poll_votes v WHERE v.user_id = :user ORDER BY v.created_at DESC LIMIT 10000',
                ['user' => $userId],
            ],
        ];

        $data = [];
        foreach ($queries as $key => [$sql, $params]) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $data[$key] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $privacy = $this->pdo->prepare(
            'SELECT last_seen_visibility, online_visibility, read_receipts_enabled
             FROM user_privacy_settings WHERE user_id = :user LIMIT 1'
        );
        $privacy->execute(['user' => $userId]);
        $data['privacy'] = $privacy->fetch(PDO::FETCH_ASSOC) ?: null;
        $messageCount = $this->pdo->prepare(
            'SELECT COUNT(*) FROM messages m
             WHERE m.sender_id = :sender OR EXISTS (
                SELECT 1 FROM chat_members cm WHERE cm.chat_id = m.chat_id AND cm.user_id = :member
             )'
        );
        $messageCount->execute(['sender' => $userId, 'member' => $userId]);
        $data['total_messages'] = (int) $messageCount->fetchColumn();
        $data['messages_truncated'] = $data['total_messages'] > 10000;
        $data['exported_at'] = gmdate('Y-m-d\\TH:i:s\\Z');
        $data['limits'] = ['messages' => 10000, 'media' => 10000, 'chats' => 2000, 'polls' => 5000];
        Response::success(['export' => ['profile' => $profileRow] + $data]);
    }

    public function storageUsage(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        $stmt = $this->pdo->prepare(
            'SELECT u.storage_quota_bytes,
                    COALESCE(SUM(m.size_bytes), 0) AS used_bytes
             FROM users u LEFT JOIN media_files m ON m.owner_id = u.id
             WHERE u.id = :user AND u.deleted_at IS NULL
             GROUP BY u.id, u.storage_quota_bytes'
        );
        $stmt->execute(['user' => $auth['user_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            Response::error('ACCOUNT_NOT_FOUND', 'Account not found.', 404);
            return;
        }
        $quota = (int) $row['storage_quota_bytes'];
        $used = (int) $row['used_bytes'];
        Response::success([
            'used_bytes' => $used,
            'quota_bytes' => $quota,
            'available_bytes' => max(0, $quota - $used),
            'usage_percent' => $quota > 0 ? round(min(100, ($used / $quota) * 100), 2) : 0,
        ]);
    }

    public function deleteAccount(): void
    {
        $auth = $this->auth();
        if ($auth === null) return;
        if ((int) ($auth['is_recently_authenticated'] ?? 0) !== 1) {
            Response::error('REAUTHENTICATION_REQUIRED', 'Please sign in again before deleting your account.', 401);
            return;
        }
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $confirmation = is_string($body['confirm_username'] ?? null) ? trim($body['confirm_username']) : '';
        $userId = (string) $auth['user_id'];

        $this->pdo->beginTransaction();
        $mediaRows = [];
        try {
            $account = $this->pdo->prepare(
                'SELECT username FROM users WHERE id = :user AND deleted_at IS NULL FOR UPDATE'
            );
            $account->execute(['user' => $userId]);
            $username = $account->fetchColumn();
            if (!is_string($username) || !hash_equals($username, $confirmation)) {
                $this->pdo->rollBack();
                Response::error('CONFIRMATION_REQUIRED', 'confirm_username must exactly match the current username.', 422);
                return;
            }

            $superAdmin = $this->pdo->prepare(
                "SELECT 1 FROM admin_roles WHERE user_id = :user AND role = 'super_admin' AND revoked_at IS NULL LIMIT 1"
            );
            $superAdmin->execute(['user' => $userId]);
            if ($superAdmin->fetchColumn()) {
                $otherSuperAdmins = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM admin_roles ar
                     INNER JOIN users u ON u.id = ar.user_id
                     WHERE ar.role = 'super_admin' AND ar.revoked_at IS NULL
                       AND ar.user_id <> :user AND u.deleted_at IS NULL"
                );
                $otherSuperAdmins->execute(['user' => $userId]);
                if ((int) $otherSuperAdmins->fetchColumn() === 0) {
                    $this->pdo->rollBack();
                    Response::error('LAST_SUPER_ADMIN_PROTECTED', 'Another active super administrator must be appointed before this account can be deleted.', 409);
                    return;
                }
            }

            $ownedChats = $this->pdo->prepare(
                "SELECT c.id, c.type FROM chats c
                 INNER JOIN chat_members cm ON cm.chat_id = c.id
                 WHERE cm.user_id = :user AND cm.role = 'owner' AND c.type IN ('group', 'channel')
                 FOR UPDATE"
            );
            $ownedChats->execute(['user' => $userId]);
            foreach ($ownedChats->fetchAll(PDO::FETCH_ASSOC) as $owned) {
                $candidate = $this->pdo->prepare(
                    "SELECT cm.user_id FROM chat_members cm
                     INNER JOIN users u ON u.id = cm.user_id
                     WHERE cm.chat_id = :chat AND cm.user_id <> :user AND u.deleted_at IS NULL
                     ORDER BY CASE WHEN cm.role = 'admin' THEN 0 ELSE 1 END, cm.joined_at ASC, cm.user_id ASC
                     LIMIT 1 FOR UPDATE"
                );
                $candidate->execute(['chat' => $owned['id'], 'user' => $userId]);
                $newOwner = $candidate->fetchColumn();
                if ($newOwner) {
                    $demote = $this->pdo->prepare(
                        "UPDATE chat_members SET role = 'member' WHERE chat_id = :chat AND user_id = :user"
                    );
                    $demote->execute(['chat' => $owned['id'], 'user' => $userId]);
                    $promote = $this->pdo->prepare(
                        "UPDATE chat_members SET role = 'owner' WHERE chat_id = :chat AND user_id = :new_owner"
                    );
                    $promote->execute(['chat' => $owned['id'], 'new_owner' => $newOwner]);
                    if ($owned['type'] === 'channel') {
                        $removeOldPermission = $this->pdo->prepare(
                            'DELETE FROM channel_admin_permissions WHERE chat_id = :chat AND user_id IN (:old_owner, :new_owner)'
                        );
                        $removeOldPermission->execute([
                            'chat' => $owned['id'], 'old_owner' => $userId, 'new_owner' => $newOwner,
                        ]);
                    }
                } else {
                    $deleteChat = $this->pdo->prepare('DELETE FROM chats WHERE id = :chat');
                    $deleteChat->execute(['chat' => $owned['id']]);
                }
            }

            $memberChatQuery = $this->pdo->prepare('SELECT chat_id FROM chat_members WHERE user_id = :user');
            $memberChatQuery->execute(['user' => $userId]);
            $memberChatIds = $memberChatQuery->fetchAll(PDO::FETCH_COLUMN);

            $saved = $this->pdo->prepare('SELECT chat_id FROM user_saved_chats WHERE user_id = :user LIMIT 1');
            $saved->execute(['user' => $userId]);
            $savedChatId = $saved->fetchColumn();
            if ($savedChatId) {
                $deleteSaved = $this->pdo->prepare('DELETE FROM chats WHERE id = :chat');
                $deleteSaved->execute(['chat' => $savedChatId]);
            }

            $media = $this->pdo->prepare(
                'SELECT storage_key FROM media_files WHERE owner_id = :user'
            );
            $media->execute(['user' => $userId]);
            $mediaRows = $media->fetchAll(PDO::FETCH_COLUMN);

            $this->pdo->prepare(
                'UPDATE messages SET media_id = NULL
                 WHERE media_id IN (SELECT id FROM media_files WHERE owner_id = :user)'
            )->execute(['user' => $userId]);
            $this->pdo->prepare(
                'UPDATE chats SET photo_media_id = NULL
                 WHERE photo_media_id IN (SELECT id FROM media_files WHERE owner_id = :user)'
            )->execute(['user' => $userId]);

            $deleteStatements = [
                'DELETE FROM user_sessions WHERE user_id = :user',
                'DELETE FROM user_devices WHERE user_id = :user',
                'DELETE FROM user_contacts WHERE owner_id = :owner OR contact_user_id = :contact',
                'DELETE FROM user_blocks WHERE blocker_id = :blocker OR blocked_id = :blocked',
                'DELETE FROM user_privacy_settings WHERE user_id = :user',
                'DELETE FROM user_presence WHERE user_id = :user',
                'DELETE FROM chat_typing WHERE user_id = :user',
                'DELETE FROM chat_drafts WHERE user_id = :user',
                'DELETE FROM message_receipts WHERE user_id = :user',
                'DELETE FROM message_reactions WHERE user_id = :user',
                'DELETE FROM chat_pins WHERE pinned_by = :user',
                'DELETE FROM poll_votes WHERE user_id = :user',
                'DELETE FROM channel_post_views WHERE user_id = :user',
                'DELETE FROM admin_roles WHERE user_id = :user',
                'UPDATE group_invite_links SET revoked_at = UTC_TIMESTAMP(6) WHERE created_by = :user AND revoked_at IS NULL',
                'UPDATE channel_invite_links SET revoked_at = UTC_TIMESTAMP(6) WHERE created_by = :user AND revoked_at IS NULL',
                'DELETE FROM sync_events WHERE user_id = :user',
                'DELETE FROM idempotency_keys WHERE user_id = :user',
                'DELETE FROM user_rate_limits WHERE user_id = :user',
                'DELETE FROM user_saved_chats WHERE user_id = :user',
                'DELETE FROM chat_members WHERE user_id = :user',
                'DELETE FROM media_files WHERE owner_id = :user',
            ];
            foreach ($deleteStatements as $sql) {
                $stmt = $this->pdo->prepare($sql);
                if (str_contains($sql, 'user_contacts')) {
                    $stmt->execute(['owner' => $userId, 'contact' => $userId]);
                } elseif (str_contains($sql, 'user_blocks')) {
                    $stmt->execute(['blocker' => $userId, 'blocked' => $userId]);
                } else {
                    $stmt->execute(['user' => $userId]);
                }
            }

            $this->pdo->prepare(
                'UPDATE users
                 SET username = :username, display_name = \'Deleted Account\',
                     email = NULL, phone = NULL, password_hash = :password,
                     bio = \'\', avatar_media_id = NULL, is_verified = 0,
                     deleted_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6)
                 WHERE id = :user'
            )->execute([
                'username' => 'deleted_' . substr(hash('sha256', $userId), 0, 24),
                'password' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'user' => $userId,
            ]);

            foreach ($memberChatIds as $memberChatId) {
                $remaining = $this->pdo->prepare('SELECT COUNT(*) FROM chat_members WHERE chat_id = :chat');
                $remaining->execute(['chat' => $memberChatId]);
                if ((int) $remaining->fetchColumn() === 0) {
                    $this->pdo->prepare('DELETE FROM chats WHERE id = :chat')->execute(['chat' => $memberChatId]);
                }
            }

            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        $base = realpath(dirname(__DIR__, 2) . '/storage/uploads');
        if ($base !== false) {
            foreach ($mediaRows as $storageKey) {
                $path = realpath($base . '/' . (string) $storageKey);
                if ($path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path)) {
                    @unlink($path);
                }
            }
        }
        Response::success(['account_deleted' => true, 'message' => 'Account data was anonymized and active sessions were revoked.']);
    }

    private function ensurePrivacy(string $userId): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO user_privacy_settings (user_id, updated_at)
             VALUES (:user, UTC_TIMESTAMP(6))'
        );
        $stmt->execute(['user' => $userId]);
    }

    private function auth(): ?array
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
        $hash = hash('sha256', $matches[1]);
        $stmt = $this->pdo->prepare(
            'SELECT s.id AS session_id, s.user_id,
                    CASE WHEN s.created_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 10 MINUTE) THEN 1 ELSE 0 END AS is_recently_authenticated
             FROM user_sessions s INNER JOIN users u ON u.id = s.user_id
             WHERE s.access_token_hash = :hash AND s.revoked_at IS NULL
               AND s.access_expires_at > UTC_TIMESTAMP(6)
               AND u.deleted_at IS NULL
               AND (u.banned_at IS NULL OR (u.ban_expires_at IS NOT NULL AND u.ban_expires_at <= UTC_TIMESTAMP(6)))
             LIMIT 1'
        );
        $stmt->execute(['hash' => $hash]);
        $auth = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$auth) {
            Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
            return null;
        }
        return $auth;
    }
}
