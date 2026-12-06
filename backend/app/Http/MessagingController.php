<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\FcmPushService;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class MessagingController
{
    private PDO $pdo;
    private AuthService $auth;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function listChats(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.type, c.title, c.photo_media_id, c.is_verified, c.created_at, c.updated_at,
                    cm.role, cm.last_read_message_id, cm.archived_at, cm.pinned_at, cm.muted_until,
                    (SELECT COUNT(*) FROM chat_members gm WHERE gm.chat_id = c.id) AS member_count,
                    CASE WHEN c.type = \'direct\' THEN (SELECT peer.user_id FROM chat_members peer
                     WHERE peer.chat_id = c.id AND peer.user_id <> cm.user_id LIMIT 1) ELSE NULL END AS peer_user_id,
                    CASE WHEN c.type = \'direct\' THEN (SELECT pu.username FROM chat_members peer
                     INNER JOIN users pu ON pu.id = peer.user_id
                     WHERE peer.chat_id = c.id AND peer.user_id <> cm.user_id LIMIT 1) ELSE NULL END AS peer_username,
                    CASE WHEN c.type = \'direct\' THEN (SELECT pu.display_name FROM chat_members peer
                     INNER JOIN users pu ON pu.id = peer.user_id
                     WHERE peer.chat_id = c.id AND peer.user_id <> cm.user_id LIMIT 1) ELSE NULL END AS peer_display_name,
                    CASE WHEN c.type = \'direct\' THEN (SELECT pu.avatar_media_id FROM chat_members peer
                     INNER JOIN users pu ON pu.id = peer.user_id
                     WHERE peer.chat_id = c.id AND peer.user_id <> cm.user_id LIMIT 1) ELSE NULL END AS peer_avatar_media_id,
                    CASE WHEN c.type = \'direct\' THEN (SELECT pu.is_verified FROM chat_members peer
                     INNER JOIN users pu ON pu.id = peer.user_id
                     WHERE peer.chat_id = c.id AND peer.user_id <> cm.user_id LIMIT 1) ELSE NULL END AS peer_is_verified,
                    (SELECT COUNT(*) FROM messages um
                     WHERE um.chat_id = c.id AND um.deleted_at IS NULL
                       AND (c.type = \'system\' OR um.sender_id <> :unread_uid)
                       AND (cm.last_read_message_id IS NULL
                            OR (um.created_at, um.id) > (
                                SELECT rm.created_at, rm.id FROM messages rm
                                WHERE rm.id = cm.last_read_message_id LIMIT 1
                            ))) AS unread_count,
                    (SELECT lm.id FROM messages lm
                     WHERE lm.chat_id = c.id AND lm.deleted_at IS NULL
                     ORDER BY lm.created_at DESC, lm.id DESC LIMIT 1) AS last_message_id,
                    (SELECT lm.body FROM messages lm
                     WHERE lm.chat_id = c.id AND lm.deleted_at IS NULL
                     ORDER BY lm.created_at DESC, lm.id DESC LIMIT 1) AS last_message_body,
                    (SELECT lm.created_at FROM messages lm
                     WHERE lm.chat_id = c.id AND lm.deleted_at IS NULL
                     ORDER BY lm.created_at DESC, lm.id DESC LIMIT 1) AS last_message_at,
                    (SELECT lm.message_type FROM messages lm
                     WHERE lm.chat_id = c.id AND lm.deleted_at IS NULL
                     ORDER BY lm.created_at DESC, lm.id DESC LIMIT 1) AS last_message_type,
                    (SELECT lm.media_id FROM messages lm
                     WHERE lm.chat_id = c.id AND lm.deleted_at IS NULL
                     ORDER BY lm.created_at DESC, lm.id DESC LIMIT 1) AS last_message_media_id
             FROM chat_members cm
             INNER JOIN chats c ON c.id = cm.chat_id
             WHERE cm.user_id = :uid
             ORDER BY (cm.pinned_at IS NOT NULL) DESC, cm.pinned_at DESC, COALESCE(last_message_at, c.updated_at) DESC
             LIMIT 100'
        );
        $stmt->execute(['uid' => $user['id'], 'unread_uid' => $user['id']]);
        Response::success(['chats' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function createDirectChat(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $otherId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        if ($otherId === '' || $otherId === $user['id']) {
            Response::error('VALIDATION_ERROR', 'A different user_id is required.', 422);
            return;
        }

        $find = $this->pdo->prepare('SELECT id FROM users WHERE id = :id AND deleted_at IS NULL AND (banned_at IS NULL OR (ban_expires_at IS NOT NULL AND ban_expires_at <= UTC_TIMESTAMP(6))) LIMIT 1');
        $find->execute(['id' => $otherId]);
        if (!$find->fetchColumn()) {
            Response::error('USER_NOT_FOUND', 'User not found.', 404);
            return;
        }
        if ($this->isBlockedPair($user['id'], $otherId)) {
            Response::error('USER_UNAVAILABLE', 'This user is unavailable for direct messaging.', 404);
            return;
        }

        $pair = [$user['id'], $otherId];
        sort($pair, SORT_STRING);
        $lockName = 'teredi_direct_' . substr(hash('sha256', implode(':', $pair)), 0, 40);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
        $lock->execute(['lock_name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            Response::error('CHAT_CREATION_BUSY', 'Direct chat creation is busy. Please retry.', 503);
            return;
        }

        try {
            $existing = $this->pdo->prepare(
                "SELECT c.id FROM chats c
                 INNER JOIN chat_members a ON a.chat_id = c.id AND a.user_id = :me
                 INNER JOIN chat_members b ON b.chat_id = c.id AND b.user_id = :other
                 WHERE c.type = 'direct'
                   AND (SELECT COUNT(*) FROM chat_members x WHERE x.chat_id = c.id) = 2
                 LIMIT 1"
            );
            $existing->execute(['me' => $user['id'], 'other' => $otherId]);
            $chatId = $existing->fetchColumn();
            if ($chatId) {
                Response::success(['chat_id' => $chatId, 'created' => false]);
                return;
            }
    
            $chatId = bin2hex(random_bytes(16));
            $this->pdo->beginTransaction();
            try {
                $create = $this->pdo->prepare(
                    "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
                     VALUES (:id, 'direct', NULL, :creator, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
                );
                $create->execute(['id' => $chatId, 'creator' => $user['id']]);
                $member = $this->pdo->prepare(
                    'INSERT INTO chat_members (chat_id, user_id, role, joined_at)
                     VALUES (:chat, :user, \'member\', UTC_TIMESTAMP(6))'
                );
                $member->execute(['chat' => $chatId, 'user' => $user['id']]);
                $member->execute(['chat' => $chatId, 'user' => $otherId]);
                $this->addSyncEvent($user['id'], 'chat.created', $chatId, ['chat_id' => $chatId]);
                $this->addSyncEvent($otherId, 'chat.created', $chatId, ['chat_id' => $chatId]);
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
            Response::success(['chat_id' => $chatId, 'created' => true], 201);
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }
    }

    public function searchContacts(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $query = trim((string) ($_GET['q'] ?? ''));
        if (strlen($query) < 2) {
            Response::success(['contacts' => []]);
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, username, display_name, bio, avatar_media_id, is_verified
             FROM users
             WHERE id <> :uid AND deleted_at IS NULL
               AND (banned_at IS NULL OR (ban_expires_at IS NOT NULL AND ban_expires_at <= UTC_TIMESTAMP(6)))
               AND (username LIKE :username OR display_name LIKE :display_name)
             ORDER BY display_name ASC LIMIT 50'
        );
        $like = '%' . addcslashes($query, '%_\\\\') . '%';
        $stmt->execute(['uid' => $user['id'], 'username' => $like, 'display_name' => $like]);
        Response::success(['contacts' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function listContacts(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $offset = max(0, min(10000, (int) ($_GET['offset'] ?? 0)));
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.username, u.display_name, u.bio, u.avatar_media_id,
                    u.is_verified, uc.created_at
             FROM user_contacts uc
             INNER JOIN users u ON u.id = uc.contact_user_id
             WHERE uc.owner_id = :owner
               AND NOT EXISTS (
                   SELECT 1 FROM user_blocks ub
                   WHERE (ub.blocker_id = :owner_blocker AND ub.blocked_id = u.id)
                      OR (ub.blocker_id = u.id AND ub.blocked_id = :owner_blocked)
               )
             ORDER BY uc.created_at DESC, uc.contact_user_id ASC
             LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute([
            'owner' => $user['id'],
            'owner_blocker' => $user['id'],
            'owner_blocked' => $user['id'],
        ]);
        Response::success(['contacts' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'limit' => $limit, 'offset' => $offset]);
    }

    public function addContact(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;

        $otherId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $otherId) || hash_equals((string) $user['id'], $otherId)) {
            Response::error('VALIDATION_ERROR', 'A different valid user_id is required.', 422);
            return;
        }

        $exists = $this->pdo->prepare(
            'SELECT id FROM users
             WHERE id = :id
               AND (banned_at IS NULL OR (ban_expires_at IS NOT NULL AND ban_expires_at <= UTC_TIMESTAMP(6)))
             LIMIT 1'
        );
        $exists->execute(['id' => $otherId]);
        if (!$exists->fetchColumn()) {
            Response::error('USER_NOT_FOUND', 'User not found.', 404);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $lockUsers = $this->pdo->prepare(
                'SELECT id FROM users WHERE id IN (?, ?) ORDER BY id FOR UPDATE'
            );
            $lockUsers->execute([$user['id'], $otherId]);
            if (count($lockUsers->fetchAll(PDO::FETCH_COLUMN)) !== 2) {
                $this->pdo->rollBack();
                Response::error('USER_NOT_FOUND', 'User not found.', 404);
                return;
            }

            $blocked = $this->pdo->prepare(
                'SELECT 1 FROM user_blocks
                 WHERE (blocker_id = :owner AND blocked_id = :contact)
                    OR (blocker_id = :contact_blocker AND blocked_id = :owner_blocked)
                 LIMIT 1'
            );
            $blocked->execute([
                'owner' => $user['id'],
                'contact' => $otherId,
                'contact_blocker' => $otherId,
                'owner_blocked' => $user['id'],
            ]);
            if ($blocked->fetchColumn()) {
                $this->pdo->rollBack();
                Response::error('CONTACT_BLOCKED', 'A blocked user cannot be added as a contact.', 403);
                return;
            }

            $insert = $this->pdo->prepare(
                'INSERT IGNORE INTO user_contacts (owner_id, contact_user_id, created_at)
                 VALUES (:owner, :contact, UTC_TIMESTAMP(6))'
            );
            $insert->execute(['owner' => $user['id'], 'contact' => $otherId]);
            $created = $insert->rowCount() > 0;
            if ($created) {
                $this->addSyncEvent((string) $user['id'], 'contact.added', $otherId, [
                    'user_id' => $otherId,
                ]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['user_id' => $otherId, 'is_contact' => true, 'created' => $created], $created ? 201 : 200);
    }

    public function removeContact(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;

        $otherId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $otherId) || hash_equals((string) $user['id'], $otherId)) {
            Response::error('VALIDATION_ERROR', 'A different valid user_id is required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'DELETE FROM user_contacts WHERE owner_id = :owner AND contact_user_id = :contact'
            );
            $stmt->execute(['owner' => $user['id'], 'contact' => $otherId]);
            $removed = $stmt->rowCount() > 0;
            if ($removed) {
                $this->addSyncEvent((string) $user['id'], 'contact.removed', $otherId, [
                    'user_id' => $otherId,
                ]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['user_id' => $otherId, 'is_contact' => false, 'removed' => $removed]);
    }

    public function listMessages(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        if ($chatId === '') {
            Response::error('VALIDATION_ERROR', 'chat_id is required.', 422);
            return;
        }
        if (!$this->isMember($chatId, $user['id'])) {
            Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
            return;
        }
        $before = trim((string) ($_GET['before_id'] ?? ''));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $sql = 'SELECT m.id, m.chat_id, m.sender_id, m.client_message_id, m.message_type,
                       m.body, m.media_id, m.media_group_id, m.reply_to_message_id, m.forwarded_from_message_id, m.created_at, m.edited_at,
                       u.username AS sender_username, u.display_name AS sender_display_name,
                       u.is_verified AS sender_is_verified,
                       mf.file_name AS media_file_name, mf.mime_type AS media_mime_type,
                       mf.media_type AS media_category, mf.size_bytes AS media_size_bytes,
                       mf.width AS media_width, mf.height AS media_height,
                       CASE WHEN mf.id IS NOT NULL THEN CONCAT(\'/api/v1/media?id=\', mf.id) ELSE NULL END AS media_url,
                       (SELECT COUNT(*) FROM message_receipts md
                        WHERE md.message_id = m.id AND md.delivered_at IS NOT NULL) AS delivered_count,
                       (SELECT COUNT(*) FROM message_receipts mr
                        WHERE mr.message_id = m.id AND mr.read_at IS NOT NULL) AS read_count
                FROM messages m INNER JOIN users u ON u.id = m.sender_id
                LEFT JOIN media_files mf ON mf.id = m.media_id
                WHERE m.chat_id = :chat AND m.deleted_at IS NULL';
        $params = ['chat' => $chatId];
        if ($before !== '') {
            $sql .= ' AND (m.created_at, m.id) < (SELECT bm.created_at, bm.id FROM messages bm WHERE bm.id = :before AND bm.chat_id = :before_chat LIMIT 1)';
            $params['before'] = $before;
            $params['before_chat'] = $chatId;
        }
        $sql .= ' ORDER BY m.created_at DESC, m.id DESC LIMIT ' . $limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        Response::success(['messages' => array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC))]);
    }

    public function sendMessage(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        if (!$this->enforceUserRateLimit((string) $user['id'], 'messages', 40, 60)) return;
        $body = RequestValidationMiddleware::jsonBody(65536);
        if ($body === null) return;

        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $clientId = is_string($body['client_message_id'] ?? null) ? trim($body['client_message_id']) : '';
        $messageType = is_string($body['message_type'] ?? null) ? trim($body['message_type']) : 'text';
        $text = is_string($body['body'] ?? null) ? trim($body['body']) : '';
        $mediaId = is_string($body['media_id'] ?? null) ? trim($body['media_id']) : null;
        $mediaGroupId = is_string($body['media_group_id'] ?? null) ? trim($body['media_group_id']) : null;
        if ($mediaGroupId === '') $mediaGroupId = null;
        $replyTo = is_string($body['reply_to_message_id'] ?? null) ? trim($body['reply_to_message_id']) : null;
        if ($replyTo === '') $replyTo = null;

        if ($chatId === '' || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientId)
            || !in_array($messageType, ['text', 'image', 'voice', 'file'], true)
            || mb_strlen($text) > 10000
            || ($messageType === 'text' && ($text === '' || $mediaId !== null || $mediaGroupId !== null))
            || ($messageType !== 'text' && ($mediaId === null || !preg_match('/^[a-f0-9]{32}$/', $mediaId)))
            || ($mediaGroupId !== null && ($messageType !== 'image' || !preg_match('/^[a-f0-9]{32}$/', $mediaGroupId)))) {
            Response::error('VALIDATION_ERROR', 'A valid chat_id, client_message_id and text or media payload are required.', 422);
            return;
        }

        if (!$this->isMember($chatId, $user['id'])) {
            Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
            return;
        }
        if ($messageType === 'text') {
            $duplicateQuery = $this->pdo->prepare(
                'SELECT COUNT(*) FROM messages
                 WHERE sender_id = :sender AND chat_id = :chat
                   AND message_type = \'text\' AND body = :body
                   AND deleted_at IS NULL
                   AND created_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 60 SECOND)'
            );
            $duplicateQuery->execute(['sender' => $user['id'], 'chat' => $chatId, 'body' => $text]);
            if ((int) $duplicateQuery->fetchColumn() >= 5) {
                Response::json([
                    'success' => false,
                    'error' => ['code' => 'DUPLICATE_MESSAGE_THROTTLED', 'message' => 'Repeated identical messages are temporarily limited.'],
                    'meta' => ['retry_after_seconds' => 60],
                ], 429, ['Retry-After' => '60']);
                return;
            }
        }

        $chatType = $this->pdo->prepare('SELECT type FROM chats WHERE id = :id LIMIT 1');
        $chatType->execute(['id' => $chatId]);
        if ($chatType->fetchColumn() === 'system') {
            Response::error('SYSTEM_CHAT_READ_ONLY', 'System chats do not accept user messages.', 403);
            return;
        }
        if ($this->isDirectChatBlocked($chatId, $user['id'])) {
            Response::error('USER_BLOCKED', 'Direct messaging is unavailable because one participant blocked the other.', 403);
            return;
        }

        if ($mediaId !== null) {
            $media = $this->pdo->prepare(
                'SELECT id FROM media_files
                 WHERE id = :id AND owner_id = :owner AND media_type = :type LIMIT 1'
            );
            $media->execute(['id' => $mediaId, 'owner' => $user['id'], 'type' => $messageType]);
            if (!$media->fetchColumn()) {
                Response::error('MEDIA_NOT_FOUND', 'The uploaded media is unavailable or has the wrong type.', 404);
                return;
            }
        }

        if ($replyTo !== null) {
            $reply = $this->pdo->prepare('SELECT id FROM messages WHERE id = :id AND chat_id = :chat AND deleted_at IS NULL');
            $reply->execute(['id' => $replyTo, 'chat' => $chatId]);
            if (!$reply->fetchColumn()) {
                Response::error('REPLY_NOT_FOUND', 'Reply target not found.', 404);
                return;
            }
        }

        $albumLockName = null;
        if ($mediaGroupId !== null) {
            $albumLockName = 'teredi_album_' . substr(hash('sha256', $chatId . ':' . $user['id'] . ':' . $mediaGroupId), 0, 40);
            $albumLock = $this->pdo->prepare('SELECT GET_LOCK(:name, 5)');
            $albumLock->execute(['name' => $albumLockName]);
            if ((int) $albumLock->fetchColumn() !== 1) {
                Response::error('ALBUM_BUSY', 'This media album is being updated. Please retry.', 503);
                return;
            }
            $existingAlbumItem = $this->pdo->prepare(
                'SELECT 1 FROM messages WHERE chat_id = :chat AND sender_id = :sender AND client_message_id = :client LIMIT 1'
            );
            $existingAlbumItem->execute(['chat' => $chatId, 'sender' => $user['id'], 'client' => $clientId]);
            if (!$existingAlbumItem->fetchColumn()) {
                $albumCount = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM messages
                     WHERE chat_id = :chat AND sender_id = :sender AND media_group_id = :group_id
                       AND deleted_at IS NULL'
                );
                $albumCount->execute(['chat' => $chatId, 'sender' => $user['id'], 'group_id' => $mediaGroupId]);
                if ((int) $albumCount->fetchColumn() >= 10) {
                    $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
                    $release->execute(['name' => $albumLockName]);
                    Response::error('ALBUM_LIMIT_REACHED', 'An album can contain at most 10 images.', 422);
                    return;
                }
            }
        }

        $generatedMessageId = bin2hex(random_bytes(16));
        $messageId = $generatedMessageId;
        $created = false;
        $this->pdo->beginTransaction();
        try {
            $permission = $this->pdo->prepare(
                "SELECT c.type, c.members_can_send_messages, c.members_can_send_media, cm.role
                 FROM chats c INNER JOIN chat_members cm ON cm.chat_id = c.id
                 WHERE c.id = :chat AND cm.user_id = :user
                 LOCK IN SHARE MODE"
            );
            $permission->execute(['chat' => $chatId, 'user' => $user['id']]);
            $chatPermission = $permission->fetch(PDO::FETCH_ASSOC);
            if (!$chatPermission) {
                $this->pdo->rollBack();
                Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
                return;
            }
            if ($chatPermission['type'] === 'group' && !in_array($chatPermission['role'], ['owner', 'admin'], true)) {
                $allowed = $messageType === 'text'
                    ? (int) $chatPermission['members_can_send_messages'] === 1
                    : (int) $chatPermission['members_can_send_media'] === 1;
                if (!$allowed) {
                    $this->pdo->rollBack();
                    Response::error('GROUP_PERMISSION_DENIED', 'Group administrators have disabled this type of message for members.', 403);
                    return;
                }
            }
            if ($chatPermission['type'] === 'channel') {
                $canPost = in_array($chatPermission['role'], ['owner', 'admin'], true);
                if ($chatPermission['role'] === 'admin') {
                    $adminPermission = $this->pdo->prepare(
                        'SELECT can_post FROM channel_admin_permissions WHERE chat_id = :chat AND user_id = :user LIMIT 1'
                    );
                    $adminPermission->execute(['chat' => $chatId, 'user' => $user['id']]);
                    $canPost = (bool) $adminPermission->fetchColumn();
                }
                if (!$canPost) {
                    $this->pdo->rollBack();
                    Response::error('CHANNEL_POST_FORBIDDEN', 'Only channel owners and authorized administrators can publish posts.', 403);
                    return;
                }
            }
            $insert = $this->pdo->prepare(
                'INSERT INTO messages
                 (id, chat_id, sender_id, client_message_id, message_type, body, media_id, media_group_id, reply_to_message_id, created_at)
                 VALUES (:id, :chat, :sender, :client, :type, :body, :media, :media_group, :reply, UTC_TIMESTAMP(6))
                 ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
            );
            $insert->execute([
                'id' => $messageId,
                'chat' => $chatId,
                'sender' => $user['id'],
                'client' => $clientId,
                'type' => $messageType,
                'body' => $text !== '' ? $text : null,
                'media' => $mediaId,
                'media_group' => $mediaGroupId,
                'reply' => $replyTo,
            ]);

            $lookup = $this->pdo->prepare(
                'SELECT id, message_type, body, media_id, media_group_id, reply_to_message_id
                 FROM messages WHERE chat_id = :chat AND sender_id = :sender AND client_message_id = :client LIMIT 1'
            );
            $lookup->execute(['chat' => $chatId, 'sender' => $user['id'], 'client' => $clientId]);
            $existing = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                throw new \RuntimeException('Message could not be persisted.');
            }
            $messageId = (string) $existing['id'];
            $sameRequest = $existing['message_type'] === $messageType
                && (string) ($existing['body'] ?? '') === $text
                && (string) ($existing['media_id'] ?? '') === (string) ($mediaId ?? '')
                && (string) ($existing['media_group_id'] ?? '') === (string) ($mediaGroupId ?? '')
                && (string) ($existing['reply_to_message_id'] ?? '') === (string) ($replyTo ?? '');
            if (!$sameRequest) {
                $this->pdo->rollBack();
                Response::error('IDEMPOTENCY_CONFLICT', 'client_message_id was already used for a different message.', 409);
                return;
            }

            // A newly inserted row keeps the random ID generated above; a retry resolves to the original ID.
            $created = hash_equals($generatedMessageId, $messageId);
            if ($created) {
                $updateChat = $this->pdo->prepare('UPDATE chats SET updated_at = UTC_TIMESTAMP(6) WHERE id = :id');
                $updateChat->execute(['id' => $chatId]);
                $members = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat AND user_id <> :sender');
                $members->execute(['chat' => $chatId, 'sender' => $user['id']]);
                foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $recipient) {
                    if ($chatPermission['type'] !== 'channel') {
                        $receipt = $this->pdo->prepare(
                            'INSERT IGNORE INTO message_receipts (message_id, user_id, delivered_at, read_at)
                             VALUES (:message, :user, NULL, NULL)'
                        );
                        $receipt->execute(['message' => $messageId, 'user' => $recipient]);
                    }
                    $this->addSyncEvent((string) $recipient, 'message.created', $messageId, [
                        'chat_id' => $chatId,
                        'message_id' => $messageId,
                    ]);
                }
                // A user-scoped sync cursor is shared by all of that account's devices.
                // Include the sender so their other devices receive their own new message.
                $this->addSyncEvent($user['id'], 'message.created', $messageId, [
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                ]);
            }
            $this->pdo->commit();
            if ($albumLockName !== null) {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
                $release->execute(['name' => $albumLockName]);
            }
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($albumLockName !== null) {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
                $release->execute(['name' => $albumLockName]);
            }
            throw $exception;
        }

        Response::success([
            'message_id' => $messageId,
            'chat_id' => $chatId,
            'message_type' => $messageType,
            'created' => $created,
        ], $created ? 201 : 200);

        // Flush the committed message response before optional push delivery on PHP-FPM.
        if ($created) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            (new FcmPushService($this->pdo))->notifyChatMessage($chatId, (string) $user['id'], $messageId, $messageType);
        }
    }

    public function editMessage(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(16384);
        if ($body === null) return;
        $id = is_string($body['message_id'] ?? null) ? trim($body['message_id']) : '';
        $text = is_string($body['body'] ?? null) ? trim($body['body']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $id) || $text === '' || mb_strlen($text) > 10000) {
            Response::error('VALIDATION_ERROR', 'message_id and body are required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT m.chat_id, m.sender_id, c.type, cm.role
                 FROM messages m
                 INNER JOIN chats c ON c.id = m.chat_id
                 INNER JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = :user
                 WHERE m.id = :id AND m.message_type <> \'system\' AND m.deleted_at IS NULL
                 LIMIT 1 FOR UPDATE'
            );
            $stmt->execute(['user' => $user['id'], 'id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $this->pdo->rollBack();
                Response::error('MESSAGE_NOT_FOUND', 'Message not found.', 404);
                return;
            }
            $allowed = hash_equals((string) $row['sender_id'], (string) $user['id']);
            if ($row['type'] === 'channel' && !$allowed) {
                $allowed = $row['role'] === 'owner';
                if ($row['role'] === 'admin') {
                    $permission = $this->pdo->prepare('SELECT can_edit_posts FROM channel_admin_permissions WHERE chat_id = :chat AND user_id = :user LIMIT 1 FOR UPDATE');
                    $permission->execute(['chat' => $row['chat_id'], 'user' => $user['id']]);
                    $allowed = (bool) $permission->fetchColumn();
                }
            }
            if (!$allowed) {
                $this->pdo->rollBack();
                Response::error('MESSAGE_FORBIDDEN', 'You cannot edit this message.', 403);
                return;
            }
            $this->pdo->prepare('UPDATE messages SET body = :body, edited_at = UTC_TIMESTAMP(6) WHERE id = :id AND deleted_at IS NULL')
                ->execute(['body' => $text, 'id' => $id]);
            $this->notifyChat((string) $row['chat_id'], $user['id'], 'message.updated', $id, [
                'chat_id' => $row['chat_id'], 'message_id' => $id,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['message_id' => $id, 'edited' => true]);
    }

    public function deleteMessage(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $id = is_string($body['message_id'] ?? null) ? trim($body['message_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            Response::error('VALIDATION_ERROR', 'A valid message_id is required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT m.chat_id, m.sender_id, c.type, cm.role
                 FROM messages m
                 INNER JOIN chats c ON c.id = m.chat_id
                 INNER JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = :user
                 WHERE m.id = :id AND m.message_type <> \'system\' AND m.deleted_at IS NULL
                 LIMIT 1 FOR UPDATE'
            );
            $stmt->execute(['user' => $user['id'], 'id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $this->pdo->rollBack();
                Response::error('MESSAGE_NOT_FOUND', 'Message not found.', 404);
                return;
            }
            $allowed = hash_equals((string) $row['sender_id'], (string) $user['id']);
            if ($row['type'] === 'channel' && !$allowed) {
                $allowed = $row['role'] === 'owner';
                if ($row['role'] === 'admin') {
                    $permission = $this->pdo->prepare('SELECT can_delete_posts FROM channel_admin_permissions WHERE chat_id = :chat AND user_id = :user LIMIT 1 FOR UPDATE');
                    $permission->execute(['chat' => $row['chat_id'], 'user' => $user['id']]);
                    $allowed = (bool) $permission->fetchColumn();
                }
            }
            if (!$allowed) {
                $this->pdo->rollBack();
                Response::error('MESSAGE_FORBIDDEN', 'You cannot delete this message.', 403);
                return;
            }
            $this->pdo->prepare('UPDATE messages SET deleted_at = UTC_TIMESTAMP(6), body = NULL WHERE id = :id AND deleted_at IS NULL')
                ->execute(['id' => $id]);
            $this->notifyChat((string) $row['chat_id'], $user['id'], 'message.deleted', $id, [
                'chat_id' => $row['chat_id'], 'message_id' => $id,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['message_id' => $id, 'deleted' => true]);
    }

    public function markDelivered(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $messageId = is_string($body['message_id'] ?? null) ? trim($body['message_id']) : '';
        if ($chatId === '' || $messageId === '' || !$this->isMember($chatId, $user['id'])) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id and message_id are required.', 422);
            return;
        }

        $message = $this->pdo->prepare(
            'SELECT m.sender_id, c.type AS chat_type
             FROM messages m INNER JOIN chats c ON c.id = m.chat_id
             WHERE m.id = :id AND m.chat_id = :chat AND m.deleted_at IS NULL LIMIT 1'
        );
        $message->execute(['id' => $messageId, 'chat' => $chatId]);
        $messageRow = $message->fetch(PDO::FETCH_ASSOC);
        $senderId = $messageRow['sender_id'] ?? null;
        if (!$senderId || ($messageRow['chat_type'] ?? '') === 'channel' || hash_equals((string) $senderId, (string) $user['id'])) {
            Response::error('MESSAGE_NOT_FOUND', 'Incoming message not found.', 404);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $receipt = $this->pdo->prepare(
                'INSERT INTO message_receipts (message_id, user_id, delivered_at, read_at)
                 VALUES (:message, :user, UTC_TIMESTAMP(6), NULL)
                 ON DUPLICATE KEY UPDATE delivered_at = COALESCE(delivered_at, VALUES(delivered_at))'
            );
            $receipt->execute(['message' => $messageId, 'user' => $user['id']]);
            if ($receipt->rowCount() > 0) {
                $eventPayload = [
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'recipient_id' => $user['id'],
                ];
                $this->addSyncEvent((string) $senderId, 'message.delivered', $messageId, $eventPayload);
                $this->addSyncEvent($user['id'], 'message.delivered', $messageId, $eventPayload);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        Response::success(['chat_id' => $chatId, 'message_id' => $messageId, 'delivered' => true]);
    }

    public function markRead(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $messageId = is_string($body['message_id'] ?? null) ? trim($body['message_id']) : '';
        if ($chatId === '' || $messageId === '' || !$this->isMember($chatId, $user['id'])) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id and message_id are required.', 422);
            return;
        }
        $check = $this->pdo->prepare(
            'SELECT c.type FROM messages m INNER JOIN chats c ON c.id = m.chat_id
             WHERE m.id = :id AND m.chat_id = :chat AND m.deleted_at IS NULL LIMIT 1'
        );
        $check->execute(['id' => $messageId, 'chat' => $chatId]);
        $chatType = $check->fetchColumn();
        if (!$chatType) {
            Response::error('MESSAGE_NOT_FOUND', 'Message not found.', 404);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $member = $this->pdo->prepare(
                'UPDATE chat_members cm
                 INNER JOIN messages new_message ON new_message.id = :new_message AND new_message.chat_id = cm.chat_id
                 LEFT JOIN messages old_message ON old_message.id = cm.last_read_message_id
                 SET cm.last_read_message_id = new_message.id
                 WHERE cm.chat_id = :chat AND cm.user_id = :user
                   AND (old_message.id IS NULL
                        OR (new_message.created_at, new_message.id) > (old_message.created_at, old_message.id))'
            );
            $member->execute(['new_message' => $messageId, 'chat' => $chatId, 'user' => $user['id']]);
            if ($chatType !== 'channel') {
                $privacy = $this->pdo->prepare('SELECT read_receipts_enabled FROM user_privacy_settings WHERE user_id = :user LIMIT 1');
                $privacy->execute(['user' => $user['id']]);
                $readReceiptsEnabled = $privacy->fetchColumn();
                if ($readReceiptsEnabled === false || (int) $readReceiptsEnabled === 1) {
                $receipts = $this->pdo->prepare(
                    'INSERT INTO message_receipts (message_id, user_id, delivered_at, read_at)
                     SELECT m.id, :user, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
                     FROM messages m WHERE m.chat_id = :chat AND (m.sender_id <> :user2 OR EXISTS (SELECT 1 FROM chats sc WHERE sc.id = m.chat_id AND sc.type = \'system\'))
                       AND m.deleted_at IS NULL AND (m.created_at, m.id) <=
                           (SELECT x.created_at, x.id FROM messages x WHERE x.id = :last_id)
                     ON DUPLICATE KEY UPDATE delivered_at = COALESCE(delivered_at, VALUES(delivered_at)), read_at = COALESCE(read_at, VALUES(read_at))'
                );
                $receipts->execute(['user' => $user['id'], 'chat' => $chatId, 'user2' => $user['id'], 'last_id' => $messageId]);
                if ($receipts->rowCount() > 0) {
                    $this->notifyChat($chatId, $user['id'], 'message.read', $messageId, ['chat_id' => $chatId, 'message_id' => $messageId, 'reader_id' => $user['id']]);
                }
                }
    
            }
    
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'message_id' => $messageId, 'read' => true]);
    }

    public function pullSync(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $cursor = max(0, (int) ($_GET['cursor'] ?? 0));
        $limit = max(1, min(200, (int) ($_GET['limit'] ?? 100)));
        $stmt = $this->pdo->prepare(
            'SELECT sequence_id, event_id, event_type, entity_id, payload_json, created_at
             FROM sync_events WHERE user_id = :user AND sequence_id > :cursor
             ORDER BY sequence_id ASC LIMIT ' . $limit
        );
        $stmt->execute(['user' => $user['id'], 'cursor' => $cursor]);
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($events as &$event) {
            $event['sequence_id'] = (int) $event['sequence_id'];
            $event['payload'] = json_decode((string) $event['payload_json'], true) ?: [];
            unset($event['payload_json']);
        }
        unset($event);
        $next = $events ? (int) end($events)['sequence_id'] : $cursor;
        Response::success(['events' => $events, 'next_cursor' => $next, 'has_more' => count($events) === $limit]);
    }

    public function createReport(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $type = is_string($body['target_type'] ?? null) ? trim($body['target_type']) : '';
        $targetId = is_string($body['target_id'] ?? null) ? trim($body['target_id']) : '';
        $reason = is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        $details = is_string($body['details'] ?? null) ? trim($body['details']) : '';
        $allowedReasons = ['spam', 'harassment', 'violence', 'sexual_content', 'impersonation', 'other'];
        if (!in_array($type, ['account', 'group', 'channel', 'message'], true) || $targetId === ''
            || !in_array($reason, $allowedReasons, true) || mb_strlen($details) > 1000) {
            Response::error('VALIDATION_ERROR', 'A valid target_type, target_id, reason and optional details are required.', 422);
            return;
        }

        $messageId = null;
        $targetExists = false;
        if ($type === 'account') {
            if ($targetId === $user['id']) {
                Response::error('VALIDATION_ERROR', 'You cannot report your own account.', 422);
                return;
            }
            $target = $this->pdo->prepare('SELECT id FROM users WHERE id = :id LIMIT 1');
            $target->execute(['id' => $targetId]);
            $targetExists = (bool) $target->fetchColumn();
        } elseif ($type === 'group') {
            $target = $this->pdo->prepare("SELECT id FROM chats WHERE id = :id AND type = 'group' LIMIT 1");
            $target->execute(['id' => $targetId]);
            $targetExists = (bool) $target->fetchColumn();
            if ($targetExists && !$this->isMember($targetId, $user['id'])) {
                Response::error('CHAT_NOT_FOUND', 'Group not found.', 404);
                return;
            }
        } elseif ($type === 'channel') {
            $target = $this->pdo->prepare("SELECT c.id, ch.visibility FROM chats c INNER JOIN channels ch ON ch.chat_id = c.id WHERE c.id = :id AND c.type = 'channel' LIMIT 1");
            $target->execute(['id' => $targetId]);
            $channel = $target->fetch(PDO::FETCH_ASSOC);
            $targetExists = (bool) $channel;
            if ($channel && $channel['visibility'] === 'private' && !$this->isMember($targetId, $user['id'])) {
                Response::error('CHANNEL_NOT_FOUND', 'Channel not found.', 404);
                return;
            }
        } else {
            $target = $this->pdo->prepare(
                'SELECT m.id, m.chat_id, c.type AS chat_type, ch.visibility
                 FROM messages m INNER JOIN chats c ON c.id = m.chat_id
                 LEFT JOIN channels ch ON ch.chat_id = m.chat_id
                 WHERE m.id = :id AND m.deleted_at IS NULL LIMIT 1'
            );
            $target->execute(['id' => $targetId]);
            $message = $target->fetch(PDO::FETCH_ASSOC);
            if ($message) {
                $hasAccess = $this->isMember((string) $message['chat_id'], $user['id'])
                    || ($message['chat_type'] === 'channel' && $message['visibility'] === 'public');
                if (!$hasAccess) {
                    Response::error('MESSAGE_NOT_FOUND', 'Message not found.', 404);
                    return;
                }
                $messageId = (string) $message['id'];
            } else {
                Response::error('MESSAGE_NOT_FOUND', 'Message not found.', 404);
                return;
            }
        }

        if (!$targetExists && $type !== 'message') {
            Response::error($type === 'group' ? 'GROUP_NOT_FOUND' : ($type === 'channel' ? 'CHANNEL_NOT_FOUND' : 'USER_NOT_FOUND'), 'Report target not found.', 404);
            return;
        }

        $duplicate = $this->pdo->prepare(
            "SELECT id FROM reports
             WHERE reporter_id = :reporter AND target_type = :type AND target_id = :target
               AND status IN ('pending', 'in_review') LIMIT 1"
        );
        $duplicate->execute(['reporter' => $user['id'], 'type' => $type, 'target' => $targetId]);
        if ($duplicate->fetchColumn()) {
            Response::error('DUPLICATE_REPORT', 'You already have an open report for this target.', 409);
            return;
        }

        $reportId = bin2hex(random_bytes(16));
        $insert = $this->pdo->prepare(
            'INSERT INTO reports
                (id, reporter_id, target_type, target_id, message_id, reason, details, status, created_at, updated_at)
             VALUES
                (:id, :reporter, :type, :target, :message, :reason, :details, \'pending\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $insert->execute([
            'id' => $reportId, 'reporter' => $user['id'], 'type' => $type,
            'target' => $targetId, 'message' => $messageId, 'reason' => $reason,
            'details' => $details !== '' ? $details : null,
        ]);
        Response::success(['report_id' => $reportId, 'status' => 'pending'], 201);
    }

    public function setUserBlock(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $otherId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $blocked = is_bool($body['blocked'] ?? null) ? $body['blocked'] : null;
        if ($otherId === '' || $blocked === null || $otherId === $user['id']) {
            Response::error('VALIDATION_ERROR', 'A different user_id and boolean blocked value are required.', 422);
            return;
        }
        $exists = $this->pdo->prepare('SELECT id FROM users WHERE id = :id LIMIT 1');
        $exists->execute(['id' => $otherId]);
        if (!$exists->fetchColumn()) {
            Response::error('USER_NOT_FOUND', 'User not found.', 404);
            return;
        }
        if ($blocked) {
            $this->pdo->beginTransaction();
            try {
                $lockUsers = $this->pdo->prepare(
                    'SELECT id FROM users WHERE id IN (?, ?) ORDER BY id FOR UPDATE'
                );
                $lockUsers->execute([$user['id'], $otherId]);
                if (count($lockUsers->fetchAll(PDO::FETCH_COLUMN)) !== 2) {
                    $this->pdo->rollBack();
                    Response::error('USER_NOT_FOUND', 'User not found.', 404);
                    return;
                }
                $stmt = $this->pdo->prepare(
                    'INSERT IGNORE INTO user_blocks (blocker_id, blocked_id, created_at)
                     VALUES (:blocker, :blocked, UTC_TIMESTAMP(6))'
                );
                $stmt->execute(['blocker' => $user['id'], 'blocked' => $otherId]);
                $removeContact = $this->pdo->prepare(
                    'DELETE FROM user_contacts WHERE owner_id = :owner AND contact_user_id = :contact'
                );
                $removeContact->execute(['owner' => $user['id'], 'contact' => $otherId]);
                if ($removeContact->rowCount() > 0) {
                    $this->addSyncEvent((string) $user['id'], 'contact.removed', $otherId, ['user_id' => $otherId]);
                }
                $this->pdo->commit();
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $exception;
            }
        } else {
            $stmt = $this->pdo->prepare(
                'DELETE FROM user_blocks WHERE blocker_id = :blocker AND blocked_id = :blocked'
            );
            $stmt->execute(['blocker' => $user['id'], 'blocked' => $otherId]);
        }
        Response::success(['user_id' => $otherId, 'blocked' => $blocked]);
    }

    private function enforceUserRateLimit(string $userId, string $bucket, int $limit, int $windowSeconds): bool
    {
        $windowSeconds = max(1, min(3600, $windowSeconds));
        $cutoff = 'DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ' . $windowSeconds . ' SECOND)';
        $sql = 'INSERT INTO user_rate_limits (user_id, bucket, window_started_at, hit_count)
                VALUES (:user, :bucket, UTC_TIMESTAMP(6), 1)
                ON DUPLICATE KEY UPDATE
                    hit_count = IF(window_started_at <= ' . $cutoff . ', 1, hit_count + 1),
                    window_started_at = IF(window_started_at <= ' . $cutoff . ', UTC_TIMESTAMP(6), window_started_at)';
        $write = $this->pdo->prepare($sql);
        $write->execute(['user' => $userId, 'bucket' => $bucket]);

        $read = $this->pdo->prepare(
            'SELECT hit_count, window_started_at FROM user_rate_limits
             WHERE user_id = :user AND bucket = :bucket LIMIT 1'
        );
        $read->execute(['user' => $userId, 'bucket' => $bucket]);
        $state = $read->fetch(PDO::FETCH_ASSOC);
        if (!$state || (int) $state['hit_count'] <= $limit) return true;
        $started = strtotime((string) $state['window_started_at']) ?: time();
        $retry = max(1, $windowSeconds - (time() - $started));
        Response::json([
            'success' => false,
            'error' => ['code' => 'RATE_LIMITED', 'message' => 'Too many requests for this account.'],
            'meta' => ['retry_after_seconds' => $retry],
        ], 429, ['Retry-After' => (string) $retry]);
        return false;
    }

    private function authenticatedUser(): ?array
    {
        $header = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if ($header === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $header = trim((string) ($headers['Authorization'] ?? ''));
        }
        if (!preg_match('/^Bearer\\s+([A-Za-z0-9_-]+)$/i', $header, $matches)) {
            Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
            return null;
        }
        $user = $this->auth->authenticateAccessToken($matches[1]);
        if ($user === null) Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
        return $user;
    }

    private function isBlockedPair(string $firstUserId, string $secondUserId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM user_blocks
             WHERE (blocker_id = :first AND blocked_id = :second)
                OR (blocker_id = :second2 AND blocked_id = :first2)
             LIMIT 1'
        );
        $stmt->execute([
            'first' => $firstUserId, 'second' => $secondUserId,
            'second2' => $secondUserId, 'first2' => $firstUserId,
        ]);
        return (bool) $stmt->fetchColumn();
    }

    private function isDirectChatBlocked(string $chatId, string $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM chats c
             INNER JOIN chat_members a ON a.chat_id = c.id AND a.user_id = :user_id
             INNER JOIN chat_members b ON b.chat_id = c.id AND b.user_id <> :user_id2
             INNER JOIN user_blocks ub
               ON (ub.blocker_id = a.user_id AND ub.blocked_id = b.user_id)
               OR (ub.blocker_id = b.user_id AND ub.blocked_id = a.user_id)
             WHERE c.id = :chat_id AND c.type = 'direct'
             LIMIT 1"
        );
        $stmt->execute(['user_id' => $userId, 'user_id2' => $userId, 'chat_id' => $chatId]);
        return (bool) $stmt->fetchColumn();
    }

    private function isMember(string $chatId, string $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1');
        $stmt->execute(['chat' => $chatId, 'user' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    private function addSyncEvent(string $userId, string $type, string $entityId, array $payload): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
             VALUES (:id, :user, :type, :entity, :payload, UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            'id' => bin2hex(random_bytes(16)), 'user' => $userId, 'type' => $type,
            'entity' => $entityId, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
    }

    private function notifyChat(string $chatId, string $actorId, string $type, string $entityId, array $payload): void
    {
        // Include the acting account as well: its other logged-in devices consume
        // the same per-user cursor and must observe edits, deletions and read receipts.
        $stmt = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
        $stmt->execute(['chat' => $chatId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $recipient) {
            $this->addSyncEvent((string) $recipient, $type, $entityId, $payload);
        }
    }
}
