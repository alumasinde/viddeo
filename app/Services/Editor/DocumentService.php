<?php

declare(strict_types=1);

namespace App\Services\Editor;

use App\Core\Exceptions\ValidationException;
use App\Core\Support\Uuid;

/**
 * Creates, upgrades and validates editor documents (see docs/DOCUMENT_FORMAT.md).
 * The server never trusts client documents: unknown element/clip types are
 * rejected, numbers are clamped, strings are length-limited and asset
 * references are returned for ownership verification by the caller.
 */
final class DocumentService
{
    public const SCHEMA = 'viddeo.document';
    public const ELEMENT_TYPES = ['text', 'image', 'shape', 'line', 'icon', 'group', 'video', 'svg'];
    public const TRACK_KINDS = ['video', 'audio', 'image', 'text', 'overlay'];
    public const CLIP_KINDS = ['video', 'audio', 'image', 'text', 'shape', 'color'];
    public const TRANSITIONS = ['none', 'fade', 'fadeblack', 'fadewhite', 'dissolve', 'wipeleft', 'wiperight', 'wipeup', 'wipedown', 'slideleft', 'slideright', 'slideup', 'slidedown', 'circleopen', 'circleclose', 'zoomin', 'pixelize', 'radial'];
    public const FILTERS = ['brightness', 'contrast', 'saturation', 'exposure', 'gamma', 'hue', 'blur', 'sharpen', 'vignette', 'grayscale', 'sepia', 'invert', 'temperature'];

    private array $migrations;

    public function __construct(private int $currentVersion = 1, private int $maxBytes = 5242880, private int $maxElements = 1000, private int $maxTracks = 30, private int $maxClips = 2000)
    {
        // version => callable(array $doc): array   (upgrades doc from version-1 to version)
        $this->migrations = [];
    }

    public function currentVersion(): int
    {
        return $this->currentVersion;
    }

    public function blank(string $type, int $width, int $height, float $fps = 30.0): array
    {
        $doc = [
            'schema' => self::SCHEMA,
            'version' => $this->currentVersion,
            'type' => $type === 'video' ? 'video' : 'design',
            'canvas' => ['width' => $width, 'height' => $height, 'background' => '#ffffff'],
            'assets' => [],
            'fonts' => [],
        ];
        if ($doc['type'] === 'video') {
            $doc['canvas']['fps'] = $fps;
            $doc['canvas']['background'] = '#000000';
            $doc['duration_ms'] = 0;
            $doc['tracks'] = [
                ['id' => Uuid::shortId('trk_'), 'kind' => 'text', 'name' => 'Text', 'muted' => false, 'locked' => false, 'hidden' => false, 'volume' => 1],
                ['id' => Uuid::shortId('trk_'), 'kind' => 'video', 'name' => 'Video 1', 'muted' => false, 'locked' => false, 'hidden' => false, 'volume' => 1],
                ['id' => Uuid::shortId('trk_'), 'kind' => 'audio', 'name' => 'Audio 1', 'muted' => false, 'locked' => false, 'hidden' => false, 'volume' => 1],
            ];
            $doc['clips'] = [];
            $doc['export'] = ['format' => 'mp4', 'height' => 1080];
        } else {
            $doc['pages'] = [$this->blankPage('Page 1')];
        }
        return $doc;
    }

    public function blankPage(string $name): array
    {
        return ['id' => Uuid::shortId('pg_'), 'name' => $name, 'background' => ['type' => 'color', 'color' => '#ffffff'], 'elements' => []];
    }

    /** Upgrades an older document to the current schema version. */
    public function upgrade(array $doc): array
    {
        $version = (int) ($doc['version'] ?? 1);
        while ($version < $this->currentVersion) {
            $version++;
            if (isset($this->migrations[$version])) {
                $doc = ($this->migrations[$version])($doc);
            }
            $doc['version'] = $version;
        }
        return $doc;
    }

