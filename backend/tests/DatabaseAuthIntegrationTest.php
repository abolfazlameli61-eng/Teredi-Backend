<?php

declare(strict_types=1);

use App\Core\Database;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;
use App\Http\MessagingController;
use App\Http\GroupController;
use App\Http\AdminController;
use App\Http\AccountController;
use App\Http\MessageReactionController;
use App\Http\MessagePinController;
use App\Http\ChannelController;
use App\Http\ExtrasController;
use App\Http\MediaController;
use App\Services\MediaAccessPolicy;

require dirname(__DIR__) . '/vendor/autoload.php';


function callJsonEndpoint(callable $endpoint): array
{
    ob_start();
    $endpoint();
    $raw = (string) ob_get_clean();
    $response = json_decode($raw, true);
    if (!is_array($response) || ($response['success'] ?? false) !== true) {
        throw new RuntimeException('Endpoint integration call failed: ' . $raw);
    }
    return $response['data'] ?? [];
}


function assertJsonEndpointError(callable $endpoint, string $expectedCode, int $expectedStatus, string $message): void
{
    http_response_code(200);
    ob_start();
    $endpoint();
    $raw = (string) ob_get_clean();
    $response = json_decode($raw, true);
    assertSameValue(false, $response['success'] ?? null, $message . ' returns an error response');
    assertSameValue($expectedCode, $response['error']['code'] ?? null, $message . ' error code');
    assertSameValue($expectedStatus, http_response_code(), $message . ' HTTP status');
}

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . '; expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true)
        );
    }
}

foreach ([
    'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
    'DB_PORT' => getenv('DB_PORT') ?: '3306',
    'DB_DATABASE' => getenv('DB_DATABASE') ?: 'teredi_test',
    'DB_USERNAME' => getenv('DB_USERNAME') ?: 'root',
    'DB_PASSWORD' => getenv('DB_PASSWORD') ?: 'root',
    'MSGWAY_API_KEY' => 'ci-test-key',
    'MSGWAY_OTP_TEMPLATE_ID' => '25145',
    'MSGWAY_OTP_EXPIRES_SECONDS' => '180',
] as $key => $value) {
    putenv($key . '=' . $value);
}

$pdo = Database::connection();

$requiredTables = [
    'users', 'user_devices', 'user_sessions', 'chats', 'chat_members',
    'media_files', 'messages', 'message_receipts', 'sync_events',
    'idempotency_keys', 'otp_challenges', 'auth_rate_limits', 'schema_migrations',
    'admin_roles', 'admin_audit_logs', 'reports', 'user_blocks', 'api_rate_limits', 'message_reactions', 'chat_pins', 'group_invite_links',
    'user_privacy_settings', 'user_presence', 'chat_typing', 'user_contacts', 'channels', 'channel_admin_permissions', 'channel_invite_links', 'channel_post_views', 'channel_bans', 'user_saved_chats', 'chat_drafts', 'polls', 'poll_options', 'poll_votes', 'user_rate_limits',
];

$tableQuery = $pdo->prepare(
    'SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name = :table_name'
);
foreach ($requiredTables as $table) {
    $tableQuery->execute(['table_name' => $table]);
    assertSameValue(1, (int) $tableQuery->fetchColumn(), 'Required table exists: ' . $table);
}

$migrationCount = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
assertSameValue(15, $migrationCount, 'All fifteen schema migrations are recorded');

$accountLifecycleColumns = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'users'
       AND column_name IN ('deleted_at', 'storage_quota_bytes')"
);
assertSameValue(2, (int) $accountLifecycleColumns->fetchColumn(), 'Account deletion and storage quota columns exist');

$albumColumn = $pdo->query(
    "SELECT IS_NULLABLE FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'messages'
       AND column_name = 'media_group_id'"
);
assertSameValue('YES', $albumColumn->fetchColumn(), 'Message album grouping column exists and is nullable');

$chatPreferenceColumns = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'chat_members'
       AND column_name IN ('archived_at', 'pinned_at')"
);
assertSameValue(2, (int) $chatPreferenceColumns->fetchColumn(), 'Chat archive and pin preference columns exist');

$groupPermissionColumns = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'chats'
       AND column_name IN ('members_can_send_messages', 'members_can_send_media')"
);
assertSameValue(2, (int) $groupPermissionColumns->fetchColumn(), 'Group member posting permission columns exist');

$forwardColumn = $pdo->query(
    "SELECT IS_NULLABLE FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'messages'
       AND column_name = 'forwarded_from_message_id'"
);
assertSameValue('YES', $forwardColumn->fetchColumn(), 'Forwarding source reference is nullable');

$columnQuery = $pdo->query(
    "SELECT IS_NULLABLE FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'users'
       AND column_name = 'password_hash'"
);
assertSameValue('YES', $columnQuery->fetchColumn(), 'Password hash is nullable for OTP accounts');

$smsSendCalls = 0;
$provider = new MsgWaySmsProvider(
    static function (string $url, array $payload, string $apiKey) use (&$smsSendCalls): array {
        if ($apiKey !== 'ci-test-key') {
            throw new RuntimeException('Unexpected test API key.');
        }

        if (str_ends_with($url, '/send')) {
            $smsSendCalls++;
            return [
                'http_code' => 200,
                'body' => '{"status":"success","referenceID":"ci-' . bin2hex(random_bytes(8)) . '"}',
            ];
        }

        if (str_ends_with($url, '/otp/verify')) {
            return ['http_code' => 200, 'body' => '{"status":"success"}'];
        }

        throw new RuntimeException('Unexpected SMS provider endpoint.');
    }
);

$auth = new AuthService($pdo, $provider);
$phone = '+4915' . random_int(100000000, 999999999);

// Hold the same phone-scoped MySQL advisory lock from a second connection.
// A concurrent OTP request must be rejected before another SMS is sent.
$lockPdo = new PDO(
    sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        getenv('DB_HOST') ?: '127.0.0.1',
        getenv('DB_PORT') ?: '3306',
        getenv('DB_DATABASE') ?: 'teredi_test'
    ),
    getenv('DB_USERNAME') ?: 'root',
    getenv('DB_PASSWORD') ?: 'root',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);
