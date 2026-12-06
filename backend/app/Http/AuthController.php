<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\DiagnosticLogger;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\AuthRateLimitUnavailableException;
use App\Services\AccountBannedException;
use App\Services\DeviceTokenConflictException;
use InvalidArgumentException;
use OverflowException;
use UnexpectedValueException;
use RuntimeException;

final class AuthController
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    public function requestOtp(): void
    {
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) {
            return;
        }

        try {
            $phone = is_string($body['phone'] ?? null) ? $body['phone'] : '';
            $this->auth->requestOtp($phone, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            Response::success(['message' => 'Verification code requested.'], 202);
        } catch (InvalidArgumentException $exception) {
            Response::error('VALIDATION_ERROR', $exception->getMessage(), 422);
        } catch (OverflowException $exception) {
            Response::error('RATE_LIMITED', $exception->getMessage(), 429);
        } catch (AuthRateLimitUnavailableException $exception) {
            DiagnosticLogger::current()?->logException($exception, 'AUTH_RATE_LIMIT_FAILURE');
            Response::error('AUTH_UNAVAILABLE', 'Authentication is temporarily unavailable.', 503);
        } catch (RuntimeException $exception) {
            DiagnosticLogger::current()?->logException($exception, 'SMS_PROVIDER_FAILURE');
            Response::error('SMS_UNAVAILABLE', 'Unable to send a verification code right now.', 503);
        }
    }

    public function verifyOtp(): void
    {
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) {
            return;
        }

        try {
            $result = $this->auth->verifyOtp(
                is_string($body['phone'] ?? null) ? $body['phone'] : '',
                is_string($body['code'] ?? null) ? $body['code'] : '',
                is_string($body['platform'] ?? null) ? $body['platform'] : 'android',
                is_string($body['device_name'] ?? null) ? substr($body['device_name'], 0, 120) : null,
                is_string($body['fcm_token'] ?? null) ? substr($body['fcm_token'], 0, 512) : null
            );
            Response::success($result);
        } catch (InvalidArgumentException $exception) {
            Response::error('VALIDATION_ERROR', $exception->getMessage(), 422);
        } catch (OverflowException $exception) {
            Response::error('RATE_LIMITED', $exception->getMessage(), 429);
        } catch (UnexpectedValueException $exception) {
            Response::error('INVALID_OTP', 'The code is invalid, expired, or already used.', 401);
        } catch (AccountBannedException $exception) {
            Response::error('ACCOUNT_BANNED', 'This account is currently suspended.', 403);
        } catch (DeviceTokenConflictException $exception) {
            Response::error('DEVICE_TOKEN_CONFLICT', 'This device notification token is already linked to another account.', 409);
        } catch (RuntimeException $exception) {
            DiagnosticLogger::current()?->logException($exception, 'AUTH_SERVICE_FAILURE');
            Response::error('AUTH_UNAVAILABLE', 'Authentication is temporarily unavailable.', 503);
        }
    }

    public function refresh(): void
    {
        $body = RequestValidationMiddleware::jsonBody(8192);
        if ($body === null) {
            return;
        }

        try {
            $token = is_string($body['refresh_token'] ?? null) ? $body['refresh_token'] : '';
            Response::success($this->auth->refresh($token));
        } catch (UnexpectedValueException $exception) {
            Response::error('INVALID_SESSION', 'Session is invalid or expired.', 401);
        } catch (RuntimeException $exception) {
            DiagnosticLogger::current()?->logException($exception, 'AUTH_REFRESH_FAILURE');
            Response::error('AUTH_UNAVAILABLE', 'Authentication is temporarily unavailable.', 503);
        }
    }

    public function logout(): void
    {
        $token = $this->bearerToken();
        if ($token === null || $this->auth->authenticateAccessToken($token) === null) {
            Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
            return;
        }

        $this->auth->logout($token);
        Response::success(['logged_out' => true]);
    }

    private function bearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $header = is_array($headers) ? (string) ($headers['Authorization'] ?? '') : '';
        }

        if (!preg_match('/^Bearer\s+([A-Za-z0-9_-]+)$/i', trim($header), $matches)) {
            return null;
        }
        return $matches[1];
    }
}
