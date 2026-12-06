# Teredi database migrations and safe upgrades

## Purpose

Teredi upgrades the existing MySQL/MariaDB database in place. Migrations are ordered SQL files; they do not recreate the database or replace existing user, chat, message, group, channel, or media metadata rows. Applied migration files are immutable and protected by SHA-256 checksums.

The supported installation path for cPanel hosting is the protected browser installer at `/installer.php`. It requires no SSH, Terminal, Cron, command line, or hosting-support execution.

## Browser installer safeguards

The installer is disabled by default. It runs only when all of these conditions are met:

- HTTPS is active.
- `MIGRATIONS_WEB_ENABLED=true`.
- `MIGRATIONS_ALLOWED_DATABASE` exactly matches `DB_DATABASE`.
- `MIGRATIONS_WEB_KEY` is configured with at least 48 characters.
- The operator unlocks the installer with that key.
- Each migration request includes a CSRF token, same-origin HTTPS request, a fresh-backup acknowledgement, and the exact database name.
- A MySQL/MariaDB advisory lock prevents concurrent migration requests.
- Only one migration is applied per confirmation.
- The runner verifies the migration ledger and checksums and stops on an unknown, modified, failed, or interrupted migration.
- A durable run record is written before DDL begins. The API enters maintenance mode while migrations are pending and stays paused if a migration fails or a request is interrupted. The installer blocks further migrations for manual review; it does not blindly retry potentially partially applied DDL.
- After all migrations are complete, a marker outside the public document root permanently disables the installer until an operator deliberately re-enables it for a later release.

The installer does not accept a database name, SQL statement, file path, or migration source from the browser. The target database is selected only by the server-side `.env` configuration.

## cPanel installation and migration procedure

1. In cPanel File Manager, back up the backend files and download a fresh full database export from phpMyAdmin. Confirm the export belongs to the exact database configured in `DB_DATABASE`. A backup file existing is not proof that it can be restored.
2. Upload the approved backend package using File Manager and preserve the existing server-side `.env`. The backend project directory should remain outside the public document root where possible; the domain's document root should point to the backend `public` directory.
3. In cPanel, enable HTTPS/SSL for the target domain and verify the API domain opens over HTTPS.
4. Edit the server-side `.env` file using File Manager. Keep all database credentials private. Temporarily set:
   - `MIGRATIONS_WEB_ENABLED=true`
   - `MIGRATIONS_ALLOWED_DATABASE` to exactly the same value as `DB_DATABASE`
   - `MIGRATIONS_WEB_KEY` to a newly generated random secret of at least 48 characters (use a password manager; do not send it in chat or commit it).
5. Open `https://your-domain.example/installer.php`. Unlock it with the temporary high-entropy key. Confirm the displayed database name and migration list.
6. For each migration, confirm that a fresh backup was created and type the exact database name. Click **Apply next migration**. Wait for the page to return before proceeding. The installer applies one migration per request and displays the remaining count.
7. If the installer reports a failed or interrupted migration, stop. Do not retry repeatedly or delete migration records. Review the schema and restore the backup or use a reviewed repair plan before continuing.
8. When the installer reports that all migrations are complete, the completion marker disables the installer. Return to cPanel File Manager and set `MIGRATIONS_WEB_ENABLED=false`, clear `MIGRATIONS_WEB_KEY`, and clear `MIGRATIONS_ALLOWED_DATABASE`. Keep the marker file in `storage/browser-migrations.completed`.
9. Verify the API health endpoint and approved authenticated flows. Check that existing accounts, chats, messages, channels, and media metadata remain present.

For a later release that adds migrations, first take a new backup. Then deliberately remove the old completion marker through File Manager, rotate the installer key, set the exact allowlisted database, and temporarily enable the installer again. Disable it immediately after completion.

## Existing database without a migration ledger

Older Teredi databases may already contain the original schema but have no `schema_migrations` table. The baseline recognizer checks the original core tables, required columns, InnoDB engines, primary keys, and OTP schema before adopting migration 001 and, where fully present, migration 002. It stops on partial, unknown, or untracked later schema rather than guessing or resetting the database.

## Important limits and recovery

MySQL and MariaDB DDL statements can commit independently. A process interruption or SQL error in the middle of a migration can leave a partially applied schema even when the migration ledger row was not written. The installer records a running/failed state before and during DDL and blocks subsequent attempts when it detects an incomplete run. In that case:

- stop; do not repeatedly rerun the migration;
- inspect the exact schema and database error;
- restore from the backup or perform a reviewed, migration-specific repair;
- only then resume using a deliberately re-enabled installer.

The installer does not claim that every possible partial DDL failure can be automatically rolled back or repaired.

## Data preservation policy for future migrations

- Prefer additive changes: new tables, nullable columns, safe defaults, and indexes.
- For data transformations, use explicit, reviewed backfills that preserve source values until verification is complete.
- Use an expand-and-contract rollout when changing a column used by a deployed application version.
- Never put `DROP TABLE`, `TRUNCATE`, or destructive data cleanup into a routine feature migration without a separately reviewed retention and recovery plan.
- Test fresh installation and upgrades from supported prior schemas on MySQL and MariaDB before release.
