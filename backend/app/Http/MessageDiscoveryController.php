<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class MessageDiscoveryController
{
    private PDO $pdo;
    private AuthService $auth;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function forward(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $sourceId = is_string($body['message_id'] ?? null) ? trim($body['message_id']) : '';
        $targetChatId = is_string($body['target_chat_id'] ?? null) ? trim($body['target_chat_id']) : '';
        $clientId = is_string($body['client_message_id'] ?? null) ? trim($body['client_message_id']) : '';

        if (!preg_match('/^[a-f0-9]{32}$/', $sourceId)
            || $targetChatId === ''
            || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientId)) {
            Response::error('VALIDATION_ERROR', 'A valid message_id, target_chat_id and client_message_id are required.', 422);
            return;
        }

        $generatedId = bin2hex(random_bytes(16));
        $messageId = $generatedId;
        $created = false;

        $this->pdo->beginTransaction();
        try {
            $targetAccess = $this->pdo->prepare(
                'SELECT c.type, c.members_can_send_messages, c.members_can_send_media, cm.role
                 FROM chats c
                 INNER JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = :user
                 WHERE c.id = :chat LIMIT 1 FOR UPDATE'
            );
            $targetAccess->execute(['user' => $user['id'], 'chat' => $targetChatId]);
            $targetPermission = $targetAccess->fetch(PDO::FETCH_ASSOC);
            $targetType = $targetPermission['type'] ?? null;
            if (!$targetType || $targetType === 'system') {
                $this->pdo->rollBack();
                Response::error('CHAT_NOT_FOUND', 'Destination chat not found.', 404);
                return;
            }

            // Resolve an already-completed retry before checking the source again:
            // a source message may have been edited or deleted after the first forward.
            $retry = $this->pdo->prepare(
                'SELECT id, forwarded_from_message_id FROM messages
                 WHERE chat_id = :chat AND sender_id = :sender AND client_message_id = :client
                 LIMIT 1 FOR UPDATE'
            );
            $retry->execute(['chat' => $targetChatId, 'sender' => $user['id'], 'client' => $clientId]);
            $prior = $retry->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                if ((string) ($prior['forwarded_from_message_id'] ?? '') !== $sourceId) {
                    $this->pdo->rollBack();
                    Response::error('IDEMPOTENCY_CONFLICT', 'client_message_id was already used for a different message.', 409);
                    return;
                }
                $this->pdo->commit();
                Response::success([
                    'message_id' => (string) $prior['id'],
                    'chat_id' => $targetChatId,
                    'forwarded_from_message_id' => $sourceId,
                    'created' => false,
                ]);
                return;
            }

            // Lock both memberships and the source message before copying content.
            $source = $this->pdo->prepare(
                'SELECT m.id, m.chat_id AS source_chat_id, m.message_type, m.body, m.media_id,
                        source_chat.type AS source_chat_type, target_chat.type AS target_chat_type
                 FROM messages m
                 INNER JOIN chats source_chat ON source_chat.id = m.chat_id
                 INNER JOIN chat_members source_member
                    ON source_member.chat_id = m.chat_id AND source_member.user_id = :source_user
                 INNER JOIN chats target_chat ON target_chat.id = :target_chat
                 INNER JOIN chat_members target_member
                    ON target_member.chat_id = target_chat.id AND target_member.user_id = :target_user
                 WHERE m.id = :message AND m.deleted_at IS NULL AND m.message_type <> \'system\'
                 LIMIT 1 FOR UPDATE'
            );
            $source->execute([
                'source_user' => $user['id'],
                'target_chat' => $targetChatId,
                'target_user' => $user['id'],
                'message' => $sourceId,
            ]);
            $message = $source->fetch(PDO::FETCH_ASSOC);
            if (!$message || $message['target_chat_type'] === 'system') {
                $this->pdo->rollBack();
                Response::error('MESSAGE_NOT_FOUND', 'Source message or destination chat not found.', 404);
                return;
            }

            if ($targetType === 'group' && !in_array($targetPermission['role'], ['owner', 'admin'], true)) {
                $allowed = $message['message_type'] === 'text'
                    ? (int) $targetPermission['members_can_send_messages'] === 1
                    : (int) $targetPermission['members_can_send_media'] === 1;
                if (!$allowed) {
                    $this->pdo->rollBack();
                    Response::error('GROUP_PERMISSION_DENIED', 'Group administrators have disabled this type of message for members.', 403);
                    return;
                }
            }

            if ($this->isDirectChatBlocked((string) $message['source_chat_id'], $user['id'])
                || $this->isDirectChatBlocked($targetChatId, $user['id'])) {
                $this->pdo->rollBack();
                Response::error('USER_BLOCKED', 'Forwarding is unavailable in this direct chat.', 403);
                return;
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO messages
                 (id, chat_id, sender_id, client_message_id, message_type, body, media_id,
                  reply_to_message_id, forwarded_from_message_id, created_at)
                 VALUES (:id, :chat, :sender, :client, :type, :body, :media, NULL, :source, UTC_TIMESTAMP(6))
                 ON DUPLICATE KEY UPDATE client_message_id = VALUES(client_message_id)'
            );
            $insert->execute([
                'id' => $generatedId,
                'chat' => $targetChatId,
                'sender' => $user['id'],
                'client' => $clientId,
                'type' => $message['message_type'],
                'body' => $message['body'],
                'media' => $message['media_id'],
                'source' => $sourceId,
            ]);

            $lookup = $this->pdo->prepare(
                'SELECT id, message_type, body, media_id, forwarded_from_message_id
                 FROM messages
                 WHERE chat_id = :chat AND sender_id = :sender AND client_message_id = :client
                 LIMIT 1'
            );
            $lookup->execute(['chat' => $targetChatId, 'sender' => $user['id'], 'client' => $clientId]);
            $existing = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$existing) throw new \RuntimeException('Forwarded message could not be persisted.');

            $messageId = (string) $existing['id'];
            $sameRequest = (string) ($existing['forwarded_from_message_id'] ?? '') === $sourceId;
            if (!$sameRequest) {
                $this->pdo->rollBack();
                Response::error('IDEMPOTENCY_CONFLICT', 'client_message_id was already used for a different message.', 409);
                return;
            }

            $created = hash_equals($generatedId, $messageId);
            if ($created) {
                $this->pdo->prepare('UPDATE chats SET updated_at = UTC_TIMESTAMP(6) WHERE id = :chat')
                    ->execute(['chat' => $targetChatId]);

                $members = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
                $members->execute(['chat' => $targetChatId]);
                $receipt = $this->pdo->prepare(
                    'INSERT IGNORE INTO message_receipts (message_id, user_id, delivered_at, read_at)
                     VALUES (:message, :user, NULL, NULL)'
                );
                $event = $this->pdo->prepare(
                    'INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
                     VALUES (:id, :user, \'message.created\', :entity, :payload, UTC_TIMESTAMP(6))'
                );
                $payload = json_encode([
                    'chat_id' => $targetChatId,
                    'message_id' => $messageId,
                    'forwarded_from_message_id' => $sourceId,
                ], JSON_THROW_ON_ERROR);
                foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $memberId) {
                    if (!hash_equals((string) $memberId, (string) $user['id'])) {
                        $receipt->execute(['message' => $messageId, 'user' => $memberId]);
                    }
                    $event->execute([
                        'id' => bin2hex(random_bytes(16)),
                        'user' => $memberId,
                        'entity' => $messageId,
                        'payload' => $payload,
                    ]);
                }
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        Response::success([
            'message_id' => $messageId,
            'chat_id' => $targetChatId,
            'forwarded_from_message_id' => $sourceId,
            'created' => $created,
        ], $created ? 201 : 200);
    }

    public function search(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        $query = trim((string) ($_GET['q'] ?? ''));
        $beforeId = trim((string) ($_GET['before_id'] ?? ''));
        $limit = max(1, min(50, (int) ($_GET['limit'] ?? 30)));

        if ($chatId === '' || mb_strlen($query) < 3 || mb_strlen($query) > 100) {
            Response::error('VALIDATION_ERROR', 'chat_id and a search query between 3 and 100 characters are required.', 422);
            return;
        }
        if ($beforeId !== '' && !preg_match('/^[a-f0-9]{32}$/', $beforeId)) {
            Response::error('VALIDATION_ERROR', 'before_id must be a valid message ID.', 422);
            return;
        }

        $membership = $this->pdo->prepare(
            'SELECT 1 FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1'
        );
        $membership->execute(['chat' => $chatId, 'user' => $user['id']]);
        if (!$membership->fetchColumn()) {
            Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
            return;
        }

        $sql = 'SELECT m.id, m.chat_id, m.sender_id, m.message_type, m.body, m.media_id,
                       m.forwarded_from_message_id, m.created_at, m.edited_at,
                       forwarded_user.username AS forwarded_from_username,
                       forwarded_user.display_name AS forwarded_from_display_name,
                       u.username AS sender_username, u.display_name AS sender_display_name,
                       u.is_verified AS sender_is_verified,
                       mf.file_name AS media_file_name, mf.mime_type AS media_mime_type,
                       mf.media_type AS media_category, mf.size_bytes AS media_size_bytes,
                       mf.width AS media_width, mf.height AS media_height,
                       CASE WHEN mf.id IS NOT NULL THEN CONCAT(\'/api/v1/media?id=\', mf.id) ELSE NULL END AS media_url
                FROM messages m
                INNER JOIN users u ON u.id = m.sender_id
                LEFT JOIN messages forwarded_message ON forwarded_message.id = m.forwarded_from_message_id
                LEFT JOIN users forwarded_user ON forwarded_user.id = forwarded_message.sender_id
                LEFT JOIN media_files mf ON mf.id = m.media_id
                WHERE m.chat_id = :chat AND m.deleted_at IS NULL
                  AND m.message_type <> \'system\'
                  AND LOCATE(:needle, m.body) > 0';
        $params = ['chat' => $chatId, 'needle' => $query];
        if ($beforeId !== '') {
            $sql .= ' AND (m.created_at, m.id) < (
                SELECT cursor_message.created_at, cursor_message.id
                FROM messages cursor_message
                WHERE cursor_message.id = :before_id AND cursor_message.chat_id = :before_chat
                LIMIT 1
            )';
            $params['before_id'] = $beforeId;
            $params['before_chat'] = $chatId;
        }
        $sql .= ' ORDER BY m.created_at DESC, m.id DESC LIMIT ' . $limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        Response::success(['messages' => array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC))]);
    }

    private function isDirectChatBlocked(string $chatId, string $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM chats c
             INNER JOIN chat_members a ON a.chat_id = c.id AND a.user_id = :user_a
             INNER JOIN chat_members b ON b.chat_id = c.id AND b.user_id <> :user_b
             INNER JOIN user_blocks ub
               ON (ub.blocker_id = a.user_id AND ub.blocked_id = b.user_id)
               OR (ub.blocker_id = b.user_id AND ub.blocked_id = a.user_id)
             WHERE c.id = :chat AND c.type = 'direct'
             LIMIT 1"
        );
        $stmt->execute(['user_a' => $userId, 'user_b' => $userId, 'chat' => $chatId]);
        return (bool) $stmt->fetchColumn();
    }

    private function authenticatedUser(): ?array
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
        if ($user === null) Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
        return $user;
    }
}