    /**
     * Validates and normalises a client-submitted document.
     *
     * @return array{document: array, asset_ids: list<string>}
     */
    public function sanitize(array $doc, string $expectedType): array
    {
        $json = json_encode($doc);
        if ($json === false || strlen($json) > $this->maxBytes) {
            throw ValidationException::withMessage('document', 'Document is too large.');
        }
        if (($doc['schema'] ?? null) !== self::SCHEMA) {
            throw ValidationException::withMessage('document', 'Unknown document schema.');
        }
        $doc = $this->upgrade($doc);
        $type = $expectedType === 'video' ? 'video' : 'design';
        if (($doc['type'] ?? null) !== $type) {
            throw ValidationException::withMessage('document', 'Document type mismatch.');
        }
        $assets = [];
        $out = [
            'schema' => self::SCHEMA,
            'version' => $this->currentVersion,
            'type' => $type,
            'canvas' => [
                'width' => $this->int($doc['canvas']['width'] ?? 1080, 16, 8192),
                'height' => $this->int($doc['canvas']['height'] ?? 1080, 16, 8192),
                'background' => $this->color($doc['canvas']['background'] ?? '#ffffff'),
            ],
            'fonts' => array_values(array_unique(array_map(fn ($f) => $this->str($f, 100), array_slice((array) ($doc['fonts'] ?? []), 0, 50)))),
        ];
        if ($type === 'video') {
            $out['canvas']['fps'] = $this->num($doc['canvas']['fps'] ?? 30, 1, 120);
            $out['tracks'] = [];
            $trackIds = [];
            foreach (array_slice((array) ($doc['tracks'] ?? []), 0, $this->maxTracks) as $t) {
                $kind = in_array($t['kind'] ?? '', self::TRACK_KINDS, true) ? $t['kind'] : throw ValidationException::withMessage('document', 'Invalid track kind.');
                $id = $this->id($t['id'] ?? '');
                $trackIds[$id] = $kind;
                $out['tracks'][] = [
                    'id' => $id, 'kind' => $kind, 'name' => $this->str($t['name'] ?? ucfirst($kind), 60),
                    'muted' => (bool) ($t['muted'] ?? false), 'locked' => (bool) ($t['locked'] ?? false), 'hidden' => (bool) ($t['hidden'] ?? false),
                    'volume' => $this->num($t['volume'] ?? 1, 0, 2),
                ];
            }
            $out['clips'] = [];
            $end = 0;
            foreach (array_slice((array) ($doc['clips'] ?? []), 0, $this->maxClips) as $c) {
                if (!isset($trackIds[$c['track_id'] ?? ''])) {
                    continue;
                }
                $clip = $this->sanitizeClip($c, $assets);
                $end = max($end, $clip['start_ms'] + $clip['duration_ms']);
                $out['clips'][] = $clip;
            }
            $out['duration_ms'] = $end;
            $exp = (array) ($doc['export'] ?? []);
            $out['export'] = [
                'format' => in_array($exp['format'] ?? 'mp4', ['mp4', 'webm'], true) ? $exp['format'] ?? 'mp4' : 'mp4',
                'height' => in_array((int) ($exp['height'] ?? 1080), [480, 720, 1080, 2160], true) ? (int) ($exp['height'] ?? 1080) : 1080,
            ];
        } else {
            $out['pages'] = [];
            foreach (array_slice((array) ($doc['pages'] ?? []), 0, 200) as $p) {
                $bg = (array) ($p['background'] ?? []);
                $page = [
                    'id' => $this->id($p['id'] ?? ''),
                    'name' => $this->str($p['name'] ?? 'Page', 120),
                    'background' => $this->sanitizeBackground($bg, $assets),
                    'elements' => [],
                ];
                if (isset($p['duration_ms'])) {
                    $page['duration_ms'] = $this->int($p['duration_ms'], 500, 600000);
                }
                $count = 0;
                foreach ((array) ($p['elements'] ?? []) as $el) {
                    $page['elements'][] = $this->sanitizeElement((array) $el, $assets, 0, $count);
                }
                if ($count > $this->maxElements) {
                    throw ValidationException::withMessage('document', 'Too many elements on a page.');
                }
                $out['pages'][] = $page;
            }
            if ($out['pages'] === []) {
                $out['pages'][] = $this->blankPage('Page 1');
            }
        }
        $out['assets'] = [];
        foreach (array_unique($assets) as $uuid) {
            $out['assets'][$uuid] = ['uuid' => $uuid];
        }
        return ['document' => $out, 'asset_ids' => array_values(array_unique($assets))];
    }

