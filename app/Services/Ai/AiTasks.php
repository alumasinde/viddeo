<?php

declare(strict_types=1);

namespace App\Services\Ai;

/**
 * Catalogue of creative tasks: what to ask the model for and how to coerce the reply into a
 * predictable, editable structure. Normalisation is defensive because model output is untrusted.
 */
final class AiTasks
{
    private const SCENE = '{"title":"","description":"what the viewer sees","visual":"shot or footage suggestion","on_screen_text":"max 8 words","voiceover":"","duration_s":4,"transition":"fade|slideleft|wipeleft|zoomin|dissolve|none"}';
    private const MUSIC = '{"mood":"","tempo":"","suggestion":"genre and instrumentation, never a copyrighted track"}';

    public const TASKS = [
        'campaign' => ['label' => 'Full ad campaign', 'hint' => 'Headline, copy, storyboard, music and captions', 'tokens' => 2500,
            'schema' => '{"headline":"","supporting_text":"2-3 sentences","ctas":["3 calls to action"],"scenes":[' . self::SCENE . '],"music":' . self::MUSIC . ',"captions":["2 social captions"],"hashtags":["8 hashtags without #"]}'],
        'headline' => ['label' => 'Ad headlines', 'hint' => 'Five punchy headline options', 'tokens' => 400, 'schema' => '{"headlines":["5 headlines, max 8 words each"]}'],
        'copy' => ['label' => 'Marketing copy', 'hint' => 'Headline, body text and CTAs', 'tokens' => 700, 'schema' => '{"headline":"","body":"2-3 sentences","ctas":["3 calls to action"]}'],
        'cta' => ['label' => 'Calls to action', 'hint' => 'Short button and closing lines', 'tokens' => 300, 'schema' => '{"ctas":["6 calls to action, max 5 words each"]}'],
        'caption' => ['label' => 'Social captions', 'hint' => 'Captions plus hashtag suggestions', 'tokens' => 700, 'schema' => '{"captions":["3 captions"],"hashtags":["10 hashtags without #"]}'],
        'script' => ['label' => 'Video script', 'hint' => 'Timed narration lines', 'tokens' => 1200, 'schema' => '{"title":"","lines":[{"speaker":"Narrator","line":"","duration_s":4}]}'],
        'storyboard' => ['label' => 'Storyboard', 'hint' => 'Scenes, transitions and music, ready for the timeline', 'tokens' => 2000,
            'schema' => '{"title":"","scenes":[' . self::SCENE . '],"music":' . self::MUSIC . ',"cta":""}'],
        'product_description' => ['label' => 'Product description', 'hint' => 'Short, long and bullet versions', 'tokens' => 800, 'schema' => '{"short":"one sentence","long":"one paragraph","bullets":["4-6 benefit bullets"]}'],
        'colors' => ['label' => 'Colour palettes', 'hint' => 'Three on-brand colour combinations', 'tokens' => 500, 'schema' => '{"palettes":[{"name":"","colors":["5 hex colours such as #1f2937"]}]}'],
        'layout' => ['label' => 'Layout ideas', 'hint' => 'Element arrangements for the current canvas', 'tokens' => 1200,
            'schema' => '{"layouts":[{"name":"","description":"","elements":[{"role":"headline|subheading|body|cta|image|logo|shape","text":"","x":0.1,"y":0.1,"w":0.8,"h":0.2}]}]} with x/y/w/h as fractions of the canvas (0-1); 3 layouts'],
        'subtitles' => ['label' => 'Subtitles from script', 'hint' => 'Timed caption cues', 'tokens' => 1500, 'schema' => '{"cues":[{"start_s":0,"end_s":2.5,"text":"max 42 characters"}]}'],
    ];

    public const ROLES = ['headline', 'subheading', 'body', 'cta', 'image', 'logo', 'shape'];

    public static function exists(string $task): bool
    {
        return isset(self::TASKS[$task]);
    }

    public static function catalog(): array
    {
        $out = [];
        foreach (self::TASKS as $key => $t) {
            $out[] = ['key' => $key, 'label' => $t['label'], 'hint' => $t['hint']];
        }
        return $out;
    }

