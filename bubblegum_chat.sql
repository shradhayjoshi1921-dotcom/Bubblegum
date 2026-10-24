-- ============================================================
-- Bubblegum Chat — Elite Database v2
-- MySQL 8.x / MariaDB 10.5+
-- ============================================================

CREATE DATABASE IF NOT EXISTS bubblegum_chat
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE bubblegum_chat;

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS reports;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS blocked_users;
DROP TABLE IF EXISTS contacts;
DROP TABLE IF EXISTS message_reactions;
DROP TABLE IF EXISTS message_reads;
DROP TABLE IF EXISTS message_attachments;
DROP TABLE IF EXISTS messages;
DROP TABLE IF EXISTS conversation_members;
DROP TABLE IF EXISTS conversations;
DROP TABLE IF EXISTS login_activity;
DROP TABLE IF EXISTS user_sessions;
DROP TABLE IF EXISTS user_settings;
DROP TABLE IF EXISTS users;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- 1. USERS
-- ============================================================
CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    email VARCHAR(150) NOT NULL,
    password VARCHAR(255) NOT NULL,

    profile_pic VARCHAR(255) DEFAULT NULL,
    bio VARCHAR(255) DEFAULT NULL,

    status ENUM('online','offline','away','busy','invisible')
        NOT NULL DEFAULT 'offline',

    last_seen DATETIME NULL,

    is_verified TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    is_admin TINYINT(1) NOT NULL DEFAULT 0,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    INDEX idx_users_status (status),
    INDEX idx_users_last_seen (last_seen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 2. USER SETTINGS
-- ============================================================
CREATE TABLE user_settings (
    user_id BIGINT UNSIGNED PRIMARY KEY,

    theme ENUM('light','dark','system')
        NOT NULL DEFAULT 'system',

    notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
    sound_enabled TINYINT(1) NOT NULL DEFAULT 1,
    read_receipts_enabled TINYINT(1) NOT NULL DEFAULT 1,
    typing_indicator_enabled TINYINT(1) NOT NULL DEFAULT 1,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_settings_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 3. USER SESSIONS
-- Stores application login sessions / device sessions.
-- Never store a raw session token here; store a hash.
-- ============================================================
CREATE TABLE user_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,

    session_token_hash CHAR(64) NOT NULL,

    ip_address VARCHAR(45) DEFAULT NULL,
    user_agent VARCHAR(500) DEFAULT NULL,
    device_name VARCHAR(150) DEFAULT NULL,

    last_activity DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_session_token (session_token_hash),
    INDEX idx_sessions_user (user_id),
    INDEX idx_sessions_expiry (expires_at),

    CONSTRAINT fk_sessions_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 4. LOGIN ACTIVITY
-- ============================================================
CREATE TABLE login_activity (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,

    email_attempted VARCHAR(150) DEFAULT NULL,

    event_type ENUM(
        'login_success',
        'login_failed',
        'logout',
        'session_expired'
    ) NOT NULL,

    ip_address VARCHAR(45) DEFAULT NULL,
    user_agent VARCHAR(500) DEFAULT NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_login_user (user_id),
    INDEX idx_login_created (created_at),

    CONSTRAINT fk_login_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 5. CONVERSATIONS
-- Supports private chats AND groups.
-- ============================================================
CREATE TABLE conversations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    type ENUM('private','group')
        NOT NULL DEFAULT 'private',

    name VARCHAR(100) DEFAULT NULL,
    description VARCHAR(255) DEFAULT NULL,
    avatar VARCHAR(255) DEFAULT NULL,

    created_by BIGINT UNSIGNED NULL,

    last_message_id BIGINT UNSIGNED NULL,
    last_message_at DATETIME NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_conversations_type (type),
    INDEX idx_conversations_last_message (last_message_at),
    INDEX idx_conversations_creator (created_by),

    CONSTRAINT fk_conversations_creator
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 6. CONVERSATION MEMBERS
-- One row per user in a conversation.
-- ============================================================
CREATE TABLE conversation_members (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,

    role ENUM('member','admin','owner')
        NOT NULL DEFAULT 'member',

    nickname VARCHAR(50) DEFAULT NULL,

    is_muted TINYINT(1) NOT NULL DEFAULT 0,
    is_archived TINYINT(1) NOT NULL DEFAULT 0,

    joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    left_at DATETIME NULL,

    UNIQUE KEY uq_conversation_member (conversation_id, user_id),
    INDEX idx_members_user (user_id),
    INDEX idx_members_conversation (conversation_id),

    CONSTRAINT fk_members_conversation
        FOREIGN KEY (conversation_id) REFERENCES conversations(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_members_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 7. MESSAGES
-- Core message table.
-- ============================================================
CREATE TABLE messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    conversation_id BIGINT UNSIGNED NOT NULL,
    sender_id BIGINT UNSIGNED NOT NULL,

    reply_to_message_id BIGINT UNSIGNED NULL,

    message_type ENUM(
        'text',
        'image',
        'file',
        'system'
    ) NOT NULL DEFAULT 'text',

    message TEXT NULL,

    is_edited TINYINT(1) NOT NULL DEFAULT 0,
    edited_at DATETIME NULL,

    is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at DATETIME NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_messages_conversation (conversation_id, id),
    INDEX idx_messages_sender (sender_id),
    INDEX idx_messages_created (created_at),
    INDEX idx_messages_reply (reply_to_message_id),

    CONSTRAINT fk_messages_conversation
        FOREIGN KEY (conversation_id) REFERENCES conversations(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_messages_sender
        FOREIGN KEY (sender_id) REFERENCES users(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_messages_reply
        FOREIGN KEY (reply_to_message_id) REFERENCES messages(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 8. MESSAGE ATTACHMENTS
-- Images/files are separated from the message itself.
-- ============================================================
CREATE TABLE message_attachments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    message_id BIGINT UNSIGNED NOT NULL,

    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(500) NOT NULL,

    mime_type VARCHAR(150) DEFAULT NULL,
    file_extension VARCHAR(20) DEFAULT NULL,
    file_size BIGINT UNSIGNED DEFAULT NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_attachments_message (message_id),

    CONSTRAINT fk_attachments_message
        FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 9. MESSAGE READ RECEIPTS
-- Supports sent / delivered / seen per member.
-- ============================================================
CREATE TABLE message_reads (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,

    delivered_at DATETIME NULL,
    seen_at DATETIME NULL,

    UNIQUE KEY uq_message_reader (message_id, user_id),
    INDEX idx_reads_user (user_id),
    INDEX idx_reads_message (message_id),

    CONSTRAINT fk_reads_message
        FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_reads_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 10. MESSAGE REACTIONS
-- Example: ❤️ 👍 😂 🔥
-- ============================================================
CREATE TABLE message_reactions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,

    reaction VARCHAR(20) NOT NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_message_reaction (message_id, user_id, reaction),
    INDEX idx_reactions_message (message_id),
    INDEX idx_reactions_user (user_id),

    CONSTRAINT fk_reactions_message
        FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_reactions_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 11. CONTACTS
-- Friend/contact system for future expansion.
-- ============================================================
CREATE TABLE contacts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    user_id BIGINT UNSIGNED NOT NULL,
    contact_user_id BIGINT UNSIGNED NOT NULL,

    status ENUM('pending','accepted','declined','blocked')
        NOT NULL DEFAULT 'pending',

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_contact_pair (user_id, contact_user_id),
    INDEX idx_contacts_user (user_id),
    INDEX idx_contacts_contact (contact_user_id),

    CONSTRAINT fk_contacts_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_contacts_contact_user
        FOREIGN KEY (contact_user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 12. BLOCKED USERS
-- ============================================================
CREATE TABLE blocked_users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    user_id BIGINT UNSIGNED NOT NULL,
    blocked_user_id BIGINT UNSIGNED NOT NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_block_pair (user_id, blocked_user_id),
    INDEX idx_blocked_user (user_id),

    CONSTRAINT fk_blocked_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_blocked_target
        FOREIGN KEY (blocked_user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 13. NOTIFICATIONS
-- ============================================================
CREATE TABLE notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    user_id BIGINT UNSIGNED NOT NULL,

    type VARCHAR(50) NOT NULL,
    title VARCHAR(150) NOT NULL,
    body VARCHAR(500) DEFAULT NULL,

    related_user_id BIGINT UNSIGNED NULL,
    related_conversation_id BIGINT UNSIGNED NULL,
    related_message_id BIGINT UNSIGNED NULL,

    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_at DATETIME NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_notifications_user (user_id, is_read, created_at),

    CONSTRAINT fk_notifications_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_notifications_related_user
        FOREIGN KEY (related_user_id) REFERENCES users(id)
        ON DELETE SET NULL,

    CONSTRAINT fk_notifications_conversation
        FOREIGN KEY (related_conversation_id) REFERENCES conversations(id)
        ON DELETE SET NULL,

    CONSTRAINT fk_notifications_message
        FOREIGN KEY (related_message_id) REFERENCES messages(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- 14. REPORTS
-- Moderation/reporting system.
-- ============================================================
CREATE TABLE reports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    reporter_id BIGINT UNSIGNED NOT NULL,
    reported_user_id BIGINT UNSIGNED NULL,
    message_id BIGINT UNSIGNED NULL,

    reason VARCHAR(100) NOT NULL,
    details TEXT NULL,

    status ENUM('pending','reviewed','resolved','dismissed')
        NOT NULL DEFAULT 'pending',

    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_reports_status (status),
    INDEX idx_reports_reporter (reporter_id),
    INDEX idx_reports_message (message_id),

    CONSTRAINT fk_reports_reporter
        FOREIGN KEY (reporter_id) REFERENCES users(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_reports_reported_user
        FOREIGN KEY (reported_user_id) REFERENCES users(id)
        ON DELETE SET NULL,

    CONSTRAINT fk_reports_message
        FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE SET NULL,

    CONSTRAINT fk_reports_reviewer
        FOREIGN KEY (reviewed_by) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- DEFAULT ADMIN / USERS
-- No default accounts are inserted.
-- register.php will create users.
-- ============================================================

-- ============================================================
-- VERIFICATION
-- ============================================================
SHOW TABLES;

SELECT
    TABLE_NAME,
    TABLE_ROWS
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'bubblegum_chat'
ORDER BY TABLE_NAME;