    private function sanitizeBackground(array $bg, array &$assets): array
    {
        $type = in_array($bg['type'] ?? 'color', ['color', 'gradient', 'image'], true) ? $bg['type'] ?? 'color' : 'color';
        $out = ['type' => $type, 'color' => $this->color($bg['color'] ?? '#ffffff')];
        if ($type === 'gradient') {
            $out['gradient'] = $this->gradient((array) ($bg['gradient'] ?? []));
        }
        if ($type === 'image' && Uuid::isValid($bg['asset'] ?? null)) {
            $out['asset'] = $bg['asset'];
            $out['fit'] = in_array($bg['fit'] ?? 'cover', ['cover', 'contain', 'stretch'], true) ? $bg['fit'] : 'cover';
            $assets[] = $bg['asset'];
        }
        return $out;
    }

    private function sanitizeElement(array $el, array &$assets, int $depth, int &$count): array
    {
        $count++;
        if ($depth > 5) {
            throw ValidationException::withMessage('document', 'Groups are nested too deeply.');
        }
        $type = $el['type'] ?? '';
        if (!in_array($type, self::ELEMENT_TYPES, true)) {
            throw ValidationException::withMessage('document', 'Invalid element type.');
        }
        $out = [
            'id' => $this->id($el['id'] ?? ''),
            'type' => $type,
            'name' => $this->str($el['name'] ?? ucfirst($type), 80),
            'x' => $this->num($el['x'] ?? 0, -100000, 100000),
            'y' => $this->num($el['y'] ?? 0, -100000, 100000),
            'width' => $this->num($el['width'] ?? 100, 0, 100000),
            'height' => $this->num($el['height'] ?? 100, 0, 100000),
            'rotation' => $this->num($el['rotation'] ?? 0, -360, 360),
            'scaleX' => $this->num($el['scaleX'] ?? 1, -1000, 1000),
            'scaleY' => $this->num($el['scaleY'] ?? 1, -1000, 1000),
            'flipX' => (bool) ($el['flipX'] ?? false),
            'flipY' => (bool) ($el['flipY'] ?? false),
            'opacity' => $this->num($el['opacity'] ?? 1, 0, 1),
            'locked' => (bool) ($el['locked'] ?? false),
            'hidden' => (bool) ($el['hidden'] ?? false),
        ];
        if (isset($el['fill'])) {
            $out['fill'] = is_array($el['fill']) ? ['gradient' => $this->gradient($el['fill']['gradient'] ?? $el['fill'])] : $this->color($el['fill']);
        }
        if (isset($el['stroke'])) {
            $out['stroke'] = ['color' => $this->color($el['stroke']['color'] ?? '#000000'), 'width' => $this->num($el['stroke']['width'] ?? 0, 0, 500), 'dash' => array_map(fn ($v) => $this->num($v, 0, 1000), array_slice((array) ($el['stroke']['dash'] ?? []), 0, 8))];
        }
        if (isset($el['shadow'])) {
            $out['shadow'] = ['color' => $this->color($el['shadow']['color'] ?? 'rgba(0,0,0,0.4)'), 'blur' => $this->num($el['shadow']['blur'] ?? 10, 0, 500), 'offsetX' => $this->num($el['shadow']['offsetX'] ?? 0, -1000, 1000), 'offsetY' => $this->num($el['shadow']['offsetY'] ?? 0, -1000, 1000)];
        }
        if (isset($el['radius'])) {
            $out['radius'] = $this->num($el['radius'], 0, 10000);
        }
        if (isset($el['filters'])) {
            $out['filters'] = $this->filters((array) $el['filters']);
        }
        if (isset($el['animation'])) {
            $out['animation'] = $this->animation((array) $el['animation']);
        }
        switch ($type) {
            case 'text':
                $t = (array) ($el['text'] ?? []);
                $out['text'] = [
                    'content' => $this->str($t['content'] ?? '', 20000, true),
                    'fontFamily' => $this->str($t['fontFamily'] ?? 'Inter', 100),
                    'fontSize' => $this->num($t['fontSize'] ?? 48, 1, 2000),
                    'fontWeight' => (string) $this->int($t['fontWeight'] ?? 400, 100, 900),
                    'fontStyle' => ($t['fontStyle'] ?? 'normal') === 'italic' ? 'italic' : 'normal',
                    'underline' => (bool) ($t['underline'] ?? false),
                    'linethrough' => (bool) ($t['linethrough'] ?? false),
                    'align' => in_array($t['align'] ?? 'left', ['left', 'center', 'right', 'justify'], true) ? $t['align'] ?? 'left' : 'left',
                    'lineHeight' => $this->num($t['lineHeight'] ?? 1.2, 0.5, 5),
                    'letterSpacing' => $this->num($t['letterSpacing'] ?? 0, -500, 2000),
                    'textTransform' => in_array($t['textTransform'] ?? 'none', ['none', 'uppercase', 'lowercase'], true) ? $t['textTransform'] ?? 'none' : 'none',
                    'background' => isset($t['background']) ? $this->color($t['background']) : null,
                ];
                break;
            case 'image':
            case 'video':
            case 'svg':
                if (!Uuid::isValid($el['asset'] ?? null)) {
                    throw ValidationException::withMessage('document', 'Media element without a valid asset.');
                }
                $assets[] = $el['asset'];
                $out['asset'] = $el['asset'];
                if (isset($el['crop'])) {
                    $out['crop'] = ['x' => $this->num($el['crop']['x'] ?? 0, 0, 100000), 'y' => $this->num($el['crop']['y'] ?? 0, 0, 100000), 'width' => $this->num($el['crop']['width'] ?? 0, 0, 100000), 'height' => $this->num($el['crop']['height'] ?? 0, 0, 100000)];
                }
                if (isset($el['mask'])) {
                    $out['mask'] = in_array($el['mask'], ['none', 'circle', 'rounded', 'star', 'heart', 'hexagon'], true) ? $el['mask'] : 'none';
                }
                break;
            case 'shape':
                $out['shape'] = in_array($el['shape'] ?? 'rect', ['rect', 'circle', 'ellipse', 'triangle', 'star', 'polygon', 'heart', 'arrow', 'hexagon'], true) ? $el['shape'] ?? 'rect' : 'rect';
                if (isset($el['points'])) {
                    $out['points'] = array_map(fn ($p) => ['x' => $this->num($p['x'] ?? 0, -100000, 100000), 'y' => $this->num($p['y'] ?? 0, -100000, 100000)], array_slice((array) $el['points'], 0, 200));
                }
                break;
            case 'line':
                $out['points'] = array_map(fn ($p) => ['x' => $this->num($p['x'] ?? 0, -100000, 100000), 'y' => $this->num($p['y'] ?? 0, -100000, 100000)], array_slice((array) ($el['points'] ?? []), 0, 2));
                break;
            case 'icon':
                $out['path'] = $this->svgPath($el['path'] ?? '');
                break;
            case 'group':
                $out['children'] = [];
                foreach (array_slice((array) ($el['children'] ?? []), 0, $this->maxElements) as $child) {
                    $out['children'][] = $this->sanitizeElement((array) $child, $assets, $depth + 1, $count);
                }
                break;
        }
        return $out;
    }

