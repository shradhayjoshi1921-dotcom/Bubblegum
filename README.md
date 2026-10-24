# Bubblegum Chat

A real-time private messaging application built with **PHP 8 + MySQL**, an
optional **Python WebSocket** server for live delivery, and a vanilla
JavaScript front end. It supports one-to-one conversations, contact requests,
presence, read receipts and image/file attachments.

## Directory structure

```
Bubblegum/
├── public/                     # Web document root (only this folder is web-accessible)
│   ├── index.php               # Landing / marketing page
│   ├── login.php               # Authentication
│   ├── register.php            # Account creation
│   ├── profile.php             # Profile + settings (handles its own form actions)
│   ├── chat.php                # Main chat app + in-page AJAX actions
│   ├── home.php                # Simple dashboard
│   ├── logout.php
│   ├── .htaccess               # Public-directory hardening
│   ├── api/                    # JSON API endpoints
│   │   ├── messages/           # send_message, get_messages, delete_message, mark_read
│   │   ├── attachments/        # send_attachment, download_attachment
│   │   ├── contacts/           # get_users, send_req, get_req, accept_req, reject_req
│   │   ├── conversations/      # get_conversations
│   │   └── presence/           # presence (heartbeat), update_status
│   ├── assets/
│   │   ├── css/style.css       # Stylesheet used by home.php
│   │   └── js/socket.js        # WebSocket client (maintained; used by the real-time layer)
│   └── uploads/                # User-uploaded files (git-ignored except .gitkeep)
│       └── chat_attachments/
│
├── app/                        # Application code, never web-accessible
│   ├── bootstrap.php           # Path constants + loads config and database
│   ├── config/config.php       # Database credentials and application constants
│   ├── core/db.php             # Shared mysqli connection ($conn)
│   └── helpers/                # Reserved for shared helper functions
│
├── websocket/                  # Optional real-time server
│   ├── socket_server.py
│   └── requirements.txt
│
├── database/
│   └── bubblegum_chat.sql      # Full MySQL 8 / MariaDB schema
│
├── legacy/                     # Retired v1 code, not loaded by the app (see legacy/README.md)
│   ├── php/
│   ├── js/
│   └── css/
│
├── .htaccess                   # Shared-hosting fallback that routes the root into public/
├── .gitignore
└── README.md
```

## Requirements

- PHP **8.1+** with the `mysqli`, `fileinfo`, `mbstring` and `openssl` extensions
- MySQL **8.x** or MariaDB **10.5+**
- Python **3.9+** with the `websockets` package (only for the real-time server)

## Installation

### 1. Create the database

Import the schema:

```bash
mysql -u root -p < database/bubblegum_chat.sql
```

This creates the `bubblegum_chat` database and all tables.

### 2. Configure the database connection

Edit `app/config/config.php` and set your credentials:

```php
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'bubblegum_chat');
```

### 3. Serve the application

The web server's **document root should point at the `public/` folder**.

- **Apache (production / XAMPP):** set the vhost `DocumentRoot` to `…/Bubblegum/public`.
- **PHP built-in server (quick local run):**

  ```bash
  php -S localhost:8000 -t public
  ```

- **Shared hosting where the document root cannot be changed:** upload the whole
  project and open its URL — the root `.htaccess` rewrites every request into
  `public/` and blocks HTTP access to `app/`, `legacy/`, `database/` and
  `websocket/`.
- **Nginx:** set `root …/Bubblegum/public;` and use `try_files $uri $uri/ /index.php?$query_string;`.

Make sure `public/uploads/` and `public/uploads/chat_attachments/` are writable
by the web server (they already exist and are created automatically on demand).

### 4. Run the WebSocket server (optional)

The app works without it using HTTP, but real-time delivery needs the socket
server, which listens on port `8765`:

```bash
cd websocket
pip install -r requirements.txt
python socket_server.py
```

## JSON API overview

All endpoints live under `public/api/`, require an authenticated session and
return JSON (`{ "success": bool, "message": string, ... }`).

| Group | Endpoint | Method | Purpose |
| --- | --- | --- | --- |
| messages | `api/messages/send_message.php` | POST | Send a text message |
| messages | `api/messages/get_messages.php` | GET | Paginated messages for a conversation |
| messages | `api/messages/delete_message.php` | POST | Soft-delete own message |
| messages | `api/messages/mark_read.php` | POST | Record read receipts |
| attachments | `api/attachments/send_attachment.php` | POST | Upload an image/file message |
| attachments | `api/attachments/download_attachment.php` | GET | Membership-checked file access |
| contacts | `api/contacts/get_users.php` | GET | Search/directory of users |
| contacts | `api/contacts/send_req.php` | POST | Send a contact request |
| contacts | `api/contacts/get_req.php` | GET | List incoming requests |
| contacts | `api/contacts/accept_req.php` | POST | Accept a request (creates a conversation) |
| contacts | `api/contacts/reject_req.php` | POST | Reject a request |
| conversations | `api/conversations/get_conversations.php` | GET | List the user's conversations |
| presence | `api/presence/presence.php` | POST | Chat heartbeat (keeps presence fresh) |
| presence | `api/presence/update_status.php` | POST | Set online/offline/away/busy/invisible |

The chat page also posts `action`-based requests (`send_request`,
`get_requests`, `respond_request`, `start_conversation`) directly to
`chat.php`, which acts as a small front controller for those operations.

## Security notes

- Passwords use `password_hash()` / `password_verify()`; session IDs are stored
  hashed in the database, never in plain text.
- All forms use per-session CSRF tokens.
- API endpoints verify conversation membership before reading or writing data.
- File downloads are membership-checked and resolved inside the uploads root to
  prevent path traversal.
- Keep `app/` outside the web root; the included `.htaccess` files defend it
  when the whole project must be served from one folder.

## Legacy code

First-generation files (the old `rooms` schema, duplicate endpoints and unused
CSS/JS) were moved into `legacy/` rather than deleted. See
[`legacy/README.md`](legacy/README.md) for the full list and rationale.
