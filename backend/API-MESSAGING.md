# Teredi Backend API Contract

Base URL: `https://core.teredi.site/api/v1/`

## Authentication and response format

- `GET /health`, `POST /auth/otp/request`, and `POST /auth/otp/verify` are public.
- All other API routes require `Authorization: Bearer <access_token>`.
- JSON endpoints use the response envelope `{ "success": true, "data": {}, "meta": [] }`.
- JSON request bodies must use `Content-Type: application/json`.
- Access tokens expire after 15 minutes. Refresh tokens rotate and expire after 30 days.
- Active account bans reject OTP login, access-token authentication, and refresh; active sessions are revoked when a ban is applied.

## Authentication and profile

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/auth/otp/request` | Request phone verification code |
| POST | `/auth/otp/verify` | Verify code and create session; supports `android`, `ios`, and `web` platforms |
| POST | `/auth/refresh` | Rotate access and refresh tokens |
| POST | `/auth/logout` | Revoke current session |
| GET | `/account/export` | Export profile, chats and personal chat settings, up to 10,000 messages, contacts, media metadata, drafts, devices, polls/options and poll votes as JSON |
| GET | `/account/storage` | Read current storage usage, 1 GiB default quota and remaining capacity |
| POST | `/account/delete` | Irreversibly deactivate and anonymize the account; body: `{"confirm_username":"current_username"}`. Sessions and personal data are removed; existing chat history is retained with the sender shown as Deleted Account. Group/channel ownership is transferred to an existing active member where possible. |
| POST | `/devices/push-token` | Update or clear the current device's FCM token (`{"fcm_token":"..."}` or `{"fcm_token":null}`) |
| GET | `/profile` | Read own profile; optional `user_id` returns public profile without phone |
| POST | `/profile/update` | Update username, display name and bio |
| POST | `/profile/avatar` | Upload avatar as multipart field `avatar`; JPEG/PNG/WebP, max 5 MB |
| GET | `/media?id=...` | Authenticated avatar or message-media download |
 
Sensitive account actions:
- `GET /account/export` and `POST /account/delete` require a session created by successful OTP verification within the previous 10 minutes.
- Refreshing an existing access/refresh token pair does not reset this window. If the API returns `REAUTHENTICATION_REQUIRED`, sign in again with OTP and retry using the newly issued access token.
- Account deletion still requires the exact current username in `confirm_username`; the recent-authentication check runs before the deletion body is processed.

Profile update body:
`{"username":"...","display_name":"...","bio":"..."}` (fields may be sent partially).

## Chats, contacts and groups

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/chats` | List the authenticated user's chats, unread count, latest message, group member count, and personal archive/pin/mute state |
| POST | `/chats/settings` | Update personal chat settings; body accepts `chat_id` plus any of `archived` (boolean), `pinned` (boolean), and `muted_until` (ISO-8601 date-time or `null` to unmute) |
| POST | `/chats/direct` | Create or return a one-to-one chat; body: `{"user_id":"..."}` |
| GET | `/chats/saved` | Create once or return the current user's private Saved Messages chat; it appears in `/chats` as `type=saved` |
| GET | `/contacts` | List up to 100 of the current user's contacts; supports `limit` and `offset` |
| GET | `/contacts/search?q=...` | Search active accounts by username or display name |
| POST | `/contacts/add` | Add a user to the current account's contacts; body: `{"user_id":"32-character-user-id"}` |
| POST | `/contacts/remove` | Remove a user from the current account's contacts; body: `{"user_id":"32-character-user-id"}` |
| POST | `/contacts/block` | Block/unblock a user; body: `{"user_id":"...","blocked":true}` |
| POST | `/groups` | Create group; body: `{"title":"...","member_ids":["..."]}` |
| GET | `/groups?chat_id=...` | Read group details |
| GET | `/groups/members?chat_id=...` | List group members and roles |
| POST | `/groups/update` | Update title/photo; body includes `chat_id` and optional `title` or `photo_media_id` |
| POST | `/groups/members/add` | Add members; body: `{"chat_id":"...","user_ids":["..."]}` |
| POST | `/groups/members/remove` | Remove a member; body: `{"chat_id":"...","user_id":"..."}` |
| POST | `/groups/members/role` | Owner assigns `admin` or `member`; body: `{"chat_id":"...","user_id":"...","role":"admin"}` |
| POST | `/groups/leave` | Leave group; owner must transfer ownership first |
| POST | `/groups/transfer-ownership` | Transfer ownership to an existing member |
| POST | `/groups/permissions` | Owner-only member posting controls; body: `{"chat_id":"...","members_can_send_messages":false,"members_can_send_media":false}`. Either boolean can be updated independently. |
| POST | `/groups/invites` | Create a secure invite token; body: `{"chat_id":"...","expires_in_hours":168,"max_uses":100}` |
| POST | `/groups/invites/revoke` | Revoke an invite; body: `{"chat_id":"...","invite_id":"..."}` |
| POST | `/groups/join` | Join with token; body: `{"invite_token":"64-character-token"}` |

