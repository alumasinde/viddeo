-- Template marketplace and brand kits.

CREATE TABLE template_categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    parent_id INT UNSIGNED NULL,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(140) NOT NULL,
    description VARCHAR(500) NULL,
    icon VARCHAR(60) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_tc_slug (slug),
    KEY idx_tc_parent (parent_id, sort_order),
    CONSTRAINT fk_tc_parent FOREIGN KEY (parent_id) REFERENCES template_categories (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE templates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    category_id INT UNSIGNED NULL,
    workspace_id BIGINT UNSIGNED NULL COMMENT 'NULL = marketplace template; set = private team template',
    type ENUM('design', 'video', 'presentation', 'advertisement') NOT NULL,
    title VARCHAR(200) NOT NULL,
    slug VARCHAR(220) NOT NULL,
    description TEXT NULL,
    format_preset VARCHAR(60) NULL,
    width INT UNSIGNED NOT NULL,
    height INT UNSIGNED NOT NULL,
    duration_ms INT UNSIGNED NULL,
    tags JSON NULL,
    is_premium TINYINT(1) NOT NULL DEFAULT 0,
    is_featured TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('draft', 'published', 'archived') NOT NULL DEFAULT 'draft',
    current_version_id BIGINT UNSIGNED NULL,
    thumbnail_path VARCHAR(500) NULL,
    preview_path VARCHAR(500) NULL,
    usage_count INT UNSIGNED NOT NULL DEFAULT 0,
    favourite_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NULL,
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    UNIQUE KEY uq_templates_uuid (uuid),
    UNIQUE KEY uq_templates_slug (slug),
    KEY idx_templates_listing (status, workspace_id, category_id, published_at),
    KEY idx_templates_popular (status, usage_count),
    KEY idx_templates_featured (status, is_featured),
    FULLTEXT KEY ft_templates (title, description),
    CONSTRAINT fk_templates_category FOREIGN KEY (category_id) REFERENCES template_categories (id) ON DELETE SET NULL,
    CONSTRAINT fk_templates_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_templates_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE template_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    template_id BIGINT UNSIGNED NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    schema_version SMALLINT UNSIGNED NOT NULL,
    document JSON NOT NULL,
    changelog VARCHAR(500) NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_template_version (template_id, version_number),
    CONSTRAINT fk_tv_template FOREIGN KEY (template_id) REFERENCES templates (id) ON DELETE CASCADE,
    CONSTRAINT fk_tv_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE templates
    ADD CONSTRAINT fk_templates_current_version FOREIGN KEY (current_version_id) REFERENCES template_versions (id) ON DELETE SET NULL;

CREATE TABLE brand_kits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    workspace_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(120) NOT NULL,
    business_name VARCHAR(200) NULL,
    tagline VARCHAR(255) NULL,
    colors JSON NOT NULL COMMENT '{"primary": ["#hex"], "secondary": ["#hex"]}',
    fonts JSON NOT NULL COMMENT '{"heading": {...}, "body": {...}}',
    guidelines TEXT NULL,
    contact JSON NULL COMMENT '{"email","phone","address"}',
    website VARCHAR(255) NULL,
    social_accounts JSON NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    UNIQUE KEY uq_brand_kits_uuid (uuid),
    KEY idx_brand_kits_ws (workspace_id, deleted_at),
    CONSTRAINT fk_bk_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_bk_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE brand_assets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    brand_kit_id BIGINT UNSIGNED NOT NULL,
    media_asset_id BIGINT UNSIGNED NOT NULL,
    role ENUM('logo', 'logo_alt', 'icon', 'image', 'pattern', 'other') NOT NULL DEFAULT 'image',
    sort_order SMALLINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_brand_asset (brand_kit_id, media_asset_id),
    CONSTRAINT fk_ba_kit FOREIGN KEY (brand_kit_id) REFERENCES brand_kits (id) ON DELETE CASCADE,
    CONSTRAINT fk_ba_media FOREIGN KEY (media_asset_id) REFERENCES media_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
