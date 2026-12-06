<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Database;
use App\Core\Response;
use App\Services\AuthService;
use App\Services\DeviceTokenConflictException;
use App\Services\MsgWaySmsProvider;
use InvalidArgumentException;
use PDO;
use UnexpectedValueException;

final class DeviceController
{
    private AuthService $auth;

    public function __construct()
    {
        $this->auth = new AuthService(Database::connection(), new MsgWaySmsProvider());
    }

    public function updatePushToken(): void
    {
        $accessToken = $this->bearerToken();
        if ($accessToken === null) return;
        $body = RequestValidationMiddleware::jsonBody(4096);
        if ($body === null) return;
        if (!array_key_exists('fcm_token', $body)
            || ($body['fcm_token'] !== null && !is_string($body['fcm_token']))) {
            Response::error('VALIDATION_ERROR', 'fcm_token must be a string or null.', 422);
            return;
        }

        try {
            $this->auth->updateFcmToken($accessToken, $body['fcm_token']);
        } catch (DeviceTokenConflictException $exception) {
            Response::error('DEVICE_TOKEN_CONFLICT', $exception->getMessage(), 409);
            return;
        } catch (InvalidArgumentException $exception) {
            Response::error('VALIDATION_ERROR', $exception->getMessage(), 422);
            return;
        } catch (UnexpectedValueException $exception) {
            Response::error('UNAUTHENTICATED', 'Authentication is required.', 401);
            return;
        }

        Response::success(['push_token_updated' => true]);
    }

    private function bearerToken(): ?string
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
        return $matches[1];
    }
}
