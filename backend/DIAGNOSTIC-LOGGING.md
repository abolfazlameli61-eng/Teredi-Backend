# Backend technical diagnostics

Teredi's API records technical faults and performance anomalies only. This is not a user activity/audit log.

## Captured events

- PHP warnings/notices and recoverable errors
- uncaught exceptions and exceptions reaching the API boundary
- fatal PHP shutdown errors
- failed API requests (HTTP 5xx)
- slow API requests above the configured threshold
- request duration and peak PHP memory for failed/slow requests

Database connection/query exceptions, media processing failures, SMS/provider failures, and messaging/group failures are captured when they surface as PHP errors or exceptions. Successful requests and normal user actions are not recorded.

## Storage and format

Records are newline-delimited JSON written to backend/storage/logs/teredi-YYYY-MM-DD.jsonl.

The deployed project keeps storage/ outside the web document root. The logger creates the directory with restrictive permissions when needed. Each daily log is capped at 5 MiB and rotated through three backups. No cron job, SSH session, daemon, or external monitoring service is required.

The PHP process must be allowed to write to storage/. On cPanel, grant write access to this directory only; do not make the entire project world-writable. If the directory is not writable, the logger falls back to PHP's configured error_log.

## Correlation and investigation

Every API request receives an X-Request-Id response header. The same ID is stored in its diagnostic records and included in internal-error response metadata. When reporting an issue, share the request ID and approximate time, not credentials or private message content.

## Privacy and redaction

The logger does not capture request bodies, message contents, passwords, OTPs, authorization headers, cookies, session identifiers, phone numbers, email addresses, or device tokens. Sensitive context keys and common inline secret patterns are redacted. Request query strings are excluded from the recorded path. Stack traces contain code locations, not function arguments.

## Configuration

Set DIAGNOSTICS_SLOW_REQUEST_MS=1500 in the server-side .env file. The value is milliseconds; the default is 1500 and the supported range is 100–60000. HTTP 5xx requests are logged regardless of duration.

## Operational notes

- The logger is deliberately file-based so a database outage cannot prevent recording the database failure and no schema migration is required.
- Log writes are guarded with a file lock; one failed log write must not interrupt the API response.
- Rotation is size-based and requires no scheduled task.
- This provides application-level diagnostics. Shared hosting does not expose reliable host-wide CPU, disk, or process metrics to this PHP application.
- Logs are technical evidence for diagnosis; they do not automatically repair faults.
