# Teredi

Independent messaging platform.

## Project identifiers

- Android application ID: `com.teredi.messenger`
- Backend runtime target: PHP 8.1.34 (upgrade to a maintained PHP release when the hosting provider supports it)
- Database: MySQL/MariaDB
- Android client: Java + XML
- UI direction: preserve the existing Telegram Android presentation layer; do not redesign the UI/UX.

## Repository layout

- `backend/`: PHP REST API.
- Android source will be added and integrated separately. The application ID above is the target identity; it is not yet applied to Gradle or Firebase because this repository currently contains no Android project.

## Backend local setup

1. Install PHP 8.1+ with PDO and PDO MySQL.
2. Install Composer dependencies from `backend/`.
3. Copy `backend/.env.example` to `backend/.env` and configure the actual domain, API prefix, database credentials, allowed frontend origins, and provider credentials.
4. Point the web server document root to `backend/public/`; keep `.env`, application source, migrations, logs, and Composer dependencies outside the public document root.
5. Use HTTPS and keep `APP_DEBUG=false` in production.
6. After taking a fresh database backup, apply database migrations through the protected HTTPS browser installer in `backend/public/installer.php`; no SSH, Terminal, Cron, or CLI is required. Follow `backend/DATABASE-MIGRATIONS.md`.

The API host and path are deployment configuration, not source-code constants. The default API path is `/api/v1`; set `API_PREFIX` if the hosting layout requires a different path.

Do not commit production secrets or database credentials. See [backend deployment documentation](backend/DEPLOYMENT-CPANEL.md).
