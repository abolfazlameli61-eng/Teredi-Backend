# Teredi Web — Vue 3 API-connected Messenger

A standalone Vue 3 browser client for the existing Teredi backend. This is the experimental user-facing messenger, not the separate admin dashboard.

## Frontend architecture

- Vue 3.5.13 global production build, loaded from jsDelivr.
- Vue app root owns the application lifecycle, reactive client state, authentication visibility, and delegated click/input/keyboard events.
- Existing messenger views and API workflows are retained during the Vue migration so the working feature set is not discarded. Their legacy HTML renderers are being progressively moved into Vue components.
- No Node.js, npm, Vite, or build command is required on cPanel. The client remains static HTML and JavaScript.
- The frontend can be deployed by uploading `index.html` and `app.js` into the web subdomain document root.

## Scope guarantees

- Frontend-only changes under `tools/web-client/`.
- No backend PHP, routes, middleware, environment variables, database schema, migrations, or hosting configuration are changed.
- All network actions call existing routes registered in `backend/routes/api.php`.
- The Android application and its UI are untouched.
- The admin dashboard remains a separate client/repository.

## Implemented user-facing features

- OTP login, rotating refresh-token persistence, logout, and session restoration after refresh.
- Chat list, direct chats, saved messages, text messaging, message history, read/delivered receipts, reply, edit, delete, forward, search, reactions, and pinned messages.
- Media upload and authenticated media retrieval for supported image/audio/document files.
- Draft loading, saving, and deletion; typing status and online-presence heartbeat/status.
- Poll creation, retrieval, and voting.
- Contacts list/search, add/remove, block users through the existing block API, and user reports.
- Group creation, details, member listing, adding/removing members, role changes, member permissions, ownership transfer, leaving, and invite create/revoke/join.
- Channel creation, public discovery/search, join/leave, details, member listing, admin assignment, member bans, ownership transfer, invite create/revoke/join, posts, and post-view recording.
- Profile editing and avatar upload; privacy controls; session listing/revocation; storage usage; account export; explicit two-step account deletion.
- Sync cursor polling and local browser diagnostics. Diagnostics never store OTPs, access/refresh tokens, or message bodies.

## Deliberate boundaries

- Admin endpoints are not exposed in this messenger. They belong to the separate Teredi admin-panel client and remain protected by backend authorization.
- FCM push-token registration is not wired because the repository does not currently provide the required Firebase Web configuration/VAPID setup.
- Updates are polled; this client does not introduce WebSocket infrastructure.
- Audio files supported by the backend can be uploaded. A dedicated in-browser voice recorder is not yet included.
- This is not a public production release. The account-delete control calls the existing destructive API only after the user enters the exact username and confirms again.

## Deploy using cPanel File Manager

Upload **both** files from this folder to the Document Root of `web.teredi.site`, replacing the previous versions:

1. `index.html`
2. `app.js`

Keep both files in the same directory. The page loads `app.js?v=5`; the version query bypasses the previous browser cache. Vue 3 is loaded from jsDelivr by `index.html`; no backend upload is needed.

Then open:

`https://web.teredi.site/?v=5`

No backend file, database, migration, or `.env` change is part of this deployment.

## CORS

The API origin is fixed to `https://core.teredi.site/api/v1`. The browser client requires `https://web.teredi.site` to already be present in the backend's existing CORS allowlist. Do not change backend CORS or `.env` as part of this frontend update.

## Security

- Keep cPanel Directory Privacy enabled while the client is experimental.
- Access tokens stay in JavaScript memory; only the rotating refresh token is stored in browser `localStorage` to preserve sessions across reloads.
- A script running on this origin can access the refresh token. Keep the site protected and do not add untrusted scripts or browser extensions.
- Media retrieval sends the current access token in an authenticated fetch; media URLs are not exposed as unauthenticated links.
- The client uses the live API and production database. Sending messages, uploading media, creating groups/channels, changing settings, voting, revoking sessions, and deleting an account affect real data. Use a dedicated test account and controlled test data.
- Browser diagnostics are local to the current browser and are not uploaded to the backend.

## Release handling

The entire `tools/web-client/` folder is experimental tooling and must be excluded from the backend stable/production package. No backend code depends on it.
