<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\FcmPushService;
use App\Services\MsgWaySmsProvider;
use PDO;
use Throwable;

final class ChannelController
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
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;

        $title = is_string($body['title'] ?? null) ? trim($body['title']) : '';
        $about = is_string($body['about'] ?? '') ? trim((string) ($body['about'] ?? '')) : '';
        $visibility = $body['visibility'] ?? 'private';
        $username = isset($body['username']) && is_string($body['username']) ? strtolower(trim($body['username'])) : null;
        if ($title === '' || mb_strlen($title) > 120 || mb_strlen($about) > 255
            || !in_array($visibility, ['public', 'private'], true)
            || ($username !== null && !preg_match('/^[a-z][a-z0-9_]{4,31}$/', $username))
            || ($visibility === 'public' && $username === null)) {
            Response::error('VALIDATION_ERROR', 'A title, valid visibility, and a 5–32 character public username are required.', 422);
            return;
        }

        $chatId = bin2hex(random_bytes(16));
        $this->pdo->beginTransaction();
        try {
            $chat = $this->pdo->prepare(
                "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
                 VALUES (:id, 'channel', :title, :creator, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );
            $chat->execute(['id' => $chatId, 'title' => $title, 'creator' => $user['id']]);
            $member = $this->pdo->prepare(
                "INSERT INTO chat_members (chat_id, user_id, role, joined_at)
                 VALUES (:chat, :user, 'owner', UTC_TIMESTAMP(6))"
            );
            $member->execute(['chat' => $chatId, 'user' => $user['id']]);
            $channel = $this->pdo->prepare(
                'INSERT INTO channels (chat_id, username, about, visibility, created_at, updated_at)
                 VALUES (:chat, :username, :about, :visibility, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
            );
            $channel->execute([
                'chat' => $chatId,
                'username' => $username,
                'about' => $about,
                'visibility' => $visibility,
            ]);
            $this->event($user['id'], 'channel.created', $chatId, ['chat_id' => $chatId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ((string) $exception->getCode() === '23000') {
                Response::error('CHANNEL_USERNAME_TAKEN', 'This channel username is already in use.', 409);
                return;
            }
            throw $exception;
        }

        Response::success(['chat_id' => $chatId, 'title' => $title, 'username' => $username, 'visibility' => $visibility], 201);
    }

    public function details(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        $username = strtolower(trim((string) ($_GET['username'] ?? '')));
        if ($chatId !== '' && !preg_match('/^[a-f0-9]{32}$/', $chatId)) {
            Response::error('VALIDATION_ERROR', 'Invalid chat_id.', 422);
            return;
        }
        if ($chatId === '' && $username === '') {
            Response::error('VALIDATION_ERROR', 'chat_id or username is required.', 422);
            return;
        }
        $sql = 'SELECT c.id AS chat_id, c.title, c.photo_media_id, c.is_verified, c.created_at,
                       ch.username, ch.about, ch.visibility, ch.allow_reactions,
                       (SELECT COUNT(*) FROM chat_members cm2 WHERE cm2.chat_id = c.id) AS member_count,
                       EXISTS(SELECT 1 FROM chat_members mine WHERE mine.chat_id = c.id AND mine.user_id = :viewer) AS is_member,
                       (SELECT mine.role FROM chat_members mine WHERE mine.chat_id = c.id AND mine.user_id = :role_viewer LIMIT 1) AS my_role
                FROM channels ch INNER JOIN chats c ON c.id = ch.chat_id
                WHERE ' . ($chatId !== '' ? 'c.id = :target' : 'ch.username = :target') . ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['viewer' => $user['id'], 'role_viewer' => $user['id'], 'target' => $chatId !== '' ? $chatId : $username]);
        $channel = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$channel || ($channel['visibility'] === 'private' && !(bool) $channel['is_member'])) {
            Response::error('CHANNEL_NOT_FOUND', 'Channel not found.', 404);
            return;
        }
        $channel['member_count'] = (int) $channel['member_count'];
        $channel['is_member'] = (bool) $channel['is_member'];
        Response::success(['channel' => $channel]);
    }


    public function searchPublic(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;

        $queryValue = $_GET['q'] ?? '';
        $beforeValue = $_GET['before_id'] ?? '';
        $query = is_string($queryValue) ? trim($queryValue) : '';
        $beforeId = is_string($beforeValue) ? trim($beforeValue) : '';
        $requestedLimit = filter_var($_GET['limit'] ?? 30, FILTER_VALIDATE_INT);
        if (mb_strlen($query) < 2 || mb_strlen($query) > 64
            || $requestedLimit === false || $requestedLimit < 1 || $requestedLimit > 50) {
            Response::error('VALIDATION_ERROR', 'A search query between 2 and 64 characters and a limit between 1 and 50 are required.', 422);
            return;
        }
        if ($beforeId !== '' && !preg_match('/^[a-f0-9]{32}$/', $beforeId)) {
            Response::error('VALIDATION_ERROR', 'before_id must be a valid channel ID.', 422);
            return;
        }

        $needle = mb_strtolower($query, 'UTF-8');
        $params = [
            'needle_username' => $needle,
            'needle_title' => $needle,
            'needle_about' => $needle,
            'viewer' => $user['id'],
        ];
        $cursorSql = '';
        if ($beforeId !== '') {
            $cursorSql = ' AND (c.created_at, c.id) < (
                SELECT cursor_chat.created_at, cursor_chat.id
                FROM chats cursor_chat
                INNER JOIN channels cursor_channel ON cursor_channel.chat_id = cursor_chat.id
                WHERE cursor_chat.id = :before_id AND cursor_channel.visibility = \'public\'
                LIMIT 1
            )';
            $params['before_id'] = $beforeId;
        }

        $limit = (int) $requestedLimit;
        $stmt = $this->pdo->prepare(
            'SELECT c.id AS chat_id, c.title, c.photo_media_id, c.is_verified, c.created_at,
                    ch.username, ch.about,
                    (SELECT COUNT(*) FROM chat_members cm_count WHERE cm_count.chat_id = c.id) AS member_count,
                    EXISTS(SELECT 1 FROM chat_members cm_viewer WHERE cm_viewer.chat_id = c.id AND cm_viewer.user_id = :viewer) AS is_member
             FROM channels ch
             INNER JOIN chats c ON c.id = ch.chat_id
             WHERE ch.visibility = \'public\'
               AND (
                    LOCATE(:needle_username, LOWER(ch.username)) > 0
                    OR LOCATE(:needle_title, LOWER(c.title)) > 0
                    OR LOCATE(:needle_about, LOWER(ch.about)) > 0
               )' . $cursorSql . '
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT ' . ($limit + 1)
        );
        $stmt->execute($params);
        $channels = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($channels) > $limit;
        if ($hasMore) array_pop($channels);

        foreach ($channels as &$channel) {
            $channel['member_count'] = (int) $channel['member_count'];
            $channel['is_member'] = (bool) $channel['is_member'];
            $channel['is_verified'] = (bool) $channel['is_verified'];
        }
        unset($channel);

        $nextBeforeId = $hasMore && $channels
            ? (string) $channels[count($channels) - 1]['chat_id']
            : null;
        Response::success([
            'channels' => $channels,
            'has_more' => $hasMore,
            'next_before_id' => $nextBeforeId,
        ]);
    }

    public function update(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId)) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id is required.', 422);
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $role = $this->role($chatId, $user['id'], true);
            $canManageInfo = $role === 'owner'
                || ($role === 'admin' && $this->adminPermission($chatId, $user['id'], 'can_manage_info'));
            if (!$canManageInfo) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_FORBIDDEN', 'You do not have permission to update channel information.', 403);
                return;
            }
            $current = $this->pdo->prepare('SELECT username, visibility FROM channels WHERE chat_id = :chat LIMIT 1 FOR UPDATE');
            $current->execute(['chat' => $chatId]);
            $currentInfo = $current->fetch(PDO::FETCH_ASSOC);
            if (!$currentInfo) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_NOT_FOUND', 'Channel not found.', 404);
                return;
            }
            $fields = [];
            $params = ['chat' => $chatId];
            $finalVisibility = $body['visibility'] ?? $currentInfo['visibility'];
            $finalUsername = array_key_exists('username', $body)
                ? (is_string($body['username']) ? strtolower(trim($body['username'])) : null)
                : $currentInfo['username'];
            if ($finalVisibility === 'public' && $finalUsername === null) {
                $this->pdo->rollBack();
                Response::error('VALIDATION_ERROR', 'Public channels must have a username.', 422);
                return;
            }
            if (array_key_exists('title', $body)) {
                if (!is_string($body['title']) || trim($body['title']) === '' || mb_strlen(trim($body['title'])) > 120) {
                    $this->pdo->rollBack();
                    Response::error('VALIDATION_ERROR', 'Title must contain 1–120 characters.', 422);
                    return;
                }
                $fields[] = 'title = :title';
                $params['title'] = trim($body['title']);
            }
            if (array_key_exists('about', $body)) {
                if (!is_string($body['about']) || mb_strlen(trim($body['about'])) > 255) {
                    $this->pdo->rollBack();
                    Response::error('VALIDATION_ERROR', 'About must contain at most 255 characters.', 422);
                    return;
                }
                $fields[] = 'about = :about';
                $params['about'] = trim($body['about']);
            }
            if (array_key_exists('visibility', $body)) {
                if (!in_array($body['visibility'], ['public', 'private'], true)) {
                    $this->pdo->rollBack();
                    Response::error('VALIDATION_ERROR', 'Visibility must be public or private.', 422);
                    return;
                }
                $fields[] = 'visibility = :visibility';
                $params['visibility'] = $body['visibility'];
            }
            if (array_key_exists('username', $body)) {
                $name = $body['username'];
                if ($name !== null && (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{4,31}$/', strtolower(trim($name))))) {
                    $this->pdo->rollBack();
                    Response::error('VALIDATION_ERROR', 'Username must be null or 5–32 lowercase letters, digits and underscores.', 422);
                    return;
                }
                $fields[] = 'username = :username';
                $params['username'] = $name === null ? null : strtolower(trim($name));
            }
            if (array_key_exists('photo_media_id', $body)) {
                $photoId = $body['photo_media_id'];
                if ($photoId !== null && (!is_string($photoId) || !preg_match('/^[a-f0-9]{32}$/', $photoId))) {
                    $this->pdo->rollBack();
                    Response::error('VALIDATION_ERROR', 'photo_media_id must be null or a valid media ID.', 422);
                    return;
                }
                if (is_string($photoId)) {
                    $photo = $this->pdo->prepare("SELECT id FROM media_files WHERE id = :id AND owner_id = :owner AND media_type = 'image' LIMIT 1");
                    $photo->execute(['id' => $photoId, 'owner' => $user['id']]);
                    if (!$photo->fetchColumn()) {
                        $this->pdo->rollBack();
                        Response::error('MEDIA_NOT_FOUND', 'Channel photo must be an image uploaded by you.', 404);
                        return;
                    }
                }
                $this->pdo->prepare('UPDATE chats SET photo_media_id = :photo, updated_at = UTC_TIMESTAMP(6) WHERE id = :chat')
                    ->execute(['photo' => $photoId, 'chat' => $chatId]);
            }
            if (array_key_exists('allow_reactions', $body)) {
                if (!is_bool($body['allow_reactions'])) {
                    $this->pdo->rollBack();
                    Response::error('VALIDATION_ERROR', 'allow_reactions must be boolean.', 422);
                    return;
                }
                $fields[] = 'allow_reactions = :reactions';
                $params['reactions'] = $body['allow_reactions'] ? 1 : 0;
            }
            if (!$fields && !array_key_exists('photo_media_id', $body)) {
                $this->pdo->rollBack();
                Response::error('VALIDATION_ERROR', 'No supported channel fields were provided.', 422);
                return;
            }
            if ($fields) {
                $params['chat'] = $chatId;
                $this->pdo->prepare('UPDATE channels SET ' . implode(', ', $fields) . ', updated_at = UTC_TIMESTAMP(6) WHERE chat_id = :chat')->execute($params);
            }
            if (array_key_exists('title', $body)) {
                $this->pdo->prepare('UPDATE chats SET title = :title, updated_at = UTC_TIMESTAMP(6) WHERE id = :chat')->execute(['title' => trim($body['title']), 'chat' => $chatId]);
            }
            $this->notifyMembers($chatId, 'channel.updated', ['chat_id' => $chatId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ((string) $exception->getCode() === '23000') {
                Response::error('CHANNEL_USERNAME_TAKEN', 'This channel username is already in use.', 409);
                return;
            }
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'updated' => true]);
    }

    public function join(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId)) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id is required.', 422);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $channel = $this->pdo->prepare("SELECT visibility FROM channels WHERE chat_id = :chat FOR UPDATE");
            $channel->execute(['chat' => $chatId]);
            $visibility = $channel->fetchColumn();
            if ($visibility !== 'public') {
                $this->pdo->rollBack();
                Response::error('CHANNEL_NOT_FOUND', 'Channel not found or requires an invite link.', 404);
                return;
            }
            if ($this->isBanned($chatId, $user['id'])) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_BANNED', 'You cannot join this channel.', 403);
                return;
            }
            $membership = $this->pdo->prepare(
                "INSERT IGNORE INTO chat_members (chat_id, user_id, role, joined_at)
                 VALUES (:chat, :user, 'member', UTC_TIMESTAMP(6))"
            );
            $membership->execute(['chat' => $chatId, 'user' => $user['id']]);
            $joinedNow = $membership->rowCount() > 0;
            if ($joinedNow) {
                $this->event($user['id'], 'channel.joined', $chatId, ['chat_id' => $chatId]);
                $this->notifyMembers($chatId, 'channel.members_updated', ['chat_id' => $chatId]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'joined' => true]);
    }

    public function leave(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId)) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id is required.', 422);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $role = $this->role($chatId, $user['id'], true);
            if ($role === null) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_NOT_FOUND', 'Channel membership not found.', 404);
                return;
            }
            if ($role === 'owner') {
                $this->pdo->rollBack();
                Response::error('OWNER_TRANSFER_REQUIRED', 'Transfer channel ownership before leaving.', 409);
                return;
            }
            $this->pdo->prepare('DELETE FROM chat_members WHERE chat_id = :chat AND user_id = :user')->execute(['chat' => $chatId, 'user' => $user['id']]);
            $this->event($user['id'], 'channel.left', $chatId, ['chat_id' => $chatId]);
            $this->notifyMembers($chatId, 'channel.members_updated', ['chat_id' => $chatId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'left' => true]);
    }

    public function members(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || !$this->isMember($chatId, $user['id'])) {
            Response::error('CHANNEL_NOT_FOUND', 'Channel not found.', 404);
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.username, u.display_name, u.avatar_media_id, u.is_verified,
                    cm.role, cm.joined_at
             FROM chat_members cm INNER JOIN users u ON u.id = cm.user_id
             WHERE cm.chat_id = :chat
             ORDER BY CASE cm.role WHEN \'owner\' THEN 0 WHEN \'admin\' THEN 1 ELSE 2 END, cm.joined_at ASC
             LIMIT 500'
        );
        $stmt->execute(['chat' => $chatId]);
        Response::success(['members' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function setAdmin(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $targetId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $enabled = $body['enabled'] ?? null;
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || !preg_match('/^[a-f0-9]{32}$/', $targetId) || !is_bool($enabled) || $targetId === $user['id']) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id, user_id and enabled are required; self-role changes are not allowed.', 422);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            if ($this->role($chatId, $user['id'], true) !== 'owner') {
                $this->pdo->rollBack();
                Response::error('CHANNEL_FORBIDDEN', 'Only the owner can manage channel administrators.', 403);
                return;
            }
            $target = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user FOR UPDATE');
            $target->execute(['chat' => $chatId, 'user' => $targetId]);
            $role = $target->fetchColumn();
            if ($role === false || $role === 'owner') {
                $this->pdo->rollBack();
                Response::error('CHANNEL_MEMBER_NOT_FOUND', 'Target member not found or is the owner.', 404);
                return;
            }
            if ($enabled) {
                $this->pdo->prepare("UPDATE chat_members SET role = 'admin' WHERE chat_id = :chat AND user_id = :user")->execute(['chat' => $chatId, 'user' => $targetId]);
                $permissions = $body['permissions'] ?? [];
                if (!is_array($permissions)) $permissions = [];
                $allowed = ['can_post', 'can_edit_posts', 'can_delete_posts', 'can_manage_members', 'can_manage_info', 'can_invite'];
                $values = [];
                foreach ($allowed as $key) {
                    if (array_key_exists($key, $permissions) && !is_bool($permissions[$key])) {
                        $this->pdo->rollBack();
                        Response::error('VALIDATION_ERROR', 'Admin permissions must be boolean.', 422);
                        return;
                    }
                    $values[$key] = isset($permissions[$key]) ? (int) $permissions[$key] : (in_array($key, ['can_post', 'can_edit_posts', 'can_delete_posts', 'can_invite'], true) ? 1 : 0);
                }
                $this->pdo->prepare(
                    'INSERT INTO channel_admin_permissions
                     (chat_id, user_id, can_post, can_edit_posts, can_delete_posts, can_manage_members, can_manage_info, can_invite, granted_by, created_at, updated_at)
                     VALUES (:chat, :user, :post, :edit, :delete_post, :members, :info, :invite, :grantor, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
                     ON DUPLICATE KEY UPDATE can_post = VALUES(can_post), can_edit_posts = VALUES(can_edit_posts),
                     can_delete_posts = VALUES(can_delete_posts), can_manage_members = VALUES(can_manage_members),
                     can_manage_info = VALUES(can_manage_info), can_invite = VALUES(can_invite), granted_by = VALUES(granted_by), updated_at = UTC_TIMESTAMP(6)'
                )->execute([
                    'chat' => $chatId, 'user' => $targetId, 'post' => $values['can_post'],
                    'edit' => $values['can_edit_posts'], 'delete_post' => $values['can_delete_posts'],
                    'members' => $values['can_manage_members'], 'info' => $values['can_manage_info'],
                    'invite' => $values['can_invite'], 'grantor' => $user['id'],
                ]);
            } else {
                $this->pdo->prepare("UPDATE chat_members SET role = 'member' WHERE chat_id = :chat AND user_id = :user")->execute(['chat' => $chatId, 'user' => $targetId]);
                $this->pdo->prepare('DELETE FROM channel_admin_permissions WHERE chat_id = :chat AND user_id = :user')->execute(['chat' => $chatId, 'user' => $targetId]);
            }
            $this->event($targetId, 'channel.role_updated', $chatId, ['chat_id' => $chatId, 'role' => $enabled ? 'admin' : 'member']);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'user_id' => $targetId, 'role' => $enabled ? 'admin' : 'member']);
    }

    public function transferOwnership(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $targetId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || !preg_match('/^[a-f0-9]{32}$/', $targetId) || $targetId === $user['id']) {
            Response::error('VALIDATION_ERROR', 'A valid chat_id and a different member user_id are required.', 422);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            if ($this->role($chatId, $user['id'], true) !== 'owner') {
                $this->pdo->rollBack();
                Response::error('CHANNEL_FORBIDDEN', 'Only the current owner can transfer channel ownership.', 403);
                return;
            }
            $target = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1 FOR UPDATE');
            $target->execute(['chat' => $chatId, 'user' => $targetId]);
            if ($target->fetchColumn() === false) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_MEMBER_NOT_FOUND', 'The new owner must already be a channel member.', 404);
                return;
            }
            $this->pdo->prepare("UPDATE chat_members SET role = 'admin' WHERE chat_id = :chat AND user_id = :user")
                ->execute(['chat' => $chatId, 'user' => $user['id']]);
            $this->pdo->prepare(
                'INSERT INTO channel_admin_permissions
                 (chat_id, user_id, can_post, can_edit_posts, can_delete_posts, can_manage_members, can_manage_info, can_invite, granted_by, created_at, updated_at)
                 VALUES (:chat, :user, 1, 1, 1, 1, 1, 1, :grantor, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
                 ON DUPLICATE KEY UPDATE can_post = 1, can_edit_posts = 1, can_delete_posts = 1,
                 can_manage_members = 1, can_manage_info = 1, can_invite = 1, updated_at = UTC_TIMESTAMP(6)'
            )->execute(['chat' => $chatId, 'user' => $user['id'], 'grantor' => $targetId]);
            $this->pdo->prepare("UPDATE chat_members SET role = 'owner' WHERE chat_id = :chat AND user_id = :user")
                ->execute(['chat' => $chatId, 'user' => $targetId]);
            $this->pdo->prepare('DELETE FROM channel_admin_permissions WHERE chat_id = :chat AND user_id = :user')
                ->execute(['chat' => $chatId, 'user' => $targetId]);
            $this->notifyMembers($chatId, 'channel.ownership_transferred', [
                'chat_id' => $chatId, 'previous_owner_id' => $user['id'], 'owner_id' => $targetId,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'owner_id' => $targetId, 'previous_owner_role' => 'admin']);
    }

    public function setMemberBan(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $targetId = is_string($body['user_id'] ?? null) ? trim($body['user_id']) : '';
        $banned = $body['banned'] ?? null;
        $reason = is_string($body['reason'] ?? '') ? trim((string) ($body['reason'] ?? '')) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || $targetId === '' || !is_bool($banned) || mb_strlen($reason) > 255) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id, user_id, banned boolean and optional reason are required.', 422);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $actorRole = $this->role($chatId, $user['id'], true);
            $canManage = $actorRole === 'owner'
                || ($actorRole === 'admin' && $this->adminPermission($chatId, $user['id'], 'can_manage_members'));
            if (!$canManage || $targetId === $user['id']) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_FORBIDDEN', 'You cannot manage this channel member.', 403);
                return;
            }
            $target = $this->pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1 FOR UPDATE');
            $target->execute(['chat' => $chatId, 'user' => $targetId]);
            $targetRole = $target->fetchColumn();
            if ($banned && ($targetRole === false || $targetRole === 'owner' || ($targetRole === 'admin' && $actorRole !== 'owner'))) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_MEMBER_PROTECTED', 'This member cannot be managed by your role.', 403);
                return;
            }
            if (!$banned && $targetRole === false) {
                $existingBan = $this->pdo->prepare('SELECT 1 FROM channel_bans WHERE chat_id = :chat AND user_id = :user AND revoked_at IS NULL LIMIT 1 FOR UPDATE');
                $existingBan->execute(['chat' => $chatId, 'user' => $targetId]);
                if (!$existingBan->fetchColumn()) {
                    $this->pdo->rollBack();
                    Response::error('CHANNEL_MEMBER_NOT_FOUND', 'No active channel ban exists for this user.', 404);
                    return;
                }
            }
            if ($banned) {
                $this->pdo->prepare(
                    'INSERT INTO channel_bans (chat_id, user_id, banned_by, reason, created_at, expires_at, revoked_at)
                     VALUES (:chat, :user, :actor, :reason, UTC_TIMESTAMP(6), NULL, NULL)
                     ON DUPLICATE KEY UPDATE banned_by = VALUES(banned_by), reason = VALUES(reason),
                     created_at = UTC_TIMESTAMP(6), expires_at = NULL, revoked_at = NULL'
                )->execute(['chat' => $chatId, 'user' => $targetId, 'actor' => $user['id'], 'reason' => $reason]);
                $this->pdo->prepare('DELETE FROM chat_members WHERE chat_id = :chat AND user_id = :user')
                    ->execute(['chat' => $chatId, 'user' => $targetId]);
            } else {
                $this->pdo->prepare(
                    'UPDATE channel_bans SET revoked_at = UTC_TIMESTAMP(6)
                     WHERE chat_id = :chat AND user_id = :user AND revoked_at IS NULL'
                )->execute(['chat' => $chatId, 'user' => $targetId]);
            }
            $this->event($targetId, $banned ? 'channel.member_banned' : 'channel.member_unbanned', $chatId, [
                'chat_id' => $chatId, 'user_id' => $targetId,
            ]);
            $this->notifyMembers($chatId, 'channel.members_updated', ['chat_id' => $chatId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'user_id' => $targetId, 'banned' => $banned]);
    }

    public function createInvite(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $hours = $body['expires_in_hours'] ?? 168;
        $maxUses = $body['max_uses'] ?? 100;
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || !is_int($hours) || $hours < 1 || $hours > 720
            || !is_int($maxUses) || $maxUses < 1 || $maxUses > 50000) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id, expiry (1–720 hours) and max_uses (1–50000) are required.', 422);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            // Lock the actor's membership before checking role and channel permissions.
            // Role changes lock the same membership row, preventing stale invite grants.
            $role = $this->role($chatId, $user['id'], true);
            if (!in_array($role, ['owner', 'admin'], true)) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_FORBIDDEN', 'Only channel owners and administrators can create invite links.', 403);
                return;
            }
            if ($role === 'admin' && !$this->adminPermission($chatId, $user['id'], 'can_invite')) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_FORBIDDEN', 'This administrator cannot create invite links.', 403);
                return;
            }

            $token = bin2hex(random_bytes(32));
            $id = bin2hex(random_bytes(16));
            $insert = $this->pdo->prepare(
                'INSERT INTO channel_invite_links (id, chat_id, token_hash, created_by, max_uses, use_count, expires_at, created_at)
                 VALUES (:id, :chat, :hash, :creator, :uses, 0, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :hours HOUR), UTC_TIMESTAMP(6))'
            );
            $insert->bindValue(':id', $id);
            $insert->bindValue(':chat', $chatId);
            $insert->bindValue(':hash', hash('sha256', $token));
            $insert->bindValue(':creator', $user['id']);
            $insert->bindValue(':uses', $maxUses, PDO::PARAM_INT);
            $insert->bindValue(':hours', $hours, PDO::PARAM_INT);
            $insert->execute();
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['invite_id' => $id, 'invite_token' => $token, 'expires_in_hours' => $hours, 'max_uses' => $maxUses], 201);
    }

    public function revokeInvite(): void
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
            // Revalidate the actor's current role under a row lock before revoking.
            $role = $this->role($chatId, $user['id'], true);
            if (!in_array($role, ['owner', 'admin'], true)
                || ($role === 'admin' && !$this->adminPermission($chatId, $user['id'], 'can_invite'))) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_FORBIDDEN', 'You cannot revoke channel invite links.', 403);
                return;
            }
            $stmt = $this->pdo->prepare(
                'UPDATE channel_invite_links SET revoked_at = UTC_TIMESTAMP(6)
                 WHERE id = :id AND chat_id = :chat AND revoked_at IS NULL'
            );
            $stmt->execute(['id' => $inviteId, 'chat' => $chatId]);
            if ($stmt->rowCount() < 1) {
                $this->pdo->rollBack();
                Response::error('INVITE_NOT_FOUND', 'Active invite link not found.', 404);
                return;
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['invite_id' => $inviteId, 'revoked' => true]);
    }

    public function joinInvite(): void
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
            $stmt = $this->pdo->prepare(
                'SELECT i.id, i.chat_id, i.max_uses, i.use_count
                 FROM channel_invite_links i INNER JOIN channels c ON c.chat_id = i.chat_id
                 WHERE i.token_hash = :hash AND i.revoked_at IS NULL
                   AND i.expires_at > UTC_TIMESTAMP(6) AND i.use_count < i.max_uses
                 FOR UPDATE'
            );
            $stmt->execute(['hash' => hash('sha256', $token)]);
            $invite = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$invite) {
                $this->pdo->rollBack();
                Response::error('INVALID_INVITE', 'Invite link is invalid, expired or exhausted.', 404);
                return;
            }
            $chatId = (string) $invite['chat_id'];
            if ($this->isBanned($chatId, $user['id'])) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_BANNED', 'You cannot join this channel.', 403);
                return;
            }
            $membership = $this->pdo->prepare(
                "INSERT IGNORE INTO chat_members (chat_id, user_id, role, joined_at)
                 VALUES (:chat, :user, 'member', UTC_TIMESTAMP(6))"
            );
            $membership->execute(['chat' => $chatId, 'user' => $user['id']]);
            $joinedNow = $membership->rowCount() > 0;
            if ($joinedNow) {
                $consume = $this->pdo->prepare(
                    'UPDATE channel_invite_links SET use_count = use_count + 1
                     WHERE id = :id AND use_count < max_uses AND revoked_at IS NULL
                       AND expires_at > UTC_TIMESTAMP(6)'
                );
                $consume->execute(['id' => $invite['id']]);
                if ($consume->rowCount() !== 1) {
                    throw new RuntimeException('Channel invite became unavailable during join.');
                }
                $this->event($user['id'], 'channel.joined', $chatId, ['chat_id' => $chatId]);
                $this->notifyMembers($chatId, 'channel.members_updated', ['chat_id' => $chatId]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        Response::success(['chat_id' => $chatId, 'joined' => true]);
    }

    public function listPosts(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $chatId = trim((string) ($_GET['chat_id'] ?? ''));
        $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT);
        $beforeId = trim((string) ($_GET['before_id'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || $limit === false || $limit < 1 || $limit > 100) {
            Response::error('VALIDATION_ERROR', 'Valid chat_id and limit (1–100) are required.', 422);
            return;
        }
        $access = $this->pdo->prepare(
            'SELECT ch.visibility, EXISTS(SELECT 1 FROM chat_members cm WHERE cm.chat_id = ch.chat_id AND cm.user_id = :user) AS member
             FROM channels ch WHERE ch.chat_id = :chat LIMIT 1'
        );
        $access->execute(['user' => $user['id'], 'chat' => $chatId]);
        $row = $access->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['visibility'] === 'private' && !(bool) $row['member'])) {
            Response::error('CHANNEL_NOT_FOUND', 'Channel not found.', 404);
            return;
        }
        $params = ['chat' => $chatId];
        $cursorSql = '';
        if ($beforeId !== '') {
            if (!preg_match('/^[a-f0-9]{32}$/', $beforeId)) {
                Response::error('VALIDATION_ERROR', 'Invalid before_id.', 422);
                return;
            }
            $cursorSql = ' AND (m.created_at, m.id) < (SELECT cursor.created_at, cursor.id FROM messages cursor WHERE cursor.id = :before AND cursor.chat_id = :cursor_chat LIMIT 1)';
            $params['before'] = $beforeId;
            $params['cursor_chat'] = $chatId;
        }
        $params['limit'] = (int) $limit;
        $stmt = $this->pdo->prepare(
            'SELECT m.id, m.sender_id, m.client_message_id, m.message_type, m.body, m.media_id,
                    m.created_at, m.edited_at, u.username AS sender_username, u.display_name AS sender_name,
                    u.is_verified AS sender_is_verified,
                    (SELECT COUNT(*) FROM channel_post_views v WHERE v.message_id = m.id) AS view_count
             FROM messages m INNER JOIN users u ON u.id = m.sender_id
             WHERE m.chat_id = :chat AND m.deleted_at IS NULL AND m.message_type <> \'system\'' . $cursorSql . '
             ORDER BY m.created_at DESC, m.id DESC LIMIT :limit'
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, $key === 'limit' ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        Response::success(['posts' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function publishPost(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(16384);
        if ($body === null) return;
        $chatId = is_string($body['chat_id'] ?? null) ? trim($body['chat_id']) : '';
        $clientId = is_string($body['client_message_id'] ?? null) ? trim($body['client_message_id']) : '';
        $type = is_string($body['message_type'] ?? null) ? trim($body['message_type']) : 'text';
        $text = is_string($body['body'] ?? '') ? trim((string) ($body['body'] ?? '')) : '';
        $mediaId = isset($body['media_id']) && is_string($body['media_id']) ? trim($body['media_id']) : null;
        if (!preg_match('/^[a-f0-9]{32}$/', $chatId) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientId)
            || !in_array($type, ['text', 'image', 'voice', 'file'], true)
            || ($type === 'text' && $text === '') || ($type !== 'text' && !preg_match('/^[a-f0-9]{32}$/', (string) $mediaId))
            || mb_strlen($text) > 4000) {
            Response::error('VALIDATION_ERROR', 'Invalid channel post fields.', 422);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $role = $this->role($chatId, $user['id'], true);
            if (!in_array($role, ['owner', 'admin'], true)
                || ($role === 'admin' && !$this->adminPermission($chatId, $user['id'], 'can_post'))) {
                $this->pdo->rollBack();
                Response::error('CHANNEL_POST_FORBIDDEN', 'Only channel owners and authorized administrators can publish posts.', 403);
                return;
            }
            if ($mediaId !== null) {
                $media = $this->pdo->prepare('SELECT id FROM media_files WHERE id = :id AND owner_id = :owner AND media_type = :type LIMIT 1');
                $media->execute(['id' => $mediaId, 'owner' => $user['id'], 'type' => $type]);
                if (!$media->fetchColumn()) {
                    $this->pdo->rollBack();
                    Response::error('MEDIA_NOT_FOUND', 'Uploaded media not found.', 404);
                    return;
                }
            }
            $existing = $this->pdo->prepare(
                'SELECT id, message_type, body, media_id FROM messages WHERE chat_id = :chat AND sender_id = :sender AND client_message_id = :client LIMIT 1'
            );
            $existing->execute(['chat' => $chatId, 'sender' => $user['id'], 'client' => $clientId]);
            $previous = $existing->fetch(PDO::FETCH_ASSOC);
            if ($previous) {
                if ($previous['message_type'] !== $type || (string) $previous['body'] !== $text || $previous['media_id'] !== $mediaId) {
                    $this->pdo->rollBack();
                    Response::error('IDEMPOTENCY_CONFLICT', 'client_message_id was already used for different content.', 409);
                    return;
                }
                $this->pdo->commit();
                Response::success(['message_id' => $previous['id'], 'duplicate' => true]);
                return;
            }
            $messageId = bin2hex(random_bytes(16));
            $insert = $this->pdo->prepare(
                'INSERT INTO messages (id, chat_id, sender_id, client_message_id, message_type, body, media_id, created_at)
                 VALUES (:id, :chat, :sender, :client, :type, :body, :media, UTC_TIMESTAMP(6))'
            );
            $insert->execute([
                'id' => $messageId, 'chat' => $chatId, 'sender' => $user['id'],
                'client' => $clientId, 'type' => $type, 'body' => $text === '' ? null : $text, 'media' => $mediaId,
            ]);
            $this->pdo->prepare('UPDATE chats SET updated_at = UTC_TIMESTAMP(6) WHERE id = :chat')->execute(['chat' => $chatId]);
            $this->notifyMembers($chatId, 'channel.post_created', ['chat_id' => $chatId, 'message_id' => $messageId]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        (new FcmPushService($this->pdo))->notifyChatMessage($chatId, (string) $user['id'], $messageId, $type);
        Response::success(['message_id' => $messageId, 'chat_id' => $chatId], 201);
    }

    public function recordView(): void
    {
        $user = $this->authenticatedUser();
        if ($user === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        $messageId = is_string($body['message_id'] ?? null) ? trim($body['message_id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $messageId)) {
            Response::error('VALIDATION_ERROR', 'Valid message_id is required.', 422);
            return;
        }
        $message = $this->pdo->prepare(
            'SELECT m.chat_id, ch.visibility,
                    EXISTS(SELECT 1 FROM chat_members cm WHERE cm.chat_id = m.chat_id AND cm.user_id = :user) AS member
             FROM messages m INNER JOIN channels ch ON ch.chat_id = m.chat_id
             WHERE m.id = :message AND m.deleted_at IS NULL LIMIT 1'
        );
        $message->execute(['user' => $user['id'], 'message' => $messageId]);
        $row = $message->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['visibility'] === 'private' && !(bool) $row['member'])) {
            Response::error('MESSAGE_NOT_FOUND', 'Channel post not found.', 404);
            return;
        }
        $insert = $this->pdo->prepare(
            'INSERT IGNORE INTO channel_post_views (message_id, user_id, first_viewed_at)
             VALUES (:message, :user, UTC_TIMESTAMP(6))'
        );
        $insert->execute(['message' => $messageId, 'user' => $user['id']]);
        Response::success(['message_id' => $messageId, 'counted' => $insert->rowCount() > 0]);
    }

    private function isBanned(string $chatId, string $userId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM channel_bans
             WHERE chat_id = :chat AND user_id = :user AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP(6)) LIMIT 1'
        );
        $stmt->execute(['chat' => $chatId, 'user' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    private function role(string $chatId, string $userId, bool $lock): ?string
    {
        $sql = 'SELECT cm.role FROM chat_members cm INNER JOIN channels ch ON ch.chat_id = cm.chat_id
                WHERE cm.chat_id = :chat AND cm.user_id = :user LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['chat' => $chatId, 'user' => $userId]);
        $role = $stmt->fetchColumn();
        return $role === false ? null : (string) $role;
    }

    private function isMember(string $chatId, string $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM chat_members cm INNER JOIN channels ch ON ch.chat_id = cm.chat_id WHERE cm.chat_id = :chat AND cm.user_id = :user LIMIT 1');
        $stmt->execute(['chat' => $chatId, 'user' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    private function adminPermission(string $chatId, string $userId, string $permission): bool
    {
        $allowed = ['can_post', 'can_edit_posts', 'can_delete_posts', 'can_manage_members', 'can_manage_info', 'can_invite'];
        if (!in_array($permission, $allowed, true)) return false;
        $stmt = $this->pdo->prepare('SELECT ' . $permission . ' FROM channel_admin_permissions WHERE chat_id = :chat AND user_id = :user LIMIT 1');
        $stmt->execute(['chat' => $chatId, 'user' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    private function notifyMembers(string $chatId, string $eventType, array $payload): void
    {
        $members = $this->pdo->prepare('SELECT user_id FROM chat_members WHERE chat_id = :chat');
        $members->execute(['chat' => $chatId]);
        foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $memberId) {
            $this->event((string) $memberId, $eventType, $chatId, $payload);
        }
    }

    private function event(string $userId, string $type, string $entityId, array $payload): void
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
