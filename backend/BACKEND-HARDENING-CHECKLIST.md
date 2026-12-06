# Backend Hardening Checklist

Target branch: `teredi/portable-production-release`  
Working branch: `security/backend-concurrency-otp-upload-phase-7`  
Runtime baseline: PHP 8.1, MySQL 8.0, MariaDB 10.11 / 11.4

This is a source-code and CI checklist. A checked item means the corresponding code or automated test was reviewed/updated; it does **not** imply a live production penetration test or hosting verification.

## Phase 1 — Critical account and request-path protections

- [x] Require a session created by successful OTP verification within the previous 10 minutes for account export.
- [x] Require recent OTP authentication before irreversible account deletion.
- [x] Keep refresh-token rotation from resetting the recent-authentication window.
- [x] Add integration regression coverage proving stale sessions are rejected and account data remains unchanged.
- [x] Document the `REAUTHENTICATION_REQUIRED` API behavior.
- [x] Fail closed if a rate-limit upsert succeeds but its persisted state cannot be read.
- [x] Add a contract assertion for the rate-limiter fail-closed path.
- [x] Flush a committed message response before optional FCM delivery when PHP-FPM exposes `fastcgi_finish_request()`.
- [x] Add a contract assertion for response/FCM ordering.

## Phase 2 — Access-control audit (in progress)

- [x] Review chat and message reads/writes for per-user membership scoping, including sync event ownership.
- [x] Review group member/role/ownership mutations for in-transaction role rechecks.
- [x] Recheck group membership and owner status under row locks before leaving a group.
- [x] Recheck channel administrator role and `can_invite` permission under a membership row lock before creating or revoking invite links.
- [x] Add source-contract regression checks for the group-leave and channel-invite authorization locks.
- [x] Revalidate the acting administrator's current `manage_users` permission inside the moderation transaction.
- [x] Lock the target user row and recheck active administrator roles before banning or unbanning the account.
- [x] Add regression contracts for admin moderation and channel invite redemption checks.
- [x] Extract media visibility into a dedicated policy used by the download endpoint.
- [x] Add database integration cases for private-group and private-channel media, public-channel media, owner-only unlinked uploads, public avatars, and deleted message references.
- [ ] Exercise IDOR checks for every user-, chat-, group-, channel-, media-, and admin-scoped route.
- [x] Add authenticated cross-account negative route tests proving outsiders cannot read private group message history, group details, group members, reactions, pins, or private channel posts.
- [x] Add behavioral IDOR checks for outsider access to private drafts, polls, typing indicators, media download, account sessions, and admin session; verify presence privacy filtering.
- [x] Add source-contract checks for message edit/delete, receipts, contact ownership, draft/poll membership, session ownership, presence privacy, admin permissions, and media download policy.
- [ ] Extend behavioral mutation coverage for message writes, receipts, polls, drafts, contacts, and account/session mutations using a controllable request-body harness.
- [ ] Add behavioral negative tests for role escalation, invite replay, banned users, and revoked sessions.
- [x] Add cross-account media policy integration tests with isolated owner, member, and outsider fixtures.
- [x] Add database integration coverage for logged-out refresh-token rejection and currently banned versus expired-ban session behavior.
- [x] Add regression contracts for group/channel administrator role boundaries and atomic group-invite use consumption.
- [ ] Review remaining authorization time-of-check/time-of-use windows in channel membership and other moderation flows.
- [x] Serialize OTP send/verification per phone with one shared MySQL advisory lock; add cross-connection contention regression coverage.
- [x] Fail closed when the persisted authentication rate-limit row cannot be read.
- [x] Preserve structured MsgWay invalid-code responses on HTTP 4xx so failed attempts are still counted; keep 5xx/provider failures distinct.
- [x] Confirm OTP request flow does not query account existence before sending a code; banned-account detail is disclosed only after successful phone verification.
- [x] Add an integration regression proving a crafted media storage path cannot escape the uploads directory.
- [x] Require exact `application/json` media type (allowing parameters) and continue enforcing actual raw-body size.
- [x] Verify upload validation uses server-side MIME detection, genuine PHP uploads, bounded file sizes and image dimension limits; supported archives are stored without extraction.
- [x] Prevent browser caching of private chat media while retaining bounded public-avatar caching.
- [x] Add HSTS to API responses and assert exact-origin CORS allowlisting, frame denial and MIME sniffing protection.
- [ ] Verify actual HTTPS/HSTS delivery, proxy/IP trust and PHP/server request-size limits against hosting configuration.
- [ ] Verify secrets never enter source control, package artifacts, API responses, or diagnostic logs.
- [ ] Review exception traces and third-party provider error handling for information disclosure.

