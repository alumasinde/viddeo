-- AI, usage metering, notifications, audit, settings, feature flags, support,
-- abuse reports and the social content studio.

CREATE TABLE ai_providers (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(50) NOT NULL,
    name VARCHAR(100) NOT NULL,
    driver VARCHAR(50) NOT NULL COMMENT 'openai, anthropic, gemini, stability, elevenlabs, openai_compatible, mock',
    capabilities JSON NOT NULL COMMENT '["text","image","voice","video","captions"]',
    config_encrypted TEXT NULL COMMENT 'API keys / endpoints, encrypted with APP_KEY',
    default_models JSON NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 0,
    priority SMALLINT NOT NULL DEFAULT 100,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_ai_providers_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ai_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    workspace_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NULL,
    provider_id SMALLINT UNSIGNED NULL,
    capability ENUM('text', 'image', 'voice', 'video', 'captions') NOT NULL,
    task VARCHAR(60) NOT NULL COMMENT 'headline, caption, script, storyboard, layout, colors, ...',
    model VARCHAR(100) NULL,
    input JSON NOT NULL,
    output JSON NULL,
    status ENUM('pending', 'completed', 'failed') NOT NULL DEFAULT 'pending',
    tokens_in INT UNSIGNED NULL,
    tokens_out INT UNSIGNED NULL,
    cost_units DECIMAL(12, 4) NULL,
    latency_ms INT UNSIGNED NULL,
    error_message VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL,
    completed_at DATETIME NULL,
    UNIQUE KEY uq_ai_requests_uuid (uuid),
    KEY idx_ai_ws_created (workspace_id, created_at),
    KEY idx_ai_user_created (user_id, created_at),
    CONSTRAINT fk_ai_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_ai_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_ai_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL,
    CONSTRAINT fk_ai_provider FOREIGN KEY (provider_id) REFERENCES ai_providers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Metered usage (exports, render seconds, AI requests...). period = YYYY-MM.
CREATE TABLE usage_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    metric VARCHAR(60) NOT NULL,
    quantity BIGINT NOT NULL,
    period CHAR(7) NOT NULL,
    reference_type VARCHAR(40) NULL,
    reference_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    KEY idx_usage_ws_metric_period (workspace_id, metric, period),
    KEY idx_usage_period_metric (period, metric),
    CONSTRAINT fk_usage_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_usage_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    type VARCHAR(60) NOT NULL,
    title VARCHAR(200) NOT NULL,
    body VARCHAR(1000) NULL,
    action_url VARCHAR(500) NULL,
    data JSON NULL,
    read_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_notifications_uuid (uuid),
    KEY idx_notifications_user (user_id, read_at, created_at),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    workspace_id BIGINT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(60) NULL,
    entity_id BIGINT UNSIGNED NULL,
    old_values JSON NULL,
    new_values JSON NULL,
    metadata JSON NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(512) NULL,
    created_at DATETIME NOT NULL,
    KEY idx_audit_user (user_id, created_at),
    KEY idx_audit_action (action, created_at),
    KEY idx_audit_entity (entity_type, entity_id),
    KEY idx_audit_created (created_at),
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_audit_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_settings (
    `key` VARCHAR(120) NOT NULL PRIMARY KEY,
    value JSON NOT NULL,
    value_type ENUM('bool', 'int', 'string', 'json') NOT NULL DEFAULT 'string',
    group_name VARCHAR(50) NOT NULL DEFAULT 'general',
    label VARCHAR(150) NOT NULL,
    description VARCHAR(500) NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Exposed to the frontend',
    updated_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_settings_group (group_name),
    CONSTRAINT fk_settings_user FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE feature_flags (
    `key` VARCHAR(100) NOT NULL PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    description VARCHAR(500) NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 0,
    rules JSON NULL COMMENT '{"plans": [...], "user_ids": [...], "percentage": 0-100}',
    updated_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_flags_user FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_tickets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    workspace_id BIGINT UNSIGNED NULL,
    subject VARCHAR(200) NOT NULL,
    category ENUM('billing', 'technical', 'account', 'rendering', 'feedback', 'other') NOT NULL DEFAULT 'other',
    priority ENUM('low', 'normal', 'high', 'urgent') NOT NULL DEFAULT 'normal',
    status ENUM('open', 'pending', 'resolved', 'closed') NOT NULL DEFAULT 'open',
    assigned_to BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_tickets_uuid (uuid),
    KEY idx_tickets_status (status, priority, updated_at),
    KEY idx_tickets_user (user_id, created_at),
    CONSTRAINT fk_tickets_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_tickets_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_assignee FOREIGN KEY (assigned_to) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_ticket_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    is_staff TINYINT(1) NOT NULL DEFAULT 0,
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_ticket_messages (ticket_id, created_at),
    CONSTRAINT fk_tm_ticket FOREIGN KEY (ticket_id) REFERENCES support_tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_tm_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE abuse_reports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    reporter_id BIGINT UNSIGNED NULL,
    entity_type ENUM('project', 'shared_link', 'media_asset', 'template', 'user', 'comment') NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    reason ENUM('copyright', 'harassment', 'explicit', 'spam', 'malware', 'other') NOT NULL,
    details TEXT NULL,
    status ENUM('open', 'reviewing', 'actioned', 'dismissed') NOT NULL DEFAULT 'open',
    resolution_note VARCHAR(1000) NULL,
    handled_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_abuse_uuid (uuid),
    KEY idx_abuse_status (status, created_at),
    KEY idx_abuse_entity (entity_type, entity_id),
    CONSTRAINT fk_abuse_reporter FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_abuse_handler FOREIGN KEY (handled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE social_platforms (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(40) NOT NULL,
    name VARCHAR(80) NOT NULL,
    formats JSON NOT NULL COMMENT 'Supported output formats with width/height/max duration',
    caption_max_length INT UNSIGNED NULL,
    hashtag_limit SMALLINT UNSIGNED NULL,
    supports_publishing TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_social_platform_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE saved_captions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    workspace_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    platform VARCHAR(40) NULL,
    title VARCHAR(150) NULL,
    body TEXT NOT NULL,
    hashtags JSON NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_saved_captions_uuid (uuid),
    KEY idx_saved_captions_ws (workspace_id, created_at),
    CONSTRAINT fk_sc_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_sc_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE content_calendar_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    workspace_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NULL,
    export_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NULL,
    platform VARCHAR(40) NOT NULL,
    title VARCHAR(200) NOT NULL,
    caption TEXT NULL,
    hashtags JSON NULL,
    scheduled_for DATETIME NOT NULL,
    status ENUM('idea', 'draft', 'ready', 'scheduled', 'published', 'cancelled') NOT NULL DEFAULT 'draft',
    publish_result JSON NULL COMMENT 'Reserved for direct publishing integrations',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_calendar_uuid (uuid),
    KEY idx_calendar_ws_date (workspace_id, scheduled_for),
    CONSTRAINT fk_cal_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_cal_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL,
    CONSTRAINT fk_cal_export FOREIGN KEY (export_id) REFERENCES exports (id) ON DELETE SET NULL,
    CONSTRAINT fk_cal_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
