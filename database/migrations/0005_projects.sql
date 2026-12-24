-- Projects and their editor documents, versions, sharing and collaboration.

CREATE TABLE projects (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    workspace_id BIGINT UNSIGNED NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    type ENUM('design', 'video', 'presentation', 'advertisement') NOT NULL,
    title VARCHAR(200) NOT NULL,
    description VARCHAR(1000) NULL,
    format_preset VARCHAR(60) NULL,
    width INT UNSIGNED NOT NULL,
    height INT UNSIGNED NOT NULL,
    fps DECIMAL(6, 3) NULL,
    duration_ms INT UNSIGNED NULL,
    schema_version SMALLINT UNSIGNED NOT NULL,
    document JSON NOT NULL COMMENT 'Project-level document: settings, timeline (video), page order. Pages live in project_pages.',
    revision INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Optimistic concurrency counter',
    thumbnail_path VARCHAR(500) NULL,
    visibility ENUM('private', 'workspace', 'public') NOT NULL DEFAULT 'private',
    status ENUM('active', 'archived', 'trashed') NOT NULL DEFAULT 'active',
    template_id BIGINT UNSIGNED NULL,
    brand_kit_id BIGINT UNSIGNED NULL,
    last_edited_by BIGINT UNSIGNED NULL,
    last_opened_at DATETIME NULL,
    trashed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_projects_uuid (uuid),
    KEY idx_projects_ws_status_updated (workspace_id, status, updated_at),
    KEY idx_projects_ws_type (workspace_id, type, status),
    KEY idx_projects_owner (owner_id, status, updated_at),
    KEY idx_projects_trashed (status, trashed_at),
    FULLTEXT KEY ft_projects_title (title),
    CONSTRAINT fk_projects_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_projects_owner FOREIGN KEY (owner_id) REFERENCES users (id),
    CONSTRAINT fk_projects_template FOREIGN KEY (template_id) REFERENCES templates (id) ON DELETE SET NULL,
    CONSTRAINT fk_projects_brand_kit FOREIGN KEY (brand_kit_id) REFERENCES brand_kits (id) ON DELETE SET NULL,
    CONSTRAINT fk_projects_editor FOREIGN KEY (last_edited_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_pages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    page_key VARCHAR(40) NOT NULL COMMENT 'Stable id used inside the document (pg_xxx)',
    position SMALLINT UNSIGNED NOT NULL,
    name VARCHAR(120) NULL,
    content JSON NOT NULL COMMENT 'Page document: background, elements, duration',
    thumbnail_path VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_project_page_key (project_id, page_key),
    KEY idx_project_pages_order (project_id, position),
    CONSTRAINT fk_pp_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    schema_version SMALLINT UNSIGNED NOT NULL,
    reason ENUM('manual', 'autosave', 'restore', 'template', 'import', 'pre_migration') NOT NULL,
    label VARCHAR(120) NULL,
    document JSON NOT NULL COMMENT 'Full assembled document snapshot',
    size_bytes INT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_project_version (project_id, version_number),
    KEY idx_project_versions_reason (project_id, reason, created_at),
    CONSTRAINT fk_pv_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_pv_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which media assets a project references (used for permission checks, rendering and cleanup).
CREATE TABLE project_assets (
    project_id BIGINT UNSIGNED NOT NULL,
    media_asset_id BIGINT UNSIGNED NOT NULL,
    added_at DATETIME NOT NULL,
    PRIMARY KEY (project_id, media_asset_id),
    KEY idx_project_assets_media (media_asset_id),
    CONSTRAINT fk_pa_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_pa_media FOREIGN KEY (media_asset_id) REFERENCES media_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_collaborators (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('viewer', 'commenter', 'editor') NOT NULL DEFAULT 'viewer',
    invited_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_project_collaborator (project_id, user_id),
    KEY idx_pc_user (user_id),
    CONSTRAINT fk_pc_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_pc_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_pc_inviter FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE shared_links (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    token_encrypted VARCHAR(255) NOT NULL COMMENT 'Encrypted with APP_KEY so the link can be shown again',
    permission ENUM('view', 'comment', 'edit', 'duplicate') NOT NULL DEFAULT 'view',
    password_hash VARCHAR(255) NULL,
    expires_at DATETIME NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    view_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_accessed_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_shared_links_uuid (uuid),
    UNIQUE KEY uq_shared_links_token (token_hash),
    KEY idx_shared_links_project (project_id),
    CONSTRAINT fk_sl_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_sl_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_comments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    parent_id BIGINT UNSIGNED NULL,
    page_key VARCHAR(40) NULL,
    element_key VARCHAR(40) NULL,
    time_ms INT UNSIGNED NULL COMMENT 'Timeline position for video comments',
    anchor JSON NULL COMMENT '{"x": .., "y": ..} relative canvas position',
    body TEXT NOT NULL,
    resolved_at DATETIME NULL,
    resolved_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    UNIQUE KEY uq_comments_uuid (uuid),
    KEY idx_comments_project (project_id, deleted_at, created_at),
    CONSTRAINT fk_comments_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_parent FOREIGN KEY (parent_id) REFERENCES project_comments (id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_resolver FOREIGN KEY (resolved_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-user favourites for projects, templates and media.
CREATE TABLE favourites (
    user_id BIGINT UNSIGNED NOT NULL,
    entity_type ENUM('project', 'template', 'media_asset', 'audio_asset') NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, entity_type, entity_id),
    KEY idx_favourites_entity (entity_type, entity_id),
    CONSTRAINT fk_favourites_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- User-facing activity history (workspace / project feed).
CREATE TABLE activities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NULL,
    verb VARCHAR(60) NOT NULL,
    summary VARCHAR(500) NOT NULL,
    data JSON NULL,
    created_at DATETIME NOT NULL,
    KEY idx_activities_ws (workspace_id, created_at),
    KEY idx_activities_project (project_id, created_at),
    CONSTRAINT fk_activities_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_activities_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
    CONSTRAINT fk_activities_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
