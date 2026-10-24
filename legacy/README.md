# Legacy / archived code

Everything in this folder is **retired first-generation code**. It is kept for
reference only and is **not loaded by the application** — nothing in `public/`
or `app/` includes these files. They are preserved verbatim, so some of them
reference database tables, columns or constants that no longer exist and will
not run against the current `bubblegum_chat` schema.

## Why each file was archived

### `php/`
| File | Reason |
| --- | --- |
| `get_messages_attachments.php` | Byte-for-byte duplicate of the active `public/api/messages/get_messages.php`; never referenced. |
| `encryption.php` | Depends on `ENCRYPTION_KEY` / `ENCRYPTION_METHOD` constants that are not defined anywhere. |
| `validator.php` | Standalone validation helpers; never `include`d by any active script. |
| `helpers.php` | `getOrCreateRoom()` targets the old `rooms` table that was removed in the v2 schema. |
| `helpers_room.php` | Old room-creation endpoint built on the removed `rooms` table. |
| `upload_image.php` | Inserts into a `messages.image` column that does not exist in v2. Superseded by `api/attachments/send_attachment.php`. |
| `download_file.php` | Uses an undefined `UPLOAD_DIR` constant. Superseded by `api/attachments/download_attachment.php`. |

### `js/`
| File | Reason |
| --- | --- |
| `chat.js` | Old 1-second polling client. The active chat UI ships its own inline JavaScript in `public/chat.php`. |
| `script.js` | Old global theme / chat helpers, unused. |
| `theme-toggle.js` | Duplicate old theme toggle, unused. |
| `socket_client.js` | Minimal first WebSocket client. The maintained client is `public/assets/js/socket.js`. |

### `css/`
`chat.css`, `dark-theme.css`, `responsive.css` and `theme.css` styled the old
rooms-based UI and are not linked by any current page. The only external
stylesheet still in use is `public/assets/css/style.css` (loaded by `home.php`).

> These files intentionally keep their original (now-broken) relative includes.
> Delete this whole folder once you are confident nothing here is needed.
