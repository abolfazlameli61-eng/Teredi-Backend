<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

function contractAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Backend feature contract failed: ' . $message);
    }
}

$classes = [
    App\Http\ExtrasController::class => ['savedChat', 'getDraft', 'saveDraft', 'deleteDraft', 'createPoll', 'getPoll', 'votePoll'],
    App\Http\MessagingController::class => [
        'listChats', 'createDirectChat', 'searchContacts', 'listMessages',
        'sendMessage', 'editMessage', 'deleteMessage', 'markDelivered',
        'markRead', 'pullSync', 'createReport', 'setUserBlock',
        'listContacts', 'addContact', 'removeContact',
    ],
    App\Http\ChannelController::class => [
        'create', 'details', 'update', 'join', 'leave', 'members', 'setAdmin',
        'transferOwnership', 'setMemberBan', 'createInvite', 'revokeInvite',
        'joinInvite', 'listPosts', 'publishPost', 'recordView', 'searchPublic',
    ],
    App\Http\GroupInviteController::class => ['create', 'revoke', 'join'],
    App\Http\GroupController::class => [
        'create', 'details', 'members', 'update', 'addMembers',
        'removeMember', 'setMemberRole', 'updatePermissions', 'leave', 'transferOwnership',
    ],
    App\Http\MessageReactionController::class => ['getReactions', 'set'],
    App\Http\MessagePinController::class => ['getPins', 'set'],
    App\Http\MessageDiscoveryController::class => ['forward', 'search'],
    App\Http\ChatSettingsController::class => ['update'],
    App\Http\MediaController::class => ['upload', 'serve'],
    App\Http\DeviceController::class => ['updatePushToken'],
    App\Http\AccountController::class => ['sessions', 'revokeSession', 'revokeOtherSessions', 'exportData', 'storageUsage', 'deleteAccount', 'getPrivacy', 'updatePrivacy', 'updatePresence', 'getPresence', 'setTyping', 'getTyping'],
    App\Http\ProfileController::class => ['getProfile', 'updateProfile', 'uploadAvatar'],
    App\Http\AdminController::class => [
        'session', 'overview', 'listUsers', 'setUserBan', 'setUserVerified',
        'listGroups', 'setGroupVerified', 'listReports', 'reviewReport', 'listAudit', 'listAdminRoles', 'setAdminRole',
    ],
];

foreach ($classes as $class => $methods) {
    contractAssert(class_exists($class), 'Controller loads: ' . $class);
    foreach ($methods as $method) {
        contractAssert(method_exists($class, $method), $class . ' exposes ' . $method);
    }
}

$routes = file_get_contents(dirname(__DIR__) . '/routes/api.php');
if ($routes === false) {
    throw new RuntimeException('Could not read API routes.');
}

$registeredRoutes = [];
preg_match_all('/\$router->(get|post)\(\'([^\']+)\'/i', $routes, $routeMatches, PREG_SET_ORDER);
foreach ($routeMatches as $routeMatch) {
    $routeKey = strtoupper($routeMatch[1]) . ' ' . $routeMatch[2];
    contractAssert(!isset($registeredRoutes[$routeKey]), 'Route is registered only once: ' . $routeKey);
    $registeredRoutes[$routeKey] = true;
}
contractAssert(!str_contains($routes, '\\n'), 'API routes contain no literal escaped newline sequences');

foreach ([
    "'/groups'", "'/groups/members'", "'/groups/update'",
    "'/groups/members/add'", "'/groups/members/remove'",
    "'/groups/members/role'", "'/groups/leave'",
    "'/account/sessions'", "'/account/sessions/revoke'", "'/account/sessions/revoke-others'", "'/account/privacy'", "'/presence'", "'/typing'",
    "'/groups/transfer-ownership'", "'/groups/permissions'", "'/groups/invites'", "'/groups/invites/revoke'", "'/groups/join'", "'/contacts'", "'/contacts/add'", "'/contacts/remove'", "'/chats/settings'", "'/media/upload'", "'/devices/push-token'",
    "'/chats/saved'", "'/drafts'", "'/drafts/delete'", "'/polls'", "'/polls/vote'", "'/account/export'", "'/account/storage'", "'/account/delete'", "'/channels/search'", "'/messages/delivered'", "'/messages/read'", "'/messages/reactions'", "'/messages/pins'", "'/messages/search'", "'/messages/forward'", "'/sync'",
    "'/admin/users/ban'", "'/admin/groups/verified'", "'/admin/roles'", "'/reports'",
] as $route) {
    contractAssert(str_contains($routes, $route), 'Route registered: ' . $route);
}

$migration = file_get_contents(dirname(__DIR__) . '/database/migrations/003_admin_moderation_foundation.sql');
contractAssert(is_string($migration) && str_contains($migration, 'CREATE TABLE reports'), 'Moderation schema migration exists');

$reactionMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/005_message_reactions.sql');
contractAssert(is_string($reactionMigration) && str_contains($reactionMigration, 'CREATE TABLE message_reactions'), 'Message reaction schema migration exists');
contractAssert(str_contains($reactionMigration, 'PRIMARY KEY (message_id, user_id, emoji)'), 'A user can add each supported reaction only once per message');

$forwardMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/007_message_forwarding.sql');
contractAssert(is_string($forwardMigration) && str_contains($forwardMigration, 'forwarded_from_message_id'), 'Message forwarding schema migration exists');

$pinMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/006_message_pins.sql');
contractAssert(is_string($pinMigration) && str_contains($pinMigration, 'CREATE TABLE chat_pins'), 'Message pin schema migration exists');

$groupPermissionMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/010_group_permissions.sql');
contractAssert(is_string($groupPermissionMigration) && str_contains($groupPermissionMigration, 'members_can_send_messages') && str_contains($groupPermissionMigration, 'members_can_send_media'), 'Group posting permission schema exists');
$messagingPermissionSource = file_get_contents(dirname(__DIR__) . '/app/Http/MessagingController.php');
contractAssert(is_string($messagingPermissionSource) && str_contains($messagingPermissionSource, 'GROUP_PERMISSION_DENIED') && str_contains($messagingPermissionSource, 'LOCK IN SHARE MODE'), 'Group posting permissions are enforced transactionally when sending messages');
$forwardPermissionSource = file_get_contents(dirname(__DIR__) . '/app/Http/MessageDiscoveryController.php');
contractAssert(is_string($forwardPermissionSource) && str_contains($forwardPermissionSource, 'GROUP_PERMISSION_DENIED') && str_contains($forwardPermissionSource, 'members_can_send_media'), 'Group posting permissions are also enforced for forwarded messages');

$connectivityMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/011_account_connectivity.sql');
contractAssert(is_string($connectivityMigration) && str_contains($connectivityMigration, 'CREATE TABLE user_privacy_settings') && str_contains($connectivityMigration, 'CREATE TABLE user_presence') && str_contains($connectivityMigration, 'CREATE TABLE chat_typing'), 'Account privacy, presence and typing schema exists');
$accountSource = file_get_contents(dirname(__DIR__) . '/app/Http/AccountController.php');
contractAssert(is_string($accountSource) && str_contains($accountSource, 'refresh_expires_at') && str_contains($accountSource, 'revokeOtherSessions'), 'Session management lists and revokes active sessions');
contractAssert(str_contains($accountSource, 'user_contacts') && !str_contains($accountSource, 'sharesChat') && str_contains($accountSource, 'blocked_pair'), 'Presence contacts visibility uses explicit contact relationships and hides blocked pairs');
contractAssert(str_contains($accountSource, 'expires_at') && str_contains($accountSource, 'FORBIDDEN'), 'Typing is access-scoped and expires automatically');
$contactsMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/013_user_contacts.sql');
contractAssert(is_string($contactsMigration) && str_contains($contactsMigration, 'CREATE TABLE user_contacts') && str_contains($contactsMigration, 'PRIMARY KEY (owner_id, contact_user_id)'), 'Explicit user contacts schema exists');
$messagingPrivacySource = file_get_contents(dirname(__DIR__) . '/app/Http/MessagingController.php');
contractAssert(is_string($messagingPrivacySource) && str_contains($messagingPrivacySource, 'CONTACT_BLOCKED') && str_contains($messagingPrivacySource, 'contact.added') && str_contains($messagingPrivacySource, 'contact.removed'), 'Contact management rejects blocked pairs and emits account sync events');
contractAssert(is_string($messagingPrivacySource) && str_contains($messagingPrivacySource, 'read_receipts_enabled'), 'Read receipt privacy preference is enforced by message read handling');

$mediaSource = file_get_contents(dirname(__DIR__) . '/app/Http/MediaController.php');
contractAssert(is_string($mediaSource) && str_contains($mediaSource, 'duration_ms') && str_contains($mediaSource, '3600000'), 'Voice uploads validate and persist duration metadata');
contractAssert(str_contains($mediaSource, 'cleanupOrphanMedia') && str_contains($mediaSource, 'INTERVAL 30 DAY') && str_contains($mediaSource, 'LIMIT 20'), 'Old unreferenced media cleanup is bounded and excludes active references');

contractAssert(str_contains($mediaSource, 'finfo(FILEINFO_MIME_TYPE)')
    && str_contains($mediaSource, 'is_uploaded_file')
    && str_contains($mediaSource, '10 * 1024 * 1024')
    && str_contains($mediaSource, '20 * 1024 * 1024')
    && str_contains($mediaSource, '25 * 1024 * 1024'),
    'Media uploads require genuine uploaded files, server-detected MIME types and bounded media-type sizes');
contractAssert(str_contains($mediaSource, '$path = $base ? realpath(')
    && str_contains($mediaSource, 'str_starts_with($path, $base . DIRECTORY_SEPARATOR)'),
    'Media downloads reject symlink and traversal paths outside the uploads root');
contractAssert(str_contains($mediaSource, 'private, no-store, max-age=0')
    && str_contains($mediaSource, 'public, max-age=3600'),
    'Private media is not cached while public avatars retain bounded caching');

$httpSecurityHeaders = file_get_contents(dirname(__DIR__) . '/public/index.php');
contractAssert(is_string($httpSecurityHeaders)
    && str_contains($httpSecurityHeaders, 'Strict-Transport-Security: max-age=31536000')
    && str_contains($httpSecurityHeaders, 'X-Content-Type-Options: nosniff')
    && str_contains($httpSecurityHeaders, 'X-Frame-Options: DENY'),
    'API responses include HSTS, content-type sniffing protection and frame denial');
