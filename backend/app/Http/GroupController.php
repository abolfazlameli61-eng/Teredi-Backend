<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class GroupController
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
        $body = RequestValidationMiddleware::jsonBody(16384);
        if ($body === null) return;

        $title = is_string($body['title'] ?? null) ? trim($body['title']) : '';
        $memberIds = $body['member_ids'] ?? [];
        if ($title === '' || mb_strlen($title) > 120 || !is_array($memberIds) || !array_is_list($memberIds) || count($memberIds) > 100) {
            Response::error('VALIDATION_ERROR', 'A group title (1–120 characters) and up to 100 member IDs are required.', 422);
            return;
        }

        $members = [];
        foreach ($memberIds as $memberId) {
            if (!is_string($memberId) || trim($memberId) === '') {
                Response::error('VALIDATION_ERROR', 'Every member ID must be a non-empty string.', 422);
                return;
            }
            $memberId = trim($memberId);
            if ($memberId !== $user['id']) $members[$memberId] = true;
        }

        if ($members) {
            $placeholders = implode(',', array_fill(0, count($members), '?'));
            $check = $this->pdo->prepare('SELECT id FROM users WHERE deleted_at IS NULL AND id IN (' . $placeholders . ')
                AND (banned_at IS NULL OR (ban_expires_at IS NOT NULL AND ban_expires_at <= UTC_TIMESTAMP(6)))');
            $check->execute(array_keys($members));
            $found = $check->fetchAll(PDO::FETCH_COLUMN);
            if (count($found) !== count($members)) {
                Response::error('USER_NOT_FOUND', 'One or more group members do not exist.', 404);
                return;
            }
        }

        $chatId = bin2hex(random_bytes(16));
        $this->pdo->beginTransaction();
        try {
            $create = $this->pdo->prepare(
                "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
                 VALUES (:id, 'group', :title, :creator, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );
            $create->execute(['id' => $chatId, 'title' => $title, 'creator' => $user['id']]);

            $insertMember = $this->pdo->prepare(
                'INSERT INTO chat_members (chat_id, user_id, role, joined_at)
                 VALUES (:chat, :user, :role, UTC_TIMESTAMP(6))'
            );
            $insertMember->execute(['chat' => $chatId, 'user' => $user['id'], 'role' => 'owner']);
            foreach (array_keys($members) as $memberId) {
                $insertMember->execute(['chat' => $chatId, 'user' => $memberId, 'role' => 'member']);
            }

            $this->insertSystemMessage($chatId, $user['id'], $user['display_name'] . ' created the group.');
            foreach (array_merge([$user['id']], array_keys($members)) as $memberId) {
                $this->addSyncEvent($memberId, 'chat.created', $chatId, ['chat_id' => $chatId, 'chat_type' => 'group']);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }

        Response::success(['chat_id' => $chatId, 'title' => $title, 'member_count' => count($members) + 1], 201);
    }

    public function details(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        $group = $this->requireGroupMember($chatId, $user['id']);
        if ($group === null) return;

        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.title, c.photo_media_id, c.is_verified, c.created_by,
                    c.created_at, c.updated_at,
                    c.members_can_send_messages, c.members_can_send_media,
                    (SELECT COUNT(*) FROM chat_members cm WHERE cm.chat_id = c.id) AS member_count
             FROM chats c WHERE c.id = :id AND c.type = 'group' LIMIT 1"
        );
        $stmt->execute(['id' => $chatId]);
        Response::success(['group' => $stmt->fetch(PDO::FETCH_ASSOC)]);
    }

    public function updatePermissions(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $hasMessages = array_key_exists('members_can_send_messages', $body);
        $hasMedia = array_key_exists('members_can_send_media', $body);
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || (!$hasMessages && !$hasMedia)
            || ($hasMessages && !is_bool($body['members_can_send_messages']))
            || ($hasMedia && !is_bool($body['members_can_send_media']))) {
            Response::error('VALIDATION_ERROR', 'A valid chat_id and at least one boolean permission are required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            if (!$this->lockGroupRole($chatId, $user['id'], ['owner'])) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Only the group owner can change member permissions.', 403);
                return;
            }
            $fields = [];
            $params = ['chat' => $chatId];
            if ($hasMessages) {
                $fields[] = 'members_can_send_messages = :messages';
                $params['messages'] = $body['members_can_send_messages'] ? 1 : 0;
            }
            if ($hasMedia) {
                $fields[] = 'members_can_send_media = :media';
                $params['media'] = $body['members_can_send_media'] ? 1 : 0;
            }
            $update = $this->pdo->prepare('UPDATE chats SET ' . implode(', ', $fields) . ', updated_at = UTC_TIMESTAMP(6) WHERE id = :chat');
            $update->execute($params);
            $this->insertSystemMessage($chatId, $user['id'], 'Group member permissions were updated.');
            $this->notifyMembers($chatId, $user['id'], 'group.permissions_updated', $chatId, [
                'chat_id' => $chatId,
                'members_can_send_messages' => $hasMessages ? $body['members_can_send_messages'] : null,
                'members_can_send_media' => $hasMedia ? $body['members_can_send_media'] : null,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'updated' => true]);
    }

    public function members(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        if ($this->requireGroupMember($chatId, $user['id']) === null) return;

        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.username, u.display_name, u.avatar_media_id, u.is_verified,
                    cm.role, cm.joined_at
             FROM chat_members cm INNER JOIN users u ON u.id = cm.user_id
             WHERE cm.chat_id = :chat
             ORDER BY CASE cm.role WHEN \'owner\' THEN 0 WHEN \'admin\' THEN 1 ELSE 2 END,
                      cm.joined_at ASC'
        );
        $stmt->execute(['chat' => $chatId]);
        Response::success(['members' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function update(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $group = $this->requireGroupManager($chatId, $user['id']);
        if ($group === null) return;

        $fields = [];
        $params = ['id' => $chatId];
        if (array_key_exists('title', $body)) {
            if (!is_string($body['title']) || trim($body['title']) === '' || mb_strlen(trim($body['title'])) > 120) {
                Response::error('VALIDATION_ERROR', 'Group title must contain 1–120 characters.', 422);
                return;
            }
            $fields[] = 'title = :title';
            $params['title'] = trim($body['title']);
        }
        if (array_key_exists('photo_media_id', $body)) {
            $mediaId = $body['photo_media_id'];
            if ($mediaId !== null && (!is_string($mediaId) || !preg_match('/^[a-f0-9]{32}$/', $mediaId))) {
                Response::error('VALIDATION_ERROR', 'photo_media_id must be a valid media ID or null.', 422);
                return;
            }
            if (is_string($mediaId)) {
                $media = $this->pdo->prepare(
                    "SELECT id FROM media_files
                     WHERE id = :id AND owner_id = :owner AND media_type = 'image' LIMIT 1"
                );
                $media->execute(['id' => $mediaId, 'owner' => $user['id']]);
                if (!$media->fetchColumn()) {
                    Response::error('MEDIA_NOT_FOUND', 'Group photo media not found.', 404);
                    return;
                }
            }
            $fields[] = 'photo_media_id = :photo';
            $params['photo'] = $mediaId;
        }
        if (!$fields) {
            Response::error('VALIDATION_ERROR', 'At least one group field must be provided.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            if (!$this->lockGroupRole($chatId, $user['id'], ['owner', 'admin'])) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Group owner or administrator privileges are required.', 403);
                return;
            }
            $update = $this->pdo->prepare(
                'UPDATE chats SET ' . implode(', ', $fields) . ', updated_at = UTC_TIMESTAMP(6)
                 WHERE id = :id AND type = \'group\''
            );
            $update->execute($params);
            $this->insertSystemMessage($chatId, $user['id'], 'Group information was updated.');
            $this->notifyMembers($chatId, $user['id'], 'group.updated', $chatId, ['chat_id' => $chatId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'updated' => true]);
    }

    public function addMembers(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(16384);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $memberIds = $body['user_ids'] ?? null;
        $group = $this->requireGroupManager($chatId, $user['id']);
        if ($group === null) return;
        if (!is_array($memberIds) || !array_is_list($memberIds) || count($memberIds) < 1 || count($memberIds) > 100) {
            Response::error('VALIDATION_ERROR', 'Between 1 and 100 user IDs are required.', 422);
            return;
        }

        $ids = [];
        foreach ($memberIds as $id) {
            if (!is_string($id) || trim($id) === '') {
                Response::error('VALIDATION_ERROR', 'Every user ID must be a non-empty string.', 422);
                return;
            }
            $id = trim($id);
            if ($id !== $user['id']) $ids[$id] = true;
        }
        if (!$ids) {
            Response::error('VALIDATION_ERROR', 'At least one other user is required.', 422);
            return;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $check = $this->pdo->prepare('SELECT id FROM users WHERE id IN (' . $placeholders . ') AND deleted_at IS NULL AND (banned_at IS NULL OR (ban_expires_at IS NOT NULL AND ban_expires_at <= UTC_TIMESTAMP(6)))');
        $check->execute(array_keys($ids));
        if (count($check->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
            Response::error('USER_NOT_FOUND', 'One or more users do not exist.', 404);
            return;
        }

        $this->pdo->beginTransaction();
        $added = [];
        try {
            $lock = $this->pdo->prepare("SELECT id FROM chats WHERE id = :chat AND type = 'group' FOR UPDATE");
            $lock->execute(['chat' => $chatId]);
            if (!$lock->fetchColumn()) {
                $this->pdo->rollBack();
                Response::error('GROUP_NOT_FOUND', 'Group not found.', 404);
                return;
            }

            // Re-check the manager role after acquiring the group lock. The
            // earlier authorization check can become stale if the role is
            // revoked while this request is waiting for its transaction.
            $currentRoleQuery = $this->pdo->prepare(
                'SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user FOR UPDATE'
            );
            $currentRoleQuery->execute(['chat' => $chatId, 'user' => $user['id']]);
            $currentRole = $currentRoleQuery->fetchColumn();
            if (!in_array($currentRole, ['owner', 'admin'], true)) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Only group owners and administrators can add members.', 403);
                return;
            }

            $count = $this->pdo->prepare('SELECT COUNT(*) FROM chat_members WHERE chat_id = :chat');
            $count->execute(['chat' => $chatId]);
            $currentCount = (int) $count->fetchColumn();
            $existingCountQuery = $this->pdo->prepare(
                'SELECT COUNT(*) FROM chat_members WHERE chat_id = ? AND user_id IN (' . $placeholders . ')'
            );
            $existingCountQuery->execute(array_merge([$chatId], array_keys($ids)));
            $newCount = count($ids) - (int) $existingCountQuery->fetchColumn();
            if ($currentCount + $newCount > 500) {
                throw new \DomainException('Group member limit reached.');
            }
            $insert = $this->pdo->prepare(
                "INSERT IGNORE INTO chat_members (chat_id, user_id, role, joined_at)
                 VALUES (:chat, :user, 'member', UTC_TIMESTAMP(6))"
            );
            foreach (array_keys($ids) as $memberId) {
                $insert->execute(['chat' => $chatId, 'user' => $memberId]);
                if ($insert->rowCount() === 1) $added[] = $memberId;
            }
            if ($added) {
                $names = implode(', ', array_fill(0, count($added), '?'));
                $nameQuery = $this->pdo->prepare('SELECT display_name FROM users WHERE id IN (' . $names . ')');
                $nameQuery->execute($added);
                $displayNames = $nameQuery->fetchAll(PDO::FETCH_COLUMN);
                $this->insertSystemMessage($chatId, $user['id'], implode(', ', $displayNames) . ' joined the group.');
                foreach ($added as $memberId) {
                    $this->addSyncEvent($memberId, 'chat.added', $chatId, ['chat_id' => $chatId]);
                }
                $this->notifyMembers($chatId, $user['id'], 'chat.member_added', $chatId, ['chat_id' => $chatId, 'user_ids' => $added]);
            }
            $this->pdo->commit();
        } catch (\DomainException $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            Response::error('GROUP_LIMIT_REACHED', $exception->getMessage(), 409);
            return;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'added_user_ids' => $added]);
    }

    public function removeMember(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $targetId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $group = $this->requireGroupManager($chatId, $user['id']);
        if ($group === null) return;
        if ($targetId === '' || $targetId === $group['created_by']) {
            Response::error('VALIDATION_ERROR', 'A non-owner user_id is required.', 422);
            return;
        }

        $target = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1');
        $target->execute(['chat' => $chatId, 'user' => $targetId]);
        $targetRole = $target->fetchColumn();
        if ($targetRole === false) {
            Response::error('GROUP_MEMBER_NOT_FOUND', 'Group member not found.', 404);
            return;
        }
        if ($group['role'] !== 'owner' && $targetRole !== 'member') {
            Response::error('GROUP_FORBIDDEN', 'Group administrators can only remove regular members.', 403);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            if (!$this->lockGroupRole($chatId, $user['id'], ['owner', 'admin'])) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Group owner or administrator privileges are required.', 403);
                return;
            }
            $actorRoleQuery = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user FOR UPDATE');
            $actorRoleQuery->execute(['chat' => $chatId, 'user' => $user['id']]);
            $currentActorRole = $actorRoleQuery->fetchColumn();
            $targetRoleQuery = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user FOR UPDATE');
            $targetRoleQuery->execute(['chat' => $chatId, 'user' => $targetId]);
            $currentTargetRole = $targetRoleQuery->fetchColumn();
            if ($currentTargetRole === false || ($currentActorRole !== 'owner' && $currentTargetRole !== 'member')) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'The target member cannot be removed by this administrator.', 403);
                return;
            }
            $delete = $this->pdo->prepare('DELETE FROM chat_members WHERE chat_id = :chat AND user_id = :user');
            $delete->execute(['chat' => $chatId, 'user' => $targetId]);
            $this->insertSystemMessage($chatId, $user['id'], 'A member was removed from the group.');
            $this->addSyncEvent($targetId, 'chat.removed', $chatId, ['chat_id' => $chatId]);
            $this->notifyMembers($chatId, $user['id'], 'chat.member_removed', $chatId, ['chat_id' => $chatId, 'user_id' => $targetId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'removed_user_id' => $targetId]);
    }

    public function setMemberRole(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $targetId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $role = is_string($body['role'] ?? null) ? trim($body['role']) : '';
        $group = $this->requireGroupManager($chatId, $user['id']);
        if ($group === null) return;
        if ($group['role'] !== 'owner' || $targetId === '' || !in_array($role, ['admin', 'member'], true)) {
            Response::error('GROUP_FORBIDDEN', 'Only the group owner can assign admin or member roles.', 403);
            return;
        }

        $target = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1');
        $target->execute(['chat' => $chatId, 'user' => $targetId]);
        $targetRole = $target->fetchColumn();
        if ($targetRole === false || $targetRole === 'owner') {
            Response::error('GROUP_MEMBER_NOT_FOUND', 'A non-owner group member is required.', 404);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            if (!$this->lockGroupRole($chatId, $user['id'], ['owner'])) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Only the current group owner can change member roles.', 403);
                return;
            }
            $targetCheck = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user FOR UPDATE');
            $targetCheck->execute(['chat' => $chatId, 'user' => $targetId]);
            $currentTargetRole = $targetCheck->fetchColumn();
            if ($currentTargetRole === false || $currentTargetRole === 'owner') {
                $this->pdo->rollBack();
                Response::error('GROUP_MEMBER_NOT_FOUND', 'A non-owner group member is required.', 404);
                return;
            }
            $update = $this->pdo->prepare('UPDATE chat_members SET role = :role WHERE chat_id = :chat AND user_id = :user');
            $update->execute(['role' => $role, 'chat' => $chatId, 'user' => $targetId]);
            $this->insertSystemMessage($chatId, $user['id'], 'A group member role was updated.');
            $this->notifyMembers($chatId, $user['id'], 'chat.member_role_updated', $chatId, ['chat_id' => $chatId, 'user_id' => $targetId, 'role' => $role]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'user_id' => $targetId, 'role' => $role]);
    }

    public function leave(): void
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

        $this->pdo->beginTransaction();
        try {
            // Serialize leaving with ownership transfers and role changes.
            $groupLock = $this->pdo->prepare("SELECT id FROM chats WHERE id = :chat AND type = 'group' FOR UPDATE");
            $groupLock->execute(['chat' => $chatId]);
            if (!$groupLock->fetchColumn()) {
                $this->pdo->rollBack();
                Response::error('GROUP_NOT_FOUND', 'Group not found.', 404);
                return;
            }
            $membership = $this->pdo->prepare(
                'SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1 FOR UPDATE'
            );
            $membership->execute(['chat' => $chatId, 'user' => $user['id']]);
            $role = $membership->fetchColumn();
            if ($role === false) {
                $this->pdo->rollBack();
                Response::error('GROUP_NOT_FOUND', 'Group membership not found.', 404);
                return;
            }
            if ($role === 'owner') {
                $this->pdo->rollBack();
                Response::error('OWNER_TRANSFER_REQUIRED', 'Transfer group ownership before leaving.', 409);
                return;
            }

            $delete = $this->pdo->prepare('DELETE FROM chat_members WHERE chat_id = :chat AND user_id = :user');
            $delete->execute(['chat' => $chatId, 'user' => $user['id']]);
            $this->insertSystemMessage($chatId, $user['id'], $user['display_name'] . ' left the group.');
            $this->addSyncEvent($user['id'], 'chat.left', $chatId, ['chat_id' => $chatId]);
            $this->notifyMembers($chatId, $user['id'], 'chat.member_left', $chatId, ['chat_id' => $chatId, 'user_id' => $user['id']]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'left' => true]);
    }

    public function transferOwnership(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $targetId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $group = $this->requireGroupMember($chatId, $user['id']);
        if ($group === null) return;
        if ($group['role'] !== 'owner' || $targetId === '' || $targetId === $user['id']) {
            Response::error('GROUP_FORBIDDEN', 'Only the current owner can transfer ownership to another member.', 403);
            return;
        }

        $target = $this->pdo->prepare('SELECT 1 FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1');
        $target->execute(['chat' => $chatId, 'user' => $targetId]);
        if (!$target->fetchColumn()) {
            Response::error('GROUP_MEMBER_NOT_FOUND', 'The new owner must already be a group member.', 404);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            if (!$this->lockGroupRole($chatId, $user['id'], ['owner'])) {
                $this->pdo->rollBack();
                Response::error('GROUP_FORBIDDEN', 'Only the current group owner can transfer ownership.', 403);
                return;
            }
            $targetCheck = $this->pdo->prepare('SELECT 1 FROM chat_members WHERE chat_id = :chat AND user_id = :user FOR UPDATE');
            $targetCheck->execute(['chat' => $chatId, 'user' => $targetId]);
            if (!$targetCheck->fetchColumn()) {
                $this->pdo->rollBack();
                Response::error('GROUP_MEMBER_NOT_FOUND', 'The new owner must already be a group member.', 404);
                return;
            }
            $oldOwner = $this->pdo->prepare("UPDATE chat_members SET role = 'admin' WHERE chat_id = :chat AND user_id = :user");
            $oldOwner->execute(['chat' => $chatId, 'user' => $user['id']]);
            $newOwner = $this->pdo->prepare("UPDATE chat_members SET role = 'owner' WHERE chat_id = :chat AND user_id = :user");
            $newOwner->execute(['chat' => $chatId, 'user' => $targetId]);
            $updateChat = $this->pdo->prepare('UPDATE chats SET created_by = :owner, updated_at = UTC_TIMESTAMP(6) WHERE id = :chat AND type = \'group\'');
            $updateChat->execute(['owner' => $targetId, 'chat' => $chatId]);
            $this->insertSystemMessage($chatId, $user['id'], 'Group ownership was transferred.');
            $this->notifyMembers($chatId, $user['id'], 'group.owner_changed', $chatId, ['chat_id' => $chatId, 'owner_id' => $targetId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'owner_id' => $targetId]);
    }

    private function requireGroupMember(string $chatId, string $userId): ?array
    {
        if ($chatId === '') {
            Response::error('VALIDATION_ERROR', 'chat_id is required.', 422);
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.title, c.created_by, cm.role
             FROM chats c INNER JOIN chat_members cm ON cm.chat_id = c.id
             WHERE c.id = :chat AND c.type = 'group' AND cm.user_id = :user LIMIT 1"
        );
        $stmt->execute(['chat' => $chatId, 'user' => $userId]);
        $group = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$group) {
            Response::error('GROUP_NOT_FOUND', 'Group not found.', 404);
            return null;
        }
        return $group;
    }

    private function requireGroupManager(string $chatId, string $userId): ?array
    {
        $group = $this->requireGroupMember($chatId, $userId);
        if ($group === null) return null;
        if (!in_array($group['role'], ['owner', 'admin'], true)) {
            Response::error('GROUP_FORBIDDEN', 'Group owner or administrator privileges are required.', 403);
            return null;
        }
        return $group;
    }

    private function lockGroupRole(string $chatId, string $userId, array $allowedRoles): bool
    {
        $groupLock = $this->pdo->prepare("SELECT id FROM chats WHERE id = :chat AND type = 'group' FOR UPDATE");
        $groupLock->execute(['chat' => $chatId]);
        if (!$groupLock->fetchColumn()) return false;

        $role = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user FOR UPDATE');
        $role->execute(['chat' => $chatId, 'user' => $userId]);
        return in_array($role->fetchColumn(), $allowedRoles, true);
    }

    private function insertSystemMessage(string $chatId, string $senderId, string $text): void
    {
        $messageId = bin2hex(random_bytes(16));
        $insert = $this->pdo->prepare(
            "INSERT INTO messages (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
             VALUES (:id, :chat, :sender, :client, 'system', :body, UTC_TIMESTAMP(6))"
        );
        $insert->execute([
            'id' => $messageId, 'chat' => $chatId, 'sender' => $senderId,
            'client' => bin2hex(random_bytes(16)), 'body' => $text,
        ]);
        $update = $this->pdo->prepare('UPDATE chats SET updated_at = UTC_TIMESTAMP(6) WHERE id = :chat');
        $update->execute(['chat' => $chatId]);
        $this->notifyMembers($chatId, $senderId, 'message.created', $messageId, ['chat_id' => $chatId, 'message_id' => $messageId]);
    }

    private function notifyMembers(string $chatId, string $actorId, string $eventType, string $entityId, array $payload): void
    {
        // Include the actor's account so its other signed-in devices receive
        // system messages and membership changes through the shared sync cursor.
        $stmt = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
        $stmt->execute(['chat' => $chatId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $memberId) {
            $this->addSyncEvent((string) $memberId, $eventType, $entityId, $payload);
        }
    }

    private function addSyncEvent(string $userId, string $eventType, string $entityId, array $payload): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
             VALUES (:id, :user, :type, :entity, :payload, UTC_TIMESTAMP(6))'
        );
        $stmt->execute([
            'id' => bin2hex(random_bytes(16)), 'user' => $userId, 'type' => $eventType,
            'entity' => $entityId, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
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
