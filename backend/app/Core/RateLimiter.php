<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use Throwable;

final class RateLimiter
{
    private const DEFAULT_LIMIT = 120;
    private const DEFAULT_WINDOW = 60;

    public static function enforce(PDO $pdo, string $method, string $path, string $ip, ?DiagnosticLogger $diagnostics = null): bool
    {
        [$bucket, $limit, $window] = self::policy($method, $path);
        $key = hash('sha256', $bucket . "\n" . $ip);

        try {
            $upsert = $pdo->prepare(
                'INSERT INTO api_rate_limits (bucket_hash, hit_count, window_started_at, updated_at)
                 VALUES (:bucket, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
                 ON DUPLICATE KEY UPDATE
                    hit_count = IF(
                        window_started_at <= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ' . $window . ' SECOND),
                        1,
                        hit_count + 1
                    ),
                    window_started_at = IF(
                        window_started_at <= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ' . $window . ' SECOND),
                        UTC_TIMESTAMP(6),
                        window_started_at
                    ),
                    updated_at = UTC_TIMESTAMP(6)'
            );
            $upsert->execute(['bucket' => $key]);

            $read = $pdo->prepare(
                'SELECT hit_count, window_started_at FROM api_rate_limits WHERE bucket_hash = :bucket LIMIT 1'
            );
            $read->execute(['bucket' => $key]);
            $state = $read->fetch(PDO::FETCH_ASSOC);
            if (!is_array($state)) {
                throw new \RuntimeException('Persistent rate-limit state could not be read after a successful write.');
            }

            $count = (int) $state['hit_count'];
            if ($count <= $limit) {
                return true;
            }

            $started = strtotime((string) $state['window_started_at'] . ' UTC') ?: time();
            $retryAfter = max(1, ($started + $window) - time());
            Response::json([
                'success' => false,
                'error' => [
                    'code' => 'RATE_LIMITED',
                    'message' => 'Too many requests. Please retry later.',
                ],
                'meta' => ['retry_after_seconds' => $retryAfter],
            ], 429, ['Retry-After' => (string) $retryAfter]);
            return false;
        } catch (Throwable $exception) {
            // Never silently disable a security control. If the persistent limiter
            // cannot be read or written, reject the request until it is healthy.
            $errorInfo = $exception instanceof \PDOException && is_array($exception->errorInfo ?? null)
                ? $exception->errorInfo
                : [];
            if ($diagnostics instanceof DiagnosticLogger) {
                $diagnostics->logEvent('error', 'RATE_LIMITER_STORAGE_FAILURE', 'Persistent rate-limit storage operation failed.', [
                    'component' => 'database',
                    'operation' => 'api_rate_limits_upsert_or_read',
                    'exception_class' => get_class($exception),
                    'sql_state' => (string) $exception->getCode(),
                    'driver_error_code' => isset($errorInfo[1]) ? (int) $errorInfo[1] : null,
                    'database_error' => isset($errorInfo[2]) ? (string) $errorInfo[2] : $exception->getMessage(),
                ]);
            } else {
                error_log('[Teredi rate limiter] storage unavailable (' . get_class($exception) . ')');
            }
            Response::error(
                'RATE_LIMITER_UNAVAILABLE',
                'The service is temporarily unavailable. Please retry shortly.',
                503,
                ['retry_after_seconds' => 30]
            );
            return false;
        }
    }

    private static function policy(string $method, string $path): array
    {
        $path = '/' . trim(parse_url($path, PHP_URL_PATH) ?: '/', '/');
        if ($method === 'POST' && $path === '/auth/otp/request') {
            return ['auth-otp-request', 5, 900];
        }
        if ($method === 'POST' && $path === '/auth/otp/verify') {
            return ['auth-otp-verify', 10, 900];
        }
        if ($method === 'POST' && $path === '/messages/send') {
            return ['message-send', 60, 60];
        }
        if ($method === 'GET' && $path === '/account/export') {
            return ['account-export', 2, 3600];
        }
        if ($method === 'POST' && $path === '/account/delete') {
            return ['account-delete', 2, 3600];
        }
        if ($method === 'POST' && $path === '/polls') {
            return ['poll-create', 10, 60];
        }
        if ($method === 'POST' && $path === '/polls/vote') {
            return ['poll-vote', 30, 60];
        }
        if ($method === 'POST' && $path === '/drafts') {
            return ['draft-write', 60, 60];
        }
        if ($method === 'POST' && $path === '/media/upload') {
            return ['media-upload', 12, 300];
        }
        if ($method === 'GET' && $path === '/contacts/search') {
            return ['contact-search', 30, 60];
        }
        if ($method === 'GET' && $path === '/contacts') {
            return ['contact-list', 60, 60];
        }
        if ($method === 'POST' && str_starts_with($path, '/contacts/')) {
            return ['contact-write', 30, 60];
        }
        if ($method === 'GET' && $path === '/channels/search') {
            return ['channel-search', 30, 60];
        }
        if ($method === 'POST' && $path === '/reports') {
            return ['report-create', 10, 3600];
        }
        if ($method === 'POST' && str_starts_with($path, '/channels')) {
            return ['channel-write', 30, 60];
        }
        if ($method === 'POST' && str_starts_with($path, '/groups')) {
            return ['group-write', 30, 60];
        }

        return ['api-' . strtolower($method), self::DEFAULT_LIMIT, self::DEFAULT_WINDOW];
    }
}
