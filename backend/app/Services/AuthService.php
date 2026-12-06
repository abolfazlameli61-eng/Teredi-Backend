<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use PDO;
use RuntimeException;
use InvalidArgumentException;
use OverflowException;
use UnexpectedValueException;

final class AuthService
{
    private const ACCESS_TTL_SECONDS = 900;
    private const REFRESH_TTL_SECONDS = 2592000;
    private const OTP_MAX_ATTEMPTS = 5;
    private const OTP_LOCK_WAIT_SECONDS = 2;

    public function __construct(
        private readonly PDO $pdo,
        private readonly MsgWaySmsProvider $smsProvider
    ) {
    }

    public function requestOtp(string $rawPhone, string $ipAddress): void
    {
        $phone = self::normalizePhone($rawPhone);
        $phoneHash = hash('sha256', $phone);
        $ipHash = hash('sha256', $ipAddress !== '' ? $ipAddress : 'unknown');
        $lockName = self::otpLockName($phoneHash);

        // Serialize OTP requests and verification for the same phone number.
        // Without this lock, simultaneous requests can both pass the cooldown
        // query before either one inserts a challenge.
        try {
            $lock = $this->pdo->prepare(
                'SELECT GET_LOCK(:lock_name, ' . self::OTP_LOCK_WAIT_SECONDS . ')'
            );
            $lock->execute(['lock_name' => $lockName]);
            $acquired = $lock->fetchColumn();
        } catch (\Throwable $exception) {
            throw new AuthRateLimitUnavailableException(
                'OTP coordination storage is temporarily unavailable.',
                0,
                $exception
            );
        }
        if ($acquired === false || $acquired === null) {
            throw new AuthRateLimitUnavailableException('OTP coordination storage is temporarily unavailable.');
        }
        if ((int) $acquired !== 1) {
            throw new OverflowException('Another OTP operation is in progress. Please retry shortly.');
        }

        try {
            $this->hitRateLimit('phone:' . $phoneHash, 5, 900);
            $this->hitRateLimit('ip:' . $ipHash, 20, 900);

            // Opportunistic cleanup runs only after the request passes rate limiting.
            $this->pdo->exec('DELETE FROM otp_challenges WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 DAY)');
            $this->pdo->exec('DELETE FROM auth_rate_limits WHERE updated_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 7 DAY)');

            $cooldown = $this->pdo->prepare(
                'SELECT id FROM otp_challenges
                 WHERE phone_hash = :phone_hash
                   AND created_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 60 SECOND)
                 LIMIT 1'
            );
            $cooldown->execute(['phone_hash' => $phoneHash]);
            if ($cooldown->fetchColumn() !== false) {
                throw new OverflowException('Please wait before requesting another code.');
            }

            $reference = $this->smsProvider->sendOtp($phone);
            $challengeId = bin2hex(random_bytes(16));
            $expiresIn = max(60, min(
                (int) (Env::get('MSGWAY_OTP_EXPIRES_SECONDS', '180') ?? '180'),
                600
            ));

            $insert = $this->pdo->prepare(
                'INSERT INTO otp_challenges
                    (id, phone, phone_hash, provider_reference, ip_hash, attempts, expires_at, created_at)
                 VALUES
                    (:id, :phone, :phone_hash, :reference, :ip_hash, 0,
                     DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :expires SECOND), UTC_TIMESTAMP(6))'
            );
            $insert->bindValue(':id', $challengeId);
            $insert->bindValue(':phone', $phone);
            $insert->bindValue(':phone_hash', $phoneHash);
            $insert->bindValue(':reference', $reference);
            $insert->bindValue(':ip_hash', $ipHash);
            $insert->bindValue(':expires', $expiresIn, PDO::PARAM_INT);
            $insert->execute();
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }
    }

    public function verifyOtp(
        string $rawPhone,
        string $code,
        string $platform,
        ?string $deviceName,
        ?string $fcmToken
    ): array {
        $phone = self::normalizePhone($rawPhone);
        if (!preg_match('/^[0-9]{4,8}$/', $code)) {
            throw new InvalidArgumentException('Invalid verification code.');
        }

        if (!in_array($platform, ['android', 'ios', 'web'], true)) {
            $platform = 'android';
        }

        $phoneHash = hash('sha256', $phone);
        $lockName = self::otpLockName($phoneHash);
        $lock = $this->pdo->prepare(
            'SELECT GET_LOCK(:lock_name, ' . self::OTP_LOCK_WAIT_SECONDS . ')'
        );
        $lock->execute(['lock_name' => $lockName]);
        $acquired = $lock->fetchColumn();
        if ($acquired === false || $acquired === null) {
            throw new RuntimeException('OTP coordination storage is temporarily unavailable.');
        }
        if ((int) $acquired !== 1) {
            throw new OverflowException('Verification is already in progress.');
        }

        try {
            $query = $this->pdo->prepare(
                'SELECT id, attempts
                 FROM otp_challenges
                 WHERE phone_hash = :phone_hash
                   AND consumed_at IS NULL
                   AND expires_at > UTC_TIMESTAMP(6)
                 ORDER BY created_at DESC
                 LIMIT 1'
            );
            $query->execute(['phone_hash' => $phoneHash]);
            $challenge = $query->fetch(PDO::FETCH_ASSOC);

            if (!$challenge || (int) $challenge['attempts'] >= self::OTP_MAX_ATTEMPTS) {
                throw new UnexpectedValueException('The code is invalid or expired.');
            }

            if (!$this->smsProvider->verifyOtp($phone, $code)) {
                $attempt = $this->pdo->prepare(
                    'UPDATE otp_challenges SET attempts = attempts + 1
                     WHERE id = :id AND consumed_at IS NULL AND attempts < :max_attempts'
                );
                $attempt->bindValue(':id', $challenge['id']);
                $attempt->bindValue(':max_attempts', self::OTP_MAX_ATTEMPTS, PDO::PARAM_INT);
                $attempt->execute();

                throw new UnexpectedValueException('The code is invalid or expired.');
            }

            return $this->createSession(
                $phone,
                $platform,
                $deviceName,
                $fcmToken,
                (string) $challenge['id']
            );
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }
    }

    public function refresh(string $refreshToken): array
    {
        if ($refreshToken === '' || strlen($refreshToken) > 256) {
            throw new UnexpectedValueException('Invalid session.');
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT s.id AS session_id, s.user_id, u.id AS id, u.username, u.display_name, u.phone
                 FROM user_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 WHERE s.refresh_token_hash = :token_hash
                   AND s.revoked_at IS NULL
                   AND s.refresh_expires_at > UTC_TIMESTAMP(6)
                   AND u.deleted_at IS NULL
                   AND (u.banned_at IS NULL OR (u.ban_expires_at IS NOT NULL AND u.ban_expires_at <= UTC_TIMESTAMP(6)))
                 LIMIT 1 FOR UPDATE'
            );
            $query->execute(['token_hash' => hash('sha256', $refreshToken)]);
            $session = $query->fetch(PDO::FETCH_ASSOC);
            if (!$session) {
                throw new UnexpectedValueException('Invalid session.');
            }

            $tokens = self::generateTokens();
            $update = $this->pdo->prepare(
                'UPDATE user_sessions
                 SET access_token_hash = :access_hash,
                     refresh_token_hash = :refresh_hash,
                     access_expires_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :access_ttl SECOND),
                     refresh_expires_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :refresh_ttl SECOND),
                     last_used_at = UTC_TIMESTAMP(6)
                 WHERE id = :session_id AND revoked_at IS NULL'
            );
            $update->bindValue(':access_hash', hash('sha256', $tokens['access_token']));
            $update->bindValue(':refresh_hash', hash('sha256', $tokens['refresh_token']));
            $update->bindValue(':access_ttl', self::ACCESS_TTL_SECONDS, PDO::PARAM_INT);
            $update->bindValue(':refresh_ttl', self::REFRESH_TTL_SECONDS, PDO::PARAM_INT);
            $update->bindValue(':session_id', $session['session_id']);
            $update->execute();

            $this->pdo->commit();
            return $this->tokenResponse($tokens, $session);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function authenticateAccessToken(string $accessToken): ?array
    {
        if ($accessToken === '' || strlen($accessToken) > 256) {
            return null;
        }

        $query = $this->pdo->prepare(
            'SELECT u.id, u.username, u.display_name, u.phone
             FROM user_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.access_token_hash = :token_hash
               AND s.revoked_at IS NULL
               AND s.access_expires_at > UTC_TIMESTAMP(6)
               AND u.deleted_at IS NULL
               AND (u.banned_at IS NULL OR (u.ban_expires_at IS NOT NULL AND u.ban_expires_at <= UTC_TIMESTAMP(6)))
             LIMIT 1'
        );
        $query->execute(['token_hash' => hash('sha256', $accessToken)]);
        $user = $query->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }

        $touch = $this->pdo->prepare(
            'UPDATE user_sessions SET last_used_at = UTC_TIMESTAMP(6)
             WHERE access_token_hash = :token_hash AND revoked_at IS NULL'
        );
        $touch->execute(['token_hash' => hash('sha256', $accessToken)]);
        return $user;
    }

    public function updateFcmToken(string $accessToken, ?string $fcmToken): void
    {
        if ($accessToken === '' || strlen($accessToken) > 256) {
            throw new UnexpectedValueException('Invalid session.');
        }
        if ($fcmToken !== null) {
            $fcmToken = trim($fcmToken);
            if ($fcmToken === '' || strlen($fcmToken) > 512 || preg_match('/[\x00-\x20\x7F]/', $fcmToken)) {
                throw new InvalidArgumentException('A valid FCM token is required.');
            }
        }

        $this->pdo->beginTransaction();
        try {
            $sessionQuery = $this->pdo->prepare(
                'SELECT s.device_id, s.user_id
                 FROM user_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 WHERE s.access_token_hash = :token_hash
                   AND s.revoked_at IS NULL
                   AND s.access_expires_at > UTC_TIMESTAMP(6)
                   AND (u.banned_at IS NULL OR (u.ban_expires_at IS NOT NULL AND u.ban_expires_at <= UTC_TIMESTAMP(6)))
                 LIMIT 1 FOR UPDATE'
            );
            $sessionQuery->execute(['token_hash' => hash('sha256', $accessToken)]);
            $session = $sessionQuery->fetch(PDO::FETCH_ASSOC);
            if (!$session || !$session['device_id']) {
                throw new UnexpectedValueException('Invalid session.');
            }

            $deviceId = (string) $session['device_id'];
            $userId = (string) $session['user_id'];
            if ($fcmToken !== null) {
                $existing = $this->pdo->prepare(
                    'SELECT id, user_id FROM user_devices WHERE fcm_token = :token LIMIT 1 FOR UPDATE'
                );
                $existing->execute(['token' => $fcmToken]);
                $existingDevice = $existing->fetch(PDO::FETCH_ASSOC);
                if ($existingDevice && !hash_equals((string) $existingDevice['user_id'], $userId)) {
                    throw new DeviceTokenConflictException('FCM token is already assigned to another account.');
                }
                if ($existingDevice && !hash_equals((string) $existingDevice['id'], $deviceId)) {
                    $clearOld = $this->pdo->prepare('UPDATE user_devices SET fcm_token = NULL WHERE id = :id');
                    $clearOld->execute(['id' => $existingDevice['id']]);
                }
            }

            $update = $this->pdo->prepare(
                'UPDATE user_devices
                 SET fcm_token = :token, last_seen_at = UTC_TIMESTAMP(6)
                 WHERE id = :device AND user_id = :user'
            );
            $update->execute(['token' => $fcmToken, 'device' => $deviceId, 'user' => $userId]);
            if ($update->rowCount() === 0) {
                $check = $this->pdo->prepare('SELECT id FROM user_devices WHERE id = :device AND user_id = :user');
                $check->execute(['device' => $deviceId, 'user' => $userId]);
                if (!$check->fetchColumn()) {
                    throw new UnexpectedValueException('Device session is no longer available.');
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function logout(string $accessToken): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE user_sessions
             SET revoked_at = UTC_TIMESTAMP(6)
             WHERE access_token_hash = :token_hash AND revoked_at IS NULL'
        );
        $statement->execute(['token_hash' => hash('sha256', $accessToken)]);
    }

    private function createSession(
        string $phone,
        string $platform,
        ?string $deviceName,
        ?string $fcmToken,
        string $challengeId
    ): array {
        $this->pdo->beginTransaction();
        try {
            $lookup = $this->pdo->prepare(
                'SELECT id, username, display_name, phone, banned_at, ban_expires_at,
                        CASE WHEN banned_at IS NOT NULL
                              AND (ban_expires_at IS NULL OR ban_expires_at > UTC_TIMESTAMP(6))
                             THEN 1 ELSE 0 END AS is_currently_banned
                 FROM users WHERE phone = :phone LIMIT 1 FOR UPDATE'
            );
            $lookup->execute(['phone' => $phone]);
            $user = $lookup->fetch(PDO::FETCH_ASSOC);
            if ($user && (int) ($user['is_currently_banned'] ?? 0) === 1) {
                throw new AccountBannedException('This account is currently suspended.');
            }

            if (!$user) {
                $userId = bin2hex(random_bytes(16));
                $username = 'user_' . bin2hex(random_bytes(6));
                $create = $this->pdo->prepare(
                    'INSERT INTO users
                        (id, username, display_name, phone, phone_verified_at, password_hash, bio, created_at, updated_at)
                     VALUES
                        (:id, :username, :display_name, :phone, UTC_TIMESTAMP(6), NULL, \'\',
                         UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
                );
                $create->execute([
                    'id' => $userId,
                    'username' => $username,
                    'display_name' => 'Teredi User',
                    'phone' => $phone,
                ]);
                $user = [
                    'id' => $userId,
                    'username' => $username,
                    'display_name' => 'Teredi User',
                    'phone' => $phone,
                ];
            } else {
                $verified = $this->pdo->prepare(
                    'UPDATE users SET phone_verified_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6)
                     WHERE id = :id'
                );
                $verified->execute(['id' => $user['id']]);
            }

            $deviceId = bin2hex(random_bytes(16));
            if ($fcmToken !== null && $fcmToken !== '') {
                $findDevice = $this->pdo->prepare(
                    'SELECT id, user_id FROM user_devices WHERE fcm_token = :fcm_token LIMIT 1 FOR UPDATE'
                );
                $findDevice->execute(['fcm_token' => $fcmToken]);
                $existingDevice = $findDevice->fetch(PDO::FETCH_ASSOC);

                if ($existingDevice) {
                    if (!hash_equals((string) $existingDevice['user_id'], (string) $user['id'])) {
                        throw new DeviceTokenConflictException('FCM token is already assigned to another account.');
                    }

                    $deviceId = (string) $existingDevice['id'];
                    $updateDevice = $this->pdo->prepare(
                        'UPDATE user_devices
                         SET platform = :platform, device_name = :device_name, last_seen_at = UTC_TIMESTAMP(6)
                         WHERE id = :id AND user_id = :user_id'
                    );
                    $updateDevice->execute([
                        'platform' => $platform,
                        'device_name' => $deviceName,
                        'id' => $deviceId,
                        'user_id' => $user['id'],
                    ]);
                } else {
                    $device = $this->pdo->prepare(
                        'INSERT INTO user_devices (id, user_id, platform, device_name, fcm_token, created_at, last_seen_at)
                         VALUES (:id, :user_id, :platform, :device_name, :fcm_token, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
                    );
                    $device->execute([
                        'id' => $deviceId,
                        'user_id' => $user['id'],
                        'platform' => $platform,
                        'device_name' => $deviceName,
                        'fcm_token' => $fcmToken,
                    ]);
                }
            } else {
                $device = $this->pdo->prepare(
                    'INSERT INTO user_devices (id, user_id, platform, device_name, created_at, last_seen_at)
                     VALUES (:id, :user_id, :platform, :device_name, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
                );
                $device->execute([
                    'id' => $deviceId,
                    'user_id' => $user['id'],
                    'platform' => $platform,
                    'device_name' => $deviceName,
                ]);
            }

            $tokens = self::generateTokens();
            $sessionId = bin2hex(random_bytes(16));
            $session = $this->pdo->prepare(
                'INSERT INTO user_sessions
                    (id, user_id, device_id, access_token_hash, refresh_token_hash,
                     access_expires_at, refresh_expires_at, created_at, last_used_at)
                 VALUES
                    (:id, :user_id, :device_id, :access_hash, :refresh_hash,
                     DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :access_ttl SECOND),
                     DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :refresh_ttl SECOND),
                     UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
            );
            $session->bindValue(':id', $sessionId);
            $session->bindValue(':user_id', $user['id']);
            $session->bindValue(':device_id', $deviceId);
            $session->bindValue(':access_hash', hash('sha256', $tokens['access_token']));
            $session->bindValue(':refresh_hash', hash('sha256', $tokens['refresh_token']));
            $session->bindValue(':access_ttl', self::ACCESS_TTL_SECONDS, PDO::PARAM_INT);
            $session->bindValue(':refresh_ttl', self::REFRESH_TTL_SECONDS, PDO::PARAM_INT);
            $session->execute();

            // Consume the OTP in the same transaction as account/session creation.
            // If session creation fails, the challenge remains usable for a retry.
            $consume = $this->pdo->prepare(
                'UPDATE otp_challenges SET consumed_at = UTC_TIMESTAMP(6)
                 WHERE id = :id AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP(6)'
            );
            $consume->execute(['id' => $challengeId]);
            if ($consume->rowCount() !== 1) {
                throw new UnexpectedValueException('The code has expired or has already been used.');
            }

            $this->insertSystemMessage(
                (string) $user['id'],
                'New sign-in to your Teredi account from ' . (($deviceName !== null && $deviceName !== '') ? $deviceName : $platform) . '.'
            );

            $this->pdo->commit();
            return $this->tokenResponse($tokens, $user);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function insertSystemMessage(string $userId, string $text): void
    {
        $find = $this->pdo->prepare(
            "SELECT c.id FROM chats c
             INNER JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = :user_id
             WHERE c.type = 'system' LIMIT 1"
        );
        $find->execute(['user_id' => $userId]);
        $chatId = $find->fetchColumn();
        if (!$chatId) {
            $chatId = bin2hex(random_bytes(16));
            $create = $this->pdo->prepare(
                "INSERT INTO chats (id, type, title, created_by, created_at, updated_at)
                 VALUES (:id, 'system', 'Teredi', :user_id, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            );
            $create->execute(['id' => $chatId, 'user_id' => $userId]);
            $member = $this->pdo->prepare(
                "INSERT INTO chat_members (chat_id, user_id, role, joined_at)
                 VALUES (:chat_id, :user_id, 'owner', UTC_TIMESTAMP(6))"
            );
            $member->execute(['chat_id' => $chatId, 'user_id' => $userId]);
        }
        $messageId = bin2hex(random_bytes(16));
        $message = $this->pdo->prepare(
            "INSERT INTO messages (id, chat_id, sender_id, client_message_id, message_type, body, created_at)
             VALUES (:id, :chat_id, :sender_id, :client_id, 'system', :body, UTC_TIMESTAMP(6))"
        );
        $message->execute([
            'id' => $messageId, 'chat_id' => $chatId, 'sender_id' => $userId,
            'client_id' => bin2hex(random_bytes(16)), 'body' => $text,
        ]);
        $touchChat = $this->pdo->prepare('UPDATE chats SET updated_at = UTC_TIMESTAMP(6) WHERE id = :chat');
        $touchChat->execute(['chat' => $chatId]);
        $event = $this->pdo->prepare(
            "INSERT INTO sync_events (event_id, user_id, event_type, entity_id, payload_json, created_at)
             VALUES (:event_id, :user_id, 'message.created', :message_id, :payload, UTC_TIMESTAMP(6))"
        );
        $event->execute([
            'event_id' => bin2hex(random_bytes(16)), 'user_id' => $userId,
            'message_id' => $messageId,
            'payload' => json_encode(['chat_id' => $chatId, 'message_id' => $messageId], JSON_THROW_ON_ERROR),
        ]);
    }

    private static function otpLockName(string $phoneHash): string
    {
        // MySQL named lock identifiers are limited to 64 characters.
        return 'teredi_otp_' . substr($phoneHash, 0, 40);
    }

    private function hitRateLimit(string $subject, int $limit, int $windowSeconds): void
    {
        $bucketHash = hash('sha256', $subject);
        $upsert = $this->pdo->prepare(
            'INSERT INTO auth_rate_limits (bucket_hash, hit_count, window_started_at, updated_at)
             VALUES (:bucket_hash, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
             ON DUPLICATE KEY UPDATE
                hit_count = IF(window_started_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL '
                . $windowSeconds . ' SECOND), 1, hit_count + 1),
                window_started_at = IF(window_started_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL '
                . $windowSeconds . ' SECOND), UTC_TIMESTAMP(6), window_started_at),
                updated_at = UTC_TIMESTAMP(6)'
        );
        try {
            $upsert->execute(['bucket_hash' => $bucketHash]);

            $read = $this->pdo->prepare(
                'SELECT hit_count FROM auth_rate_limits WHERE bucket_hash = :bucket_hash'
            );
            $read->execute(['bucket_hash' => $bucketHash]);
            $hitCount = $read->fetchColumn();
            if ($hitCount === false) {
                throw new \RuntimeException('Authentication rate-limit state could not be read after a successful write.');
            }
        } catch (\Throwable $exception) {
            throw new AuthRateLimitUnavailableException(
                'Authentication rate limiting is temporarily unavailable.',
                0,
                $exception
            );
        }

        if ((int) $hitCount > $limit) {
            throw new OverflowException('Too many requests. Please try again later.');
        }
    }

    private static function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[\s().-]+/', '', trim($phone)) ?? '';
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {
            throw new InvalidArgumentException('Phone number must use international format, for example +989121234567.');
        }
        return $phone;
    }

    private static function generateTokens(): array
    {
        return [
            'access_token' => self::base64UrlEncode(random_bytes(32)),
            'refresh_token' => self::base64UrlEncode(random_bytes(48)),
        ];
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function tokenResponse(array $tokens, array $user): array
    {
        return [
            'token_type' => 'Bearer',
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'expires_in' => self::ACCESS_TTL_SECONDS,
            'refresh_expires_in' => self::REFRESH_TTL_SECONDS,
            'user' => [
                'id' => $user['id'],
                'username' => $user['username'],
                'display_name' => $user['display_name'],
                'phone' => $user['phone'],
            ],
        ];
    }
}