contractAssert(is_string($httpSecurityHeaders)
    && str_contains($httpSecurityHeaders, 'in_array($origin, $allowedOrigins, true)')
    && !str_contains($httpSecurityHeaders, 'Access-Control-Allow-Origin: *'),
    'CORS reflects only exact configured origins and never uses a wildcard');


$authServiceSource = file_get_contents(dirname(__DIR__) . '/app/Services/AuthService.php');
contractAssert(is_string($authServiceSource)
    && str_contains($authServiceSource, 'OTP_LOCK_WAIT_SECONDS')
    && str_contains($authServiceSource, 'self::otpLockName($phoneHash)')
    && str_contains($authServiceSource, 'GET_LOCK(:lock_name')
    && str_contains($authServiceSource, 'RELEASE_LOCK(:lock_name'),
    'OTP request and verification share one phone-scoped advisory lock');
$requestOtpStart = is_string($authServiceSource) ? strpos($authServiceSource, 'public function requestOtp') : false;
$verifyOtpStart = is_string($authServiceSource) ? strpos($authServiceSource, 'public function verifyOtp') : false;
$requestOtpSource = is_int($requestOtpStart) && is_int($verifyOtpStart)
    ? substr($authServiceSource, $requestOtpStart, $verifyOtpStart - $requestOtpStart)
    : '';
contractAssert(is_string($requestOtpSource)
    && strpos($requestOtpSource, 'GET_LOCK') < strpos($requestOtpSource, '$this->smsProvider->sendOtp')
    && str_contains($requestOtpSource, 'finally')
    && !str_contains($requestOtpSource, 'FROM users'),
    'OTP request serializes provider sends and does not reveal account existence');
contractAssert(class_exists(\App\Services\AuthRateLimitUnavailableException::class)
    && str_contains($authServiceSource, 'Authentication rate-limit state could not be read after a successful write.')
    && str_contains($authServiceSource, 'throw new AuthRateLimitUnavailableException'),
    'Authentication rate limiting fails closed when persisted state cannot be read');

$providerSource = file_get_contents(dirname(__DIR__) . '/app/Services/MsgWaySmsProvider.php');
contractAssert(is_string($providerSource)
    && str_contains($providerSource, '$httpCode >= 400 && $httpCode < 500')
    && str_contains($providerSource, 'throw new MsgWayRejectedException($decoded)'),
    'Structured MsgWay HTTP 4xx invalid-code responses reach the OTP attempt classifier');

$requestValidationSource = file_get_contents(dirname(__DIR__) . '/app/Http/RequestValidationMiddleware.php');
contractAssert(is_string($requestValidationSource)
    && str_contains($requestValidationSource, "\$mediaType !== 'application/json'")
    && str_contains($requestValidationSource, 'strlen($rawBody) > $maxBytes'),
    'JSON request validation requires the exact application/json media type and enforces the raw-body size');

$adminSource = file_get_contents(dirname(__DIR__) . '/app/Http/AdminController.php');
contractAssert(is_string($adminSource) && str_contains($adminSource, 'LAST_SUPER_ADMIN_PROTECTED') && str_contains($adminSource, 'BANNED_ADMIN_TARGET') && str_contains($adminSource, 'GET_LOCK'), 'Admin role changes are serialized and protect the last super administrator');

$pushSource = file_get_contents(dirname(__DIR__) . '/app/Services/FcmPushService.php');
contractAssert(class_exists(App\Services\FcmPushService::class), 'Firebase push service loads');
contractAssert(is_string($pushSource) && str_contains($pushSource, 'firebase.messaging') && str_contains($pushSource, 'FCM_SERVICE_ACCOUNT_JSON_BASE64'), 'Firebase HTTP v1 delivery uses server-side service-account credentials');
contractAssert(str_contains($pushSource, 'muted_until') && str_contains($pushSource, 'You received a new message'), 'Push delivery respects muted chats and avoids exposing message content');

$inviteMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/009_group_invite_links.sql');
contractAssert(is_string($inviteMigration) && str_contains($inviteMigration, 'token_hash CHAR(64)') && str_contains($inviteMigration, 'max_uses'), 'Group invite links store token hashes and usage limits');
$inviteControllerSource = file_get_contents(dirname(__DIR__) . '/app/Http/GroupInviteController.php');
contractAssert(is_string($inviteControllerSource) && str_contains($inviteControllerSource, "hash('sha256',") && str_contains($inviteControllerSource, 'FOR UPDATE'), 'Group invite tokens are hashed and joins are transactionally locked');
contractAssert(str_contains($inviteControllerSource, "\$inviteId = bin2hex(random_bytes(16))") && str_contains($inviteControllerSource, "bindValue(':id', \$inviteId)") && str_contains($inviteControllerSource, "'invite_id' => \$inviteId"), 'Group invite response ID matches the persisted invite record ID');

$chatPreferencesMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/008_chat_preferences.sql');
contractAssert(is_string($chatPreferencesMigration) && str_contains($chatPreferencesMigration, 'ADD COLUMN archived_at') && str_contains($chatPreferencesMigration, 'ADD COLUMN pinned_at'), 'Per-user chat archive and pin schema migration exists');

$rateLimitMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/004_api_rate_limits.sql');
contractAssert(is_string($rateLimitMigration) && str_contains($rateLimitMigration, 'CREATE TABLE api_rate_limits'), 'API rate-limit storage migration exists');
contractAssert(class_exists(App\Core\RateLimiter::class), 'API rate limiter class loads');
$rateLimiterSource = file_get_contents(dirname(__DIR__) . '/app/Core/RateLimiter.php');
contractAssert(
    is_string($rateLimiterSource)
        && str_contains($rateLimiterSource, "'RATE_LIMITER_UNAVAILABLE'")
        && str_contains($rateLimiterSource, 'return false;'),
    'API requests fail closed when persistent rate-limit storage is unavailable'
);
contractAssert(
    str_contains($rateLimiterSource, 'Persistent rate-limit state could not be read after a successful write.')
        && str_contains($rateLimiterSource, 'throw new \\RuntimeException'),
    'A missing rate-limit row after an upsert is rejected instead of bypassing throttling'
);
contractAssert(
    str_contains($rateLimiterSource, 'str_starts_with($path, \'/channels\')')
        && str_contains($rateLimiterSource, "'channel-write', 30, 60"),
    'Channel write operations have a dedicated anti-spam rate limit'
);
contractAssert(
    str_contains($rateLimiterSource, "\$method === 'GET' && \$path === '/channels/search'")
        && str_contains($rateLimiterSource, "'channel-search', 30, 60"),
    'Public channel discovery has a dedicated search rate limit'
);

$entryPoint = file_get_contents(dirname(__DIR__) . '/public/index.php');
contractAssert(is_string($entryPoint) && str_contains($entryPoint, 'RateLimiter::enforce'), 'API entry point enforces rate limits');

$messagingSource = file_get_contents(dirname(__DIR__) . '/app/Http/MessagingController.php');
contractAssert(is_string($messagingSource) && str_contains($messagingSource, "'message.created'"), 'Message creation emits sync events');
$sendMethodPosition = strpos($messagingSource, 'public function sendMessage');
$sendResponsePosition = is_int($sendMethodPosition) ? strpos($messagingSource, 'Response::success([', $sendMethodPosition) : false;
$pushFlushPosition = is_int($sendMethodPosition) ? strpos($messagingSource, 'fastcgi_finish_request()', $sendMethodPosition) : false;
$pushDeliveryPosition = is_int($sendMethodPosition) ? strpos($messagingSource, 'notifyChatMessage(', $sendMethodPosition) : false;
contractAssert(
    is_int($sendResponsePosition) && is_int($pushFlushPosition) && is_int($pushDeliveryPosition)
        && $sendResponsePosition < $pushFlushPosition && $pushFlushPosition < $pushDeliveryPosition,
    'Committed message responses are flushed before optional FCM delivery when PHP-FPM supports it'
);
contractAssert(str_contains($messagingSource, 'SELECT user_id FROM chat_members WHERE chat_id = :chat'), 'Chat sync notifications include the acting account for multi-device sync');

$discoveryControllerSource = file_get_contents(dirname(__DIR__) . '/app/Http/MessageDiscoveryController.php');
contractAssert(is_string($discoveryControllerSource) && str_contains($discoveryControllerSource, 'LOCATE(:needle, m.body)'), 'Message search uses a literal substring query rather than wildcard matching');
contractAssert(str_contains($discoveryControllerSource, 'IDEMPOTENCY_CONFLICT'), 'Message forwarding enforces idempotent client message IDs');

$pinControllerSource = file_get_contents(dirname(__DIR__) . '/app/Http/MessagePinController.php');
contractAssert(is_string($pinControllerSource) && str_contains($pinControllerSource, "['owner', 'admin']"), 'Group pin actions require owner or admin role');

$composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);
contractAssert(is_array($composer), 'Composer configuration is valid JSON');
contractAssert(isset($composer['require']['ext-fileinfo']), 'Fileinfo extension is declared');
contractAssert(isset($composer['require']['ext-mbstring']), 'Mbstring extension is declared');


$channelMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/012_channels.sql');
contractAssert(is_string($channelMigration)
    && str_contains($channelMigration, 'CREATE TABLE channels')
    && str_contains($channelMigration, 'channel_admin_permissions')
    && str_contains($channelMigration, 'channel_invite_links')
    && str_contains($channelMigration, 'channel_post_views')
    && str_contains($channelMigration, 'channel_bans'), 'Channel schema supports visibility, admin permissions, invites and unique post views');
$channelController = file_get_contents(dirname(__DIR__) . '/app/Http/ChannelController.php');
contractAssert(is_string($channelController)
    && str_contains($channelController, 'CHANNEL_POST_FORBIDDEN')
    && str_contains($channelController, 'hash(\'sha256\', $token)')
    && str_contains($channelController, 'INSERT IGNORE INTO channel_post_views')
    && str_contains($channelController, 'IDEMPOTENCY_CONFLICT')
    && str_contains($channelController, 'function setMemberBan')
    && str_contains($channelController, 'function transferOwnership')
    && str_contains($channelController, 'function revokeInvite')
    && str_contains($channelController, 'CHANNEL_BANNED')
    && str_contains($channelController, 'isBanned'), 'Channel API enforces publishing access, hashed invites, unique views and idempotent posts');
