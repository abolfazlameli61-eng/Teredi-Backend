<?php

declare(strict_types=1);

namespace App\Core;

final class Response
{
    public static function json(
        array $payload,
        int $statusCode = 200,
        array $headers = []
    ): void {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }

        try {
            echo json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (\JsonException $exception) {
            http_response_code(500);
            echo '{"success":false,"error":{"code":"INTERNAL_ERROR","message":"Internal server error"}}';
        }
    }

    public static function success(array $data = [], int $statusCode = 200, array $meta = []): void
    {
        self::json([
            'success' => true,
            'data' => $data,
            'meta' => $meta,
        ], $statusCode);
    }

    public static function error(
        string $code,
        string $message,
        int $statusCode,
        array $meta = []
    ): void {
        DiagnosticLogger::current()?->logResponseError($code, $message, $statusCode, $meta);
        self::json([
            'success' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
            'meta' => $meta,
        ], $statusCode);
    }
}
