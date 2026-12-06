# cPanel deployment — portable backend

This package contains the Teredi backend only. It can be installed on a domain or subdomain chosen by the operator. The backend does not require a particular hostname.

## Recommended target layout

Extract the package into the cPanel account home directory (replace `CPANEL_USER` with the actual cPanel account name):

    /home/CPANEL_USER/teredi-backend/
        app/
        bin/
        database/
        routes/
        storage/
        vendor/
        .env
        .env.example
        composer.json
        public/
            .htaccess
            index.php\n            installer.php

Set the selected domain or subdomain's Document Root to:

    /home/CPANEL_USER/teredi-backend/public

Do not set the document root to the account root, `public_html`, or `teredi-backend` itself. Only `public/` should be web-accessible; application code, credentials, migrations, logs, and vendor files must stay outside it.

## Build and download the deployment package

1. Open the repository's Actions tab.
2. Select **Backend cPanel Deployment Package**.
3. Run the workflow from the reviewed release branch.
4. Download the artifact named `teredi-backend-cpanel-php81`.
5. The package contains a top-level `teredi-backend/` directory and production Composer dependencies. It does not contain a real `.env` file or credentials.

## Upload using cPanel File Manager

1. Upload the package to the account home directory, not into a public document root.
2. Extract it and confirm `/home/CPANEL_USER/teredi-backend/`.
3. Copy `.env.example` to `.env`; set `APP_URL` to the chosen HTTPS origin, `API_PREFIX` to the desired API path (default `/api/v1`), and enter the actual database credentials.
4. Set `CORS_ALLOWED_ORIGINS` to the exact HTTPS origins of deployed frontend clients, separated by commas. Leave it empty if no browser frontend is deployed yet.
5. Add SMS/Firebase provider credentials only when those services are configured. Keep `APP_DEBUG=false`.
6. Ensure `storage/` and `storage/uploads/` are writable by the PHP process. Do not make the entire project world-writable.
7. Enable `curl`, `pdo_mysql`, `mbstring`, and `fileinfo`; GD with WebP support is recommended.
8. Set the selected domain or subdomain document root to `/home/CPANEL_USER/teredi-backend/public`, use PHP 8.1 or newer, and confirm HTTPS.

## Technical diagnostic logs

The API records PHP errors, exceptions, fatal errors, HTTP 5xx failures, and slow requests. These are technical diagnostics, not user activity records. Logs are written to:

    /home/CPANEL_USER/teredi-backend/storage/logs/

The log directory is created automatically on first write. The PHP process needs write permission to `storage/`; grant access to that directory only. Daily JSONL files are rotated at 5 MiB with three backups. No cron, SSH, or background process is required. If filesystem logging is unavailable, the logger falls back to PHP's configured `error_log`.

Set `DIAGNOSTICS_SLOW_REQUEST_MS=1500` in `.env` to use the default slow-request threshold (milliseconds). A request returning HTTP 5xx is logged regardless of duration. See [DIAGNOSTIC-LOGGING.md](DIAGNOSTIC-LOGGING.md) for record fields, redaction, and investigation guidance.

## Database migrations — protected browser installer

Uploading this package does not change the database. The supported cPanel migration path uses the protected HTTPS page `/installer.php`; it does not require SSH, Terminal, Cron, PHP CLI, or hosting-support execution.

1. In cPanel File Manager and phpMyAdmin, create a fresh full backup of the exact database configured in `.env`. Confirm that you can identify the correct backup for restoration.
2. In the server-side `.env`, temporarily set `MIGRATIONS_WEB_ENABLED=true`, set `MIGRATIONS_ALLOWED_DATABASE` to exactly the same database name as `DB_DATABASE`, and set `MIGRATIONS_WEB_KEY` to a new random secret of at least 48 characters. Generate and store the key privately; never send it in chat or commit it.
3. Open `https://your-domain.example/installer.php`, unlock it with the key, and verify the displayed database name and pending migration sequence.
4. Confirm the fresh backup and type the exact database name before each individual migration. The installer validates the existing schema before feature migrations, applies one migration per request, checks checksums and ordering, and uses a database lock. API requests are paused while schema migrations are active and resume after successful completion.
5. If a migration fails or a request is interrupted, stop. The installer records the incomplete run, keeps the API in maintenance mode, and blocks retries; inspect the schema and restore or perform a reviewed repair before clearing the maintenance marker and continuing.
6. When the installer reports completion, its marker outside the public document root disables it. In cPanel File Manager, set `MIGRATIONS_WEB_ENABLED=false`, clear `MIGRATIONS_WEB_KEY` and `MIGRATIONS_ALLOWED_DATABASE`, and keep the completion marker.

For a future release with new migrations, take a new backup, deliberately remove the old completion marker through File Manager, rotate the key, set the exact database allowlist, and enable the installer only for the migration window. Follow [DATABASE-MIGRATIONS.md](DATABASE-MIGRATIONS.md) for baseline checks, failure handling, and data-preservation rules.

## Initial verification

Open `{APP_URL}{API_PREFIX}/health` (for example, replace these placeholders with the values from `.env`). A successful response confirms the entry point is reachable; it does not prove OTP delivery or every database operation works. Verify those separately after migrations and credentials have been checked.

## Frontend clients

The Android, web, and admin-panel clients are deployed separately. Add only their exact HTTPS origins to `CORS_ALLOWED_ORIGINS` when they are deployed and need browser access. Backend API logic, authorization, roles, permissions, and database changes remain in this repository.