contractAssert(is_string($channelController)
    && str_contains($channelController, 'function searchPublic')
    && str_contains($channelController, "ch.visibility = \\'public\\'")
    && str_contains($channelController, 'LOCATE(:needle_username, LOWER(ch.username))')
    && str_contains($channelController, 'next_before_id'), 'Public channel discovery is visibility-scoped, literal-search based and cursor-paginated');
$messagingControllerSource = file_get_contents(dirname(__DIR__) . '/app/Http/MessagingController.php');
contractAssert(is_string($messagingControllerSource)
    && str_contains($messagingControllerSource, "type'] === 'channel'")
    && str_contains($messagingControllerSource, "'channel'")
    && str_contains($messagingControllerSource, 'channel_admin_permissions')
    && str_contains($messagingControllerSource, "type'] !== 'channel'"), 'Generic messaging endpoints cannot bypass channel broadcast-only permissions or create per-subscriber receipts');
$productivityMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/014_productivity_and_polls.sql');
contractAssert(is_string($productivityMigration)
    && str_contains($productivityMigration, 'CREATE TABLE user_saved_chats')
    && str_contains($productivityMigration, 'CREATE TABLE chat_drafts')
    && str_contains($productivityMigration, 'CREATE TABLE polls')
    && str_contains($productivityMigration, 'CREATE TABLE poll_options')
    && str_contains($productivityMigration, 'CREATE TABLE poll_votes')
    && str_contains($productivityMigration, 'media_group_id'), 'Saved messages, drafts, albums and polls schema exists');
$extrasSource = file_get_contents(dirname(__DIR__) . '/app/Http/ExtrasController.php');
contractAssert(is_string($extrasSource)
    && str_contains($extrasSource, 'GET_LOCK')
    && str_contains($extrasSource, 'POLL_CLOSED')
    && str_contains($extrasSource, 'MULTIPLE_VOTES_NOT_ALLOWED')
    && str_contains($extrasSource, 'draft.updated')
    && str_contains($extrasSource, 'poll.updated')
    && str_contains($extrasSource, 'votersByOption')
    && str_contains($extrasSource, 'POLL_CLOSED'), 'Productivity endpoints serialize saved-chat creation and enforce poll voting and anonymity rules');
$messagingAlbumSource = file_get_contents(dirname(__DIR__) . '/app/Http/MessagingController.php');
contractAssert(is_string($messagingAlbumSource)
    && str_contains($messagingAlbumSource, 'media_group_id')
    && str_contains($messagingAlbumSource, 'IDEMPOTENCY_CONFLICT')
    && str_contains($messagingAlbumSource, 'ALBUM_LIMIT_REACHED')
    && str_contains($messagingAlbumSource, 'GET_LOCK'), 'Message API supports serialized, bounded and idempotent image album grouping');

$accountLifecycleMigration = file_get_contents(dirname(__DIR__) . '/database/migrations/015_account_lifecycle_and_quotas.sql');
contractAssert(is_string($accountLifecycleMigration)
    && str_contains($accountLifecycleMigration, 'deleted_at')
    && str_contains($accountLifecycleMigration, 'storage_quota_bytes')
    && str_contains($accountLifecycleMigration, 'CREATE TABLE user_rate_limits'), 'Account lifecycle, storage quota and account anti-spam schema exists');
$accountLifecycleSource = file_get_contents(dirname(__DIR__) . '/app/Http/AccountController.php');
contractAssert(is_string($accountLifecycleSource)
    && str_contains($accountLifecycleSource, 'function exportData')
    && str_contains($accountLifecycleSource, 'function storageUsage')
    && str_contains($accountLifecycleSource, 'function deleteAccount')
    && str_contains($accountLifecycleSource, 'Deleted Account')
    && str_contains($accountLifecycleSource, 'LAST_SUPER_ADMIN_PROTECTED'), 'Account export, storage usage and safe privacy-preserving deletion are implemented');
$mediaQuotaSource = file_get_contents(dirname(__DIR__) . '/app/Http/MediaController.php');
contractAssert(is_string($mediaQuotaSource)
    && str_contains($mediaQuotaSource, 'STORAGE_QUOTA_EXCEEDED')
    && str_contains($mediaQuotaSource, 'FOR UPDATE'), 'Media uploads enforce serialized per-account storage quotas');

$migrationRunnerSource = file_get_contents(dirname(__DIR__) . '/app/Services/MigrationRunner.php');
contractAssert(is_string($migrationRunnerSource)
    && str_contains($migrationRunnerSource, 'function prepare')
    && str_contains($migrationRunnerSource, 'function applyNext')
    && str_contains($migrationRunnerSource, 'GET_LOCK')
    && str_contains($migrationRunnerSource, 'schema_migration_runs')
    && str_contains($migrationRunnerSource, 'expectedMigration')
    && str_contains($migrationRunnerSource, 'hash_equals'), 'Browser migration runner serializes work, verifies checksums and blocks interrupted migrations');