Chat settings:
- Archive, pin, and mute state belong to the individual account and do not affect other chat members.
- Pinned chats sort before unpinned chats. Archived chats remain in the chat list with their `archived_at` state so clients can render an Archived section.
- Mute expiry must be in the future and no more than one year away; `null` clears mute.
- Settings are synchronized to the account's other devices using `chat.settings.updated`.

Group rules:
- A group supports up to 500 members; one add request accepts at most 100 IDs.
- The creator is the initial owner. Only owner/admin can update group details or add members.
- Admins can remove regular members; only the owner can manage admin roles or transfer ownership.
- Only a current member can read group details, members, messages, or group media.
- Personal blocks do not prevent group messaging.
- Group owners can independently enable or disable text messages and media messages for regular members. Owners and administrators retain posting access. Permission reads are locked consistently with updates, and changes emit sync events.
- Invite links are created/revoked only by current group owners or administrators. Only a SHA-256 token hash is stored; the raw 256-bit token is returned once at creation. Links expire within 1–720 hours and allow 1–500 successful joins. Join operations lock the invite and group, enforce the 500-member limit, and atomically consume one use. Rejoining as an existing member does not consume a use. Revoked, expired and exhausted links are rejected.

Drafts and Saved Messages:
- `GET /drafts?chat_id=...` reads the current user's draft for a chat.
- `POST /drafts` saves a per-account draft; body: `{"chat_id":"...","body":"...","reply_to_message_id":"optional-message-id"}`. Draft text is limited to 10,000 characters and is synchronized only to the same account's devices.
- `POST /drafts/delete` with `{"chat_id":"..."}` clears the current user's draft.
- Drafts are private to the account and do not appear to other chat members.

## Messages and receipts

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/messages?chat_id=...&limit=50&before_id=...` | Fetch history, oldest first within the returned page; includes sender verification, media metadata and receipt counts |
| POST | `/messages/send` | Send text or an uploaded media item; image messages may include a shared `media_group_id` (32-character hex) to group images into an album |
| POST | `/messages/edit` | Edit own message; channel owners or admins with `can_edit_posts` can edit channel posts |
| POST | `/messages/delete` | Soft-delete own non-system message; channel owners or admins with `can_delete_posts` can delete channel posts |
| POST | `/messages/delivered` | Mark an incoming message delivered |
| POST | `/messages/read` | Mark incoming messages through a message as read |
| GET | `/messages/reactions?chat_id=...&message_ids=id1,id2` | Read reaction counts and whether the current user reacted; up to 100 message IDs |
| POST | `/messages/reactions` | Add or remove a reaction; body: `{"message_id":"...","emoji":"👍","action":"add"}` |
| GET | `/messages/pins?chat_id=...` | List pinned messages in a chat |
| POST | `/messages/pins` | Pin or unpin a message; body: `{"chat_id":"...","message_id":"...","action":"pin"}` |
| GET | `/messages/search?chat_id=...&q=...&limit=30&before_id=...` | Search message text and captions within one chat; query must contain 3–100 characters |
| POST | `/messages/forward` | Forward a message; body: `{"message_id":"...","target_chat_id":"...","client_message_id":"unique-id"}` |
| GET | `/sync?cursor=0&limit=100` | Pull ordered per-user events after a sequence cursor |

Text message body:
`{"chat_id":"...","client_message_id":"unique-id","message_type":"text","body":"Hello"}`

Media message body:
`{"chat_id":"...","client_message_id":"unique-id","message_type":"image","media_id":"32-character-media-id","body":"Optional caption","media_group_id":"optional-32-character-album-id"}`

Album images are uploaded individually and sent as ordinary image messages with the same `media_group_id`; the history response includes that identifier so clients can render adjacent items as one album. Only image messages may carry an album identifier, and the backend serializes writes to enforce a maximum of 10 images per album.

Allowed message types: `text`, `image`, `voice`, `file`. The client must upload media first and then send its returned `media_id`. Reusing a `client_message_id` with different content returns `IDEMPOTENCY_CONFLICT`; an exact retry returns the original message ID without creating a duplicate.

Polls:
| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/polls` | Create a poll message in a direct or group chat |
| GET | `/polls?message_id=...` | Read poll options, vote counts and the current account's selections |
| POST | `/polls/vote` | Submit or replace the current account's vote |

