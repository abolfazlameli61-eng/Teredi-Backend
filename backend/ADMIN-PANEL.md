# Teredi Admin API

The dashboard client is maintained separately in `mrabolfazl9775-ai/Teredi-Panel`. This backend repository owns every admin API, authorization check, role, migration, and audit record. The panel must never connect directly to MySQL.

## Authentication and first administrator

The dashboard signs in through the existing Teredi OTP flow:

- `POST /api/v1/auth/otp/request`
- `POST /api/v1/auth/otp/verify` with `platform: "web"`
- `GET /api/v1/admin/session` using the returned access token

A normal account receives `403 ADMIN_FORBIDDEN`. There is no public endpoint that can promote an account.

To bootstrap the first administrator, sign in with the intended owner account and obtain its user ID from `GET /api/v1/profile`. After migration `003_admin_moderation_foundation.sql` has been applied, insert the role once in phpMyAdmin:

```sql
INSERT INTO admin_roles
    (user_id, role, permissions_json, granted_by, revoked_at, created_at, updated_at)
VALUES
    ('REPLACE_WITH_OWNER_USER_ID', 'super_admin', NULL, NULL, NULL, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6));
```

A `NULL` `permissions_json` uses the role's default permissions. A JSON array can only reduce the built-in permissions.

## Roles

- `super_admin`: all currently implemented dashboard permissions.
- `admin`: user moderation, account/group verification, report moderation and audit visibility.
- `moderator`: dashboard and report moderation.
- `support`: dashboard and read-only user lookup.

The initial super administrator is provisioned through the trusted database operator. Admin role grant/revoke UI and API are not part of this first dashboard release.

## Implemented endpoints

All endpoints require `Authorization: Bearer ACCESS_TOKEN`.

| Method | Path | Permission | Purpose |
|---|---|---|---|
| GET | `/admin/session` | `view_dashboard` | Admin identity, roles and permissions |
| GET | `/admin/overview` | `view_dashboard` | Dashboard counters |
| GET | `/admin/users?q=&status=&limit=&offset=` | `view_users` | User lookup/list |
| POST | `/admin/users/ban` | `manage_users` | Ban/unban and revoke active sessions |
| POST | `/admin/users/verified` | `verify_accounts` | Verify/unverify an account |
| GET | `/admin/groups?q=&verified=&limit=` | `view_groups` | Group lookup/list |
| POST | `/admin/groups/verified` | `verify_groups` | Verify/unverify a group |
| GET | `/admin/channels?q=&verified=&visibility=&limit=` | `view_groups` | Channel lookup/list |
| POST | `/admin/channels/verified` | `verify_groups` | Verify/unverify a channel |
| GET | `/admin/reports?status=&limit=` | `moderate_reports` | Report review queue |
| POST | `/admin/reports/review` | `moderate_reports` | Update report review status |
| GET | `/admin/audit?limit=` | `view_audit` | Admin action history |

Ban request:

```json
{
  "user_id": "USER_ID",
  "banned": true,
  "reason": "Policy violation",
  "duration_hours": 0
}
```

A duration of zero means an indefinite suspension. Setting `banned` to false lifts the ban.

Verification requests:

```json
{ "user_id": "USER_ID", "verified": true }
```

```json
{ "chat_id": "GROUP_CHAT_ID", "verified": true }
```

Channel verification uses the same moderation permission:

```json
{ "chat_id": "CHANNEL_CHAT_ID", "verified": true }
```

Verification and moderation state changes, system notices and audit records are committed atomically. Account, group and channel verification are independent. Group and channel verification notices are sent to the current owner; account verification notices are sent to the account's system chat.

Report review request:

```json
{
  "report_id": "REPORT_ID",
  "status": "in_review",
  "resolution_note": "Being reviewed"
}
```

Allowed review statuses: `in_review`, `resolved`, `rejected`.

## Deployment boundary

Do not deploy the feature branch or apply migration 003 to the live cPanel database until the backend tests pass, the first administrator is provisioned securely, and deployment is separately approved. The dashboard frontend must call only the API.