$storageAccessRules = file_get_contents(dirname(__DIR__) . '/storage/.htaccess');
contractAssert(is_string($storageAccessRules) && str_contains($storageAccessRules, 'Require all denied'), 'Private storage and installer marker files deny direct web access');
$installerSource = file_get_contents(dirname(__DIR__) . '/public/installer.php');
contractAssert(is_string($installerSource)
    && str_contains($installerSource, 'MIGRATIONS_WEB_ENABLED')
    && str_contains($installerSource, 'MIGRATIONS_ALLOWED_DATABASE')
    && str_contains($installerSource, 'MIGRATIONS_WEB_KEY')
    && str_contains($installerSource, 'HTTP_ORIGIN')
    && str_contains($installerSource, 'session.use_strict_mode')
    && str_contains($installerSource, 'session_set_cookie_params')
    && str_contains($installerSource, 'backup_confirmed')
    && str_contains($installerSource, 'expected_migration')
    && str_contains($installerSource, 'confirm_database')
    && str_contains($installerSource, 'browser-migrations.completed')
    && str_contains($installerSource, 'browser-migrations.active'), 'Browser installer requires HTTPS, allowlisted database, temporary key, CSRF/session protection, backup confirmation and API maintenance mode');
$entryPointSource = file_get_contents(dirname(__DIR__) . '/public/index.php');
contractAssert(is_string($entryPointSource)
    && !str_contains($entryPointSource, '/staging/migrate')
    && !str_contains($entryPointSource, '/installer.php')
    && str_contains($entryPointSource, 'browser-migrations.active')
    && str_contains($entryPointSource, "Response::error('MAINTENANCE'"), 'API entry point stays separate from the installer and pauses requests during schema changes');
$apiRoutes = file_get_contents(dirname(__DIR__) . '/routes/api.php');
contractAssert(is_string($apiRoutes)
    && !str_contains($apiRoutes, '/staging/migrate')
    && !str_contains($apiRoutes, 'StagingMigrationController'), 'No migration route is registered in the public API');
contractAssert(!is_file(dirname(__DIR__) . '/bin/migrate.php')
    && !str_contains((string) file_get_contents(dirname(__DIR__) . '/composer.json'), '"migrate"'), 'CLI migration command is excluded from the release workflow');
contractAssert(str_contains($messagingControllerSource, 'if ($chatType !== \'channel\')'), 'Channel read cursor updates do not create per-subscriber read receipts');
$apiRoutes = file_get_contents(dirname(__DIR__) . '/routes/api.php');
contractAssert(is_string($apiRoutes) && str_contains($apiRoutes, "'/channels/posts'") && str_contains($apiRoutes, "'/channels/invites/join'")
    && str_contains($apiRoutes, "'/channels/transfer-ownership'")
    && str_contains($apiRoutes, "'/channels/members/ban'")
    && str_contains($apiRoutes, "'/admin/channels/verified'"), 'Channel lifecycle and post routes are registered');

$channelAccessSource = file_get_contents(dirname(__DIR__) . '/app/Http/ChannelController.php');
contractAssert(is_string($channelAccessSource)
    && preg_match('/public function createInvite\(\): void(.*?)public function revokeInvite\(\): void/s', $channelAccessSource, $createInviteMatch) === 1
    && str_contains($createInviteMatch[1], 'beginTransaction')
    && str_contains($createInviteMatch[1], "\$this->role(\$chatId, \$user['id'], true)")
    && str_contains($createInviteMatch[1], 'commit()'), 'Channel invite creation rechecks role and invite permission under a membership row lock');
contractAssert(preg_match('/public function revokeInvite\(\): void(.*?)public function joinInvite\(\): void/s', $channelAccessSource, $revokeInviteMatch) === 1
    && str_contains($revokeInviteMatch[1], 'beginTransaction')
    && str_contains($revokeInviteMatch[1], "\$this->role(\$chatId, \$user['id'], true)")
    && str_contains($revokeInviteMatch[1], 'commit()'), 'Channel invite revocation rechecks role and invite permission under a membership row lock');

$groupAccessSource = file_get_contents(dirname(__DIR__) . '/app/Http/GroupController.php');
contractAssert(is_string($groupAccessSource)
    && preg_match('/public function leave\(\): void(.*?)public function transferOwnership\(\): void/s', $groupAccessSource, $leaveGroupMatch) === 1
    && str_contains($leaveGroupMatch[1], 'chats WHERE id = :chat AND type = \'group\' FOR UPDATE')
    && str_contains($leaveGroupMatch[1], 'chat_members WHERE chat_id = :chat AND user_id = :user LIMIT 1 FOR UPDATE')
    && str_contains($leaveGroupMatch[1], "\$role === 'owner'"), 'Group leave rechecks current membership and owner role under row locks');


$adminAccessSource = file_get_contents(dirname(__DIR__) . '/app/Http/AdminController.php');
contractAssert(is_string($adminAccessSource)
    && preg_match('/public function setUserBan\\(\\): void(.*?)public function setUserVerified\\(\\): void/s', $adminAccessSource, $banMatch) === 1
    && str_contains($banMatch[1], 'FROM admin_roles')
    && str_contains($banMatch[1], 'FOR UPDATE')
    && str_contains($banMatch[1], 'SELECT id FROM users WHERE id = :id LIMIT 1 FOR UPDATE')
    && strpos($banMatch[1], 'beginTransaction') < strpos($banMatch[1], 'SELECT id FROM users')
    && strpos($banMatch[1], 'SELECT id FROM users') < strpos($banMatch[1], 'UPDATE users SET banned_at'),
    'User moderation revalidates the actor permission and target administrator status under row locks before mutation');