Create body:
`{"chat_id":"...","client_message_id":"unique-id","question":"...","options":["Option A","Option B"],"is_anonymous":true,"allows_multiple":false,"closes_at":"optional UTC YYYY-MM-DD HH:MM:SS"}`
Vote body:
`{"poll_id":"32-character-poll-id","option_ids":["32-character-option-id"]}`
Polls accept 2–10 unique options (1–100 characters each). Questions are limited to 300 characters. Multiple selections are accepted only when enabled. A vote replaces the account's previous selections. Closed polls reject new votes. The API always returns aggregate counts and the current user's selection. Anonymous polls never expose voter identities; when `is_anonymous=false`, each option also includes voter IDs, usernames and display names (never phone numbers). Poll creation is limited to direct and group chats; channel polls are not enabled.

Reaction API:
- Supported reactions: `👍`, `❤️`, `😂`, `😮`, `😢`, `🙏`, `🔥`, `🎉`, `👎`, `👏`.
- Send `action=add` or `action=remove`. Repeating the same action is safe and does not create duplicate reactions or duplicate sync events.
- Only current chat members can read or change reactions. Deleted messages and system messages cannot be reacted to.
- Reaction changes are delivered to every chat member, including the acting account's other signed-in devices, through the `message.reaction` sync event. Channel owners can disable reactions for a channel.

Forwarding and search:
- Forwarding copies the original text or media reference into a new message authored by the forwarding user and retains the source-message reference for attribution.
- Both the source chat and destination chat must still contain the forwarding user. Deleted/system messages and system chats cannot be forwarded; direct chats with an active block cannot be used as source or destination.
- `client_message_id` makes forwarding retries idempotent. Reusing it for different forwarded content returns `IDEMPOTENCY_CONFLICT`.
- Search is scoped to one chat the user currently belongs to, returns non-deleted non-system messages, supports bounded pagination (`limit` 1–50 and exclusive `before_id` cursor), and treats the query as literal text rather than a SQL wildcard pattern.

Pinned messages:
- A chat can contain multiple pinned messages; the same message can only be pinned once in a chat.
- In direct chats, either participant can pin or unpin. In groups and channels, only owners and administrators can do so; the permission is rechecked while the chat is locked in the transaction.
- Deleted and system messages cannot be pinned. Pin and unpin changes are broadcast to all current chat members as `message.pinned` and `message.unpinned` sync events.

Receipt bodies:
- Delivered: `{"chat_id":"...","message_id":"..."}`
- Read: `{"chat_id":"...","message_id":"..."}`

## Media uploads and storage

Upload using `POST /media/upload` with multipart field `file`. The server identifies MIME type from file contents, not the filename.

| Media | Accepted types | Maximum upload size |
| --- | --- | ---: |
| Images | JPEG, PNG, WebP | 10 MB |
| Voice/audio | OGG, WebM, MP3, M4A, AAC, WAV | 20 MB |
| Documents | PDF, TXT, CSV, ZIP/7Z/RAR, RTF, DOC/DOCX, XLS/XLSX, PPT/PPTX, ODT/ODS/ODP and generic binary attachments | 25 MB |

- Files are stored outside the public document root and served only through authenticated `GET /media?id=...`.
- Image uploads are resized to a maximum 1920 px edge and converted to WebP (quality 80) when the host's GD/WebP support is available. JPEG/PNG compression is used as a fallback where supported. Avatars are resized to a maximum 512 px edge.
- If the required image extension is unavailable, the original valid image is stored. Audio and document files are not transcoded; preserving their contents is safer than lossy or unsupported conversion.
- Avatar images are available to authenticated users as public profile media. A media item attached to a message or group photo is accessible only to current members of that chat. Unattached uploads remain accessible only to their owner.
- Each account has a 1 GiB default storage quota. `GET /account/storage` reports used and remaining bytes; uploads are serialized per account during quota checks so concurrent uploads cannot exceed the quota. Avatar and message media both count toward usage.
- Upload limits must also be compatible with the hosting provider's PHP `upload_max_filesize` and `post_max_size` settings.
- Voice uploads may include multipart `duration_ms` (100–3,600,000); the value is validated and returned with media metadata. It is client-supplied metadata, not server-measured audio duration.
- Upload requests opportunistically remove at most 20 media records older than 30 days that are no longer referenced by active messages, group photos or account avatars. This requires no cron job.