$otpLockName = 'teredi_otp_' . substr(hash('sha256', $phone), 0, 40);
$holdOtpLock = $lockPdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
$holdOtpLock->execute(['lock_name' => $otpLockName]);
assertSameValue(1, (int) $holdOtpLock->fetchColumn(), 'Second database connection can hold the per-phone OTP lock');
$smsCallsBeforeBlockedRequest = $smsSendCalls;
$otpRequestBlocked = false;
try {
    $auth->requestOtp($phone, '127.0.0.1');
} catch (OverflowException) {
    $otpRequestBlocked = true;
} finally {
    $releaseOtpLock = $lockPdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
    $releaseOtpLock->execute(['lock_name' => $otpLockName]);
    unset($lockPdo);
}
assertSameValue(true, $otpRequestBlocked, 'Concurrent per-phone OTP request is rejected while another OTP operation holds the lock');
assertSameValue($smsCallsBeforeBlockedRequest, $smsSendCalls, 'Blocked concurrent OTP request does not send a second SMS');

$auth->requestOtp($phone, '127.0.0.1');

$tokens = $auth->verifyOtp($phone, '123456', 'android', 'CI integration device', null);
if (empty($tokens['access_token']) || empty($tokens['refresh_token'])) {
    throw new RuntimeException('OTP verification did not issue both tokens.');
}

$user = $auth->authenticateAccessToken($tokens['access_token']);
if (!is_array($user)) {
    throw new RuntimeException('Issued access token could not authenticate.');
}
assertSameValue($phone, $user['phone'], 'Authenticated user phone matches');

$testFcmToken = 'ci-fcm-' . bin2hex(random_bytes(12));
$auth->updateFcmToken($tokens['access_token'], $testFcmToken);
$deviceTokenQuery = $pdo->prepare(
    'SELECT d.fcm_token FROM user_sessions s
     INNER JOIN user_devices d ON d.id = s.device_id
     WHERE s.access_token_hash = :access_hash LIMIT 1'
);
$deviceTokenQuery->execute(['access_hash' => hash('sha256', $tokens['access_token'])]);
assertSameValue($testFcmToken, $deviceTokenQuery->fetchColumn(), 'Current device FCM token can be refreshed');
$auth->updateFcmToken($tokens['access_token'], null);
$deviceTokenQuery->execute(['access_hash' => hash('sha256', $tokens['access_token'])]);
assertSameValue(null, $deviceTokenQuery->fetchColumn(), 'Current device FCM token can be cleared');

$systemCount = $pdo->prepare(
    "SELECT COUNT(*) FROM messages m
     INNER JOIN chats c ON c.id = m.chat_id
     WHERE c.type = 'system' AND m.sender_id = :user_id AND m.message_type = 'system'"
);
$systemCount->execute(['user_id' => $user['id']]);
assertSameValue(1, (int) $systemCount->fetchColumn(), 'Successful OTP login creates a system message');

// Exercise the group, moderation, block, receipt and per-user sync schema.
$otherUserId = bin2hex(random_bytes(16));
$groupId = bin2hex(random_bytes(16));
$messageId = bin2hex(random_bytes(16));
$reportId = bin2hex(random_bytes(16));
$testUsername = 'contract_' . bin2hex(random_bytes(5));