    public static function systemPrompt(string $task): string
    {
        return "You are the creative assistant inside Viddeo, a design and video editor for marketers and small businesses.\n"
            . 'Reply with ONE JSON object only, no markdown, matching this shape: ' . self::TASKS[$task]['schema'] . "\n"
            . "Write concise, persuasive, culturally appropriate copy for the audience in the brief. Do not invent prices, phone numbers, addresses, statistics or awards that the brief does not give. "
            . 'Use the brand details exactly as provided.';
    }

    public static function userPrompt(string $prompt, array $context = []): string
    {
        $lines = ['Brief: ' . $prompt];
        foreach (['tone' => 'Tone', 'platform' => 'Platform', 'audience' => 'Audience', 'language' => 'Language', 'duration_s' => 'Target video length (seconds)', 'canvas' => 'Canvas'] as $k => $label) {
            if (!empty($context[$k])) {
                $lines[] = $label . ': ' . $context[$k];
            }
        }
        $brand = array_filter((array) ($context['brand'] ?? []), fn ($v) => is_string($v) && $v !== '');
        if ($brand !== []) {
            $lines[] = 'Brand: ' . implode('; ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($brand), $brand));
        }
        return implode("\n", $lines);
    }

    /** Extracts the first JSON object from a model reply (tolerates code fences and preambles). */
    public static function decode(string $content): array
    {
        $content = trim($content);
        $data = json_decode($content, true);
        if (!is_array($data) && preg_match('/\{.*\}/s', $content, $m)) {
            $data = json_decode($m[0], true);
        }
        if (!is_array($data)) {
            throw new AiProviderException('The AI reply was not valid JSON.');
        }
        return $data;
    }

    public static function normalize(string $task, array $d): array
    {
        $out = match ($task) {
            'campaign' => [
                'headline' => self::str($d['headline'] ?? '', 120), 'supporting_text' => self::str($d['supporting_text'] ?? '', 800),
                'ctas' => self::strs($d['ctas'] ?? [], 6, 60), 'scenes' => self::scenes($d['scenes'] ?? []), 'music' => self::music($d['music'] ?? []),
                'captions' => self::strs($d['captions'] ?? [], 5, 600), 'hashtags' => self::hashtags($d['hashtags'] ?? []),
            ],
            'headline' => ['headlines' => self::strs($d['headlines'] ?? [], 10, 120)],
            'copy' => ['headline' => self::str($d['headline'] ?? '', 120), 'body' => self::str($d['body'] ?? '', 800), 'ctas' => self::strs($d['ctas'] ?? [], 6, 60)],
            'cta' => ['ctas' => self::strs($d['ctas'] ?? [], 10, 60)],
            'caption' => ['captions' => self::strs($d['captions'] ?? [], 6, 1000), 'hashtags' => self::hashtags($d['hashtags'] ?? [])],
            'script' => ['title' => self::str($d['title'] ?? '', 120), 'lines' => array_values(array_filter(array_map(fn ($l) => is_array($l) ? [
                'speaker' => self::str($l['speaker'] ?? 'Narrator', 40) ?: 'Narrator', 'line' => self::str($l['line'] ?? '', 400), 'duration_s' => self::num($l['duration_s'] ?? 4, 1, 30, 4),
            ] : null, array_slice(self::arr($d['lines'] ?? []), 0, 40)), fn ($l) => $l !== null && $l['line'] !== ''))],
            'storyboard' => ['title' => self::str($d['title'] ?? '', 120), 'scenes' => self::scenes($d['scenes'] ?? []), 'music' => self::music($d['music'] ?? []), 'cta' => self::str($d['cta'] ?? '', 60)],
            'product_description' => ['short' => self::str($d['short'] ?? '', 200), 'long' => self::str($d['long'] ?? '', 1500), 'bullets' => self::strs($d['bullets'] ?? [], 8, 160)],
            'colors' => ['palettes' => array_values(array_filter(array_map(fn ($p) => is_array($p) ? [
                'name' => self::str($p['name'] ?? 'Palette', 60) ?: 'Palette',
                'colors' => array_slice(array_values(array_filter(array_map(fn ($c) => is_string($c) && preg_match('/^#?([0-9a-f]{6})$/i', trim($c), $m) ? '#' . strtolower($m[1]) : null, self::arr($p['colors'] ?? [])))), 0, 6),
            ] : null, array_slice(self::arr($d['palettes'] ?? []), 0, 6)), fn ($p) => $p !== null && count($p['colors']) >= 2))],
            'layout' => ['layouts' => array_values(array_filter(array_map(fn ($l) => is_array($l) ? [
                'name' => self::str($l['name'] ?? 'Layout', 60) ?: 'Layout', 'description' => self::str($l['description'] ?? '', 300),
                'elements' => array_values(array_filter(array_map(fn ($e) => is_array($e) && in_array($e['role'] ?? '', self::ROLES, true) ? [
                    'role' => $e['role'], 'text' => self::str($e['text'] ?? '', 200),
                    'x' => self::num($e['x'] ?? 0, 0, 1, 0), 'y' => self::num($e['y'] ?? 0, 0, 1, 0), 'w' => self::num($e['w'] ?? 0.5, 0.02, 1, 0.5), 'h' => self::num($e['h'] ?? 0.1, 0.02, 1, 0.1),
                ] : null, array_slice(self::arr($l['elements'] ?? []), 0, 20)))),
            ] : null, array_slice(self::arr($d['layouts'] ?? []), 0, 5)), fn ($l) => $l !== null && $l['elements'] !== []))],
            'subtitles' => ['cues' => self::cues($d['cues'] ?? [])],
            default => throw new \InvalidArgumentException('Unknown AI task.'),
        };
        $primary = ['campaign' => 'headline', 'headline' => 'headlines', 'copy' => 'headline', 'cta' => 'ctas', 'caption' => 'captions', 'script' => 'lines',
            'storyboard' => 'scenes', 'product_description' => 'short', 'colors' => 'palettes', 'layout' => 'layouts', 'subtitles' => 'cues'][$task];
        if ($out[$primary] === '' || $out[$primary] === []) {
            throw new AiProviderException('The AI reply was missing the requested content.');
        }
        return $out;
    }

    public static function cues(mixed $v): array
    {
        $cues = [];
        foreach (array_slice(self::arr($v), 0, 500) as $c) {
            if (!is_array($c) || ($text = self::str($c['text'] ?? '', 200)) === '') {
                continue;
            }
            $s = self::num($c['start_s'] ?? 0, 0, 86400, 0);
            $e = self::num($c['end_s'] ?? $s + 2, 0, 86400, $s + 2);
            $cues[] = ['start_s' => round($s, 3), 'end_s' => round(max($e, $s + 0.3), 3), 'text' => $text];
        }
        usort($cues, fn ($a, $b) => $a['start_s'] <=> $b['start_s']);
        return $cues;
    }

    private static function scenes(mixed $v): array
    {
        $out = [];
        foreach (array_slice(self::arr($v), 0, 12) as $i => $s) {
            if (!is_array($s)) {
                continue;
            }
            $out[] = [
                'title' => self::str($s['title'] ?? '', 80) ?: 'Scene ' . ($i + 1), 'description' => self::str($s['description'] ?? '', 500),
                'visual' => self::str($s['visual'] ?? '', 300), 'on_screen_text' => self::str($s['on_screen_text'] ?? '', 120),
                'voiceover' => self::str($s['voiceover'] ?? '', 500), 'duration_s' => self::num($s['duration_s'] ?? 4, 1, 20, 4),
                'transition' => self::str($s['transition'] ?? 'fade', 30),
            ];
        }
        return $out;
    }

    private static function music(mixed $v): array
    {
        $v = is_array($v) ? $v : [];
        return ['mood' => self::str($v['mood'] ?? '', 60), 'tempo' => self::str($v['tempo'] ?? '', 60), 'suggestion' => self::str($v['suggestion'] ?? '', 300)];
    }

    private static function hashtags(mixed $v): array
    {
        $tags = array_map(fn ($t) => preg_replace('/[^\p{L}\p{N}_]/u', '', (string) $t), self::strs($v, 20, 60));
        return array_values(array_unique(array_filter($tags)));
    }

    private static function arr(mixed $v): array
    {
        return is_array($v) ? array_values($v) : [];
    }

    private static function str(mixed $v, int $max): string
    {
        if (!is_scalar($v)) {
            return '';
        }
        return mb_substr(trim(strip_tags((string) $v)), 0, $max);
    }

    private static function strs(mixed $v, int $maxItems, int $maxLen): array
    {
        return array_slice(array_values(array_filter(array_map(fn ($s) => self::str($s, $maxLen), self::arr($v)), fn ($s) => $s !== '')), 0, $maxItems);
    }

    private static function num(mixed $v, float $min, float $max, float $default): float
    {
        return is_numeric($v) ? max($min, min($max, (float) $v)) : $default;
    }
}
