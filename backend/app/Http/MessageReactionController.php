<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class MessageReactionController
{
    private PDO $pdo;
    private AuthService $auth;

    private const ALLOWED_EMOJIS = ['👍', '❤️', '😂', '😮', '😢', '🙏', '🔥', '🎉', '👎', '👏'];

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function getReactions(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        $rawIds = trim((string) ($_GET['message_ids'] ?? ''));
        $messageIds = $rawIds === '' ? [] : array_values(array_unique(array_filter(
            array_map('trim', explode(',', $rawIds)),
            static fn (string $id): bool => $id !== ''
        )));

        if ($chatId === '' || count($messageIds) < 1 || count($messageIds) > 100) {
            Response::error('VALIDATION_ERROR', 'chat_id and between 1 and 100 message_ids are required.', 422);
            return;
        }
        foreach ($messageIds as $id) {
            if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
                Response::error('VALIDATION_ERROR', 'Every message_id must be a valid message ID.', 422);
                return;
            }
        }

        $membership = $this->pdo->prepare(
            'SELECT 1 FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1'
        );
        $membership->execute(['chat' => $chatId, 'user' => $user['id']]);
        if (!$membership->fetchColumn()) {
            Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
            return;
        }

        $placeholders = [];
        $params = ['chat' => $chatId];
        foreach ($messageIds as $index => $id) {
            $key = 'message_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }

        $messages = $this->pdo->prepare(
            'SELECT id FROM messages
             WHERE chat_id = :chat AND deleted_at IS NULL
               AND id IN (' . implode(',', $placeholders) . ')'
        );
        $messages->execute($params);
        $foundIds = $messages->fetchAll(PDO::FETCH_COLUMN);
        if (!$foundIds) {
            Response::success(['reactions' => []]);
            return;
        }

        $foundPlaceholders = [];
        $reactionParams = ['user' => $user['id']];
        foreach (array_values($foundIds) as $index => $id) {
            $key = 'message_' . $index;
            $foundPlaceholders[] = ':' . $key;
            $reactionParams[$key] = $id;
        }
        $query = $this->pdo->prepare(
            'SELECT message_id, emoji, COUNT(*) AS reaction_count,
                    SUM(CASE WHEN user_id = :user THEN 1 ELSE 0 END) AS reacted_by_me
             FROM message_reactions
             WHERE message_id IN (' . implode(',', $foundPlaceholders) . ')
             GROUP BY message_id, emoji
             ORDER BY message_id ASC, emoji ASC'
        );
        $query->execute($reactionParams);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['reaction_count'] = (int) $row['reaction_count'];
            $row['reacted_by_me'] = (int) $row['reacted_by_me'] > 0;
        }
        unset($row);

        Response::success(['reactions' => $rows]);
    }

    public function set(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $messageId = is_string($body['message_id'] ?? null) ? trim($body['message_id']) : '';
        $emoji = is_string($body['emoji'] ?? null) ? trim($body['emoji']) : '';
        $action = is_string($body['action'] ?? null) ? trim($body['action']) : '';

        if (!preg_match('/^[a-f0-9]{32}$/', $messageId)
            || !in_array($emoji, self::ALLOWED_EMOJIS, true)
            || !in_array($action, ['add', 'remove'], true)) {
            Response::error('VALIDATION_ERROR', 'A valid message_id, supported emoji and add/remove action are required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $message = $this->pdo->prepare(
                'SELECT m.chat_id, c.type AS chat_type, ch.allow_reactions
                 FROM messages m
                 INNER JOIN chats c ON c.id = m.chat_id
                 INNER JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = :user
                 LEFT JOIN channels ch ON ch.chat_id = m.chat_id
                 WHERE m.id = :message AND m.deleted_at IS NULL AND m.message_type <> \'system\'
                 LIMIT 1 FOR UPDATE'
            );
            $message->execute(['user' => $user['id'], 'message' => $messageId]);
            $messageRow = $message->fetch(PDO::FETCH_ASSOC);
            if (!$messageRow) {
                $this->pdo->rollBack();
                Response::error('MESSAGE_NOT_FOUND', 'Message not found.', 404);
                return;
            }
            $chatId = (string) $messageRow['chat_id'];
            if ($messageRow['chat_type'] === 'channel' && !(bool) $messageRow['allow_reactions']) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_REACTIONS_DISABLED', 'Reactions are disabled for this channel.', 403);
                return;
            }

            if ($action === 'add') {
                $change = $this->pdo->prepare(
                    'INSERT IGNORE INTO message_reactions (message_id, user_id, emoji, created_at)
                     VALUES (:message, :user, :emoji, UTC_TIMESTAMP(6))'
                );
            } else {
                $change = $this->pdo->prepare(
                    'DELETE FROM message_reactions
                     WHERE message_id = :message AND user_id = :user AND emoji = :emoji'
                );
            }
            $change->execute(['message' => $messageId, 'user' => $user['id'], 'emoji' => $emoji]);
            $changed = $change->rowCount() > 0;

            if ($changed) {
                $recipients = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
                $recipients->execute(['chat' => $chatId]);
                $event = $this->pdo->prepare(
                    'INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
                     VALUES (:id, :user, \'message.reaction\', :entity, :payload, UTC_TIMESTAMP(6))'
                );
                $payload = json_encode([
                    'chat_id' => (string) $chatId,
                    'message_id' => $messageId,
                    'user_id' => $user['id'],
                    'emoji' => $emoji,
                    'action' => $action,
                ], JSON_THROW_ON_ERROR);
                foreach ($recipients->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
                    $event->execute([
                        'id' => bin2hex(random_bytes(16)),
                        'user' => $recipientId,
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
            'emoji' => $emoji,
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
        if (!preg_match('/^Bearer\\s+([A-Za-z0-9_-]+)$/i', $header, $matches)) {
            Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
            return null;
        }
        $user = $this->auth->authenticateAccessToken($matches[1]);
        if ($user === null) Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
        return $user;
    }
}