$createOther = $pdo->prepare(
    'INSERT INTO users (id, username, display_name, password_hash, bio, created_at, updated_at)
     VALUES (:id, :username, :display_name, NULL, \'\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
);
$createOther->execute([
    'id' => $otherUserId,
    'username' => $testUsername,
    'display_name' => 'Contract Test Member',
]);

$createGroup = $pdo->prepare(
    "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
     VALUES (:id, 'group', 'Contract Test Group', :owner, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
);
$createGroup->execute(['id' => $groupId, 'owner' => $user['id']]);

$memberInsert = $pdo->prepare(
    'INSERT INTO chat_members (chat_id, user_id, role, joined_at)
     VALUES (:chat, :user, :role, UTC_TIMESTAMP(6))'
);
$memberInsert->execute(['chat' => $groupId, 'user' => $user['id'], 'role' => 'owner']);
$memberInsert->execute(['chat' => $groupId, 'user' => $otherUserId, 'role' => 'member']);

$channelId = bin2hex(random_bytes(16));
$channelPostId = bin2hex(random_bytes(16));
$inviteToken = bin2hex(random_bytes(32));
$createChannelChat = $pdo->prepare(
    "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
     VALUES (:id, 'channel', 'Contract Test Channel', :owner, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
);
$createChannelChat->execute(['id' => $channelId, 'owner' => $user['id']]);
$channelInsert = $pdo->prepare(
    "INSERT INTO channels (chat_id, username, about, visibility, created_at, updated_at)
     VALUES (:chat, :username, 'Channel integration test', 'private', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
);
$channelInsert->execute(['chat' => $channelId, 'username' => 'channel_' . bin2hex(random_bytes(4))]);
$memberInsert->execute(['chat' => $channelId, 'user' => $user['id'], 'role' => 'owner']);
$memberInsert->execute(['chat' => $channelId, 'user' => $otherUserId, 'role' => 'admin']);
$channelAdminPermission = $pdo->prepare(
    'INSERT INTO channel_admin_permissions
     (chat_id, user_id, can_post, can_edit_posts, can_delete_posts, can_manage_members, can_manage_info, can_invite, granted_by, created_at, updated_at)
     VALUES (:chat, :user, 1, 0, 0, 0, 0, 1, :grantor, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
);
$channelAdminPermission->execute(['chat' => $channelId, 'user' => $otherUserId, 'grantor' => $user['id']]);
$channelInvite = $pdo->prepare(
    'INSERT INTO channel_invite_links
     (id, chat_id, token_hash, created_by, max_uses, use_count, expires_at, created_at)
     VALUES (:id, :chat, :hash, :creator, 5, 0, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 DAY), UTC_TIMESTAMP(6))'
);
$channelInvite->execute([
    'id' => bin2hex(random_bytes(16)), 'chat' => $channelId,
    'hash' => hash('sha256', $inviteToken), 'creator' => $user['id'],
]);
$channelPostInsert = $pdo->prepare(
    "INSERT INTO messages (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
     VALUES (:id, :chat, :sender, :client, 'text', 'Channel post', UTC_TIMESTAMP(6))"
);
$channelPostInsert->execute([
    'id' => $channelPostId, 'chat' => $channelId, 'sender' => $user['id'], 'client' => bin2hex(random_bytes(16)),
]);
$viewInsert = $pdo->prepare(
    'INSERT IGNORE INTO channel_post_views (message_id, user_id, first_viewed_at)
     VALUES (:message, :user, UTC_TIMESTAMP(6))'
);
$viewInsert->execute(['message' => $channelPostId, 'user' => $otherUserId]);
$viewInsert->execute(['message' => $channelPostId, 'user' => $otherUserId]);
assertSameValue(0, $viewInsert->rowCount(), 'Channel post views are unique per account');
$viewCount = $pdo->prepare('SELECT COUNT(*) FROM channel_post_views WHERE message_id = :message');
$viewCount->execute(['message' => $channelPostId]);
assertSameValue(1, (int) $viewCount->fetchColumn(), 'Channel view count is deduplicated');
$storedInviteHash = $pdo->prepare('SELECT token_hash FROM channel_invite_links WHERE chat_id = :chat');
$storedInviteHash->execute(['chat' => $channelId]);
assertSameValue(hash('sha256', $inviteToken), $storedInviteHash->fetchColumn(), 'Channel invite stores only the token hash');
$channelBan = $pdo->prepare(
    'INSERT INTO channel_bans (chat_id, user_id, banned_by, reason, created_at)
     VALUES (:chat, :user, :actor, :reason, UTC_TIMESTAMP(6))'
);
$channelBan->execute(['chat' => $channelId, 'user' => $otherUserId, 'actor' => $user['id'], 'reason' => 'integration test']);
$banCheck = $pdo->prepare(
    'SELECT COUNT(*) FROM channel_bans
     WHERE chat_id = :chat AND user_id = :user AND revoked_at IS NULL
       AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP(6))'
);
$banCheck->execute(['chat' => $channelId, 'user' => $otherUserId]);
assertSameValue(1, (int) $banCheck->fetchColumn(), 'Channel member bans are persisted and active by default');

// Exercise media authorization with independent owner, member and outsider identities.
$outsiderId = bin2hex(random_bytes(16));
$createOther->execute([
    'id' => $outsiderId,
    'username' => 'outsider_' . bin2hex(random_bytes(5)),
    'display_name' => 'Contract Test Outsider',
]);

$mediaGroupId = bin2hex(random_bytes(16));
$mediaChannelId = bin2hex(random_bytes(16));
$pdo->prepare(
    "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
     VALUES (:id, 'group', 'Media Policy Test Group', :owner, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
)->execute(['id' => $mediaGroupId, 'owner' => $user['id']]);
$memberInsert->execute(['chat' => $mediaGroupId, 'user' => $user['id'], 'role' => 'owner']);
$memberInsert->execute(['chat' => $mediaGroupId, 'user' => $otherUserId, 'role' => 'member']);
$pdo->prepare(
    "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
     VALUES (:id, 'channel', 'Media Policy Test Channel', :owner, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
)->execute(['id' => $mediaChannelId, 'owner' => $user['id']]);
$channelInsert->execute([
    'chat' => $mediaChannelId,
    'username' => 'media_channel_' . bin2hex(random_bytes(4)),
]);
$memberInsert->execute(['chat' => $mediaChannelId, 'user' => $user['id'], 'role' => 'owner']);
$memberInsert->execute(['chat' => $mediaChannelId, 'user' => $otherUserId, 'role' => 'member']);

$mediaPolicy = new MediaAccessPolicy($pdo);

$insertMedia = $pdo->prepare(
    'INSERT INTO media_files
     (id, owner_id, storage_key, file_name, mime_type, media_type, size_bytes, width, height, duration_ms, created_at)
     VALUES (:id, :owner, :storage, :name, :mime, :type, 128, NULL, NULL, NULL, UTC_TIMESTAMP(6))'
);
$insertMessageWithMedia = $pdo->prepare(
    "INSERT INTO messages
     (id, chat_id, sender_id, client_message_id, message_type, body, media_id, created_at)
     VALUES (:id, :chat, :sender, :client, 'text', '', :media, UTC_TIMESTAMP(6))"
);

$privateGroupMediaId = bin2hex(random_bytes(16));
$insertMedia->execute([
    'id' => $privateGroupMediaId, 'owner' => $user['id'],
    'storage' => 'messages/' . $user['id'] . '/' . $privateGroupMediaId . '.pdf',
    'name' => 'private-group.pdf', 'mime' => 'application/pdf', 'type' => 'file',
]);
$insertMessageWithMedia->execute([
    'id' => bin2hex(random_bytes(16)), 'chat' => $mediaGroupId, 'sender' => $user['id'],
    'client' => bin2hex(random_bytes(16)), 'media' => $privateGroupMediaId,
]);
assertSameValue(true, $mediaPolicy->canView($privateGroupMediaId, $user['id'], 'file', $otherUserId), 'A current group member can access media linked to the group');
assertSameValue(false, $mediaPolicy->canView($privateGroupMediaId, $user['id'], 'file', $outsiderId), 'A non-member cannot access private group media even when the uploader owns it');

$privateChannelMediaId = bin2hex(random_bytes(16));
$insertMedia->execute([
    'id' => $privateChannelMediaId, 'owner' => $user['id'],
    'storage' => 'messages/' . $user['id'] . '/' . $privateChannelMediaId . '.pdf',
    'name' => 'private-channel.pdf', 'mime' => 'application/pdf', 'type' => 'file',
]);
$insertMessageWithMedia->execute([
    'id' => bin2hex(random_bytes(16)), 'chat' => $mediaChannelId, 'sender' => $user['id'],
    'client' => bin2hex(random_bytes(16)), 'media' => $privateChannelMediaId,
]);
assertSameValue(false, $mediaPolicy->canView($privateChannelMediaId, $user['id'], 'file', $outsiderId), 'A non-member cannot access private channel media');

$pdo->prepare("UPDATE channels SET visibility = 'public' WHERE chat_id = :chat")->execute(['chat' => $mediaChannelId]);
assertSameValue(true, $mediaPolicy->canView($privateChannelMediaId, $user['id'], 'file', $outsiderId), 'Public channel media is visible to a non-member');

$unlinkedMediaId = bin2hex(random_bytes(16));
$insertMedia->execute([
    'id' => $unlinkedMediaId, 'owner' => $user['id'],
    'storage' => 'messages/' . $user['id'] . '/' . $unlinkedMediaId . '.pdf',
    'name' => 'unlinked.pdf', 'mime' => 'application/pdf', 'type' => 'file',
]);
assertSameValue(true, $mediaPolicy->canView($unlinkedMediaId, $user['id'], 'file', $user['id']), 'An owner can access their unlinked uploaded media');
assertSameValue(false, $mediaPolicy->canView($unlinkedMediaId, $user['id'], 'file', $outsiderId), 'An outsider cannot access another account unlinked media');
assertSameValue(true, $mediaPolicy->canView($unlinkedMediaId, $user['id'], 'avatar', $outsiderId), 'Profile avatars remain publicly readable by design');

$deletedLinkMediaId = bin2hex(random_bytes(16));
$insertMedia->execute([
    'id' => $deletedLinkMediaId, 'owner' => $user['id'],
    'storage' => 'messages/' . $user['id'] . '/' . $deletedLinkMediaId . '.pdf',
    'name' => 'deleted-link.pdf', 'mime' => 'application/pdf', 'type' => 'file',
]);
$deletedLink = $pdo->prepare(
    "INSERT INTO messages
     (id, chat_id, sender_id, client_message_id, message_type, body, media_id, deleted_at, created_at)
     VALUES (:id, :chat, :sender, :client, 'text', '', :media, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
);
$deletedLink->execute([
    'id' => bin2hex(random_bytes(16)), 'chat' => $mediaGroupId, 'sender' => $user['id'],
    'client' => bin2hex(random_bytes(16)), 'media' => $deletedLinkMediaId,
]);
assertSameValue(true, $mediaPolicy->canView($deletedLinkMediaId, $user['id'], 'file', $user['id']), 'A deleted message link does not prevent the owner from accessing their otherwise unlinked media');
assertSameValue(false, $mediaPolicy->canView($deletedLinkMediaId, $user['id'], 'file', $outsiderId), 'A deleted message link does not grant outsiders access');




$preferenceUpdate = $pdo->prepare(
    'UPDATE chat_members SET archived_at = UTC_TIMESTAMP(6), pinned_at = UTC_TIMESTAMP(6),
     muted_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 DAY) WHERE chat_id = :chat AND user_id = :user'
);
$preferenceUpdate->execute(['chat' => $groupId, 'user' => $user['id']]);
$preferenceRead = $pdo->prepare(
    'SELECT archived_at, pinned_at, muted_until FROM chat_members WHERE chat_id = :chat AND user_id = :user'
);
$preferenceRead->execute(['chat' => $groupId, 'user' => $user['id']]);
$preferenceValues = $preferenceRead->fetch(PDO::FETCH_ASSOC);
assertSameValue(true, $preferenceValues['archived_at'] !== null, 'Chat archive preference persists per member');
assertSameValue(true, $preferenceValues['pinned_at'] !== null, 'Chat pin preference persists per member');
assertSameValue(true, $preferenceValues['muted_until'] !== null, 'Chat mute expiry persists per member');

$messageInsert = $pdo->prepare(
    "INSERT INTO messages
     (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
     VALUES (:id, :chat, :sender, :client, 'text', 'Contract test message', UTC_TIMESTAMP(6))"
);
$messageInsert->execute([
    'id' => $messageId,
    'chat' => $groupId,
    'sender' => $user['id'],
    'client' => bin2hex(random_bytes(16)),
]);

$forwardedMessageId = bin2hex(random_bytes(16));
$forwardClientId = bin2hex(random_bytes(16));
$forwardInsert = $pdo->prepare(
    'INSERT INTO messages
     (id, chat_id, sender_id, client_message_id, message_type, body, forwarded_from_message_id, created_at)
     VALUES (:id, :chat, :sender, :client, :type, :body, :source, UTC_TIMESTAMP(6))
     ON DUPLICATE KEY UPDATE client_message_id = VALUES(client_message_id)'
);
$forwardInsert->execute([
    'id' => $forwardedMessageId,
    'chat' => $groupId,
    'sender' => $user['id'],
    'client' => $forwardClientId,
    'type' => 'text',
    'body' => 'Forwarded Contract test message',
    'source' => $messageId,
]);
$forwardCheck = $pdo->prepare(
    'SELECT forwarded_from_message_id FROM messages WHERE id = :id AND chat_id = :chat'
);
$forwardCheck->execute(['id' => $forwardedMessageId, 'chat' => $groupId]);
assertSameValue($messageId, $forwardCheck->fetchColumn(), 'Forwarded message retains its source reference');
$searchCheck = $pdo->prepare(
    'SELECT id FROM messages
     WHERE chat_id = :chat AND deleted_at IS NULL
       AND message_type <> \'system\' AND LOCATE(:needle, body) > 0
     ORDER BY created_at DESC, id DESC LIMIT 50'
);
$searchCheck->execute(['chat' => $groupId, 'needle' => 'Forwarded Contract']);
$searchRows = $searchCheck->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(true, in_array($forwardedMessageId, $searchRows, true), 'In-chat search finds forwarded message content');
$forwardInsert->execute([
    'id' => bin2hex(random_bytes(16)),
    'chat' => $groupId,
    'sender' => $user['id'],
    'client' => $forwardClientId,
    'type' => 'text',
    'body' => 'Forwarded Contract test message',
    'source' => $messageId,
]);
$forwardIdempotency = $pdo->prepare(
    'SELECT COUNT(*) FROM messages WHERE chat_id = :chat AND sender_id = :sender AND client_message_id = :client'
);
$forwardIdempotency->execute(['chat' => $groupId, 'sender' => $user['id'], 'client' => $forwardClientId]);
assertSameValue(1, (int) $forwardIdempotency->fetchColumn(), 'Forwarding client message ID prevents duplicate rows');

$pinInsert = $pdo->prepare(
    'INSERT IGNORE INTO chat_pins (chat_id, message_id, pinned_by, created_at)
     VALUES (:chat, :message, :user, UTC_TIMESTAMP(6))'
);
$pinInsert->execute(['chat' => $groupId, 'message' => $messageId, 'user' => $user['id']]);
$pinInsert->execute(['chat' => $groupId, 'message' => $messageId, 'user' => $user['id']]);
assertSameValue(0, $pinInsert->rowCount(), 'A message can only be pinned once in the same chat');
$pinCheck = $pdo->prepare('SELECT pinned_by FROM chat_pins WHERE chat_id = :chat AND message_id = :message');
$pinCheck->execute(['chat' => $groupId, 'message' => $messageId]);
assertSameValue($user['id'], $pinCheck->fetchColumn(), 'Pinned message records the actor');

$reactionInsert = $pdo->prepare(
    'INSERT IGNORE INTO message_reactions (message_id, user_id, emoji, created_at)
     VALUES (:message, :user, :emoji, UTC_TIMESTAMP(6))'
);
$reactionInsert->execute(['message' => $messageId, 'user' => $user['id'], 'emoji' => '👍']);
$reactionInsert->execute(['message' => $messageId, 'user' => $user['id'], 'emoji' => '👍']);
assertSameValue(0, $reactionInsert->rowCount(), 'Duplicate reaction insertion is idempotent');
$reactionInsert->execute(['message' => $messageId, 'user' => $otherUserId, 'emoji' => '👍']);
$reactionInsert->execute(['message' => $messageId, 'user' => $otherUserId, 'emoji' => '😂']);
$reactionSummary = $pdo->prepare(
    'SELECT emoji, COUNT(*) AS reaction_count,
            SUM(CASE WHEN user_id = :user THEN 1 ELSE 0 END) AS reacted_by_me
     FROM message_reactions WHERE message_id = :message
     GROUP BY emoji ORDER BY emoji'
);
$reactionSummary->execute(['user' => $user['id'], 'message' => $messageId]);
$reactionRows = $reactionSummary->fetchAll(PDO::FETCH_ASSOC);
assertSameValue(2, count($reactionRows), 'Reaction summary groups counts by emoji');
$thumbsUp = null;
foreach ($reactionRows as $reactionRow) {
    if ($reactionRow['emoji'] === '👍') $thumbsUp = $reactionRow;
}
assertSameValue(2, (int) ($thumbsUp['reaction_count'] ?? 0), 'Reaction summary returns total reaction count');
assertSameValue(1, (int) ($thumbsUp['reacted_by_me'] ?? 0), 'Reaction summary identifies the current user reaction');

$receiptInsert = $pdo->prepare(
    'INSERT INTO message_receipts (message_id, user_id, delivered_at, read_at)
     VALUES (:message, :user, UTC_TIMESTAMP(6), NULL)'
);
$receiptInsert->execute(['message' => $messageId, 'user' => $otherUserId]);
$receiptUpdate = $pdo->prepare(
    'UPDATE message_receipts SET read_at = UTC_TIMESTAMP(6)
     WHERE message_id = :message AND user_id = :user'
);
$receiptUpdate->execute(['message' => $messageId, 'user' => $otherUserId]);
$receiptCheck = $pdo->prepare(
    'SELECT delivered_at IS NOT NULL AND read_at IS NOT NULL
     FROM message_receipts WHERE message_id = :message AND user_id = :user'
);
$receiptCheck->execute(['message' => $messageId, 'user' => $otherUserId]);
assertSameValue(1, (int) $receiptCheck->fetchColumn(), 'Group message delivery and read receipts persist');

$syncInsert = $pdo->prepare(
    "INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
     VALUES (:event, :user, 'message.created', :entity, :payload, UTC_TIMESTAMP(6))"
);
$syncInsert->execute([
    'event' => bin2hex(random_bytes(16)),
    'user' => $otherUserId,
    'entity' => $messageId,
    'payload' => json_encode(['chat_id' => $groupId, 'message_id' => $messageId], JSON_THROW_ON_ERROR),
]);

$reportInsert = $pdo->prepare(
    "INSERT INTO reports
     (id, reporter_id, target_type, target_id, reason, status, created_at, updated_at)
     VALUES (:id, :reporter, 'group', :target, 'spam', 'pending', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
);
$reportInsert->execute(['id' => $reportId, 'reporter' => $otherUserId, 'target' => $groupId]);

$contactInsert = $pdo->prepare(
    'INSERT INTO user_contacts (owner_id, contact_user_id, created_at)
     VALUES (:owner, :contact, UTC_TIMESTAMP(6))'
);
$contactInsert->execute(['owner' => $otherUserId, 'contact' => $user['id']]);
$contactLookup = $pdo->prepare(
    'SELECT 1 FROM user_contacts WHERE owner_id = :owner AND contact_user_id = :contact LIMIT 1'
);
$contactLookup->execute(['owner' => $otherUserId, 'contact' => $user['id']]);
assertSameValue(1, (int) $contactLookup->fetchColumn(), 'Contact relationship is stored directionally');
$contactLookup->execute(['owner' => $user['id'], 'contact' => $otherUserId]);
assertSameValue(0, (int) $contactLookup->fetchColumn(), 'Adding a contact does not implicitly create a reciprocal relationship');

$blockInsert = $pdo->prepare(
    'INSERT INTO user_blocks (blocker_id, blocked_id, created_at)
     VALUES (:blocker, :blocked, UTC_TIMESTAMP(6))'
);
$blockInsert->execute(['blocker' => $user['id'], 'blocked' => $otherUserId]);

$directChatId = bin2hex(random_bytes(16));
$directChatInsert = $pdo->prepare(
    "INSERT INTO chats (id, type, created_by, created_at, updated_at)
     VALUES (:id, 'direct', :owner, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
);
$directChatInsert->execute(['id' => $directChatId, 'owner' => $user['id']]);
$memberInsert->execute(['chat' => $directChatId, 'user' => $user['id'], 'role' => 'member']);
$memberInsert->execute(['chat' => $directChatId, 'user' => $otherUserId, 'role' => 'member']);

$adminInsert = $pdo->prepare(
    "INSERT INTO admin_roles (user_id, role, permissions_json, granted_by, revoked_at, created_at, updated_at)
     VALUES (:user, 'super_admin', NULL, NULL, NULL, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
);
$adminInsert->execute(['user' => $user['id']]);


$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['access_token'];
$_GET = [];
$chatData = callJsonEndpoint(static function (): void {
    (new MessagingController())->listChats();
});
$groupChat = null;
foreach (($chatData['chats'] ?? []) as $chatRow) {
    if (($chatRow['id'] ?? null) === $groupId) $groupChat = $chatRow;
}
assertSameValue($groupId, $groupChat['id'] ?? null, 'Chat listing returns group details and summary fields');
$directChat = null;
foreach (($chatData['chats'] ?? []) as $chatRow) {
    if (($chatRow['id'] ?? null) === $directChatId) $directChat = $chatRow;
}
assertSameValue($otherUserId, $directChat['peer_user_id'] ?? null, 'Direct chat listing resolves peer user ID');

$_GET = ['chat_id' => $groupId];
$messageData = callJsonEndpoint(static function (): void {
    (new MessagingController())->listMessages();
});
assertSameValue($messageId, $messageData['messages'][0]['id'] ?? null, 'Message history query returns group messages');

$olderMessageId = str_repeat('0', 32);
$newerMessageId = str_repeat('f', 32);
$cursorMessageInsert = $pdo->prepare(
    "INSERT INTO messages
     (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
     VALUES (:id, :chat, :sender, :client, 'text', 'Cursor test', '2026-01-01 00:00:00.000001')"
);
$cursorMessageInsert->execute([
    'id' => $olderMessageId, 'chat' => $groupId, 'sender' => $user['id'],
    'client' => bin2hex(random_bytes(16)),
]);
$cursorMessageInsert->execute([
    'id' => $newerMessageId, 'chat' => $groupId, 'sender' => $user['id'],
    'client' => bin2hex(random_bytes(16)),
]);
$pdo->prepare('UPDATE chat_members SET last_read_message_id = :message WHERE chat_id = :chat AND user_id = :user')
    ->execute(['message' => $newerMessageId, 'chat' => $groupId, 'user' => $user['id']]);
$advanceCursor = $pdo->prepare(
    'UPDATE chat_members cm
     INNER JOIN messages new_message ON new_message.id = :new_message AND new_message.chat_id = cm.chat_id
     LEFT JOIN messages old_message ON old_message.id = cm.last_read_message_id
     SET cm.last_read_message_id = new_message.id
     WHERE cm.chat_id = :chat AND cm.user_id = :user
       AND (old_message.id IS NULL
            OR (new_message.created_at, new_message.id) > (old_message.created_at, old_message.id))'
);
$advanceCursor->execute([
    'new_message' => $olderMessageId, 'chat' => $groupId, 'user' => $user['id'],
]);
$cursorCheck = $pdo->prepare('SELECT last_read_message_id FROM chat_members WHERE chat_id = :chat AND user_id = :user');
$cursorCheck->execute(['chat' => $groupId, 'user' => $user['id']]);
assertSameValue($newerMessageId, $cursorCheck->fetchColumn(), 'Read cursor never moves backwards for same-timestamp messages');

$groupData = callJsonEndpoint(static function (): void {
    (new GroupController())->details();
});
assertSameValue($groupId, $groupData['group']['id'] ?? null, 'Group details endpoint returns current member group');

$memberData = callJsonEndpoint(static function (): void {
    (new GroupController())->members();
});
assertSameValue(2, count($memberData['members'] ?? []), 'Group members endpoint returns both members');
 
// Route-level IDOR regression checks: a separately authenticated outsider must
// not read private group messages, membership lists, reactions, pins or channel posts.
$outsiderPhone = '+4915' . random_int(100000000, 999999999);
$outsiderAuth = new AuthService($pdo, $provider);
$outsiderAuth->requestOtp($outsiderPhone, '127.0.0.1');
$outsiderTokens = $outsiderAuth->verifyOtp(
    $outsiderPhone,
    '123456',
    'web',
    'CI IDOR outsider device',
    null
);
if (empty($outsiderTokens['access_token'])) {
    throw new RuntimeException('Outsider OTP verification did not issue an access token.');
}
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $outsiderTokens['access_token'];

$_GET = ['chat_id' => $groupId];
assertJsonEndpointError(static function (): void {
    (new MessagingController())->listMessages();
}, 'CHAT_NOT_FOUND', 404, 'Outsider cannot read private group message history');

assertJsonEndpointError(static function (): void {
    (new GroupController())->details();
}, 'GROUP_NOT_FOUND', 404, 'Outsider cannot read private group details');

assertJsonEndpointError(static function (): void {
    (new GroupController())->members();
}, 'GROUP_NOT_FOUND', 404, 'Outsider cannot enumerate private group members');

$_GET = ['chat_id' => $groupId, 'message_ids' => $messageId];
assertJsonEndpointError(static function (): void {
    (new MessageReactionController())->getReactions();
}, 'CHAT_NOT_FOUND', 404, 'Outsider cannot read private group reactions');

$_GET = ['chat_id' => $groupId];
assertJsonEndpointError(static function (): void {
    (new MessagePinController())->getPins();
}, 'CHAT_NOT_FOUND', 404, 'Outsider cannot read private group pins');

$pdo->prepare("UPDATE channels SET visibility = 'private' WHERE chat_id = :chat")
    ->execute(['chat' => $mediaChannelId]);
$_GET = ['chat_id' => $mediaChannelId, 'limit' => 20];
assertJsonEndpointError(static function (): void {
    (new ChannelController())->listPosts();
}, 'CHANNEL_NOT_FOUND', 404, 'Outsider cannot read private channel posts');

// Phase 6 behavioral IDOR coverage for remaining account/chat-scoped read routes.
$outsiderUser = $outsiderAuth->authenticateAccessToken($outsiderTokens['access_token']);
if (!is_array($outsiderUser)) {
    throw new RuntimeException('Outsider token could not be resolved for account-scope assertions.');
}

// Drafts are private to the authenticated user and chat membership.
$draftInsert = $pdo->prepare(
    'INSERT INTO chat_drafts (user_id, chat_id, body, reply_to_message_id, updated_at)
     VALUES (:user, :chat, :body, NULL, UTC_TIMESTAMP(6))
     ON DUPLICATE KEY UPDATE body = VALUES(body), updated_at = UTC_TIMESTAMP(6)'
);
$draftInsert->execute(['user' => $user['id'], 'chat' => $groupId, 'body' => 'owner-only draft fixture']);
$_GET = ['chat_id' => $groupId];
assertJsonEndpointError(static function (): void {
    (new ExtrasController())->getDraft();
}, 'CHAT_NOT_FOUND', 404, 'Outsider cannot read another member chat draft');
$draftCheck = $pdo->prepare('SELECT body FROM chat_drafts WHERE user_id = :user AND chat_id = :chat');
$draftCheck->execute(['user' => $user['id'], 'chat' => $groupId]);
assertSameValue('owner-only draft fixture', $draftCheck->fetchColumn(), 'Outsider draft read does not alter the owner draft');

// Poll lookup must require membership in the poll's parent chat.
$pollMessageId = bin2hex(random_bytes(16));
$pollId = bin2hex(random_bytes(16));
$pollOptionId = bin2hex(random_bytes(16));
$pdo->prepare(
    "INSERT INTO messages (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
     VALUES (:id, :chat, :sender, :client, 'poll', 'Private poll fixture', UTC_TIMESTAMP(6))"
)->execute([
    'id' => $pollMessageId, 'chat' => $groupId, 'sender' => $user['id'],
    'client' => 'phase6_' . bin2hex(random_bytes(8)),
]);
$pdo->prepare(
    'INSERT INTO polls (id, message_id, question, is_anonymous, allows_multiple, closes_at, created_at)
     VALUES (:id, :message, :question, 1, 0, NULL, UTC_TIMESTAMP(6))'
)->execute(['id' => $pollId, 'message' => $pollMessageId, 'question' => 'Private poll fixture']);
$pdo->prepare(
    'INSERT INTO poll_options (id, poll_id, option_text, position)
     VALUES (:id, :poll, :option, 0)'
)->execute(['id' => $pollOptionId, 'poll' => $pollId, 'option' => 'Private option']);
$_GET = ['message_id' => $pollMessageId];
assertJsonEndpointError(static function (): void {
    (new ExtrasController())->getPoll();
}, 'POLL_NOT_FOUND', 404, 'Outsider cannot read a poll in a private group');

// Typing indicators are not enumerable by non-members.
$pdo->prepare(
    'INSERT INTO chat_typing (chat_id, user_id, expires_at, updated_at)
     VALUES (:chat, :user, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 8 SECOND), UTC_TIMESTAMP(6))
     ON DUPLICATE KEY UPDATE expires_at = VALUES(expires_at), updated_at = VALUES(updated_at)'
)->execute(['chat' => $groupId, 'user' => $user['id']]);
$_GET = ['chat_id' => $groupId];
assertJsonEndpointError(static function (): void {
    (new AccountController())->getTyping();
}, 'FORBIDDEN', 403, 'Outsider cannot enumerate private group typing users');

// Account session listing is constrained to the authenticated account.
http_response_code(200);
$_GET = [];
$outsiderSessions = callJsonEndpoint(static function (): void {
    (new AccountController())->sessions();
});
$sessionOwnerCheck = $pdo->prepare('SELECT user_id FROM user_sessions WHERE id = :id LIMIT 1');
foreach (($outsiderSessions['sessions'] ?? []) as $sessionRow) {
    $sessionOwnerCheck->execute(['id' => $sessionRow['id']]);
    assertSameValue($outsiderUser['id'], $sessionOwnerCheck->fetchColumn(), 'Session listing never exposes another account session');
}

// A normal account cannot access admin-only endpoints.
assertJsonEndpointError(static function (): void {
    (new AdminController())->session();
}, 'ADMIN_FORBIDDEN', 403, 'Non-admin cannot open admin session');

// Presence respects the target account's privacy settings.
$pdo->prepare(
    "INSERT INTO user_privacy_settings (user_id, last_seen_visibility, online_visibility, read_receipts_enabled, updated_at)
     VALUES (:user, 'nobody', 'nobody', 1, UTC_TIMESTAMP(6))
     ON DUPLICATE KEY UPDATE last_seen_visibility = 'nobody', online_visibility = 'nobody', updated_at = UTC_TIMESTAMP(6)"
)->execute(['user' => $user['id']]);
$pdo->prepare(
    'INSERT INTO user_presence (user_id, last_seen_at, online_until, updated_at)
     VALUES (:user, NULL, DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 45 SECOND), UTC_TIMESTAMP(6))
     ON DUPLICATE KEY UPDATE online_until = VALUES(online_until), updated_at = VALUES(updated_at)'
)->execute(['user' => $user['id']]);
$_GET = ['user_ids' => $user['id']];
http_response_code(200);
$presenceData = callJsonEndpoint(static function (): void {
    (new AccountController())->getPresence();
});
$visiblePresence = $presenceData['presence'][0] ?? [];
assertSameValue(false, $visiblePresence['online'] ?? null, 'Online presence is hidden when target privacy is nobody');
assertSameValue(null, $visiblePresence['last_seen_at'] ?? null, 'Last seen is hidden when target privacy is nobody');

// Exercise the actual media-serving route with a real CI-only fixture file.
$mediaStorageRoot = dirname(__DIR__) . '/storage/uploads';
$mediaFixtureRelative = 'messages/' . $user['id'] . '/' . $privateGroupMediaId . '.pdf';
$mediaFixturePath = $mediaStorageRoot . '/' . $mediaFixtureRelative;
if (!is_dir(dirname($mediaFixturePath)) && !mkdir(dirname($mediaFixturePath), 0770, true) && !is_dir(dirname($mediaFixturePath))) {
    throw new RuntimeException('Could not create isolated media fixture directory.');
}
if (file_put_contents($mediaFixturePath, 'phase6-private-media-fixture') === false) {
    throw new RuntimeException('Could not create isolated media fixture file.');
}
$_GET = ['id' => $privateGroupMediaId];
assertJsonEndpointError(static function (): void {
    (new MediaController())->serve();
}, 'MEDIA_NOT_FOUND', 404, 'Outsider cannot download private group media through the HTTP controller');
@unlink($mediaFixturePath);
@rmdir(dirname($mediaFixturePath));
@rmdir($mediaStorageRoot . '/messages');

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['access_token'];

// Regression: a valid owner row must not let a crafted storage_key escape uploads/.
$traversalMediaId = bin2hex(random_bytes(16));
$insertMedia->execute([
    'id' => $traversalMediaId,
    'owner' => $user['id'],
    'storage' => '../../vendor/autoload.php',
    'name' => 'outside-root.php',
    'mime' => 'application/octet-stream',
    'type' => 'file',
]);
$_GET = ['id' => $traversalMediaId];
assertJsonEndpointError(static function (): void {
    (new MediaController())->serve();
}, 'MEDIA_NOT_FOUND', 404, 'Media download rejects a storage path that resolves outside the uploads directory');
$pdo->prepare('DELETE FROM media_files WHERE id = :id')->execute(['id' => $traversalMediaId]);

http_response_code(200);
$_GET = [];
$adminData = callJsonEndpoint(static function (): void {
    (new AdminController())->session();
});
assertSameValue(true, in_array('manage_admins', $adminData['permissions'] ?? [], true), 'NULL role permissions retain super-admin defaults');

$_GET = ['status' => 'pending'];
$reportData = callJsonEndpoint(static function (): void {
    (new AdminController())->listReports();
});
assertSameValue('Contract Test Group', $reportData['reports'][0]['target_group_title'] ?? null, 'Admin report queue includes target group context');

// Regression: account-scoped sync must notify the acting account as well as peers,
// so the same account's other signed-in devices observe its own mutations.
$syncController = new MessagingController();
$notifyMethod = new ReflectionMethod(MessagingController::class, 'notifyChat');
$notifyMethod->setAccessible(true);
$syncEntityId = bin2hex(random_bytes(16));
$notifyMethod->invoke($syncController, $groupId, $user['id'], 'message.updated', $syncEntityId, [
    'chat_id' => $groupId,
    'message_id' => $syncEntityId,
]);
$actorSync = $pdo->prepare(
    "SELECT COUNT(*) FROM sync_events WHERE user_id = :user AND event_type = 'message.updated' AND entity_id = :entity"
);
$actorSync->execute(['user' => $user['id'], 'entity' => $syncEntityId]);
assertSameValue(1, (int) $actorSync->fetchColumn(), 'Acting account receives its own mutation event for other devices');
$peerSync = $pdo->prepare(
    "SELECT COUNT(*) FROM sync_events WHERE user_id = :user AND event_type = 'message.updated' AND entity_id = :entity"
);
$peerSync->execute(['user' => $otherUserId, 'entity' => $syncEntityId]);
assertSameValue(1, (int) $peerSync->fetchColumn(), 'Other group members receive the mutation event');

$_GET = [];
$syncData = callJsonEndpoint(static function (): void {
    (new MessagingController())->pullSync();
});
assertSameValue(true, is_array($syncData['events'] ?? null), 'Per-user sync endpoint returns event list');

// Sensitive account export and deletion require a freshly authenticated OTP session.
$ageSession = $pdo->prepare(
    'UPDATE user_sessions SET created_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 11 MINUTE)
     WHERE access_token_hash = :access_hash'
);
$ageSession->execute(['access_hash' => hash('sha256', $tokens['access_token'])]);
ob_start();
(new AccountController())->exportData();
$staleExportRaw = (string) ob_get_clean();
$staleExport = json_decode($staleExportRaw, true);
assertSameValue('REAUTHENTICATION_REQUIRED', $staleExport['error']['code'] ?? null, 'Account export rejects a session older than the reauthentication window');
ob_start();
(new AccountController())->deleteAccount();
$staleDeleteRaw = (string) ob_get_clean();
$staleDelete = json_decode($staleDeleteRaw, true);
assertSameValue('REAUTHENTICATION_REQUIRED', $staleDelete['error']['code'] ?? null, 'Account deletion rejects a session older than the reauthentication window');
$restoreSessionAge = $pdo->prepare(
    'UPDATE user_sessions SET created_at = UTC_TIMESTAMP(6)
     WHERE access_token_hash = :access_hash'
);
$restoreSessionAge->execute(['access_hash' => hash('sha256', $tokens['access_token'])]);
$deletedAccountCheck = $pdo->prepare('SELECT deleted_at FROM users WHERE id = :user');
$deletedAccountCheck->execute(['user' => $user['id']]);
assertSameValue(null, $deletedAccountCheck->fetchColumn(), 'Rejected stale-session deletion leaves the account unchanged');
unset($_SERVER['HTTP_AUTHORIZATION']);

$adminRole = $pdo->prepare('SELECT role FROM admin_roles WHERE user_id = :user AND revoked_at IS NULL');
$adminRole->execute(['user' => $user['id']]);
assertSameValue('super_admin', $adminRole->fetchColumn(), 'Super administrator role persists with default permissions');
$memberRole = $pdo->prepare('SELECT role FROM chat_members WHERE chat_id = :chat AND user_id = :user');
$memberRole->execute(['chat' => $groupId, 'user' => $otherUserId]);
assertSameValue('member', $memberRole->fetchColumn(), 'Group member role persists');

$pdo->prepare('DELETE FROM admin_roles WHERE user_id = :user')->execute(['user' => $user['id']]);
$pdo->prepare('DELETE FROM user_blocks WHERE blocker_id = :blocker AND blocked_id = :blocked')
    ->execute(['blocker' => $user['id'], 'blocked' => $otherUserId]);
$pdo->prepare('DELETE FROM reports WHERE id = :id')->execute(['id' => $reportId]);
$pdo->prepare('DELETE FROM chats WHERE id = :id')->execute(['id' => $groupId]);
$pdo->prepare('DELETE FROM chats WHERE id = :id')->execute(['id' => $directChatId]);
$pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $otherUserId]);

$rotated = $auth->refresh($tokens['refresh_token']);
if (empty($rotated['access_token']) || empty($rotated['refresh_token'])) {
    throw new RuntimeException('Refresh did not issue rotated tokens.');
}
assertSameValue(
    null,
    $auth->authenticateAccessToken($tokens['access_token']),
    'Previous access token is invalid after refresh rotation'
);

$oldRefreshRejected = false;
try {
    $auth->refresh($tokens['refresh_token']);
} catch (UnexpectedValueException) {
    $oldRefreshRejected = true;
}
assertSameValue(true, $oldRefreshRejected, 'Previous refresh token cannot be reused');

$auth->logout($rotated['access_token']);
assertSameValue(
    null,
    $auth->authenticateAccessToken($rotated['access_token']),
    'Logged-out access token is rejected'
);
$revokedRefreshRejected = false;
try {
    $auth->refresh($rotated['refresh_token']);
} catch (UnexpectedValueException) {
    $revokedRefreshRejected = true;
}
assertSameValue(true, $revokedRefreshRejected, 'A logged-out refresh token cannot create a new session');

// A globally banned account must lose both access-token and refresh-token access.
// An expired ban remains non-blocking, matching the API's documented temporary-ban behavior.
// Age the consumed challenge so the production OTP resend cooldown does not make this
// deterministic integration test depend on wall-clock waiting.
$ageOtpCooldown = $pdo->prepare(
    'UPDATE otp_challenges SET created_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 61 SECOND)
     WHERE phone_hash = :phone_hash'
);
$ageOtpCooldown->execute(['phone_hash' => hash('sha256', $phone)]);
$auth->requestOtp($phone, '127.0.0.1');
$banTokens = $auth->verifyOtp($phone, '123456', 'android', 'CI ban regression device', null);
$applyBan = $pdo->prepare(
    'UPDATE users
     SET banned_at = UTC_TIMESTAMP(6),
         ban_expires_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 HOUR)
     WHERE id = :user'
);
$applyBan->execute(['user' => $user['id']]);
assertSameValue(
    null,
    $auth->authenticateAccessToken($banTokens['access_token']),
    'A currently banned account cannot use an access token'
);
$bannedRefreshRejected = false;
try {
    $auth->refresh($banTokens['refresh_token']);
} catch (UnexpectedValueException) {
    $bannedRefreshRejected = true;
}
assertSameValue(true, $bannedRefreshRejected, 'A currently banned account cannot refresh its session');

$expireBan = $pdo->prepare(
    'UPDATE users SET ban_expires_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE id = :user'
);
$expireBan->execute(['user' => $user['id']]);
assertSameValue(
    $user['id'],
    $auth->authenticateAccessToken($banTokens['access_token'])['id'] ?? null,
    'An expired temporary ban does not block an otherwise valid access token'
);
$clearBan = $pdo->prepare('UPDATE users SET banned_at = NULL, ban_expires_at = NULL WHERE id = :user');
$clearBan->execute(['user' => $user['id']]);

echo "Database migration and auth integration tests passed.\n";
