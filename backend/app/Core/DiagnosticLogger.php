<?php

declare(strict_types=1);

namespace App\Core;

use Throwable;

final class DiagnosticLogger
{
    private static ?self $current = null;
    private bool $writing = false;

    public function __construct(
        private string $directory,
        private string $requestId,
        private string $method,
        private string $requestPath,
        private int $startedAtNs,
        private int $slowThresholdMs = 1500
    ) {
        $path = parse_url($this->requestPath, PHP_URL_PATH);
        $this->requestPath = is_string($path) && $path !== '' ? $path : '/';
        $this->slowThresholdMs = max(100, min(60000, $this->slowThresholdMs));
    }

    public function register(): void
    {
        self::$current = $this;
        set_error_handler([$this, 'handlePhpError']);
        set_exception_handler([$this, 'handleUncaughtException']);
        register_shutdown_function([$this, 'handleShutdown']);
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public function logResponseError(string $code, string $message, int $statusCode, array $meta = []): void
    {
        if ($statusCode < 500) {
            return;
        }
        $this->logEvent('error', 'API_' . $code, $message, [
            'component' => 'api_response',
            'http_status' => $statusCode,
            'meta' => $meta,
        ]);
    }

    public function logException(Throwable $exception, string $code = 'UNHANDLED_EXCEPTION'): void
    {
        $chain = [];
        $current = $exception;
        $depth = 0;
        while ($current !== null && $depth < 5) {
            $chain[] = [
                'class' => get_class($current),
                'message' => $this->sanitizeString($current->getMessage()),
                'file' => basename($current->getFile()),
                'line' => $current->getLine(),
            ];
            $current = $current->getPrevious();
            $depth++;
        }

        $this->logEvent('error', $code, $exception->getMessage(), [
            'exception_class' => get_class($exception),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine(),
            'exception_chain' => $chain,
            'trace' => $exception->getTraceAsString(),
            'component' => 'api',
        ]);
    }

    public function logEvent(string $level, string $code, string $message, array $context = []): void
    {
        if ($this->writing) {
            return;
        }

        $record = [
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => strtolower($level),
            'code' => strtoupper($code),
            'message' => $this->sanitizeString($message),
            'request_id' => $this->requestId,
            'environment' => Env::get('APP_ENV', 'unknown'),
            'request' => ['method' => $this->method, 'path' => $this->requestPath],
            'context' => $this->sanitizeContext($context),
        ];

        $this->writeRecord($record);
    }

    public function handlePhpError(int $severity, string $message, string $file, int $line): bool
    {
        if ((error_reporting() & $severity) === 0 || $this->writing) {
            return false;
        }

        $fatal = in_array($severity, [E_USER_ERROR, E_RECOVERABLE_ERROR], true);
        $this->logEvent($fatal ? 'error' : 'warning', 'PHP_ERROR_' . $severity, $message, [
            'component' => 'php',
            'severity' => $severity,
            'file' => basename($file),
            'line' => $line,
        ]);

        return !$fatal;
    }

    public function handleUncaughtException(Throwable $exception): void
    {
        $this->logException($exception, 'UNCAUGHT_EXCEPTION');
        if (!headers_sent()) {
            Response::error('INTERNAL_ERROR', 'Internal server error', 500, ['request_id' => $this->requestId]);
        }
    }

    public function handleShutdown(): void
    {
        $lastError = error_get_last();
        if (is_array($lastError) && in_array(
            $lastError['type'] ?? 0,
            [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR],
            true
        )) {
            $this->logEvent('critical', 'PHP_FATAL_ERROR', (string) ($lastError['message'] ?? 'Fatal PHP error'), [
                'component' => 'php',
                'severity' => $lastError['type'] ?? null,
                'file' => basename((string) ($lastError['file'] ?? 'unknown')),
                'line' => $lastError['line'] ?? null,
            ]);
        }

        $durationMs = (int) round((hrtime(true) - $this->startedAtNs) / 1000000);
        $status = http_response_code();
        $status = is_int($status) ? $status : 200;
        $logAllRequests = filter_var(Env::get('DIAGNOSTICS_LOG_REQUESTS', 'true'), FILTER_VALIDATE_BOOL);
        if ($logAllRequests || $status >= 400 || $durationMs >= $this->slowThresholdMs) {
            $this->logEvent(
                $status >= 500 ? 'error' : ($status >= 400 || $durationMs >= $this->slowThresholdMs ? 'warning' : 'info'),
                $status >= 500 ? 'REQUEST_FAILED' : ($status >= 400 ? 'REQUEST_REJECTED' : 'REQUEST_COMPLETED'),
                $status >= 500 ? 'API request completed with a server error.' : ($status >= 400 ? 'API request completed with a client error.' : ($durationMs >= $this->slowThresholdMs ? 'API request exceeded the slow-request threshold.' : 'API request completed.')),
                [
                    'component' => 'http',
                    'http_status' => $status,
                    'duration_ms' => $durationMs,
                    'slow_threshold_ms' => $this->slowThresholdMs,
                    'request_logging_enabled' => $logAllRequests,
                    'peak_memory_bytes' => memory_get_peak_usage(true),
                ]
            );
        }
    }

    private function writeRecord(array $record): void
    {
        $this->writing = true;
        $handle = null;
        try {
            if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
                throw new \RuntimeException('Diagnostic log directory is not writable.');
            }
            @chmod($this->directory, 0700);

            $file = rtrim($this->directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'teredi.log';
            $handle = @fopen($file, 'ab');
            if (!is_resource($handle) || !@flock($handle, LOCK_EX)) {
                throw new \RuntimeException('Could not open or lock diagnostic log file.');
            }

            $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($json) || @fwrite($handle, $json . PHP_EOL) === false || !@fflush($handle)) {
                throw new \RuntimeException('Could not write diagnostic log record.');
            }
            @chmod($file, 0600);
        } catch (Throwable $exception) {
            error_log('[Teredi diagnostics][' . $this->requestId . '] ' . $this->sanitizeString($exception->getMessage()));
        } finally {
            if (is_resource($handle)) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
            $this->writing = false;
        }
    }

