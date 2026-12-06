# Teredi Backend

PHP 8.1-compatible REST API.

## cPanel deployment

For a portable cPanel layout, package contents, File Manager upload steps, secure `.env` setup, and migration guidance, follow [DEPLOYMENT-CPANEL.md](DEPLOYMENT-CPANEL.md). Configure the domain or subdomain document root to the package's `public/` directory. Frontend clients are deployed separately and their exact HTTPS origins are configured through `CORS_ALLOWED_ORIGINS`.

## Requirements

- PHP 8.1.34 or newer
- Composer 2
- cURL, PDO and PDO MySQL extensions
- MySQL/MariaDB with InnoDB and JSON column support

## Installation

1. Set the web document root to this directory's `public/` folder.
2. Run `composer install --no-dev --optimize-autoloader`.
3. Copy `.env.example` to `.env` and configure `APP_URL`, `API_PREFIX`, database credentials, and exact allowed frontend origins. Keep this file outside the public document root.
4. Set `MSGWAY_API_KEY`, `MSGWAY_OTP_TEMPLATE_ID`, and `MSGWAY_OTP_EXPIRES_SECONDS` in the server-side `.env` when SMS OTP is enabled.
5. Ensure `storage/` is writable by the PHP process.
6. After taking a fresh database backup, temporarily enable the protected HTTPS browser installer using the `MIGRATIONS_WEB_*` settings in `.env`, then open `/installer.php` and apply migrations one at a time. Follow [DATABASE-MIGRATIONS.md](DATABASE-MIGRATIONS.md).

Never place `.env`, migrations, logs, or application source under the public document root. Never commit real provider credentials.

## API

The default API path is `/api/v1/`. The public host is selected through `APP_URL`; the path prefix is selected through `API_PREFIX`. The resulting health endpoint is `GET {APP_URL}{API_PREFIX}/health`.

- `GET /health`
- `POST /auth/otp/request` — JSON: `{"phone":"+989121234567"}`
- `POST /auth/otp/verify` — JSON: `{"phone":"+989121234567","code":"123456","platform":"android","device_name":"Android phone"}`
- `POST /auth/refresh` — JSON: `{"refresh_token":"..."}`
- `POST /auth/logout` — header: `Authorization: Bearer <access_token>`

Phone numbers must be submitted in international E.164 format. A successful OTP verification creates an account if the phone number is new, otherwise it signs in to the existing account. The initial display name and username are placeholders for the later profile-setup step.

Access tokens expire after 15 minutes; refresh tokens expire after 30 days and rotate on each successful refresh. Only SHA-256 token hashes are stored in the database. OTP attempts are time-limited, one-time, and rate-limited by phone number and IP address.

## Migration safety

Migration files are ordered by filename and recorded with SHA-256 checksums. Applied migration files must never be edited; create a new numbered migration instead. MySQL DDL statements may cause implicit commits, so take and verify a database backup before applying schema changes in production.

The cPanel release path is browser-only: the protected `/installer.php` page is disabled by default, requires HTTPS, a temporary high-entropy secret, an exact server-side database allowlist, CSRF/session protection, and explicit backup/database confirmation. It applies one migration per request and disables itself after completion. Never enable it without a fresh backup; disable the environment flag and clear the temporary key immediately after use.
