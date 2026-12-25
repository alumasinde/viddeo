<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\Support\Uuid;
use App\Services\Editor\DocumentService;

/** Turns structured AI output into ordinary, fully editable editor documents. */
final class ContentBuilder
{
    public const DEFAULT_PALETTE = ['#0f172a', '#6d28d9', '#0e7490', '#b45309', '#111827'];

    public function __construct(private DocumentService $docs = new DocumentService())
    {
    }

    public static function transition(string $t): string
    {
        $t = strtolower(trim($t));
        return match (true) {
            in_array($t, DocumentService::TRANSITIONS, true) => $t,
            str_contains($t, 'cut') || $t === '' => 'none',
            str_contains($t, 'slide') || str_contains($t, 'push') => 'slideleft',
            str_contains($t, 'wipe') => 'wipeleft',
            str_contains($t, 'zoom') => 'zoomin',
            str_contains($t, 'dissolve') || str_contains($t, 'cross') => 'dissolve',
            str_contains($t, 'black') => 'fadeblack',
            str_contains($t, 'white') || str_contains($t, 'flash') => 'fadewhite',
            default => 'fade',
        };
    }

    /** Splits narration into caption cues (max ~42 chars) at a natural reading pace, optionally squeezed into a span. */
    public static function cuesFromText(string $text, float $offsetS = 0.0, ?float $spanS = null, float $wordsPerSecond = 2.6): array
    {
        $chunks = [];
        foreach (preg_split('/(?<=[.!?])\s+/u', trim($text)) ?: [] as $sentence) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($sentence)) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }
                if ($line !== '' && mb_strlen($line . ' ' . $word) > 42) {
                    $chunks[] = $line;
                    $line = $word;
                } else {
                    $line = $line === '' ? $word : $line . ' ' . $word;
                }
            }
            if ($line !== '') {
                $chunks[] = $line;
            }
        }
        $durations = array_map(fn ($c) => max(1.0, count(preg_split('/\s+/u', $c)) / $wordsPerSecond), $chunks);
        $total = array_sum($durations);
        $scale = ($spanS !== null && $total > 0) ? $spanS / $total : 1.0;
        $cues = [];
        $t = $offsetS;
        foreach ($chunks as $i => $c) {
            $d = $durations[$i] * $scale;
            $cues[] = ['start_s' => round($t, 3), 'end_s' => round($t + $d, 3), 'text' => $c];
            $t += $d;
        }
        return $cues;
    }

    public static function textColorFor(string $bg): string
    {
        $hex = ltrim($bg, '#');
        if (strlen($hex) !== 6) {
            return '#ffffff';
        }
        [$r, $g, $b] = array_map('hexdec', str_split($hex, 2));
        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 150 ? '#111111' : '#ffffff';
    }

    /** Storyboard scenes -> video document: colour backgrounds, animated titles, transitions and optional caption track. */
    public function videoFromScenes(array $scenes, int $w, int $h, array $palette = [], string $font = 'Inter', bool $captions = true): array
    {
        $palette = array_values($palette) ?: self::DEFAULT_PALETTE;
        $d = $this->docs->blank('video', $w, $h, 30);
        [$textTrack, $videoTrack] = [$d['tracks'][0]['id'], $d['tracks'][1]['id']];
        $capTrack = Uuid::shortId('trk_');
        if ($captions) {
            array_unshift($d['tracks'], ['id' => $capTrack, 'kind' => 'text', 'name' => 'Captions', 'muted' => false, 'locked' => false, 'hidden' => false, 'volume' => 1]);
        }
        $u = min($w, $h);
        $t = 0;
        foreach (array_values($scenes) as $i => $s) {
            $ms = (int) round(max(1, min(20, (float) ($s['duration_s'] ?? 4))) * 1000);
            $bg = $palette[$i % count($palette)];
            $transition = self::transition((string) ($s['transition'] ?? 'fade'));
            $d['clips'][] = ['id' => Uuid::shortId('clp_'), 'track_id' => $videoTrack, 'kind' => 'color', 'name' => mb_substr((string) ($s['title'] ?? 'Scene'), 0, 80),
                'color' => $bg, 'start_ms' => $t, 'duration_ms' => $ms,
                'transition_in' => $i && $transition !== 'none' ? ['type' => $transition, 'duration_ms' => 400] : null];
            $headline = trim((string) ($s['on_screen_text'] ?? '')) ?: trim((string) ($s['title'] ?? ''));
            if ($headline !== '') {
                $d['clips'][] = ['id' => Uuid::shortId('clp_'), 'track_id' => $textTrack, 'kind' => 'text', 'name' => 'Title', 'start_ms' => $t + 200, 'duration_ms' => max(500, $ms - 300),
                    'transform' => ['x' => 0.5, 'y' => 0.42, 'scale' => 1, 'rotation' => 0, 'opacity' => 1],
                    'animation' => ['in' => ['type' => 'rise', 'duration_ms' => 500]],
                    'text' => ['content' => $headline, 'fontFamily' => $font, 'fontSize' => (int) round($u / 14), 'fontWeight' => 800, 'color' => self::textColorFor($bg), 'align' => 'center']];
            }
            if ($captions && trim((string) ($s['voiceover'] ?? '')) !== '') {
                foreach (self::cuesFromText((string) $s['voiceover'], $t / 1000, $ms / 1000) as $c) {
                    $d['clips'][] = ['id' => Uuid::shortId('clp_'), 'track_id' => $capTrack, 'kind' => 'text', 'name' => 'Caption',
                        'start_ms' => (int) round($c['start_s'] * 1000), 'duration_ms' => max(300, (int) round(($c['end_s'] - $c['start_s']) * 1000)),
                        'transform' => ['x' => 0.5, 'y' => 0.88, 'scale' => 1, 'rotation' => 0, 'opacity' => 1],
                        'text' => ['content' => $c['text'], 'fontFamily' => 'Inter', 'fontSize' => (int) round($u / 24), 'fontWeight' => 700, 'color' => '#ffffff', 'align' => 'center',
                            'strokeColor' => '#000000', 'strokeWidth' => 0, 'background' => 'rgba(0,0,0,0.55)', 'subtitle' => true]];
                }
            }
            $t += $ms;
        }
        $d['duration_ms'] = $t;
        return $this->docs->sanitize($d, 'video')['document'];
    }

    /** Copy (headline/body/cta) -> single-page design document. */
    public function designFromCopy(array $copy, int $w, int $h, array $palette = [], string $headingFont = 'Inter', string $bodyFont = 'Inter', string $brandLine = '{{brand.name}}'): array
    {
        $palette = array_values($palette) ?: self::DEFAULT_PALETTE;
        [$bg, $accent] = [$palette[0], $palette[1] ?? $palette[0]];
        $fg = self::textColorFor($bg);
        $u = min($w, $h);
        $m = round($u * 0.07);
        $el = fn (string $type, array $props) => ['id' => Uuid::shortId('el_'), 'type' => $type] + $props;
        $text = fn (string $content, float $y, float $size, string $color, int $weight, string $font, string $align = 'left', ?float $x = null, ?float $width = null) => $el('text', [
            'x' => $x ?? $m, 'y' => $y, 'width' => $width ?? $w - 2 * $m, 'height' => $size * 1.3, 'fill' => $color,
            'text' => ['content' => $content, 'fontFamily' => $font, 'fontSize' => (int) round($size), 'fontWeight' => $weight, 'align' => $align, 'lineHeight' => 1.15],
        ]);
        $elements = [
            $el('shape', ['shape' => 'circle', 'x' => $w - $u * 0.45, 'y' => -$u * 0.2, 'width' => $u * 0.65, 'height' => $u * 0.65, 'fill' => $accent, 'opacity' => 0.9]),
            $text((string) ($copy['headline'] ?? ''), $h * 0.28, $u * 0.095, $fg, 800, $headingFont),
            $el('shape', ['shape' => 'rect', 'x' => $m, 'y' => $h * 0.58, 'width' => $w - 2 * $m, 'height' => max(2, $u * 0.004), 'fill' => $accent]),
            $text((string) ($copy['body'] ?? ''), $h * 0.62, $u * 0.034, $fg === '#ffffff' ? '#cbd5e1' : '#334155', 500, $bodyFont),
        ];
        if ($brandLine !== '') {
            $elements[] = $text($brandLine, $m, $u * 0.04, $accent, 700, $headingFont);
        }
        if (!empty($copy['cta'])) {
            $bw = $u * 0.42;
            $bh = $u * 0.1;
            $by = $h - $m - $bh;
            $elements[] = $el('shape', ['shape' => 'rect', 'x' => $m, 'y' => $by, 'width' => $bw, 'height' => $bh, 'fill' => $accent, 'radius' => $bh / 2]);
            $elements[] = $text((string) $copy['cta'], $by + $bh * 0.27, $u * 0.04, self::textColorFor($accent), 800, $headingFont, 'center', $m, $bw);
        }
        $d = $this->docs->blank('design', $w, $h);
        $d['pages'][0]['background'] = ['type' => 'color', 'color' => $bg];
        $d['pages'][0]['elements'] = $elements;
        return $this->docs->sanitize($d, 'design')['document'];
    }
}
