<?php

declare(strict_types=1);

/**
 * Starter marketplace templates. Idempotent (keyed by slug). Text uses {{brand.*}} tokens so
 * "Use template" + a brand kit fills in the business name, website and phone automatically.
 * Expects $db (Database) and $now in scope (included from DatabaseSeeder).
 */

use App\Core\Support\Uuid;
use App\Services\Editor\DocumentService;

$docs = new DocumentService();
$el = fn (string $type, array $props) => ['id' => Uuid::shortId('el_'), 'type' => $type] + $props;
$text = fn (string $content, float $x, float $y, float $w, int $size, string $color, int $weight = 700, string $align = 'left') => $el('text', [
    'x' => $x, 'y' => $y, 'width' => $w, 'height' => $size * 1.3, 'fill' => $color,
    'text' => ['content' => $content, 'fontFamily' => 'Inter', 'fontSize' => $size, 'fontWeight' => $weight, 'align' => $align, 'lineHeight' => 1.15],
]);
$rect = fn (float $x, float $y, float $w, float $h, string $fill, float $radius = 0) => $el('shape', ['shape' => 'rect', 'x' => $x, 'y' => $y, 'width' => $w, 'height' => $h, 'fill' => $fill, 'radius' => $radius]);
$circle = fn (float $x, float $y, float $d, string $fill, float $opacity = 1) => $el('shape', ['shape' => 'circle', 'x' => $x, 'y' => $y, 'width' => $d, 'height' => $d, 'fill' => $fill, 'opacity' => $opacity]);

$design = function (int $w, int $h, string $bg, array $elements) use ($docs) {
    $d = $docs->blank('design', $w, $h);
    $d['pages'][0]['background'] = ['type' => 'color', 'color' => $bg];
    $d['pages'][0]['elements'] = $elements;
    return $d;
};

$video = function (int $w, int $h, array $scenes) use ($docs) {
    $d = $docs->blank('video', $w, $h, 30);
    [$textTrack, $videoTrack] = [$d['tracks'][0]['id'], $d['tracks'][1]['id']];
    $t = 0;
    foreach ($scenes as $i => [$bg, $headline, $sub, $ms]) {
        $d['clips'][] = ['id' => Uuid::shortId('clp_'), 'track_id' => $videoTrack, 'kind' => 'color', 'color' => $bg, 'start_ms' => $t, 'duration_ms' => $ms,
            'transition_in' => $i ? ['type' => 'slideleft', 'duration_ms' => 400] : null];
        $d['clips'][] = ['id' => Uuid::shortId('clp_'), 'track_id' => $textTrack, 'kind' => 'text', 'start_ms' => $t + 200, 'duration_ms' => $ms - 300,
            'transform' => ['x' => 0.5, 'y' => 0.42, 'scale' => 1, 'rotation' => 0, 'opacity' => 1],
            'animation' => ['in' => ['type' => 'rise', 'duration_ms' => 500]],
            'text' => ['content' => $headline . ($sub !== '' ? "\n" . $sub : ''), 'fontFamily' => 'Inter', 'fontSize' => (int) round(min($w, $h) / 11), 'fontWeight' => 800, 'color' => '#ffffff', 'align' => 'center']];
        $t += $ms;
    }
    $d['duration_ms'] = $t;
    return $d;
};