    private function sanitizeClip(array $c, array &$assets): array
    {
        $kind = in_array($c['kind'] ?? '', self::CLIP_KINDS, true) ? $c['kind'] : throw ValidationException::withMessage('document', 'Invalid clip kind.');
        $clip = [
            'id' => $this->id($c['id'] ?? ''),
            'track_id' => $this->id($c['track_id']),
            'kind' => $kind,
            'name' => $this->str($c['name'] ?? ucfirst($kind), 80),
            'start_ms' => $this->int($c['start_ms'] ?? 0, 0, 36000000),
            'duration_ms' => $this->int($c['duration_ms'] ?? 3000, 40, 36000000),
            'in_ms' => $this->int($c['in_ms'] ?? 0, 0, 36000000),
            'speed' => $this->num($c['speed'] ?? 1, 0.25, 4),
            'volume' => $this->num($c['volume'] ?? 1, 0, 2),
            'muted' => (bool) ($c['muted'] ?? false),
            'fade_in_ms' => $this->int($c['fade_in_ms'] ?? 0, 0, 60000),
            'fade_out_ms' => $this->int($c['fade_out_ms'] ?? 0, 0, 60000),
            'transform' => [
                'x' => $this->num($c['transform']['x'] ?? 0.5, -10, 10),
                'y' => $this->num($c['transform']['y'] ?? 0.5, -10, 10),
                'scale' => $this->num($c['transform']['scale'] ?? 1, 0.01, 20),
                'rotation' => $this->num($c['transform']['rotation'] ?? 0, -360, 360),
                'opacity' => $this->num($c['transform']['opacity'] ?? 1, 0, 1),
                'fit' => in_array($c['transform']['fit'] ?? 'contain', ['contain', 'cover', 'fill', 'none'], true) ? $c['transform']['fit'] ?? 'contain' : 'contain',
            ],
            'filters' => $this->filters((array) ($c['filters'] ?? [])),
        ];
        if (isset($c['crop'])) {
            $clip['crop'] = ['left' => $this->num($c['crop']['left'] ?? 0, 0, 0.95), 'top' => $this->num($c['crop']['top'] ?? 0, 0, 0.95), 'right' => $this->num($c['crop']['right'] ?? 0, 0, 0.95), 'bottom' => $this->num($c['crop']['bottom'] ?? 0, 0, 0.95)];
        }
        if (isset($c['chroma'])) {
            $clip['chroma'] = ['enabled' => (bool) ($c['chroma']['enabled'] ?? false), 'color' => $this->color($c['chroma']['color'] ?? '#00ff00'), 'similarity' => $this->num($c['chroma']['similarity'] ?? 0.3, 0.01, 1), 'blend' => $this->num($c['chroma']['blend'] ?? 0.1, 0, 1)];
        }
        foreach (['transition_in', 'transition_out'] as $tk) {
            if (isset($c[$tk])) {
                $type = in_array($c[$tk]['type'] ?? 'none', self::TRANSITIONS, true) ? $c[$tk]['type'] ?? 'none' : 'none';
                $clip[$tk] = ['type' => $type, 'duration_ms' => $this->int($c[$tk]['duration_ms'] ?? 500, 100, 5000)];
            }
        }
        if (isset($c['keyframes'])) {
            $clip['keyframes'] = [];
            foreach (['x', 'y', 'scale', 'rotation', 'opacity', 'volume'] as $prop) {
                if (!isset($c['keyframes'][$prop])) {
                    continue;
                }
                $frames = [];
                foreach (array_slice((array) $c['keyframes'][$prop], 0, 200) as $kf) {
                    $frames[] = ['t' => $this->int($kf['t'] ?? 0, 0, 36000000), 'v' => $this->num($kf['v'] ?? 0, -100000, 100000), 'ease' => in_array($kf['ease'] ?? 'linear', ['linear', 'ease-in', 'ease-out', 'ease-in-out', 'hold'], true) ? $kf['ease'] ?? 'linear' : 'linear'];
                }
                usort($frames, fn ($a, $b) => $a['t'] <=> $b['t']);
                $clip['keyframes'][$prop] = $frames;
            }
        }
        if (isset($c['animation'])) {
            $clip['animation'] = $this->animation((array) $c['animation']);
        }
        if (in_array($kind, ['video', 'audio', 'image'], true)) {
            if (!Uuid::isValid($c['asset'] ?? null)) {
                throw ValidationException::withMessage('document', 'Clip without a valid media asset.');
            }
            $clip['asset'] = $c['asset'];
            $assets[] = $c['asset'];
        }
        if ($kind === 'text') {
            $t = (array) ($c['text'] ?? []);
            $clip['text'] = [
                'content' => $this->str($t['content'] ?? 'Text', 5000, true),
                'fontFamily' => $this->str($t['fontFamily'] ?? 'Inter', 100),
                'fontSize' => $this->num($t['fontSize'] ?? 64, 4, 1000),
                'fontWeight' => (string) $this->int($t['fontWeight'] ?? 700, 100, 900),
                'color' => $this->color($t['color'] ?? '#ffffff'),
                'background' => isset($t['background']) ? $this->color($t['background']) : null,
                'align' => in_array($t['align'] ?? 'center', ['left', 'center', 'right'], true) ? $t['align'] ?? 'center' : 'center',
                'strokeColor' => $this->color($t['strokeColor'] ?? '#000000'),
                'strokeWidth' => $this->num($t['strokeWidth'] ?? 0, 0, 50),
                'subtitle' => (bool) ($t['subtitle'] ?? false),
            ];
        }
        if (in_array($kind, ['color', 'shape'], true)) {
            $clip['color'] = $this->color($c['color'] ?? '#000000');
        }
        return $clip;
    }

