<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use PDO;
use RuntimeException;

final class FcmPushService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function notifyChatMessage(string $chatId, string $senderId, string $messageId, string $messageType): void
    {
        $raw = Env::get('FCM_SERVICE_ACCOUNT_JSON_BASE64');
        if (!is_string($raw) || trim($raw) === '') return;

        $query = $this->pdo->prepare(
            'SELECT DISTINCT d.id AS device_id, d.fcm_token
             FROM chat_members cm
             INNER JOIN user_devices d ON d.user_id = cm.user_id
             INNER JOIN user_sessions s ON s.device_id = d.id AND s.user_id = d.user_id
             WHERE s.revoked_at IS NULL AND s.refresh_expires_at > UTC_TIMESTAMP(6)
               AND cm.chat_id = :chat AND cm.user_id <> :sender
               AND d.fcm_token IS NOT NULL AND d.fcm_token <> \'\'
               AND (cm.muted_until IS NULL OR cm.muted_until <= UTC_TIMESTAMP(6))
             LIMIT 50'
        );
        $query->execute(['chat' => $chatId, 'sender' => $senderId]);
        $tokens = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!$tokens) return;

        try {
            $credentials = json_decode(base64_decode($raw, true) ?: '', true, 32, JSON_THROW_ON_ERROR);
            $projectId = (string) ($credentials['project_id'] ?? '');
            $clientEmail = (string) ($credentials['client_email'] ?? '');
            $privateKey = (string) ($credentials['private_key'] ?? '');
            if ($projectId === '' || $clientEmail === '' || $privateKey === '') {
                throw new RuntimeException('FCM service account configuration is incomplete.');
            }

            $accessToken = $this->accessToken($clientEmail, $privateKey);
            $endpoint = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send';
            $bodyText = match ($messageType) {
                'image' => 'You received a photo',
                'voice' => 'You received a voice message',
                'file' => 'You received a file',
                default => 'You received a new message',
            };

            foreach ($tokens as $row) {
                $payload = [
                    'message' => [
                        'token' => (string) $row['fcm_token'],
                        'notification' => ['title' => 'Teredi', 'body' => $bodyText],
                        'data' => [
                            'type' => 'message',
                            'chat_id' => $chatId,
                            'message_id' => $messageId,
                            'message_type' => $messageType,
                        ],
                        'android' => ['priority' => 'HIGH'],
                    ],
                ];
                $response = $this->postJson($endpoint, $payload, $accessToken);
                if (in_array($response['status'], [404, 410], true)
                    || ($response['status'] === 400 && str_contains($response['body'], 'UNREGISTERED'))) {
                    $clear = $this->pdo->prepare('UPDATE user_devices SET fcm_token = NULL WHERE id = :id');
                    $clear->execute(['id' => $row['device_id']]);
                } elseif ($response['status'] < 200 || $response['status'] >= 300) {
                    error_log('[fcm] Delivery failed with HTTP ' . $response['status'] . '.');
                }
            }
        } catch (\Throwable $exception) {
            error_log('[fcm] Push delivery unavailable: ' . get_class($exception));
        }
    }

    private function accessToken(string $clientEmail, string $privateKey): string
    {
        $now = time();
        $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->base64Url(json_encode([
            'iss' => $clientEmail,
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $unsigned = $header . '.' . $claims;
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false || !openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Unable to sign FCM authorization assertion.');
        }
        $assertion = $unsigned . '.' . $this->base64Url($signature);
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $decoded = json_decode(is_string($raw) ? $raw : '', true);
        if ($status < 200 || $status >= 300 || !is_array($decoded) || empty($decoded['access_token'])) {
            throw new RuntimeException('FCM authorization request failed.');
        }
        return (string) $decoded['access_token'];
    }

    private function postJson(string $url, array $payload, string $accessToken): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => is_string($body) ? $body : ''];
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