## Phase 3 — Performance and growth

- [ ] Replace sequential FCM delivery with bounded concurrent delivery or a durable queue; define retry and invalid-token behavior.
- [ ] Measure `listChats`, message history, sync polling, contact search, public-channel search, and message search with representative data.
- [ ] Capture MariaDB/MySQL `EXPLAIN` plans and add only evidence-backed indexes.
- [ ] Define retention and bounded cleanup for `sync_events`, `api_rate_limits`, `auth_rate_limits`, and other expiring state.
- [ ] Review large fan-out operations for channels/groups and establish documented member/event limits.
- [ ] Test simultaneous message sends, OTP verification, media uploads, and quota checks.
- [ ] Measure response latency, peak memory, and database query count under load.

## Phase 4 — Architecture and ownership boundaries

- [ ] Keep HTTP controllers limited to parsing, validation, orchestration, and response formatting.
- [ ] Move messaging, group, channel, account, and moderation use-cases into focused services.
- [ ] Move reusable SQL into repositories with explicit query boundaries.
- [ ] Centralize resource authorization in policies/services and test each policy independently.
- [ ] Keep SMS, FCM, storage, and other external integrations behind provider interfaces.
- [ ] Define transaction ownership and idempotency rules for each mutating use-case.
- [ ] Document ownership of API contracts, migrations, background work, diagnostics, and release packaging.

## Phase 5 — Reliability, observability, and release

- [ ] Confirm diagnostic logging is disabled or removed from the stable release according to the release policy.
- [ ] Ensure test diagnostics redact credentials, OTPs, tokens, phone numbers, emails, and message bodies.
- [ ] Add bounded log retention/rotation if diagnostics remain enabled in a test deployment.
- [ ] Add dependency vulnerability auditing and static analysis to CI.
- [ ] Keep PHP syntax, feature contracts, migration tests, and database integration tests green on all supported database versions.
- [ ] Verify deployment package contents exclude `.env`, test tooling, and temporary artifacts.
- [ ] Validate backup restoration in a disposable environment before any production schema change.
- [ ] Run a controlled production smoke test using non-destructive endpoints and a dedicated test account.
- [ ] Review rollback instructions and release notes before deployment.

## Production-only checks (not verifiable from GitHub)

- [ ] Confirm actual PHP version/extensions and PHP-FPM behavior on cPanel.
- [ ] Confirm `core.teredi.site` HTTPS, certificate chain, and response security headers.
- [ ] Confirm actual `.env` values without exposing secrets.
- [ ] Confirm storage directory permissions and that uploads are outside the document root.
- [ ] Confirm database user privileges follow least privilege.
- [ ] Run read-only health/database checks and inspect real query plans.
- [ ] Confirm the latest database backup can be restored.
- [ ] Verify SMS and FCM delivery with controlled accounts/devices.
- [ ] Confirm no test-only installer, debug endpoint, or test client is exposed publicly.

## Current guardrails

- No production deployment or hosting configuration changes are authorized by this checklist.
- No production database migration or destructive test is authorized.
- Backend changes remain isolated on the working branch until reviewed and explicitly approved.
- A successful CI run is not evidence of live-host correctness or penetration-test completion.