    private function sanitizeContext(array $context): array
    {
        $safe = [];
        $count = 0;
        foreach ($context as $key => $value) {
            if (++$count > 50) {
                $safe['_truncated'] = true;
                break;
            }
            $name = (string) $key;
            if (preg_match('/password|passwd|secret|token|authorization|api.?key|otp|cookie|session|phone|email|payload|request.?body|message.?body/i', $name)) {
                $safe[$name] = '[REDACTED]';
            } elseif (is_array($value)) {
                $safe[$name] = $this->sanitizeContext($value);
            } elseif (is_string($value)) {
                $safe[$name] = $this->sanitizeString($value);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $safe[$name] = $value;
            } else {
                $safe[$name] = '[NON_SCALAR:' . gettype($value) . ']';
            }
        }
        return $safe;
    }

    private function sanitizeString(string $value): string
    {
        $value = preg_replace('/(authorization\s*[:=]\s*)(?:bearer\s+)?[^\s,;]+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(bearer\s+)[A-Za-z0-9._~+\/=-]+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace(
            '/(password|passwd|secret|token|api[_-]?key|otp|verification[_-]?code)\s*([=:])\s*("[^"]*"|\'[^\']*\'|[^\s,;]+)/i',
            '$1$2[REDACTED]',
            $value
        ) ?? $value;
        $value = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $value) ?? $value;
        $value = preg_replace('/(?<![A-Za-z0-9])\+?[0-9][0-9 ()-]{7,}[0-9](?![A-Za-z0-9])/', '[REDACTED_PHONE]', $value) ?? $value;
        return mb_substr($value, 0, 8000);
    }
}
