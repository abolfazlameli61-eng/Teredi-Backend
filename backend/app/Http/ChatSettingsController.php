<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class ChatSettingsController
{
    private PDO $pdo;
    private AuthService $auth;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function update(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId)) {
            Response::error('VALIDATION_ERROR', 'A valid chat_id is required.', 422);
            return;
        }

        $hasArchive = array_key_exists('archived', $body);
        $hasPin = array_key_exists('pinned', $body);
        $hasMute = array_key_exists('muted_until', $body);
        if (!$hasArchive && !$hasPin && !$hasMute) {
            Response::error('VALIDATION_ERROR', 'At least one chat setting must be provided.', 422);
            return;
        }
        if ($hasArchive && !is_bool($body['archived'])) {
            Response::error('VALIDATION_ERROR', 'archived must be a boolean.', 422);
            return;
        }
        if ($hasPin && !is_bool($body['pinned'])) {
            Response::error('VALIDATION_ERROR', 'pinned must be a boolean.', 422);
            return;
        }

        $mutedUntil = null;
        if ($hasMute && $body['muted_until'] !== null) {
            if (!is_string($body['muted_until']) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})$/', trim($body['muted_until']))) {
                Response::error('VALIDATION_ERROR', 'muted_until must be an ISO-8601 date-time or null.', 422);
                return;
            }
            try {
                $date = new DateTimeImmutable($body['muted_until']);
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                if ($date <= $now || $date > $now->modify('+1 year')) {
                    Response::error('VALIDATION_ERROR', 'Mute expiry must be in the future and no more than one year away.', 422);
                    return;
                }
                $mutedUntil = $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            } catch (\Throwable $exception) {
                Response::error('VALIDATION_ERROR', 'muted_until must be a valid ISO-8601 date-time.', 422);
                return;
            }
        }

        $this->pdo->beginTransaction();
        try {
            $membership = $this->pdo->prepare(
                'SELECT c.type FROM chats c
                 INNER JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = :user
                 WHERE c.id = :chat LIMIT 1 FOR UPDATE'
            );
            $membership->execute(['user' => $user['id'], 'chat' => $chatId]);
            $chatType = $membership->fetchColumn();
            if ($chatType === false) {
                $this->pdo->rollBack();
                Response::error('CHAT_NOT_FOUND', 'Chat not found.', 404);
                return;
            }

            $sets = [];
            $params = ['chat' => $chatId, 'user' => $user['id']];
            if ($hasArchive) {
                $sets[] = 'archived_at = ' . ($body['archived'] ? 'UTC_TIMESTAMP(6)' : 'NULL');
            }
            if ($hasPin) {
                $sets[] = 'pinned_at = ' . ($body['pinned'] ? 'UTC_TIMESTAMP(6)' : 'NULL');
            }
            if ($hasMute) {
                $sets[] = 'muted_until = :muted_until';
                $params['muted_until'] = $mutedUntil;
            }

            $update = $this->pdo->prepare(
                'UPDATE chat_members SET ' . implode(', ', $sets) . '
                 WHERE chat_id = :chat AND user_id = :user'
            );
            $update->execute($params);

            $current = $this->pdo->prepare(
                'SELECT archived_at, pinned_at, muted_until
                 FROM chat_members WHERE chat_id = :chat AND user_id = :user'
            );
            $current->execute(['chat' => $chatId, 'user' => $user['id']]);
            $settings = $current->fetch(PDO::FETCH_ASSOC);
            $payload = [
                'chat_id' => $chatId,
                'archived' => $settings['archived_at'] !== null,
                'pinned' => $settings['pinned_at'] !== null,
                'muted_until' => $settings['muted_until'],
            ];

            // Settings are account-specific, so only this account's devices
            // receive the event. Other members' chat lists are unaffected.
            $event = $this->pdo->prepare(
                'INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
                 VALUES (:id, :user, \'chat.settings.updated\', :entity, :payload, UTC_TIMESTAMP(6))'
            );
            $event->execute([
                'id' => bin2hex(random_bytes(16)),
                'user' => $user['id'],
                'entity' => $chatId,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        Response::success($payload);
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