$templates = [
    ['car-hire-instagram-post', 'car-hire', 'design', 'Car hire weekend deal', 'instagram-post', 1080, 1080, ['car hire', 'rental', 'offer'], true,
        $design(1080, 1080, '#0f172a', [
            $circle(620, -180, 640, '#f59e0b', 0.9), $rect(64, 640, 952, 4, '#f59e0b'),
            $text('{{brand.name}}', 64, 72, 700, 40, '#f59e0b', 700),
            $text("Weekend\nSUV Deals", 64, 300, 900, 120, '#ffffff', 800),
            $text('From KES 6,500/day · Free delivery in Nairobi', 64, 680, 952, 40, '#cbd5e1', 500),
            $rect(64, 860, 420, 110, '#f59e0b', 55), $text('Book now', 64, 888, 420, 46, '#0f172a', 800, 'center'),
            $text('{{brand.phone}}', 560, 890, 456, 40, '#ffffff', 600, 'right'),
        ])],
    ['real-estate-flyer', 'real-estate', 'design', 'Modern home for sale', 'instagram-portrait', 1080, 1350, ['real estate', 'property'], false,
        $design(1080, 1350, '#f8fafc', [
            $rect(0, 0, 1080, 760, '#0e7490'), $text('FOR SALE', 72, 96, 600, 48, '#a5f3fc', 800),
            $text("4-bed family home\nin Karen", 72, 220, 940, 96, '#ffffff', 800),
            $text('3,200 sq ft · garden · 2 parking', 72, 560, 940, 40, '#e0f2fe', 500),
            $text('KES 48M', 72, 840, 600, 110, '#0e7490', 800),
            $text("Call {{brand.phone}}\n{{brand.website}}", 72, 1040, 936, 42, '#334155', 600),
            $text('{{brand.name}}', 72, 1220, 936, 36, '#0e7490', 700),
        ])],
    ['restaurant-menu-special', 'restaurants', 'design', 'Chef\'s special of the day', 'instagram-story', 1080, 1920, ['restaurant', 'food', 'menu'], false,
        $design(1080, 1920, '#1c1917', [
            $circle(140, 520, 800, '#ea580c', 0.85), $text("Today's\nspecial", 96, 160, 900, 140, '#fef3c7', 800),
            $text('Grilled tilapia, ugali & kachumbari', 96, 1420, 888, 56, '#ffffff', 600),
            $text('KES 950', 96, 1560, 600, 96, '#fb923c', 800), $text('{{brand.name}} · {{brand.address}}', 96, 1760, 888, 36, '#d6d3d1', 500),
        ])],
    ['product-launch-ad', 'product-promotions', 'advertisement', 'New product launch', 'ad-landscape', 1200, 628, ['product', 'launch', 'sale'], false,
        $design(1200, 628, '#ede9fe', [
            $rect(640, 0, 560, 628, '#6d28d9'), $circle(760, 120, 380, '#a78bfa', 0.6),
            $text('NEW', 64, 72, 300, 36, '#6d28d9', 800), $text("Meet the all-new\nproduct line", 64, 140, 560, 64, '#1e1b4b', 800),
            $text('Launch week: 20% off everything', 64, 330, 540, 30, '#4c1d95', 500),
            $rect(64, 440, 260, 76, '#6d28d9', 38), $text('Shop now', 64, 458, 260, 34, '#ffffff', 700, 'center'),
            $text('{{brand.website}}', 64, 560, 540, 24, '#6d28d9', 600),
        ])],
    ['event-poster', 'event-posters', 'design', 'Live music night poster', 'poster-a3', 3508, 4961, ['event', 'music', 'poster'], true,
        $design(3508, 4961, '#111827', [
            $circle(1754 - 1400, 600, 2800, '#db2777', 0.85), $text("LIVE\nMUSIC\nNIGHT", 240, 3000, 3000, 460, '#ffffff', 800),
            $text('Friday 8 PM · Doors 7 PM', 240, 4380, 3000, 140, '#f9a8d4', 600), $text('{{brand.name}}', 240, 4640, 3000, 120, '#ffffff', 700),
        ])],
    ['youtube-thumbnail-bold', 'youtube', 'design', 'Bold YouTube thumbnail', 'youtube-thumbnail', 1280, 720, ['youtube', 'thumbnail'], false,
        $design(1280, 720, '#facc15', [
            $rect(0, 470, 1280, 250, '#111827'), $text('5 TIPS', 60, 60, 700, 200, '#111827', 900),
            $text('you wish you knew sooner', 60, 520, 1160, 80, '#facc15', 800),
        ])],
    ['car-hire-promo-video', 'car-hire', 'video', 'Car hire promo (15s)', 'video-9x16', 1080, 1920, ['car hire', 'video', 'promo'], false,
        $video(1080, 1920, [
            ['#0f172a', '{{brand.name}}', 'Self-drive & chauffeured', 3500],
            ['#b45309', 'Nissan X-Trail', 'From KES 6,500/day', 4000],
            ['#0e7490', 'Airport pickup', 'Free delivery in Nairobi', 4000],
            ['#111827', 'Book today', '{{brand.phone}}', 3500],
        ])],
    ['business-promo-video', 'business-advertisements', 'video', 'Business promo (12s, 16:9)', 'video-16x9', 1920, 1080, ['business', 'video'], false,
        $video(1920, 1080, [
            ['#1e1b4b', '{{brand.name}}', '{{brand.tagline}}', 4000],
            ['#6d28d9', 'Trusted by 2,000+ customers', '', 4000],
            ['#0f172a', 'Get in touch', '{{brand.website}}', 4000],
        ])],
    ['course-presentation', 'presentations', 'presentation', 'Course introduction slides', 'presentation-16x9', 1920, 1080, ['presentation', 'education'], false,
        $design(1920, 1080, '#ffffff', [
            $rect(0, 0, 24, 1080, '#2563eb'), $text('Module 1', 140, 300, 1200, 48, '#2563eb', 700),
            $text('Introduction to digital marketing', 140, 380, 1600, 110, '#0f172a', 800),
            $text('{{brand.name}}', 140, 900, 1200, 40, '#64748b', 500),
        ])],
];

$catIds = [];
foreach ($db->fetchAll('SELECT id, slug FROM template_categories') as $c) {
    $catIds[$c['slug']] = (int) $c['id'];
}
foreach ($templates as [$slug, $cat, $type, $title, $preset, $w, $h, $tags, $featured, $doc]) {
    if ($db->fetchValue('SELECT 1 FROM templates WHERE slug = ?', [$slug])) {
        continue;
    }
    $doc = $docs->sanitize($doc, $type === 'video' ? 'video' : 'design')['document'];
    $id = $db->insert('templates', [
        'uuid' => Uuid::v7(), 'category_id' => $catIds[$cat] ?? null, 'workspace_id' => null, 'type' => $type, 'title' => $title, 'slug' => $slug,
        'description' => null, 'format_preset' => $preset, 'width' => $w, 'height' => $h, 'duration_ms' => $doc['duration_ms'] ?? null, 'tags' => $tags,
        'is_premium' => $slug === 'event-poster' ? 1 : 0, 'is_featured' => $featured ? 1 : 0, 'status' => 'published',
        'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $vid = $db->insert('template_versions', ['template_id' => $id, 'version_number' => 1, 'schema_version' => $docs->currentVersion(), 'document' => $doc, 'changelog' => 'Initial version', 'created_at' => $now]);
    $db->update('templates', ['current_version_id' => $vid], ['id' => $id]);
}