    private function filters(array $f): array
    {
        $out = [];
        $ranges = ['brightness' => [-1, 1], 'contrast' => [0, 3], 'saturation' => [0, 3], 'exposure' => [-3, 3], 'gamma' => [0.1, 3], 'hue' => [-180, 180], 'blur' => [0, 50], 'sharpen' => [0, 5], 'vignette' => [0, 1], 'grayscale' => [0, 1], 'sepia' => [0, 1], 'invert' => [0, 1], 'temperature' => [-1, 1]];
        foreach ($ranges as $name => [$min, $max]) {
            if (isset($f[$name])) {
                $out[$name] = $this->num($f[$name], $min, $max);
            }
        }
        if (isset($f['preset'])) {
            $out['preset'] = $this->str($f['preset'], 40);
        }
        return $out;
    }

    private function animation(array $a): array
    {
        $allowed = ['none', 'fade', 'slide-left', 'slide-right', 'slide-up', 'slide-down', 'zoom-in', 'zoom-out', 'pop', 'typewriter', 'rise', 'pan', 'ken-burns', 'bounce', 'spin'];
        $out = [];
        foreach (['in', 'out', 'loop'] as $k) {
            if (isset($a[$k])) {
                $out[$k] = ['type' => in_array($a[$k]['type'] ?? 'none', $allowed, true) ? $a[$k]['type'] ?? 'none' : 'none', 'duration_ms' => $this->int($a[$k]['duration_ms'] ?? 600, 100, 10000)];
            }
        }
        return $out;
    }

