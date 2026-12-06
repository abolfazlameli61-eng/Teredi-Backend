# Teredi Backend Readiness

Status: backend MVP implementation is substantially complete. The current work is the portable production-release hardening pass on `teredi/portable-production-release`. This branch is not yet approved for production deployment.

## Implemented backend capabilities

- PHP 8.1, MySQL/MariaDB, OTP authentication and session/token architecture.
- Profile read/update and avatar upload; avatar images are resized and recompressed when GD/WebP support is available.
- Direct chats with concurrent-creation protection, contact search, account blocking and server-side block enforcement.
- Group creation, group details/member listing, title/photo updates, member add/remove, owner/admin/member roles, leaving and ownership transfer, posting permissions and secure invite links.
- Public/private broadcast channels with usernames, channel photos/about, owner/admin roles and granular permissions, hashed invite links with revoke/expiry/use limits, ownership transfer, member bans, text/media posts, post edit/delete moderation, unique per-account views, reactions, pins, public-media access and admin verification.
- Text, image, voice and file messages; replies; idempotent sends; edit/delete rules; delivery/read receipts; cursor-based synchronization.
- Authenticated media storage outside the public document root. Uploads are MIME-inspected, size-limited and access-checked against current chat membership. Images are resized to a 1920 px maximum edge and converted to WebP where supported; avatars use a 512 px maximum edge. The original is retained when re-encoding would increase file size.
- Account/group/channel/message reports, user blocks, account and channel bans, independent account/group/channel verification, audit records and system notices.
- Admin API for dashboard session, overview, user/group moderation, reports, audit, and controlled administrator role grant/revoke/list with last-super-admin protection.
- FCM device-token registration/refresh/removal and Firebase Cloud Messaging HTTP v1 delivery for new messages (optional server-side service-account configuration; preview-free notifications; muted chats excluded; invalid tokens cleared).
- Account session listing/revocation, privacy controls for online/last-seen/read receipts, database-backed presence heartbeat, chat-scoped typing indicators with expiry, saved messages, drafts, grouped image messages, polls, account export/deletion, quotas and anti-spam controls.

## Previously verified automated coverage

Earlier CI runs on the backend feature and migration branches passed PHP 8.1 checks and database integration suites against MySQL 8.0, MariaDB 10.11, and MariaDB 11.4.13. Those runs covered Composer validation/install, PHP lint, feature contract checks, SMS provider tests, migrations, and selected database/auth integration paths.

**The current portable-release branch requires its own CI run after the browser-installer changes.** Earlier CI results do not certify this branch or the live hosting environment.

## Current portable-release changes

- Environment template uses generic host, API path, database name, and database user placeholders; CORS origins default to empty.
- cPanel deployment package is domain-independent and excludes the server-side `.env`.
- Database migrations are performed through a protected HTTPS browser installer at `/installer.php`; no SSH, Terminal, Cron, CLI command, or hosting-support execution is required.
- The installer is disabled by default, checks an explicit server-side database allowlist and temporary high-entropy key, uses session-bound CSRF and same-origin checks, requires explicit backup acknowledgement and exact database-name confirmation, applies one migration per request, pauses API traffic while schema changes are active, and records failed/interrupted runs to block unsafe retries.
- The installer automatically locks itself after completion. The operator must also disable its environment flag and clear the temporary key in cPanel.

## Deployment and database status

- `main` has not been changed or merged.
- No production backend files or production database schema/data have been changed by this release-preparation work.
- The production database migration state was previously inspected as migrations 001 and 002 recorded, with migrations 003–015 pending. This must be rechecked against the live database before execution.
- The user has stated that backend and database backups exist. Their restore integrity has not been independently verified in a live restore test.
- The currently deployed `/lab` package must not be assumed to be safe for production use merely because its URL is reachable; it was configured to use the main database and its schema was previously identified as behind the newer backend source.

## Required gates before production release

1. Complete portability and security review on this branch.
2. Run branch CI and verify the generated generic cPanel package.
3. Confirm the exact production host, document root, PHP version/extensions, database name, and server-side `.env` configuration without exposing secrets in chat.
4. Take a fresh production database backup and verify that the hosting provider can restore it.
5. Obtain explicit approval for the exact production deployment and database migration.
6. Upload the approved package with cPanel File Manager, configure the temporary browser-installer settings in the server-side `.env`, and apply migrations through the HTTPS installer. No CLI process is part of the release path.
7. Disable the installer and remove its temporary key immediately after completion.
8. Verify the migration ledger, required schema, health endpoint, authenticated API flows, and data preservation before declaring the backend stable.
9. Bootstrap the first `super_admin` through the trusted procedure documented in `ADMIN-PANEL.md`.

## Known transport and feature boundaries

- The shared-hosting API currently uses cursor-based polling through `GET /sync`. WebSocket delivery is not enabled.
- FCM push delivery is optional and best-effort after message commit; it requires private server-side Firebase service-account configuration. No worker or cron job is required.
- Audio and document files are not transcoded; preserving their original data is intentional. Image optimization depends on the host's GD/WebP capabilities.
- Calls, stories, bots, and linked channel discussion groups are not included in this MVP.

## Client integration gate

Do not begin Android, Web, or admin-panel client integration until the backend release is stable and its API contract has been checked against the clients' requirements. Separate frontend repositories must remain frontend-only; backend APIs, authorization, roles, permissions, and database changes stay in this repository.
