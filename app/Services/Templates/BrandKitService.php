<?php

declare(strict_types=1);

namespace App\Services\Templates;

use App\Core\Database\Database;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Uuid;
use App\Services\AuditLogger;
use App\Services\AuthorizationService;
use App\Services\EntitlementService;
use App\Services\Media\MediaService;

/**
 * Brand profiles (multiple per workspace for agencies): colours, fonts, logos, contact details.
 * apply() re-skins a template/project document with a kit: text tokens like {{brand.name}},
 * heading/body fonts, and the template's dominant colours mapped onto the brand palette.
 */
final class BrandKitService
{
    public const TOKENS = ['name', 'tagline', 'website', 'email', 'phone', 'address'];
    private const COLOR_KEYS = ['fill', 'color', 'stroke', 'background', 'boxColor', 'stroke_color', 'outlineColor'];

    public function __construct(
        private Database $db,
        private AuthorizationService $authz,
        private EntitlementService $entitlements,
        private AuditLogger $audit,
        private MediaService $media,
    ) {
    }

    public function listForWorkspace(array $user, int $workspaceId): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'viewer');
        $kits = $this->db->fetchAll('SELECT * FROM brand_kits WHERE workspace_id = ? AND deleted_at IS NULL ORDER BY is_default DESC, name', [$workspaceId]);
        return array_map(fn ($k) => $this->present($k), $kits);
    }

    public function findForUser(string $uuid, array $user, string $minimum = 'viewer'): array
    {
        $kit = $this->db->fetch('SELECT * FROM brand_kits WHERE uuid = ? AND deleted_at IS NULL', [$uuid]);
        if ($kit === null || $this->authz->workspaceRole((int) $user['id'], (int) $kit['workspace_id']) === null) {
            throw new NotFoundException('Brand kit not found.');
        }
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $kit['workspace_id'], $minimum);
        return $kit;
    }

    public function create(array $user, int $workspaceId, array $data): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'editor');
        $count = (int) $this->db->fetchValue('SELECT COUNT(*) FROM brand_kits WHERE workspace_id = ? AND deleted_at IS NULL', [$workspaceId]);
        $this->entitlements->requireWithin($workspaceId, 'brand_kits.max', $count, 1, 'Your plan does not allow more brand kits. Upgrade to add another brand.');
        $now = now();
        $id = $this->db->insert('brand_kits', $this->fields($data, true) + [
            'uuid' => Uuid::v7(), 'workspace_id' => $workspaceId, 'is_default' => $count === 0 ? 1 : 0,
            'created_by' => $user['id'], 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->log('brand_kit.created', (int) $user['id'], 'brand_kit', $id, [], [], $workspaceId);
        return $this->db->fetch('SELECT * FROM brand_kits WHERE id = ?', [$id]);
    }

    public function update(array $kit, array $user, array $data): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $kit['workspace_id'], 'editor');
        $fields = $this->fields($data, false);
        if (!empty($data['is_default'])) {
            $this->db->query('UPDATE brand_kits SET is_default = 0 WHERE workspace_id = ?', [$kit['workspace_id']]);
            $fields['is_default'] = 1;
        }
        $fields['updated_at'] = now();
        $this->db->update('brand_kits', $fields, ['id' => $kit['id']]);
        $this->audit->log('brand_kit.updated', (int) $user['id'], 'brand_kit', (int) $kit['id'], [], array_keys($fields), (int) $kit['workspace_id']);
        return $this->db->fetch('SELECT * FROM brand_kits WHERE id = ?', [$kit['id']]);
    }

    public function delete(array $kit, array $user): void
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $kit['workspace_id'], 'admin');
        $this->db->update('brand_kits', ['deleted_at' => now(), 'is_default' => 0], ['id' => $kit['id']]);
        $this->audit->log('brand_kit.deleted', (int) $user['id'], 'brand_kit', (int) $kit['id'], [], [], (int) $kit['workspace_id']);
    }

    /** Attaches an uploaded image (owned by the same workspace) as a logo or brand image. */
    public function addAsset(array $kit, array $user, string $mediaUuid, string $role): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $kit['workspace_id'], 'editor');
        if (!in_array($role, ['logo', 'logo_alt', 'icon', 'image', 'pattern', 'other'], true)) {
            throw ValidationException::withMessage('role', 'Invalid asset role.');
        }
        $asset = $this->media->findForUser($mediaUuid, $user);
        if ((int) $asset['workspace_id'] !== (int) $kit['workspace_id'] || $asset['kind'] !== 'image') {
            throw ValidationException::withMessage('media', 'Choose an image from this workspace.');
        }
        $this->db->query(
            'INSERT INTO brand_assets (brand_kit_id, media_asset_id, role, sort_order, created_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)',
            [$kit['id'], $asset['id'], $role, (int) $this->db->fetchValue('SELECT COUNT(*) FROM brand_assets WHERE brand_kit_id = ?', [$kit['id']]), now()]
        );
        return $this->assets($kit);
    }

    public function removeAsset(array $kit, array $user, string $mediaUuid): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $kit['workspace_id'], 'editor');
        $this->db->query('DELETE ba FROM brand_assets ba JOIN media_assets m ON m.id = ba.media_asset_id WHERE ba.brand_kit_id = ? AND m.uuid = ?', [$kit['id'], $mediaUuid]);
        return $this->assets($kit);
    }

    public function assets(array $kit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ba.role, m.uuid, m.original_name, m.width, m.height FROM brand_assets ba JOIN media_assets m ON m.id = ba.media_asset_id
             WHERE ba.brand_kit_id = ? AND m.deleted_at IS NULL ORDER BY ba.sort_order',
            [$kit['id']]
        );
        return array_map(fn ($r) => [
            'role' => $r['role'], 'uuid' => $r['uuid'], 'name' => $r['original_name'], 'width' => (int) $r['width'], 'height' => (int) $r['height'],
            'url' => '/media/' . $r['uuid'] . '/file', 'thumbnail_url' => '/media/' . $r['uuid'] . '/thumbnail',
        ], $rows);
    }

    /** Re-skins a document with the brand kit. Pure function over the document array. */
    public function apply(array $doc, array $kit): array
    {
        $k = $this->present($kit, false);
        $palette = array_values(array_unique(array_merge($k['colors']['primary'], $k['colors']['secondary'])));
        $map = [];
        if ($palette !== []) {
            $counts = [];
            $this->collectColors($doc, $counts);
            arsort($counts);
            $i = 0;
            foreach (array_keys($counts) as $c) {
                if ($i >= count($palette)) {
                    break;
                }
                $map[$c] = $palette[$i++];
            }
        }
        $tokens = [];
        foreach (self::TOKENS as $t) {
            $tokens['{{brand.' . $t . '}}'] = (string) match ($t) {
                'name' => $k['business_name'] ?: $k['name'],
                'tagline' => $k['tagline'] ?? '',
                'website' => $k['website'] ?? '',
                default => $k['contact'][$t] ?? '',
            };
        }
        $heading = $k['fonts']['heading']['family'] ?? null;
        $body = $k['fonts']['body']['family'] ?? null;
        $walk = function (array $node) use (&$walk, $map, $tokens, $heading, $body): array {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    if ($key === 'text' && isset($value['content'])) {
                        $value['content'] = strtr((string) $value['content'], $tokens);
                        $bold = (int) ($value['fontWeight'] ?? 400) >= 600;
                        $font = $bold ? ($heading ?: $body) : ($body ?: $heading);
                        if ($font) {
                            $value['fontFamily'] = $font;
                        }
                    }
                    $node[$key] = $walk($value);
                } elseif (is_string($value) && in_array($key, self::COLOR_KEYS, true) && isset($map[strtolower($value)])) {
                    $node[$key] = $map[strtolower($value)];
                }
            }
            return $node;
        };
        $doc = $walk($doc);
        $doc['fonts'] = array_values(array_unique(array_filter(array_merge((array) ($doc['fonts'] ?? []), [$heading, $body]))));
        return $doc;
    }

    public function present(array $k, bool $withAssets = true): array
    {
        $dec = fn ($v) => is_string($v) ? (json_decode($v, true) ?: []) : ($v ?? []);
        $colors = $dec($k['colors']) + ['primary' => [], 'secondary' => []];
        $out = [
            'uuid' => $k['uuid'], 'name' => $k['name'], 'business_name' => $k['business_name'], 'tagline' => $k['tagline'],
            'colors' => ['primary' => array_values((array) $colors['primary']), 'secondary' => array_values((array) $colors['secondary'])],
            'fonts' => $dec($k['fonts']), 'guidelines' => $k['guidelines'], 'contact' => $dec($k['contact']),
            'website' => $k['website'], 'social_accounts' => $dec($k['social_accounts']), 'is_default' => (bool) $k['is_default'],
            'updated_at' => $k['updated_at'],
        ];
        if ($withAssets) {
            $out['assets'] = $this->assets($k);
        }
        return $out;
    }

    private function collectColors(array $node, array &$counts): void
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $this->collectColors($value, $counts);
            } elseif (is_string($value) && in_array($key, self::COLOR_KEYS, true) && preg_match('/^#[0-9a-f]{6}$/i', $value)) {
                $v = strtolower($value);
                [$r, $g, $b] = sscanf($v, '#%02x%02x%02x');
                if (max($r, $g, $b) - min($r, $g, $b) < 24) {
                    continue; // neutrals (white/black/greys) keep their colour
                }
                $counts[$v] = ($counts[$v] ?? 0) + 1;
            }
        }
    }

    private function fields(array $d, bool $creating): array
    {
        $out = [];
        $str = fn ($v, $n) => $v === null ? null : mb_substr(trim((string) $v), 0, $n);
        if ($creating || array_key_exists('name', $d)) {
            $name = $str($d['name'] ?? '', 120);
            if ($name === '' || $name === null) {
                throw ValidationException::withMessage('name', 'Give the brand kit a name.');
            }
            $out['name'] = $name;
        }
        foreach (['business_name' => 200, 'tagline' => 255, 'website' => 255, 'guidelines' => 20000] as $f => $n) {
            if (array_key_exists($f, $d)) {
                $out[$f] = $str($d[$f], $n) ?: null;
            }
        }
        if (isset($out['website']) && !filter_var($out['website'], FILTER_VALIDATE_URL)) {
            throw ValidationException::withMessage('website', 'Enter a full website URL (https://…).');
        }
        if ($creating || array_key_exists('colors', $d)) {
            $c = (array) ($d['colors'] ?? []);
            $hex = fn ($list) => array_values(array_slice(array_unique(array_map('strtolower', array_filter((array) $list, fn ($x) => is_string($x) && preg_match('/^#[0-9a-fA-F]{6}$/', $x)))), 0, 12));
            $out['colors'] = ['primary' => $hex($c['primary'] ?? []), 'secondary' => $hex($c['secondary'] ?? [])];
        }
        if ($creating || array_key_exists('fonts', $d)) {
            $f = (array) ($d['fonts'] ?? []);
            $font = fn ($x) => is_array($x) && !empty($x['family']) ? ['family' => mb_substr((string) $x['family'], 0, 100), 'weight' => (int) ($x['weight'] ?? 400)] : null;
            $out['fonts'] = array_filter(['heading' => $font($f['heading'] ?? null), 'body' => $font($f['body'] ?? null)]);
        }
        if (array_key_exists('contact', $d)) {
            $c = (array) $d['contact'];
            $out['contact'] = array_filter(['email' => $str($c['email'] ?? null, 190), 'phone' => $str($c['phone'] ?? null, 40), 'address' => $str($c['address'] ?? null, 300)]);
            if (!empty($out['contact']['email']) && !filter_var($out['contact']['email'], FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessage('contact.email', 'Enter a valid email address.');
            }
        }
        if (array_key_exists('social_accounts', $d)) {
            $s = [];
            foreach ((array) $d['social_accounts'] as $platform => $handle) {
                if (preg_match('/^[a-z0-9_]{2,30}$/', (string) $platform) && is_string($handle) && trim($handle) !== '') {
                    $s[$platform] = mb_substr(trim($handle), 0, 200);
                }
            }
            $out['social_accounts'] = $s;
        }
        return $out;
    }
}
