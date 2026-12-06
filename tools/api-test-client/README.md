# Teredi API Test Client

Standalone browser-based test client for the API routes registered in `backend/routes/api.php`.

## Deploy on the existing cPanel host

1. Download `index.html` from this folder.
2. In cPanel File Manager, open the backend public document root:
   `/home/teredisi/core.teredi.site/public/`
3. Create a folder named `api-tester`.
4. Upload `index.html` into that folder.
5. In cPanel, open **Directory Privacy**, select `public/api-tester`, enable password protection, and create a dedicated username/password. Do not reuse the hosting or database password.
6. Open `https://core.teredi.site/api-tester/` and sign in to the directory-protection prompt.

The page defaults to `https://core.teredi.site/api/v1`. Hosting it under the same origin avoids the need to change `CORS_ALLOWED_ORIGINS`. Do not deploy this page on a public, unprotected directory. If you choose a different origin, add only that exact HTTPS origin to the server-side `.env` CORS allowlist and reload the API configuration as required by the host.

## Security notes

- The access and refresh tokens exist only in the current page's JavaScript memory. Refreshing or closing the page clears them.
- OTPs and tokens are entered directly into the protected browser page; never paste them into chat or source files.
- This client does not read the server-side `.env`, database, or log files.
- Requests marked as write or sensitive require the explicit confirmation checkbox.
- Account deletion is intentionally disabled. Logout, session revocation, message deletion, ownership transfer, moderation, and other sensitive operations are visibly marked and require confirmation.
- Use only controlled test data. This page sends requests to the configured API host; it is not a mock server.

## Current scope and limitations

- The navigation includes every route registered in the current `backend/routes/api.php`.
- JSON and query-string requests are supported. Media upload supports multipart file fields `file` and `avatar`.
- The request body is editable JSON. Example bodies are starting templates, not a substitute for the validation rules in each controller; confirm required fields and enum values against the controller before running a write request.
- The page includes a one-click safe scan of the registered GET endpoints. It runs sequentially using the signed-in session and reports HTTP results. Endpoints that require IDs/query parameters may return validation or not-found responses and must be reviewed with valid test data.
- The automatic scan never sends POST/PUT/PATCH/DELETE business operations. Write and sensitive operations remain manual and require the confirmation checkbox. It does not claim that any production endpoint has already been exercised.
- Admin endpoints require a user account that has an active admin role and the relevant permission.
- The media download endpoint returns binary content; use it to inspect the HTTP response, not as a file-save workflow in this initial client.