    private function gradient(array $g): array
    {
        $stops = [];
        foreach (array_slice((array) ($g['stops'] ?? []), 0, 10) as $s) {
            $stops[] = ['offset' => $this->num($s['offset'] ?? 0, 0, 1), 'color' => $this->color($s['color'] ?? '#000000')];
        }
        if (count($stops) < 2) {
            $stops = [['offset' => 0, 'color' => '#6366f1'], ['offset' => 1, 'color' => '#ec4899']];
        }
        return ['type' => ($g['type'] ?? 'linear') === 'radial' ? 'radial' : 'linear', 'angle' => $this->num($g['angle'] ?? 90, 0, 360), 'stops' => $stops];
    }

    private function color(mixed $c): string
    {
        $c = is_string($c) ? trim($c) : '';
        if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $c) || $c === 'transparent'
            || preg_match('/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+)\s*)?\)$/', $c)) {
            return $c;
        }
        return '#000000';
    }

    private function svgPath(mixed $d): string
    {
        $d = is_string($d) ? $d : '';
        if (strlen($d) > 20000 || !preg_match('/^[MmLlHhVvCcSsQqTtAaZz0-9eE\s,.\-+]*$/', $d)) {
            throw ValidationException::withMessage('document', 'Invalid icon path.');
        }
        return $d;
    }

    private function id(mixed $id): string
    {
        $id = is_string($id) ? $id : '';
        return preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $id) ? $id : Uuid::shortId('el_');
    }

    private function str(mixed $s, int $max, bool $multiline = false): string
    {
        $s = is_scalar($s) ? (string) $s : '';
        $s = (string) preg_replace($multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $s);
        return mb_substr($s, 0, $max);
    }

    private function num(mixed $v, float $min, float $max): float
    {
        $v = is_numeric($v) ? (float) $v : $min;
        if (!is_finite($v)) {
            $v = $min;
        }
        return round(max($min, min($max, $v)), 4);
    }

    private function int(mixed $v, int $min, int $max): int
    {
        return (int) max($min, min($max, is_numeric($v) ? (int) round((float) $v) : $min));
    }
}
