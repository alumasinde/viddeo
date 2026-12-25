<?php

declare(strict_types=1);

/**
 * Idempotent base data: roles, permissions, features, plans, settings,
 * feature flags, template categories, social platforms and system fonts.
 * Business values here are only defaults: admins edit them in the database.
 *
 * @var App\Core\Database\Database $db
 */

$now = now();
$upsert = function (string $table, array $row, array $unique) use ($db): void {
    $cols = array_keys($row);
    $updates = array_diff($cols, $unique);
    $sql = sprintf(
        'INSERT INTO `%s` (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
        $table,
        implode(',', array_map(fn ($c) => "`{$c}`", $cols)),
        implode(',', array_map(fn ($c) => ":{$c}", $cols)),
        $updates === [] ? "`{$unique[0]}` = `{$unique[0]}`" : implode(',', array_map(fn ($c) => "`{$c}` = VALUES(`{$c}`)", $updates))
    );
    $params = [];
    foreach ($row as $k => $v) {
        $params[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : (is_bool($v) ? (int) $v : $v);
    }
    $db->query($sql, $params);
};

// ---- Roles & permissions -------------------------------------------------
$roles = [
    ['slug' => 'super_admin', 'name' => 'Super administrator', 'description' => 'Full platform access'],
    ['slug' => 'admin', 'name' => 'Administrator', 'description' => 'Platform administration'],
    ['slug' => 'support', 'name' => 'Support agent', 'description' => 'Support tickets and user lookup'],
    ['slug' => 'content_manager', 'name' => 'Content manager', 'description' => 'Templates, audio library and fonts'],
    ['slug' => 'user', 'name' => 'User', 'description' => 'Regular customer account'],
];
foreach ($roles as $r) {
    $upsert('roles', $r + ['is_system' => 1, 'created_at' => $now, 'updated_at' => $now], ['slug']);
}
$permissions = [
    'admin.access' => ['Access admin panel', 'admin'],
    'users.manage' => ['Manage users', 'users'],
    'plans.manage' => ['Manage plans and entitlements', 'billing'],
    'subscriptions.manage' => ['Manage subscriptions', 'billing'],
    'payments.view' => ['View payments', 'billing'],
    'templates.manage' => ['Manage templates', 'content'],
    'assets.manage' => ['Manage platform assets', 'content'],
    'ai.manage' => ['Configure AI providers', 'ai'],
    'rendering.manage' => ['Monitor rendering jobs', 'rendering'],
    'settings.manage' => ['Manage system settings & feature toggles', 'system'],
    'audit.view' => ['View audit logs', 'system'],
    'support.manage' => ['Handle support tickets', 'support'],
    'abuse.manage' => ['Handle abuse reports', 'support'],
    'analytics.view' => ['View usage analytics', 'analytics'],
];
foreach ($permissions as $slug => [$name, $group]) {
    $upsert('permissions', ['slug' => $slug, 'name' => $name, 'group_name' => $group, 'created_at' => $now], ['slug']);
}
$rolePerms = [
    'super_admin' => array_keys($permissions),
    'admin' => array_keys($permissions),
    'support' => ['admin.access', 'support.manage', 'abuse.manage', 'users.manage', 'rendering.manage'],
    'content_manager' => ['admin.access', 'templates.manage', 'assets.manage'],
    'user' => [],
];
foreach ($rolePerms as $role => $perms) {
    $roleId = (int) $db->fetchValue('SELECT id FROM roles WHERE slug = ?', [$role]);
    foreach ($perms as $p) {
        $db->query('INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE slug = ?', [$roleId, $p]);
    }
}

// ---- Entitlement catalogue -------------------------------------------------
$features = [
    // key => [name, type, default, unit, group]
    'projects.max' => ['Maximum projects', 'int', 10, 'projects', 'projects'],
    'storage.max_mb' => ['Storage quota', 'int', 1024, 'MB', 'storage'],
    'upload.max_file_mb' => ['Maximum upload size', 'int', 100, 'MB', 'storage'],
    'exports.monthly' => ['Exports per month', 'int', 10, 'exports', 'exports'],
    'exports.max_height' => ['Maximum export resolution (height)', 'int', 720, 'px', 'exports'],
    'exports.watermark' => ['Watermark exports', 'bool', true, null, 'exports'],
    'exports.formats' => ['Allowed export formats', 'json', ['png', 'jpg', 'mp4'], null, 'exports'],
    'exports.commercial_license' => ['Commercial usage licence', 'bool', false, null, 'exports'],
    'render.priority' => ['Render queue priority (lower = faster)', 'int', 200, null, 'exports'],
    'render.monthly_minutes' => ['Video render minutes per month', 'int', 30, 'minutes', 'exports'],
    'video.max_duration_seconds' => ['Maximum video length', 'int', 180, 'seconds', 'video'],
    'templates.premium' => ['Premium templates', 'bool', false, null, 'templates'],
    'brand_kits.max' => ['Brand kits', 'int', 0, 'kits', 'branding'],
    'ai.enabled' => ['AI creative assistant', 'bool', false, null, 'ai'],
    'ai.monthly_requests' => ['AI requests per month', 'int', 0, 'requests', 'ai'],
    'team.max_members' => ['Team members per workspace', 'int', 1, 'members', 'team'],
    'team.shared_assets' => ['Shared asset libraries', 'bool', false, null, 'team'],
    'workspaces.max' => ['Team workspaces', 'int', 0, 'workspaces', 'team'],
    'collaboration.comments' => ['Comments & reviews', 'bool', true, null, 'team'],
    'social.calendar' => ['Content calendar', 'bool', false, null, 'social'],
    'version_history.days' => ['Version history', 'int', 7, 'days', 'projects'],
];
$i = 0;
foreach ($features as $key => [$name, $type, $default, $unit, $group]) {
    $upsert('features', [
        'key' => $key, 'name' => $name, 'value_type' => $type, 'default_value' => json_encode($default),
        'unit' => $unit, 'group_name' => $group, 'sort_order' => $i++, 'created_at' => $now, 'updated_at' => $now,
    ], ['key']);
}

// ---- Plans ---------------------------------------------------------------
$plans = [
    'free' => ['Free', 'Get started with the essentials.', 0, 0, true, [
        'projects.max' => 10, 'storage.max_mb' => 1024, 'upload.max_file_mb' => 100, 'exports.monthly' => 10,
        'exports.max_height' => 720, 'exports.watermark' => true, 'exports.formats' => ['png', 'jpg', 'webp', 'mp4'],
        'render.priority' => 200, 'render.monthly_minutes' => 30, 'video.max_duration_seconds' => 180,
        'templates.premium' => false, 'brand_kits.max' => 0, 'ai.enabled' => false, 'ai.monthly_requests' => 0,
        'team.max_members' => 1, 'workspaces.max' => 0, 'social.calendar' => false, 'version_history.days' => 7,
    ]],
    'creator' => ['Creator', 'For creators publishing every week.', 999, 9990, false, [
        'projects.max' => 200, 'storage.max_mb' => 20480, 'upload.max_file_mb' => 1024, 'exports.monthly' => 200,
        'exports.max_height' => 1080, 'exports.watermark' => false, 'exports.formats' => ['png', 'jpg', 'webp', 'pdf', 'svg', 'mp4', 'webm'],
        'render.priority' => 100, 'render.monthly_minutes' => 300, 'video.max_duration_seconds' => 1800,
        'templates.premium' => true, 'brand_kits.max' => 1, 'ai.enabled' => true, 'ai.monthly_requests' => 100,
        'team.max_members' => 1, 'workspaces.max' => 0, 'social.calendar' => true, 'version_history.days' => 30,
    ]],
    'business' => ['Business', 'Brand-consistent marketing for growing businesses.', 2999, 29990, false, [
        'projects.max' => 1000, 'storage.max_mb' => 102400, 'upload.max_file_mb' => 2048, 'exports.monthly' => 1000,
        'exports.max_height' => 2160, 'exports.watermark' => false, 'exports.formats' => ['png', 'jpg', 'webp', 'pdf', 'svg', 'mp4', 'webm'],
        'exports.commercial_license' => true, 'render.priority' => 50, 'render.monthly_minutes' => 1200,
        'video.max_duration_seconds' => 3600, 'templates.premium' => true, 'brand_kits.max' => 3, 'ai.enabled' => true,
        'ai.monthly_requests' => 1000, 'team.max_members' => 5, 'team.shared_assets' => true, 'workspaces.max' => 1,
        'social.calendar' => true, 'version_history.days' => 90,
    ]],
    'agency' => ['Agency', 'Multiple brands, teams and clients.', 7999, 79990, false, [
        'projects.max' => 10000, 'storage.max_mb' => 512000, 'upload.max_file_mb' => 4096, 'exports.monthly' => 10000,
        'exports.max_height' => 2160, 'exports.watermark' => false, 'exports.formats' => ['png', 'jpg', 'webp', 'pdf', 'svg', 'mp4', 'webm'],
        'exports.commercial_license' => true, 'render.priority' => 10, 'render.monthly_minutes' => 6000,
        'video.max_duration_seconds' => 7200, 'templates.premium' => true, 'brand_kits.max' => 50, 'ai.enabled' => true,
        'ai.monthly_requests' => 10000, 'team.max_members' => 50, 'team.shared_assets' => true, 'workspaces.max' => 20,
        'social.calendar' => true, 'version_history.days' => 365,
    ]],
];
$sort = 0;
foreach ($plans as $slug => [$name, $desc, $monthly, $yearly, $isDefault, $values]) {
    $upsert('subscription_plans', [
        'slug' => $slug, 'name' => $name, 'description' => $desc, 'price_monthly' => $monthly, 'price_yearly' => $yearly,
        'currency' => 'KES', 'is_default' => $isDefault ? 1 : 0, 'is_active' => 1, 'is_public' => 1, 'sort_order' => $sort++,
        'created_at' => $now, 'updated_at' => $now,
    ], ['slug']);
    $planId = (int) $db->fetchValue('SELECT id FROM subscription_plans WHERE slug = ?', [$slug]);
    foreach ($values as $key => $value) {
        $upsert('plan_features', ['plan_id' => $planId, 'feature_key' => $key, 'value' => json_encode($value), 'created_at' => $now, 'updated_at' => $now], ['plan_id', 'feature_key']);
    }
}

// ---- System settings -------------------------------------------------------
$settings = [
    // key => [value, type, group, label, public]
    'app.name' => ['Viddeo', 'string', 'general', 'Application name', true],
    'app.support_email' => ['support@viddeo.local', 'string', 'general', 'Support email', true],
    'auth.registration_enabled' => [true, 'bool', 'auth', 'Allow new registrations', true],
    'auth.require_email_verification' => [false, 'bool', 'auth', 'Require email verification', false],
    'editor.autosave_seconds' => [3, 'int', 'editor', 'Autosave debounce (seconds)', true],
    'editor.max_pages' => [100, 'int', 'editor', 'Maximum pages per design', true],
    'editor.max_undo_steps' => [100, 'int', 'editor', 'Undo history depth', true],
    'editor.version_snapshot_minutes' => [10, 'int', 'editor', 'Minutes between automatic version snapshots', false],
    'exports.watermark_text' => ['Made with Viddeo', 'string', 'exports', 'Watermark text', false],
    'exports.retention_days' => [30, 'int', 'exports', 'Days to keep export files', false],
    'billing.currency' => ['KES', 'string', 'billing', 'Default currency', true],
    'billing.providers' => [['mpesa', 'manual'], 'json', 'billing', 'Enabled payment providers', false],
    'billing.grace_days' => [3, 'int', 'billing', 'Days a past-due plan keeps working', false],
    'billing.manual_instructions' => ['Pay by bank transfer to Viddeo Ltd, Equity Bank, account 0000000000.', 'string', 'billing', 'Instructions for manual payments', false],
];
foreach ($settings as $key => [$value, $type, $group, $label, $public]) {
    $db->query(
        'INSERT IGNORE INTO system_settings (`key`, value, value_type, group_name, label, is_public, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$key, json_encode($value), $type, $group, $label, $public ? 1 : 0, $now, $now]
    );
}

// ---- Feature flags ---------------------------------------------------------
$flags = [
    'video_editor' => ['Video editor', true],
    'ai_assistant' => ['AI creative assistant', true],
    'templates_marketplace' => ['Template marketplace', true],
    'collaboration' => ['Collaboration & sharing', true],
    'social_studio' => ['Social media content studio', true],
    'voiceover_recording' => ['Voiceover recording', true],
    'background_removal' => ['Background removal (requires provider)', false],
    'auto_captions' => ['Auto captions (requires provider)', false],
    'direct_publishing' => ['Direct social publishing', false],
];
foreach ($flags as $key => [$name, $enabled]) {
    $db->query('INSERT IGNORE INTO feature_flags (`key`, name, is_enabled, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', [$key, $name, $enabled ? 1 : 0, $now, $now]);
}

// ---- Template categories ---------------------------------------------------
$categories = [
    'business-advertisements' => ['Business advertisements', 'briefcase'],
    'product-promotions' => ['Product promotions', 'tag'],
    'real-estate' => ['Real estate marketing', 'home'],
    'restaurants' => ['Restaurant advertisements', 'utensils'],
    'car-hire' => ['Car hire advertisements', 'car'],
    'fashion' => ['Fashion promotions', 'shirt'],
    'social-media' => ['Social media graphics', 'share'],
    'event-posters' => ['Event posters', 'calendar'],
    'youtube' => ['YouTube content', 'play'],
    'presentations' => ['Presentations', 'presentation'],
    'education' => ['Educational content', 'book'],
];
$i = 0;
foreach ($categories as $slug => [$name, $icon]) {
    $db->query('INSERT IGNORE INTO template_categories (name, slug, icon, sort_order, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)', [$name, $slug, $icon, $i++, $now, $now]);
}

// ---- Social platforms --------------------------------------------------------
$platforms = [
    'instagram' => ['Instagram', [['key' => 'post', 'w' => 1080, 'h' => 1080], ['key' => 'portrait', 'w' => 1080, 'h' => 1350], ['key' => 'story', 'w' => 1080, 'h' => 1920], ['key' => 'reel', 'w' => 1080, 'h' => 1920, 'max_seconds' => 90]], 2200, 30],
    'facebook' => ['Facebook', [['key' => 'post', 'w' => 1200, 'h' => 630], ['key' => 'square', 'w' => 1080, 'h' => 1080], ['key' => 'story', 'w' => 1080, 'h' => 1920]], 63206, 30],
    'tiktok' => ['TikTok', [['key' => 'video', 'w' => 1080, 'h' => 1920, 'max_seconds' => 600], ['key' => 'cover', 'w' => 1080, 'h' => 1920]], 2200, 100],
    'youtube' => ['YouTube', [['key' => 'video', 'w' => 1920, 'h' => 1080], ['key' => 'short', 'w' => 1080, 'h' => 1920, 'max_seconds' => 60], ['key' => 'thumbnail', 'w' => 1280, 'h' => 720], ['key' => 'banner', 'w' => 2560, 'h' => 1440]], 5000, 15],
    'linkedin' => ['LinkedIn', [['key' => 'post', 'w' => 1200, 'h' => 627], ['key' => 'square', 'w' => 1080, 'h' => 1080], ['key' => 'banner', 'w' => 1584, 'h' => 396]], 3000, 30],
    'x' => ['X (Twitter)', [['key' => 'post', 'w' => 1600, 'h' => 900], ['key' => 'header', 'w' => 1500, 'h' => 500]], 280, 10],
];
$i = 0;
foreach ($platforms as $slug => [$name, $formats, $captionMax, $hashtags]) {
    $upsert('social_platforms', ['slug' => $slug, 'name' => $name, 'formats' => $formats, 'caption_max_length' => $captionMax, 'hashtag_limit' => $hashtags, 'sort_order' => $i++, 'created_at' => $now, 'updated_at' => $now], ['slug']);
}

// ---- Fonts (Google Fonts, OFL licensed) -------------------------------------
$fonts = ['Inter' => 'sans-serif', 'Poppins' => 'sans-serif', 'Montserrat' => 'sans-serif', 'Roboto' => 'sans-serif', 'Open Sans' => 'sans-serif', 'Lato' => 'sans-serif', 'Oswald' => 'sans-serif', 'Raleway' => 'sans-serif', 'Bebas Neue' => 'display', 'Anton' => 'display', 'Playfair Display' => 'serif', 'Merriweather' => 'serif', 'Lora' => 'serif', 'Pacifico' => 'handwriting', 'Dancing Script' => 'handwriting', 'Lobster' => 'display', 'Archivo Black' => 'display', 'DM Sans' => 'sans-serif', 'Space Grotesk' => 'sans-serif', 'Caveat' => 'handwriting'];
foreach ($fonts as $family => $category) {
    $exists = $db->fetchValue('SELECT id FROM fonts WHERE workspace_id IS NULL AND family = ? AND weight = 400 AND style = ?', [$family, 'normal']);
    if (!$exists) {
        $db->insert('fonts', [
            'uuid' => App\Core\Support\Uuid::v7(), 'workspace_id' => null, 'family' => $family, 'style' => 'normal', 'weight' => 400,
            'source' => 'google', 'css_url' => 'https://fonts.googleapis.com/css2?family=' . str_replace(' ', '+', $family) . ':wght@400;700&display=swap',
            'category' => $category, 'license' => 'OFL', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}

// ---- AI providers (disabled until configured by an admin) --------------------
$providers = [
    'mock' => ['Built-in offline assistant', 'mock', ['text'], true, 1000],
    'local' => ['Offline speech engines (Whisper + Piper)', 'local', ['voice', 'captions'], true, 500],
    'openai' => ['OpenAI', 'openai', ['text', 'image', 'voice', 'captions'], false, 10],
    'anthropic' => ['Anthropic Claude', 'anthropic', ['text'], false, 20],
];
foreach ($providers as $slug => [$name, $driver, $caps, $enabled, $priority]) {
    $db->query('INSERT IGNORE INTO ai_providers (slug, name, driver, capabilities, is_enabled, priority, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$slug, $name, $driver, json_encode($caps), $enabled ? 1 : 0, $priority, $now, $now]);
}

require __DIR__ . '/TemplateSeeder.php';