$mediaAccessSource = file_get_contents(dirname(__DIR__) . '/app/Services/MediaAccessPolicy.php');
contractAssert(is_string($mediaAccessSource)
    && preg_match('/public function canView\\(/s', $mediaAccessSource, $mediaPolicyMatch) === 1
    && str_contains($mediaAccessSource, 'deleted_at IS NULL')
    && str_contains($mediaAccessSource, 'cm.user_id IS NOT NULL')
    && str_contains($mediaAccessSource, 'ch.visibility')
    && str_contains($mediaAccessSource, 'return hash_equals($ownerId, $viewerId)')
    && str_contains($mediaAccessSource, "if (\$mediaType === 'avatar')"),
    'Media visibility policy restricts linked files to chat members/public channels and unlinked files to their owner');

$channelAccessSource = file_get_contents(dirname(__DIR__) . '/app/Http/ChannelController.php');
contractAssert(is_string($channelAccessSource)
    && preg_match('/public function joinInvite\\(\\): void(.*?)public function listPosts\\(\\): void/s', $channelAccessSource, $joinInviteMatch) === 1
    && str_contains($joinInviteMatch[1], "\$this->isBanned(\$chatId, \$user['id'])")
    && str_contains($joinInviteMatch[1], 'use_count < max_uses')
    && str_contains($joinInviteMatch[1], 'revoked_at IS NULL')
    && str_contains($joinInviteMatch[1], 'expires_at > UTC_TIMESTAMP'),
    'Channel invite redemption rejects banned users and invalid, revoked, expired or exhausted invitations');


$groupRoleSource = file_get_contents(dirname(__DIR__) . '/app/Http/GroupController.php');
contractAssert(is_string($groupRoleSource)
    && preg_match('/public function setMemberRole\\(\\): void(.*?)public function leave\\(\\): void/s', $groupRoleSource, $setGroupRoleMatch) === 1
    && str_contains($setGroupRoleMatch[1], "\$group['role'] !== 'owner'")
    && str_contains($setGroupRoleMatch[1], "['admin', 'member']")
    && str_contains($setGroupRoleMatch[1], "lockGroupRole(\$chatId, \$user['id'], ['owner'])")
    && str_contains($setGroupRoleMatch[1], 'FOR UPDATE'),
    'Only the current group owner can promote or demote a non-owner member, with the target row locked');

$channelRoleSource = file_get_contents(dirname(__DIR__) . '/app/Http/ChannelController.php');
contractAssert(is_string($channelRoleSource)
    && preg_match('/public function setAdmin\\(\\): void(.*?)public function transferOwnership\\(\\): void/s', $channelRoleSource, $setChannelAdminMatch) === 1
    && str_contains($setChannelAdminMatch[1], "role(\$chatId, \$user['id'], true) !== 'owner'")
    && str_contains($setChannelAdminMatch[1], '$targetId === $user[\'id\']')
    && str_contains($setChannelAdminMatch[1], 'FOR UPDATE')
    && str_contains($setChannelAdminMatch[1], "\$role === 'owner'"),
    'Only a channel owner can assign administrator roles; self-promotion and owner replacement are blocked');

$groupInviteSource = file_get_contents(dirname(__DIR__) . '/app/Http/GroupInviteController.php');
contractAssert(is_string($groupInviteSource)
    && preg_match('/public function join\\(\\): void(.*?)private function lockManager/s', $groupInviteSource, $groupJoinMatch) === 1
    && str_contains($groupJoinMatch[1], "hash('sha256', \$token)")
    && str_contains($groupJoinMatch[1], 'LIMIT 1 FOR UPDATE')
    && str_contains($groupJoinMatch[1], 'use_count < max_uses')
    && str_contains($groupJoinMatch[1], 'rowCount() !== 1'),
    'Group invite redemption locks the hashed invite and atomically consumes a remaining use');

$authServiceSource = file_get_contents(dirname(__DIR__) . '/app/Services/AuthService.php');
contractAssert(is_string($authServiceSource)
    && preg_match('/public function refresh\\(string \\$refreshToken\\): array(.*?)public function authenticateAccessToken/s', $authServiceSource, $refreshSessionMatch) === 1
    && str_contains($refreshSessionMatch[1], 's.revoked_at IS NULL')
    && str_contains($refreshSessionMatch[1], 'u.deleted_at IS NULL')
    && str_contains($refreshSessionMatch[1], 'u.banned_at IS NULL'),
    'Refresh-token rotation rejects revoked sessions, deleted accounts and currently banned accounts');
contractAssert(preg_match('/public function authenticateAccessToken\\(string \\$accessToken\\): \\?array(.*?)public function updateFcmToken/s', $authServiceSource, $accessSessionMatch) === 1
    && str_contains($accessSessionMatch[1], 's.revoked_at IS NULL')
    && str_contains($accessSessionMatch[1], 'u.deleted_at IS NULL')
    && str_contains($accessSessionMatch[1], 'u.banned_at IS NULL'),
    'Access-token authentication rejects revoked sessions, deleted accounts and currently banned accounts');