## Reports and moderation

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/reports` | Report an account, group, channel or message; channel reports use `target_type=channel` |
| POST | `/contacts/block` | Block/unblock a user |

Report body:
`{"target_type":"message","target_id":"...","reason":"spam","details":"Optional context"}`

Allowed reasons: `spam`, `harassment`, `violence`, `sexual_content`, `impersonation`, `other`.

## Admin API

Admin routes are documented in [ADMIN-PANEL.md](ADMIN-PANEL.md). They use the same bearer authentication and enforce backend role permissions. The admin frontend is a separate repository and does not connect to MySQL.

## API rate limits

Rate limits are enforced by source IP using persistent database buckets. `GET /health` is exempt. Route-specific limits override the general per-method limit:

| Request class | Limit |
| --- | ---: |
| General API requests, per HTTP method | 120 per 60 seconds |
| Account message sends, per user | 40 per 60 seconds |
| Identical text messages in one chat, per user | 5 per 60 seconds |
| Poll creation, per user | 10 per 60 seconds |
| Poll votes, per user | 30 per 60 seconds |
| Draft writes, per user | 60 per 60 seconds |
| Account export, per IP | 2 per hour |
| Account deletion, per IP | 2 per hour |
| `POST /auth/otp/request` | 5 per 15 minutes |
| `POST /auth/otp/verify` | 10 per 15 minutes |
| `POST /messages/send` | 60 per 60 seconds |
| `POST /media/upload` | 12 per 5 minutes |
| `GET /contacts/search` | 30 per 60 seconds |
| `GET /contacts` | 60 per 60 seconds |
| `POST /contacts/*` | 30 per 60 seconds |
| `POST /reports` | 10 per hour |
| Group write requests | 30 per 60 seconds |

When a limit is exceeded, the API returns HTTP 429 with `error.code=RATE_LIMITED` and a `Retry-After` header. Existing authentication-specific throttling remains in place as an additional control.

## Synchronization and current transport boundary

- Every operation verifies the bearer token and relevant chat membership on the server.
- Message sends use the unique `(chat_id, sender_id, client_message_id)` key for idempotency.
- Sync events are stored per account (not per device). Events are emitted for the acting account as well as other chat members where relevant, so every signed-in device for the same account can consume the same cursor and observe that account's own sends, edits, deletions and read-state changes. Clients persist `next_cursor` and poll `/sync` again from that cursor.
- Read cursors never move backwards.
- The current shared-hosting backend uses cursor-based polling. Device FCM tokens can be registered during OTP login or refreshed through `/devices/push-token`. Optional outbound FCM push delivery is best-effort after message commit and requires private server-side credentials; WebSocket delivery is not enabled.
- Voice/video calling, stories and bots are not included in this release.

## Channels (MVP)

| Method | Path | Purpose |
| --- | --- | --- |
| POST | \`/channels\` | Create a public or private broadcast channel; body: \`{"title":"...","about":"...","visibility":"public|private","username":"public_name"}\` |
| GET | \`/channels/search?q=...&limit=30&before_id=...\` | Search public channels by username, title or about text; query must contain 2–64 characters; returns public channels only with stable cursor pagination |
| GET | \`/channels?chat_id=...\` or \`GET /channels?username=...\` | Read channel details and membership state; private channels are hidden from non-members |
| POST | \`/channels/update\` | Owner updates title/about/visibility/username/reaction setting; body includes \`chat_id\` |
| POST | \`/channels/join\` | Join a public channel; body: \`{"chat_id":"..."}\` |
| POST | \`/channels/leave\` | Leave a channel; owners must transfer ownership first |
| GET | \`/channels/members?chat_id=...\` | List channel members and roles (members only) |
| POST | \`/channels/admins\` | Owner grants/revokes admin and granular permissions; body: \`{"chat_id":"...","user_id":"...","enabled":true,"permissions":{"can_post":true,"can_edit_posts":true,"can_delete_posts":true,"can_manage_members":false,"can_manage_info":false,"can_invite":true}}\` |
| POST | \`/channels/invites\` | Owner/admin creates a private invite; body: \`{"chat_id":"...","expires_in_hours":168,"max_uses":100}\` |
| POST | \`/channels/invites/join\` | Join by invite; body: \`{"invite_token":"64-character-token"}\` |
| GET | \`/channels/posts?chat_id=...&limit=50&before_id=...\` | Read channel posts, newest first; public posts can be read without joining |
| POST | \`/channels/posts\` | Publish a post; body uses \`chat_id\`, \`client_message_id\`, \`message_type\`, optional \`body\` and \`media_id\` |
| POST | \`/channels/posts/views\` | Record a unique account view; body: \`{"message_id":"..."}\` |

Channel rules:
- Channels are stored as a distinct \`chats.type='channel'\` conversation type. Existing groups and direct chats keep their existing behavior.
- Membership uses the existing chat membership table. Owners and admins can publish; regular members cannot send messages. The generic \`/messages/send\` route enforces the same rule, so it cannot be used to bypass broadcast-only posting.
- Channel admin permissions are explicit and default to posting/editing/deleting/inviting enabled, with member and channel-info management disabled. Only the owner can grant or revoke admins; authorized admins can manage channel info or regular members only when those permissions are granted.
- Owners can transfer ownership to an existing member. The previous owner becomes an administrator with full channel permissions. Owners and authorized member managers can ban regular members; active bans block both public joins and invite-link joins. An owner can revoke a ban even after the banned account has left the member list.
- Channel verification is managed by the admin API; the channel's verified flag is returned with its details.
- Public channels require a unique username on creation. Private channels can be joined only with a valid invite token. Invite tokens are cryptographically random, stored only as SHA-256 hashes, expire within 1–720 hours and support 1–50,000 successful new memberships.
- Channel post creation is idempotent per sender and client message ID. Uploaded media must belong to the publishing account and match the declared media type.
- Channel posts use the existing message/media storage model. Broadcast posts do not create per-subscriber read-receipt rows; `POST /messages/read` updates only the member's private unread cursor, while delivered/read receipts are not emitted. Member updates are delivered through account-scoped sync events.
- View counts are unique per account per post, stored in \`channel_post_views\`; repeat views do not inflate the count.
- Reactions are enabled by default and use the existing reaction endpoints. Membership is required to react. Channel pinning uses the existing pin endpoint; only owners/admins may pin.
- Linked discussion groups are reserved in the schema for a later optional feature; discussion replies/comments are not part of this MVP.



## Account sessions, privacy, presence and typing

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/account/sessions` | List up to 50 active sessions for the current account; identifies the current session |
| POST | `/account/sessions/revoke` | Revoke one owned session; body: `{"session_id":"..."}` |
| POST | `/account/sessions/revoke-others` | Revoke all other sessions while keeping the current one |
| GET | `/account/privacy` | Read last-seen, online visibility and read-receipt preferences |
| POST | `/account/privacy` | Partially update `last_seen_visibility` and/or `online_visibility` (`everyone`, `contacts`, `nobody`) and/or `read_receipts_enabled` (boolean) |
| POST | `/presence` | Presence heartbeat: `{"online":true}`; send periodically (45-second online TTL), or `{"online":false}` when leaving |
| GET | `/presence?user_ids=id1,id2` | Read privacy-filtered presence for 1–50 users; `contacts` means the target account has explicitly added the requesting account to its contacts |
| POST | `/typing` | Set typing state: `{"chat_id":"...","typing":true}`; expires automatically after 8 seconds |
| GET | `/typing?chat_id=...` | List active typing users in a chat |

Contacts are directional: adding a user adds them to your own contact list; to share your own presence under a `contacts` privacy setting, the other account must also add you. Removing a contact removes only your own relationship. A blocked pair cannot be added and presence is hidden in both directions while the block exists; blocking also removes the blocker's contact entry. Contact changes emit account-scoped sync events.

Presence and typing are database-backed with short expiry windows and opportunistic cleanup; no cron or WebSocket service is required. Typing is visible only to members of the same chat. Presence responses apply each user's independent online and last-seen visibility settings.

## Push notifications

The backend can send Firebase Cloud Messaging HTTP v1 notifications after a new message has committed. Configure `FCM_SERVICE_ACCOUNT_JSON_BASE64` with the Base64-encoded Firebase service-account JSON in the server-side environment only. The service account needs Firebase Cloud Messaging permissions. Notifications contain a generic preview-free message and message identifiers; muted chats are excluded. If credentials are absent, message sending continues normally without push delivery. Invalid/unregistered device tokens are cleared automatically.


## Administrator role management

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/admin/roles` | List active administrator roles (requires `manage_admins`) |
| POST | `/admin/roles` | Grant or revoke a role; body: `{"user_id":"...","role":"admin|moderator|support|super_admin","enabled":true}` |

Only super administrators have `manage_admins`. Self-role changes are rejected, role changes are serialized, and the final active super administrator cannot be removed. Each actual change is audited and sends a system notice to the affected account. The initial super administrator remains a controlled deployment/bootstrap operation and is not exposed as a public setup endpoint.
