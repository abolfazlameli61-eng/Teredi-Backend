<?php

declare(strict_types=1);

use App\Core\Env;
use App\Services\MsgWaySmsProvider;

require dirname(__DIR__) . '/app/Core/Env.php';
require dirname(__DIR__) . '/app/Services/MsgWaySmsProvider.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Test failed: ' . $message);
    }
}

putenv('MSGWAY_API_KEY=test-key');
putenv('MSGWAY_OTP_TEMPLATE_ID=25145');
putenv('MSGWAY_OTP_EXPIRES_SECONDS=180');

$lastRequest = null;
$requests = [];
$provider = new MsgWaySmsProvider(
    static function (string $url, array $payload, string $apiKey) use (&$lastRequest, &$requests): array {
        $lastRequest = compact('url', 'payload', 'apiKey');
        $requests[] = $lastRequest;
        if (str_ends_with($url, '/send')) {
            return ['http_code' => 200, 'body' => '{"status":"success","referenceID":"ref-123"}'];
        }
        return ['http_code' => 200, 'body' => '{"status":"success"}'];
    }
);

$reference = $provider->sendOtp('+989121234567');
expect($reference === 'ref-123', 'sendOtp returns provider reference');
expect($lastRequest['url'] === 'https://api.msgway.com/send', 'send endpoint');
expect($lastRequest['payload']['mobile'] === '+989121234567', 'send preserves E.164 plus sign');
expect($lastRequest['payload']['templateID'] === 25145, 'configured template id is sent');
expect($lastRequest['payload']['expireTime'] === 180, 'OTP expiry is sent');
expect($lastRequest['apiKey'] === 'test-key', 'API key is passed only as provider header input');

expect($provider->verifyOtp('+989121234567', '123456') === true, 'successful OTP verification');
expect($lastRequest['url'] === 'https://api.msgway.com/otp/verify', 'verify endpoint');
expect($lastRequest['payload']['mobile'] === '+989121234567', 'verify preserves E.164 plus sign');
expect($lastRequest['payload']['OTP'] === '123456', 'verify sends OTP in provider field');

$invalidProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 200,
        'body' => '{"status":"error","message":"Invalid OTP"}',
    ]
);
expect($invalidProvider->verifyOtp('+989121234567', '000000') === false, 'explicit invalid OTP is false');

$unknownRejectionProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 200,
        'body' => '{"status":"error","message":"Account is disabled"}',
    ]
);
$thrown = false;
try {
    $unknownRejectionProvider->verifyOtp('+989121234567', '123456');
} catch (RuntimeException $exception) {
    $thrown = true;
}
expect($thrown, 'unknown provider rejection is treated as service failure');

$httpFailureProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 503,
        'body' => '{"status":"error","message":"Unavailable"}',
    ]
);
$thrown = false;
try {
    $httpFailureProvider->verifyOtp('+989121234567', '123456');
} catch (RuntimeException $exception) {
    $thrown = true;
}
expect($thrown, 'HTTP failure is treated as service failure');

$httpInvalidOtpProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 400,
        'body' => '{"status":"error","error":{"message":"Invalid OTP","code":"OTP_INVALID"}}',
    ]
);
expect(
    $httpInvalidOtpProvider->verifyOtp('+989121234567', '000000') === false,
    'HTTP 4xx structured invalid-OTP response is classified as a failed attempt'
);

$httpInvalidWithoutStatusProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 400,
        'body' => '{"error":{"message":"Invalid verification code","code":"OTP_INVALID"}}',
    ]
);
expect(
    $httpInvalidWithoutStatusProvider->verifyOtp('+989121234567', '000000') === false,
    'HTTP 4xx nested OTP error is classified even when the provider omits top-level status'
);

$httpUnknownRejectionProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 400,
        'body' => '{"status":"error","error":{"message":"Account is disabled","code":"ACCOUNT_DISABLED"}}',
    ]
);
$thrown = false;
try {
    $httpUnknownRejectionProvider->verifyOtp('+989121234567', '123456');
} catch (RuntimeException $exception) {
    $thrown = true;
}
expect($thrown, 'Unknown HTTP 4xx provider rejection remains an infrastructure/service failure');

$nestedInvalidByMessageProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 200,
        'body' => '{"status":"error","error":{"message":"Invalid OTP","code":4001}}',
    ]
);
expect(
    $nestedInvalidByMessageProvider->verifyOtp('+989121234567', '000000') === false,
    'MsgWay nested error.message identifies invalid OTP'
);

$nestedInvalidByCodeProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 200,
        'body' => '{"status":"error","error":{"message":"Verification failed","code":"OTP_EXPIRED"}}',
    ]
);
expect(
    $nestedInvalidByCodeProvider->verifyOtp('+989121234567', '000000') === false,
    'MsgWay nested error.code identifies expired OTP'
);

$nestedUnknownProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 200,
        'body' => '{"status":"error","error":{"message":"Account is disabled","code":5002}}',
    ]
);
$thrown = false;
try {
    $nestedUnknownProvider->verifyOtp('+989121234567', '123456');
} catch (RuntimeException $exception) {
    $thrown = true;
}
expect($thrown, 'nested non-OTP provider rejection remains a service failure');

$malformedErrorProvider = new MsgWaySmsProvider(
    static fn (string $url, array $payload, string $apiKey): array => [
        'http_code' => 200,
        'body' => '{"status":"error","error":{"message":{"detail":"unavailable"},"code":{"value":500}}}',
    ]
);
$thrown = false;
try {
    $malformedErrorProvider->verifyOtp('+989121234567', '123456');
} catch (RuntimeException $exception) {
    $thrown = true;
}
expect($thrown, 'array-valued error fields are handled without array-to-string conversion');

echo "MsgWaySmsProvider tests passed.\n";