$messagingAccessSource = file_get_contents(dirname(__DIR__) . '/app/Http/MessagingController.php');
contractAssert(is_string($messagingAccessSource)
    && preg_match('/public function editMessage\\(\\): void(.*?)public function deleteMessage\\(\\): void/s', $messagingAccessSource, $editAccessMatch) === 1
    && str_contains($editAccessMatch[1], 'cm.user_id = :user')
    && str_contains($editAccessMatch[1], "\$row['sender_id']")
    && preg_match('/public function deleteMessage\\(\\): void(.*?)public function markDelivered\\(\\): void/s', $messagingAccessSource, $deleteAccessMatch) === 1
    && str_contains($deleteAccessMatch[1], 'cm.user_id = :user')
    && str_contains($deleteAccessMatch[1], "\$row['sender_id']"),
    'Message edit and delete require current chat membership and sender/authorized channel role');
contractAssert(is_string($messagingAccessSource)
    && preg_match('/public function markDelivered\\(\\): void(.*?)public function markRead\\(\\): void/s', $messagingAccessSource, $deliveryAccessMatch) === 1
    && str_contains($deliveryAccessMatch[1], "\$this->isMember(\$chatId, \$user['id'])")
    && str_contains($deliveryAccessMatch[1], 'hash_equals')
    && preg_match('/public function markRead\\(\\): void(.*?)public function pullSync\\(\\): void/s', $messagingAccessSource, $readAccessMatch) === 1
    && str_contains($readAccessMatch[1], "\$this->isMember(\$chatId, \$user['id'])"),
    'Delivery and read receipts are scoped to a current chat member and cannot mark own/out-of-chat messages');
contractAssert(is_string($messagingAccessSource)
    && str_contains($messagingAccessSource, 'WHERE uc.owner_id = :owner')
    && str_contains($messagingAccessSource, 'DELETE FROM user_contacts WHERE owner_id = :owner AND contact_user_id = :contact')
    && str_contains($messagingAccessSource, 'INSERT IGNORE INTO user_contacts (owner_id, contact_user_id, created_at)'),
    'Contact management queries are scoped to the authenticated contact-list owner');

$extrasAccessSource = file_get_contents(dirname(__DIR__) . '/app/Http/ExtrasController.php');
contractAssert(is_string($extrasAccessSource)
    && preg_match('/public function getDraft\\(\\): void(.*?)public function saveDraft\\(\\): void/s', $extrasAccessSource, $draftReadMatch) === 1
    && str_contains($draftReadMatch[1], '$this->isMember')
    && str_contains($draftReadMatch[1], 'WHERE user_id = :user AND chat_id = :chat')
    && preg_match('/public function saveDraft\\(\\): void(.*?)public function deleteDraft\\(\\): void/s', $extrasAccessSource, $draftWriteMatch) === 1
    && str_contains($draftWriteMatch[1], '$this->isMember')
    && preg_match('/public function getPoll\\(\\): void(.*?)public function votePoll\\(\\): void/s', $extrasAccessSource, $pollReadMatch) === 1
    && str_contains($pollReadMatch[1], 'cm.user_id = :user')
    && preg_match('/public function votePoll\\(\\): void(.*?)private function pollPayload/s', $extrasAccessSource, $pollVoteMatch) === 1
    && str_contains($pollVoteMatch[1], 'cm.user_id = :user'),
    'Draft and poll reads/writes require the caller own draft scope and current parent-chat membership');

$accountAccessSource = file_get_contents(dirname(__DIR__) . '/app/Http/AccountController.php');
contractAssert(is_string($accountAccessSource)
    && str_contains($accountAccessSource, 'WHERE s.user_id = :user')
    && str_contains($accountAccessSource, 'WHERE id = :id AND user_id = :user')
    && str_contains($accountAccessSource, 'WHERE user_id = :user AND id <> :current'),
    'Session listing and revocation are constrained to the authenticated account');
contractAssert(is_string($accountAccessSource)
    && str_contains($accountAccessSource, 'online_visibility')
    && str_contains($accountAccessSource, 'last_seen_visibility')
    && str_contains($accountAccessSource, 'blocked_pair')
    && str_contains($accountAccessSource, '$canSeeOnline')
    && str_contains($accountAccessSource, '$canSeeLast'),
    'Presence responses enforce target privacy and block relationships');

$adminAccessContract = file_get_contents(dirname(__DIR__) . '/app/Http/AdminController.php');
contractAssert(is_string($adminAccessContract)
    && str_contains($adminAccessContract, 'private function requireAdmin')
    && str_contains($adminAccessContract, 'if (!in_array($permission, $permissions, true))')
    && str_contains($adminAccessContract, "Response::error('ADMIN_FORBIDDEN'"),
    'Admin endpoints deny authenticated users without the required current admin permission');

$mediaRouteAccessSource = file_get_contents(dirname(__DIR__) . '/app/Http/MediaController.php');
contractAssert(is_string($mediaRouteAccessSource)
    && str_contains($mediaRouteAccessSource, 'new MediaAccessPolicy($this->pdo)')
    && str_contains($mediaRouteAccessSource, '->canView(')
    && str_contains($mediaRouteAccessSource, 'MEDIA_NOT_FOUND'),
    'Media download route applies the centralized visibility policy before reading stored files');

echo "Backend feature contract tests passed.\n";
