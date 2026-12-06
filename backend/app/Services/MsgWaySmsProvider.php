<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use Closure;
use RuntimeException;

final class MsgWayRejectedException extends RuntimeException
{
    public function __construct(public readonly array $response)
    {
        parent::__construct('SMS provider rejected the request.');
    }
}

final class MsgWaySmsProvider
{
    private const BASE_URL = 'https://api.msgway.com';

    /** @var Closure(string, array, string): array|null */
    private ?Closure $transport;

    public function __construct(?Closure $transport = null)
    {
        $this->transport = $transport;
    }

    public function sendOtp(string $phone): string
    {
        $apiKey = Env::get('MSGWAY_API_KEY');
        $templateId = (int) (Env::get('MSGWAY_OTP_TEMPLATE_ID', '0') ?? '0');
        $expiresIn = (int) (Env::get('MSGWAY_OTP_EXPIRES_SECONDS', '180') ?? '180');

        if ($apiKey === null || trim($apiKey) === '' || $templateId < 1) {
            throw new RuntimeException('SMS provider is not configured.');
        }

        $payload = [
            'method' => 'sms',
            'mobile' => $phone,
            'templateID' => $templateId,
            'expireTime' => max(60, min($expiresIn, 600)),
        ];

        $response = $this->request('/send', $payload, $apiKey);
        $reference = $response['referenceID'] ?? null;

        if ((!is_string($reference) && !is_int($reference)) || (string) $reference === '') {
            throw new RuntimeException('SMS provider returned an invalid reference.');
        }

        return (string) $reference;
    }

    public function verifyOtp(string $phone, string $code): bool
    {
        $apiKey = Env::get('MSGWAY_API_KEY');
        if ($apiKey === null || trim($apiKey) === '') {
            throw new RuntimeException('SMS provider is not configured.');
        }

        try {
            $response = $this->request('/otp/verify', [
                'OTP' => $code,
                'mobile' => $phone,
            ], $apiKey);
        } catch (MsgWayRejectedException $exception) {
            if (self::isInvalidOtpResponse($exception->response)) {
                return false;
            }

            // Unknown provider rejections are infrastructure/configuration failures,
            // not proof that the user's OTP was incorrect.
            throw new RuntimeException('SMS provider could not verify the code.');
        }

        if (strtolower(self::scalarString($response['status'] ?? '')) !== 'success') {
            throw new RuntimeException('SMS provider returned an unknown verification status.');
        }

        return true;
    }

    private static function isInvalidOtpResponse(array $response): bool
    {
        // MsgWay's documented SDK places provider errors under error.message/error.code.
        // Keep support for older flat responses, but never cast arrays or objects to strings.
        $error = is_array($response['error'] ?? null) ? $response['error'] : [];

        $codeValue = $response['code'] ?? $response['errorCode'] ?? $error['code'] ?? '';
        $code = strtoupper(self::scalarString($codeValue));
        $knownCodes = ['INVALID_OTP', 'OTP_INVALID', 'INVALID_CODE', 'OTP_EXPIRED', 'CODE_EXPIRED'];
        if (in_array($code, $knownCodes, true)) {
            return true;
        }

        $messageValue = $response['message']
            ?? $response['description']
            ?? $error['message']
            ?? (is_string($response['error'] ?? null) ? $response['error'] : '');
        $message = strtolower(self::scalarString($messageValue));

        foreach ([
            'invalid otp',
            'wrong otp',
            'incorrect otp',
            'invalid verification code',
            'otp expired',
            'کد تایید اشتباه',
            'کد تأیید اشتباه',
            'کد وارد شده صحیح نیست',
            'کد منقضی',
        ] as $needle) {
            if (str_contains($message, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    private static function scalarString(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value)
            ? (string) $value
            : '';
    }

    private function request(string $path, array $payload, string $apiKey): array
    {
        if ($this->transport !== null) {
            $result = ($this->transport)(self::BASE_URL . $path, $payload, $apiKey);
            $httpCode = (int) ($result['http_code'] ?? 0);
            $raw = $result['body'] ?? null;
        } else {
            if (!function_exists('curl_init')) {
                throw new RuntimeException('cURL extension is required.');
            }

            $curl = curl_init(self::BASE_URL . $path);
            if ($curl === false) {
                throw new RuntimeException('Could not initialize SMS provider request.');
            }

            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'accept-language: fa',
                    'apiKey: ' . $apiKey,
                ],
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            $raw = curl_exec($curl);
            $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlError = curl_error($curl);
            curl_close($curl);

            if ($raw === false || $curlError !== '') {
                throw new RuntimeException('SMS provider connection failed.');
            }
        }

        if (!is_string($raw)) {
            throw new RuntimeException('SMS provider returned an invalid response.');
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('SMS provider returned an invalid response.');
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('SMS provider returned an invalid response.');
        }

        $providerStatus = strtolower(self::scalarString($decoded['status'] ?? ''));
        if ($httpCode >= 400 && $httpCode < 500) {
            // Preserve structured 4xx responses even when the provider omits its
            // top-level status field. verifyOtp classifies only explicit OTP errors;
            // other rejections remain service failures.
            throw new MsgWayRejectedException($decoded);
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            // Server-side and transport failures must not consume an OTP attempt.
            throw new RuntimeException('SMS provider request failed.');
        }

        if ($providerStatus === 'error') {
            throw new MsgWayRejectedException($decoded);
        }

        return $decoded;
    }
}
