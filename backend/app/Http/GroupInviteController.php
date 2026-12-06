<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class GroupInviteController
{
    private PDO $pdo;
    private AuthService $auth;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->auth = new AuthService($this->pdo, new MsgWaySmsProvider());
    }

    public function create(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $hours = $body['expires_in_hours'] ?? 168;
        $maxUses = $body['max_uses'] ?? 100;
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || !is_int($hours) || $hours < 1 || $hours > 720
            || !is_int($maxUses) || $maxUses < 1 || $maxUses > 500) {
            Response::error('VALIDATION_ERROR', 'A valid group, expiry (1–720 hours) and max_uses (1–500) are required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            if (!$this->lockManager($chatId, $user['id'])) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Only group owners and administrators can create invite links.', 403);
                return;
            }
            $token = bin2hex(random_bytes(32));
            $inviteId = bin2hex(random_bytes(16));
            $insert = $this->pdo->prepare(
                'INSERT INTO group_invite_links
                 (id, chat_id, token_hash, created_by, max_uses, use_count, expires_at, revoked_at, created_at)
                 VALUES (:id, :chat, :hash, :creator, :max_uses, 0,
                         DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :hours HOUR), NULL, UTC_TIMESTAMP(6))'
            );
            $insert->bindValue(':id', $inviteId);
            $insert->bindValue(':chat', $chatId);
            $insert->bindValue(':hash', hash('sha256', $token));
            $insert->bindValue(':creator', $user['id']);
            $insert->bindValue(':max_uses', $maxUses, PDO::PARAM_INT);
            $insert->bindValue(':hours', $hours, PDO::PARAM_INT);
            $insert->execute();
            $this->notify($chatId, $user['id'], 'group.invite_created');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        Response::success([
            'chat_id' => $chatId,
            'invite_id' => $inviteId,
            'invite_token' => $token,
            'expires_in_hours' => $hours,
            'max_uses' => $maxUses,
            'note' => 'Store this token securely; it is shown only once.',
        ], 201);
    }

    public function revoke(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $inviteId = is_string($body['invite_id'] ?? null) ? trim($body['invite_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || !preg_match('/^[a-f0-9]{32}$/', $inviteId)) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id and invite_id are required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            if (!$this->lockManager($chatId, $user['id'])) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Only group owners and administrators can revoke invite links.', 403);
                return;
            }
            $update = $this->pdo->prepare(
                'UPDATE group_invite_links SET revoked_at = UTC_TIMESTAMP(6)
                 WHERE id = :id AND chat_id = :chat AND revoked_at IS NULL'
            );
            $update->execute(['id' => $inviteId, 'chat' => $chatId]);
            $changed = $update->rowCount() > 0;
            if ($changed) $this->notify($chatId, $user['id'], 'group.invite_revoked');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'invite_id' => $inviteId, 'revoked' => $changed]);
    }

    public function join(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $token = is_string($body['invite_token'] ?? null) ? trim($body['invite_token']) : '';
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            Response::error('INVALID_INVITE', 'A valid invite token is required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $lookup = $this->pdo->prepare(
                'SELECT l.id, l.chat_id, l.max_uses, l.use_count, l.expires_at, l.revoked_at, (l.expires_at > UTC_TIMESTAMP(6)) AS not_expired, c.title
                 FROM group_invite_links l
                 INNER JOIN chats c ON c.id = l.chat_id
                 WHERE l.token_hash = :hash AND c.type = \'group\'
                 LIMIT 1 FOR UPDATE'
            );
            $lookup->execute(['hash' => hash('sha256', $token)]);
            $invite = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$invite || $invite['revoked_at'] !== null || (int) $invite['not_expired'] !== 1
                || (int) $invite['use_count'] >= (int) $invite['max_uses']) {
                $this->pdo->rollBack();
                Response::error('INVITE_UNAVAILABLE', 'This invite link is invalid, expired, revoked or fully used.', 410);
                return;
            }

            $chatLock = $this->pdo->prepare("SELECT id FROM chats WHERE id = :chat AND type = 'group' FOR UPDATE");
            $chatLock->execute(['chat' => $invite['chat_id']]);
            $existing = $this->pdo->prepare('SELECT 1 FROM chat_members WHERE chat_id = :chat AND user_id = :user');
            $existing->execute(['chat' => $invite['chat_id'], 'user' => $user['id']]);
            if ($existing->fetchColumn()) {
                $this->pdo->commit();
                Response::success(['chat_id' => $invite['chat_id'], 'joined' => false, 'already_member' => true]);
                return;
            }

            $count = $this->pdo->prepare('SELECT COUNT(*) FROM chat_members WHERE chat_id = :chat');
            $count->execute(['chat' => $invite['chat_id']]);
            if ((int) $count->fetchColumn() >= 500) {
                $this->pdo->rollBack();
                Response::error('GROUP_LIMIT_REACHED', 'This group has reached its member limit.', 409);
                return;
            }
            $insert = $this->pdo->prepare(
                "INSERT INTO chat_members (chat_id, user_id, role, joined_at)
                 VALUES (:chat, :user, 'member', UTC_TIMESTAMP(6))"
            );
            $insert->execute(['chat' => $invite['chat_id'], 'user' => $user['id']]);
            $increment = $this->pdo->prepare(
                'UPDATE group_invite_links SET use_count = use_count + 1
                 WHERE id = :id AND use_count < max_uses AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6)'
            );
            $increment->execute(['id' => $invite['id']]);
            if ($increment->rowCount() !== 1) {
                throw new \RuntimeException('Invite link became unavailable during join.');
            }

            $system = $this->pdo->prepare(
                "INSERT INTO messages (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
                 VALUES (:id, :chat, :sender, :client, 'system', 'A new member joined the group.', UTC_TIMESTAMP(6))"
            );
            $system->execute([
                'id' => bin2hex(random_bytes(16)), 'chat' => $invite['chat_id'],
                'sender' => $user['id'], 'client' => bin2hex(random_bytes(16)),
            ]);
            $this->notify($invite['chat_id'], $user['id'], 'chat.member_joined');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $invite['chat_id'], 'title' => $invite['title'], 'joined' => true], 201);
    }

    private function lockManager(string $chatId, string $userId): bool
    {
        $chat = $this->pdo->prepare("SELECT id FROM chats WHERE id = :chat AND type = 'group' FOR UPDATE");
        $chat->execute(['chat' => $chatId]);
        if (!$chat->fetchColumn()) return false;
        $role = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user FOR UPDATE');
        $role->execute(['chat' => $chatId, 'user' => $userId]);
        return in_array($role->fetchColumn(), ['owner', 'admin'], true);
    }

    private function notify(string $chatId, string $actorId, string $type): void
    {
        $members = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
        $members->execute(['chat' => $chatId]);
        $event = $this->pdo->prepare(
            'INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
             VALUES (:id, :user, :type, :entity, :payload, UTC_TIMESTAMP(6))'
        );
        foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $memberId) {
            $event->execute([
                'id' => bin2hex(random_bytes(16)), 'user' => $memberId, 'type' => $type,
                'entity' => $chatId,
                'payload' => json_encode(['chat_id' => $chatId, 'actor_id' => $actorId], JSON_THROW_ON_ERROR),
            ]);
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
