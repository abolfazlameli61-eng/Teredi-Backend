<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class ExtrasController
{
    private PDO $pdo;
    private AuthService $auth;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function savedChat(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $lockName = 'teredi_saved_' . substr(hash('sha256', (string) $user['id']), 0, 40);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:name, 5)');
        $lock->execute(['name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            Response::error('SAVED_CHAT_BUSY', 'Saved Messages is being initialized. Please retry.', 503);
            return;
        }

        try {
            $lookup = $this->pdo->prepare('SELECT chat_id FROM user_saved_chats WHERE user_id = :user LIMIT 1');
            $lookup->execute(['user' => $user['id']]);
            $chatId = $lookup->fetchColumn();
            if (!$chatId) {
                $chatId = bin2hex(random_bytes(16));
                $this->pdo->beginTransaction();
                try {
                    $create = $this->pdo->prepare(
                        "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
                         VALUES (:id, 'saved', 'Saved Messages', :creator, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
                    );
                    $create->execute(['id' => $chatId, 'creator' => $user['id']]);
                    $member = $this->pdo->prepare(
                        "INSERT INTO chat_members (chat_id, user_id, role, joined_at)
                         VALUES (:chat, :user, 'owner', UTC_TIMESTAMP(6))"
                    );
                    $member->execute(['chat' => $chatId, 'user' => $user['id']]);
                    $map = $this->pdo->prepare(
                        'INSERT INTO user_saved_chats (user_id, chat_id, created_at)
                         VALUES (:user, :chat, UTC_TIMESTAMP(6))'
                    );
                    $map->execute(['user' => $user['id'], 'chat' => $chatId]);
                    $this->addSyncEvent((string) $user['id'], 'chat.created', (string) $chatId, [
                        'chat_id' => $chatId, 'chat_type' => 'saved',
                    ]);
                    $this->pdo->commit();
                } catch (Throwable $exception) {
                    if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                    throw $exception;
                }
            }
            Response::success(['chat_id' => $chatId, 'chat_type' => 'saved']);
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => $lockName]);
        }
    }

    public function getDraft(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        if ($chatId === '' || !$this->isMember($chatId, (string) $user['id'])) {
            Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT body, reply_to_message_id, updated_at
             FROM chat_drafts WHERE user_id = :user AND chat_id = :chat LIMIT 1'
        );
        $stmt->execute(['user' => $user['id'], 'chat' => $chatId]);
        $draft = $stmt->fetch(PDO::FETCH_ASSOC);
        Response::success(['draft' => $draft ?: null]);
    }

    public function saveDraft(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        if (!$this->enforceUserRateLimit((string) $user['id'], 'drafts', 60, 60)) return;
        $body = RequestValidationMiddleware::jsonBody(16384);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $text = is_string($body['body'] ?? null) ? trim($body['body']) : '';
        $replyTo = is_string($body['reply_to_message_id'] ?? null) ? trim($body['reply_to_message_id']) : null;
        if ($replyTo === '') $replyTo = null;
        if ($chatId === '' || mb_strlen($text) > 10000 || ($text === '' && $replyTo === null)) {
            Response::error('VALIDATION_ERROR', 'A chat_id and a non-empty draft of at most 10000 characters are required.', 422);
            return;
        }
        if (!$this->isMember($chatId, (string) $user['id'])) {
            Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
            return;
        }
        if ($replyTo !== null) {
            $reply = $this->pdo->prepare('SELECT 1 FROM messages WHERE id = :id AND chat_id = :chat AND deleted_at IS NULL LIMIT 1');
            $reply->execute(['id' => $replyTo, 'chat' => $chatId]);
            if (!$reply->fetchColumn()) {
                Response::error('REPLY_NOT_FOUND', 'Reply target not found.', 404);
                return;
            }
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO chat_drafts (user_id, chat_id, body, reply_to_message_id, updated_at)
             VALUES (:user, :chat, :body, :reply, UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE body = VALUES(body),
                 reply_to_message_id = VALUES(reply_to_message_id), updated_at = UTC_TIMESTAMP(6)'
        );
        $stmt->execute(['user' => $user['id'], 'chat' => $chatId, 'body' => $text, 'reply' => $replyTo]);
        $this->addSyncEvent((string) $user['id'], 'draft.updated', $chatId, ['chat_id' => $chatId]);
        Response::success(['saved' => true]);
    }

    public function deleteDraft(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        if (!$this->enforceUserRateLimit((string) $user['id'], 'drafts', 60, 60)) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        if ($chatId === '' || !$this->isMember($chatId, (string) $user['id'])) {
            Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
            return;
        }
        $stmt = $this->pdo->prepare('DELETE FROM chat_drafts WHERE user_id = :user AND chat_id = :chat');
        $stmt->execute(['user' => $user['id'], 'chat' => $chatId]);
        if ($stmt->rowCount() > 0) {
            $this->addSyncEvent((string) $user['id'], 'draft.deleted', $chatId, ['chat_id' => $chatId]);
        }
        Response::success(['deleted' => $stmt->rowCount() > 0]);
    }

    public function createPoll(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        if (!$this->enforceUserRateLimit((string) $user['id'], 'poll_create', 10, 60)) return;
        $body = RequestValidationMiddleware::jsonBody(16384);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $clientId = is_string($body['client_message_id'] ?? null) ? trim($body['client_message_id']) : '';
        $question = is_string($body['question'] ?? null) ? trim($body['question']) : '';
        $options = $body['options'] ?? null;
        $anonymous = $body['is_anonymous'] ?? true;
        $multiple = $body['allows_multiple'] ?? false;
        $closesAt = is_string($body['closes_at'] ?? null) ? trim($body['closes_at']) : null;
        if ($closesAt === '') $closesAt = null;
        if ($chatId === '' || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientId)
            || $question === '' || mb_strlen($question) > 300
            || !is_array($options) || count($options) < 2 || count($options) > 10
            || !is_bool($anonymous) || !is_bool($multiple)) {
            Response::error('VALIDATION_ERROR', 'A valid chat, client_message_id, question, 2–10 options and boolean poll settings are required.', 422);
            return;
        }
        $cleanOptions = [];
        foreach ($options as $option) {
            if (!is_string($option)) {
                Response::error('VALIDATION_ERROR', 'Each poll option must be text.', 422);
                return;
            }
            $option = trim($option);
            if ($option === '' || mb_strlen($option) > 100) {
                Response::error('VALIDATION_ERROR', 'Poll options must contain 1–100 characters.', 422);
                return;
            }
            $cleanOptions[] = $option;
        }
        if (count(array_unique(array_map('mb_strtolower', $cleanOptions))) !== count($cleanOptions)) {
            Response::error('VALIDATION_ERROR', 'Poll options must be unique.', 422);
            return;
        }
        if ($closesAt !== null) {
            $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $closesAt, new \DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d H:i:s') !== $closesAt || $date <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
                || $date > (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+30 days')) {
                Response::error('VALIDATION_ERROR', 'closes_at must be a UTC timestamp within the next 30 days.', 422);
                return;
            }
        }
        if (!$this->isMember($chatId, (string) $user['id'])) {
            Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
            return;
        }

        $existing = $this->pdo->prepare(
            'SELECT m.id, p.id AS poll_id, p.question, p.is_anonymous, p.allows_multiple, p.closes_at
             FROM messages m LEFT JOIN polls p ON p.message_id = m.id
             WHERE m.chat_id = :chat AND m.sender_id = :sender AND m.client_message_id = :client LIMIT 1'
        );
        $existing->execute(['chat' => $chatId, 'sender' => $user['id'], 'client' => $clientId]);
        $existingRow = $existing->fetch(PDO::FETCH_ASSOC);
        if ($existingRow) {
            $samePoll = $existingRow['poll_id']
                && $existingRow['question'] === $question
                && (bool) $existingRow['is_anonymous'] === $anonymous
                && (bool) $existingRow['allows_multiple'] === $multiple
                && substr((string) ($existingRow['closes_at'] ?? ''), 0, 19) === (string) ($closesAt ?? '');
            if ($samePoll) {
                $optionQuery = $this->pdo->prepare(
                    'SELECT option_text FROM poll_options WHERE poll_id = :poll ORDER BY position'
                );
                $optionQuery->execute(['poll' => $existingRow['poll_id']]);
                $savedOptions = $optionQuery->fetchAll(PDO::FETCH_COLUMN);
                $samePoll = $savedOptions === $cleanOptions;
            }
            if ($samePoll) {
                $saved = $this->pollPayload((string) $existingRow['poll_id'], (string) $user['id']);
                Response::success($saved);
                return;
            }
            Response::error('IDEMPOTENCY_CONFLICT', 'client_message_id was already used for a different poll.', 409);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $permission = $this->pdo->prepare(
                'SELECT c.type, c.members_can_send_messages, cm.role
                 FROM chats c INNER JOIN chat_members cm ON cm.chat_id = c.id
                 WHERE c.id = :chat AND cm.user_id = :user FOR UPDATE'
            );
            $permission->execute(['chat' => $chatId, 'user' => $user['id']]);
            $chat = $permission->fetch(PDO::FETCH_ASSOC);
            if (!$chat || !in_array($chat['type'], ['direct', 'group'], true)) {
                $this->pdo->rollBack();
                Response::error('POLL_NOT_ALLOWED', 'Polls are supported in private and group chats only.', 403);
                return;
            }
            if ($chat['type'] === 'group' && !in_array($chat['role'], ['owner', 'admin'], true)
                && (int) $chat['members_can_send_messages'] !== 1) {
                $this->pdo->rollBack();
                Response::error('GROUP_PERMISSION_DENIED', 'Group administrators have disabled member messages.', 403);
                return;
            }
            $messageId = bin2hex(random_bytes(16));
            $pollId = bin2hex(random_bytes(16));
            $insertMessage = $this->pdo->prepare(
                "INSERT INTO messages
                 (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
                 VALUES (:id, :chat, :sender, :client, 'poll', :question, UTC_TIMESTAMP(6))"
            );
            $insertMessage->execute([
                'id' => $messageId, 'chat' => $chatId, 'sender' => $user['id'],
                'client' => $clientId, 'question' => $question,
            ]);
            $insertPoll = $this->pdo->prepare(
                'INSERT INTO polls (id, message_id, question, is_anonymous, allows_multiple, closes_at, created_at)
                 VALUES (:id, :message, :question, :anonymous, :multiple, :closes, UTC_TIMESTAMP(6))'
            );
            $insertPoll->execute([
                'id' => $pollId, 'message' => $messageId, 'question' => $question,
                'anonymous' => $anonymous ? 1 : 0, 'multiple' => $multiple ? 1 : 0, 'closes' => $closesAt,
            ]);
            $insertOption = $this->pdo->prepare(
                'INSERT INTO poll_options (id, poll_id, option_text, position) VALUES (:id, :poll, :text, :position)'
            );
            foreach ($cleanOptions as $index => $option) {
                $insertOption->execute([
                    'id' => bin2hex(random_bytes(16)), 'poll' => $pollId,
                    'text' => $option, 'position' => $index,
                ]);
            }
            $this->pdo->prepare('UPDATE chats SET updated_at = UTC_TIMESTAMP(6) WHERE id = :chat')->execute(['chat' => $chatId]);
            $members = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
            $members->execute(['chat' => $chatId]);
            foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $recipient) {
                $this->addSyncEvent((string) $recipient, 'message.created', $messageId, [
                    'chat_id' => $chatId, 'message_id' => $messageId, 'message_type' => 'poll',
                ]);
            }
            $this->pdo->commit();
            Response::success($this->pollPayload($pollId, (string) $user['id']), 201);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function getPoll(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $messageId = trim((string) ($_GET['message_id'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $messageId)) {
            Response::error('VALIDATION_ERROR', 'A valid message_id is required.', 422);
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT p.id, m.chat_id FROM polls p
             INNER JOIN messages m ON m.id = p.message_id
             INNER JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = :user
             WHERE p.message_id = :message AND m.deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute(['user' => $user['id'], 'message' => $messageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            Response::error('POLL_NOT_FOUND', 'Poll not found.', 404);
            return;
        }
        Response::success($this->pollPayload((string) $row['id'], (string) $user['id']));
    }

    public function votePoll(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        if (!$this->enforceUserRateLimit((string) $user['id'], 'poll_vote', 30, 60)) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $pollId = is_string($body['poll_id'] ?? null) ? trim($body['poll_id']) : '';
        $optionIds = $body['option_ids'] ?? null;
        if (!preg_match('/^[a-f0-9]{32}$/', $pollId) || !is_array($optionIds)
            || count($optionIds) < 1 || count($optionIds) > 10) {
            Response::error('VALIDATION_ERROR', 'A poll_id and 1–10 option_ids are required.', 422);
            return;
        }
        foreach ($optionIds as $optionId) {
            if (!is_string($optionId) || !preg_match('/^[a-f0-9]{32}$/', $optionId)) {
                Response::error('VALIDATION_ERROR', 'Every option_id must be a valid 32-character identifier.', 422);
                return;
            }
        }
        $rawOptionCount = count($optionIds);
        $optionIds = array_values(array_unique($optionIds));
        if (count($optionIds) !== $rawOptionCount) {
            Response::error('VALIDATION_ERROR', 'Duplicate option_ids are not allowed.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $pollQuery = $this->pdo->prepare(
                'SELECT p.id, p.allows_multiple, p.closes_at, m.chat_id,
                        CASE WHEN p.closes_at IS NOT NULL AND p.closes_at <= UTC_TIMESTAMP(6) THEN 1 ELSE 0 END AS is_closed
                 FROM polls p INNER JOIN messages m ON m.id = p.message_id
                 INNER JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = :user
                 WHERE p.id = :poll AND m.deleted_at IS NULL FOR UPDATE'
            );
            $pollQuery->execute(['user' => $user['id'], 'poll' => $pollId]);
            $poll = $pollQuery->fetch(PDO::FETCH_ASSOC);
            if (!$poll) {
                $this->pdo->rollBack();
                Response::error('POLL_NOT_FOUND', 'Poll not found.', 404);
                return;
            }
            if ((int) $poll['is_closed'] === 1) {
                $this->pdo->rollBack();
                Response::error('POLL_CLOSED', 'This poll is closed.', 409);
                return;
            }
            if (!(bool) $poll['allows_multiple'] && count($optionIds) !== 1) {
                $this->pdo->rollBack();
                Response::error('MULTIPLE_VOTES_NOT_ALLOWED', 'This poll accepts only one option.', 422);
                return;
            }
            $placeholders = implode(',', array_fill(0, count($optionIds), '?'));
            $valid = $this->pdo->prepare('SELECT COUNT(*) FROM poll_options WHERE poll_id = ? AND id IN (' . $placeholders . ')');
            $valid->execute(array_merge([$pollId], $optionIds));
            if ((int) $valid->fetchColumn() !== count($optionIds)) {
                $this->pdo->rollBack();
                Response::error('POLL_OPTION_NOT_FOUND', 'One or more poll options are invalid.', 422);
                return;
            }
            $delete = $this->pdo->prepare('DELETE FROM poll_votes WHERE poll_id = :poll AND user_id = :user');
            $delete->execute(['poll' => $pollId, 'user' => $user['id']]);
            $insert = $this->pdo->prepare(
                'INSERT INTO poll_votes (poll_id, option_id, user_id, created_at)
                 VALUES (:poll, :option, :user, UTC_TIMESTAMP(6))'
            );
            foreach ($optionIds as $optionId) {
                $insert->execute(['poll' => $pollId, 'option' => $optionId, 'user' => $user['id']]);
            }
            $this->notifyChat((string) $poll['chat_id'], 'poll.updated', $pollId, [
                'poll_id' => $pollId, 'chat_id' => $poll['chat_id'],
            ]);
            $this->pdo->commit();
            Response::success($this->pollPayload($pollId, (string) $user['id']));
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function pollPayload(string $pollId, string $userId): array
    {
        $pollQuery = $this->pdo->prepare(
            'SELECT p.id, p.message_id, p.question, p.is_anonymous, p.allows_multiple, p.closes_at, p.created_at
             FROM polls p INNER JOIN messages m ON m.id = p.message_id
             WHERE p.id = :poll AND m.deleted_at IS NULL LIMIT 1'
        );
        $pollQuery->execute(['poll' => $pollId]);
        $poll = $pollQuery->fetch(PDO::FETCH_ASSOC);
        if (!$poll) return [];
        $options = $this->pdo->prepare(
            'SELECT o.id, o.option_text, o.position, COUNT(v.user_id) AS vote_count,
                    MAX(CASE WHEN v.user_id = :user THEN 1 ELSE 0 END) AS selected_by_me
             FROM poll_options o LEFT JOIN poll_votes v ON v.poll_id = o.poll_id AND v.option_id = o.id
             WHERE o.poll_id = :poll GROUP BY o.id, o.option_text, o.position ORDER BY o.position'
        );
        $options->execute(['user' => $userId, 'poll' => $pollId]);
        $poll['is_anonymous'] = (bool) $poll['is_anonymous'];
        $poll['allows_multiple'] = (bool) $poll['allows_multiple'];
        $poll['options'] = $options->fetchAll(PDO::FETCH_ASSOC);
        if (!$poll['is_anonymous']) {
            $voters = $this->pdo->prepare(
                'SELECT v.option_id, u.id AS user_id, u.username, u.display_name
                 FROM poll_votes v INNER JOIN users u ON u.id = v.user_id
                 WHERE v.poll_id = :poll ORDER BY v.created_at ASC LIMIT 5000'
            );
            $voters->execute(['poll' => $pollId]);
            $votersByOption = [];
            foreach ($voters->fetchAll(PDO::FETCH_ASSOC) as $voter) {
                $votersByOption[$voter['option_id']][] = [
                    'user_id' => $voter['user_id'],
                    'username' => $voter['username'],
                    'display_name' => $voter['display_name'],
                ];
            }
            foreach ($poll['options'] as &$option) {
                $option['voters'] = $votersByOption[$option['id']] ?? [];
            }
            unset($option);
        }
        return ['poll' => $poll];
    }

    private function enforceUserRateLimit(string $userId, string $bucket, int $limit, int $windowSeconds): bool
    {
        $windowSeconds = max(1, min(3600, $windowSeconds));
        $cutoff = 'DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ' . $windowSeconds . ' SECOND)';
        $write = $this->pdo->prepare(
            'INSERT INTO user_rate_limits (user_id, bucket, window_started_at, hit_count)
             VALUES (:user, :bucket, UTC_TIMESTAMP(6), 1)
             ON DUPLICATE KEY UPDATE
                hit_count = IF(window_started_at <= ' . $cutoff . ', 1, hit_count + 1),
                window_started_at = IF(window_started_at <= ' . $cutoff . ', UTC_TIMESTAMP(6), window_started_at)'
        );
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

    private function notifyChat(string $chatId, string $type, string $entityId, array $payload): void
    {
        $stmt = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
        $stmt->execute(['chat' => $chatId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $recipient) {
            $this->addSyncEvent((string) $recipient, $type, $entityId, $payload);
        }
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
