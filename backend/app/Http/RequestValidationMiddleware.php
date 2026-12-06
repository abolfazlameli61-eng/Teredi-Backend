<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Response;

final class RequestValidationMiddleware
{
    public static function jsonBody(int $maxBytes = 1048576): ?array
    {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        if ($mediaType !== 'application/json') {
            Response::error('UNSUPPORTED_MEDIA_TYPE', 'Content-Type must be application/json', 415);
            return null;
        }

        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > $maxBytes) {
            Response::error('PAYLOAD_TOO_LARGE', 'Request body is too large', 413);
            return null;
        }

        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || $rawBody === '') {
            Response::error('VALIDATION_ERROR', 'A JSON request body is required', 400);
            return null;
        }

        if (strlen($rawBody) > $maxBytes) {
            Response::error('PAYLOAD_TOO_LARGE', 'Request body is too large', 413);
            return null;
        }

        try {
            $decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            Response::error('INVALID_JSON', 'Request body contains invalid JSON', 400);
            return null;
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            Response::error('VALIDATION_ERROR', 'JSON body must be an object', 400);
            return null;
        }

        return $decoded;
    }
}
