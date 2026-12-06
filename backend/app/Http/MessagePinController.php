<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class MessagePinController
{
    private PDO $pdo;
    private AuthService $auth;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function getPins(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        if ($chatId === '') {
            Response::error('VALIDATION_ERROR', 'chat_id is required.', 422);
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

        $query = $this->pdo->prepare(
            'SELECT p.chat_id, p.message_id, p.pinned_by, p.created_at AS pinned_at,
                    m.sender_id, m.message_type, m.body, m.media_id, m.reply_to_message_id,
                    m.created_at AS message_created_at,
                    u.username AS sender_username, u.display_name AS sender_display_name,
                    u.is_verified AS sender_is_verified
             FROM chat_pins p
             INNER JOIN messages m ON m.id = p.message_id
             INNER JOIN users u ON u.id = m.sender_id
             WHERE p.chat_id = :chat AND m.deleted_at IS NULL
             ORDER BY p.created_at DESC, p.message_id DESC
             LIMIT 100'
        );
        $query->execute(['chat' => $chatId]);
        Response::success(['pins' => $query->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function set(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $messageId = is_string($body['message_id'] ?? null) ? trim($body['message_id']) : '';
        $action = is_string($body['action'] ?? null) ? trim($body['action']) : '';

        if ($chatId === '' || !preg_match('/^[a-f0-9]{32}$/', $messageId)
            || !in_array($action, ['pin', 'unpin'], true)) {
            Response::error('VALIDATION_ERROR', 'A valid chat_id, message_id and pin/unpin action are required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            // Lock the chat and the actor's membership row, then recheck the role
            // inside this transaction to prevent stale group-admin permissions.
            $membership = $this->pdo->prepare(
                'SELECT c.type, cm.role
                 FROM chats c
                 INNER JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = :user
                 WHERE c.id = :chat
                 LIMIT 1 FOR UPDATE'
            );
            $membership->execute(['user' => $user['id'], 'chat' => $chatId]);
            $access = $membership->fetch(PDO::FETCH_ASSOC);
            if (!$access) {
                $this->pdo->rollBack();
                Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
                return;
            }

            if ($access['type'] === 'group' && !in_array($access['role'], ['owner', 'admin'], true)) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Only group owners and administrators can pin messages.', 403);
                return;
            }
            if ($access['type'] === 'channel' && !in_array($access['role'], ['owner', 'admin'], true)) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_FORBIDDEN', 'Only channel owners and administrators can pin posts.', 403);
                return;
            }
            if ($access['type'] === 'system') {
                $this->pdo->rollBack();
                Response::error('CHAT_READ_ONLY', 'System chats do not support pinned messages.', 403);
                return;
            }

            if ($action === 'pin') {
                $message = $this->pdo->prepare(
                    'SELECT id FROM messages
                     WHERE id = :message AND chat_id = :chat
                       AND deleted_at IS NULL AND message_type <> \'system\'
                     LIMIT 1 FOR UPDATE'
                );
                $message->execute(['message' => $messageId, 'chat' => $chatId]);
                if (!$message->fetchColumn()) {
                    $this->pdo->rollBack();
                    Response::error('MESSAGE_NOT_FOUND', 'Message not found.', 404);
                    return;
                }

                $change = $this->pdo->prepare(
                    'INSERT IGNORE INTO chat_pins (chat_id, message_id, pinned_by, created_at)
                     VALUES (:chat, :message, :user, UTC_TIMESTAMP(6))'
                );
                $change->execute(['chat' => $chatId, 'message' => $messageId, 'user' => $user['id']]);
            } else {
                $change = $this->pdo->prepare(
                    'DELETE FROM chat_pins WHERE chat_id = :chat AND message_id = :message'
                );
                $change->execute(['chat' => $chatId, 'message' => $messageId]);
            }

            $changed = $change->rowCount() > 0;
            if ($changed) {
                $recipients = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
                $recipients->execute(['chat' => $chatId]);
                $event = $this->pdo->prepare(
                    'INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
                     VALUES (:id, :user, :type, :entity, :payload, UTC_TIMESTAMP(6))'
                );
                $eventType = $action === 'pin' ? 'message.pinned' : 'message.unpinned';
                $payload = json_encode([
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'user_id' => $user['id'],
                    'action' => $action,
                ], JSON_THROW_ON_ERROR);
                foreach ($recipients->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
                    $event->execute([
                        'id' => bin2hex(random_bytes(16)),
                        'user' => $recipientId,
                        'type' => $eventType,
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
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'action' => $action,
            'changed' => $changed,
        ]);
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
