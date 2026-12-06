<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\DiagnosticLogger;

function diagnosticAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Diagnostic logger test failed: ' . $message);
    }
}

$directory = sys_get_temp_dir() . '/teredi-diagnostics-' . bin2hex(random_bytes(6));
$logger = new DiagnosticLogger($directory, 'test-request-id', 'POST', '/api/v1/test?token=hidden', hrtime(true));
$logger->logEvent('error', 'TEST_REDACTION', 'Request failed: password=secret123 Authorization: Bearer abc.def.ghi email=person@example.com phone=+4915112345678', [
    'access_token' => 'top-secret-token',
    'safe_value' => 'kept',
    'nested' => ['otp' => '123456', 'component' => 'database'],
]);

$logFile = $directory . '/teredi.log';
diagnosticAssert(is_file($logFile), 'the single teredi.log file is created');
$lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
diagnosticAssert(is_array($lines) && count($lines) === 1, 'one JSON line is written');
$record = json_decode($lines[0], true);
diagnosticAssert(is_array($record), 'log line is valid JSON');
diagnosticAssert(($record['request_id'] ?? '') === 'test-request-id', 'request ID is recorded');
diagnosticAssert(($record['request']['path'] ?? '') === '/api/v1/test', 'query string is excluded from request path');
diagnosticAssert(($record['context']['access_token'] ?? '') === '[REDACTED]', 'sensitive context keys are redacted');
diagnosticAssert(($record['context']['nested']['otp'] ?? '') === '[REDACTED]', 'nested sensitive context keys are redacted');
diagnosticAssert(($record['context']['safe_value'] ?? '') === 'kept', 'non-sensitive context is retained');

$contents = (string) file_get_contents($logFile);
foreach (['secret123', 'abc.def.ghi', 'top-secret-token', '123456', 'hidden', 'person@example.com', '+4915112345678'] as $sensitiveValue) {
    diagnosticAssert(!str_contains($contents, $sensitiveValue), 'sensitive value is not present in the log');
}

$logger->logResponseError('DATABASE_UNAVAILABLE', 'Database operation failed.', 503, ['driver_error_code' => 1146]);
$lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
diagnosticAssert(is_array($lines) && count($lines) === 2, 'server error responses are recorded centrally');
$responseRecord = json_decode($lines[1], true);
diagnosticAssert(($responseRecord['code'] ?? '') === 'API_DATABASE_UNAVAILABLE', 'server error code is preserved');
diagnosticAssert(($responseRecord['context']['http_status'] ?? 0) === 503, 'server error HTTP status is preserved');

foreach (glob($directory . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($directory);

echo "Diagnostic logger tests passed.\n";
