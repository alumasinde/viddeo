<?php

declare(strict_types=1);

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiProviderException;
use App\Services\Ai\ContentBuilder;

/**
 * Offline, deterministic text provider. Builds structured drafts from the brief with simple
 * templates so the whole workflow works (and is testable) without any API key.
 */
final class MockDriver implements AiDriver
{
    public function text(string $system, string $prompt, array $options = []): array
    {
        $brief = (string) ($options['brief'] ?? $prompt);
        $brand = (array) ($options['brand'] ?? []);
        $data = $this->build((string) ($options['task'] ?? 'copy'), $brief, $brand, (float) ($options['duration_s'] ?? 0));
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return ['content' => $json, 'model' => 'viddeo-offline-1', 'tokens_in' => (int) ceil(mb_strlen($system . $prompt) / 4), 'tokens_out' => (int) ceil(mb_strlen($json) / 4)];
    }

    public function image(string $prompt, array $options = []): array
    {
        throw new AiProviderException('The offline assistant cannot generate images.');
    }

    public function voice(string $text, array $options = []): array
    {
        throw new AiProviderException('The offline assistant cannot generate speech.');
    }

    public function transcribe(string $file, array $options = []): array
    {
        throw new AiProviderException('The offline assistant cannot transcribe audio.');
    }

    /** @return array{0:string,1:string} [product, business] */
    public static function subject(string $brief, array $brand = []): array
    {
        $b = trim(preg_replace('/\s+/', ' ', $brief));
        $product = preg_match('/\b(?:promoting|promote|featuring|selling|launching|about)\s+(?:a|an|the|our|its|their)?\s*([^,.;!?]+)/i', $b, $m) ? trim($m[1]) : '';
        $business = preg_match('/\bfor\s+(?:a|an|the|my|our)?\s*(.+?)(?=\s+(?:promoting|promote|featuring|selling|launching|that|which|who|to|with)\b|[,.;!?]|$)/i', $b, $m) ? trim($m[1]) : '';
        $business = (string) ($brand['business_name'] ?? '') ?: $business;
        if ($product === '') {
            $product = $business !== '' ? $business : mb_substr(preg_replace('/^(create|make|write|generate|design)\s+(an?|the)?\s*(\w+\s+)?(for|about)?\s*/i', '', $b), 0, 60);
        }
        return [self::title($product ?: 'our offer'), $business ?: 'our team'];
    }

    private static function title(string $s): string
    {
        return preg_replace_callback('/\b([a-z])/', fn ($m) => strtoupper($m[1]), $s);
    }

    private static function tag(string $s): string
    {
        return str_replace(' ', '', ucwords(preg_replace('/[^\p{L}\p{N} ]/u', '', strtolower($s))));
    }

    private function build(string $task, string $brief, array $brand, float $duration): array
    {
        [$product, $business] = self::subject($brief, $brand);
        $contact = trim((string) ($brand['phone'] ?? $brand['website'] ?? ''));
        $ctas = ['Book now', 'Get a quote today', 'Call us' . ($contact !== '' ? ' on ' . $contact : ' today'), 'Reserve yours', 'Learn more', 'Message us now'];
        $headlines = ["Meet the {$product}", "{$product}: Ready When You Are", "Why Settle? Choose {$product}", "Your Next Favourite: {$product}", "{$product}, Done Right"];
        $body = "Discover {$product} with {$business}. Reliable quality, friendly service and a simple booking process, so you get exactly what you need without the hassle.";
        $hashtags = array_values(array_unique(array_filter([self::tag($product), self::tag($business), 'SmallBusiness', 'ShopLocal', 'Deals', 'Kenya', 'NewArrivals', 'BookNow'])));
        $scenes = [
            ['title' => 'Hook', 'description' => "Bold opening shot of the {$product} with the headline animating in.", 'visual' => 'Hero close-up, slow push in', 'on_screen_text' => $headlines[0], 'voiceover' => "Looking for {$product}? You have found it.", 'duration_s' => 3.5, 'transition' => 'fade'],
            ['title' => 'Showcase', 'description' => "Show the {$product} in use, highlighting its best features.", 'visual' => 'Two or three quick cutaways of key features', 'on_screen_text' => 'Quality you can count on', 'voiceover' => "{$business} brings you {$product} with quality you can count on.", 'duration_s' => 4, 'transition' => 'slideleft'],
            ['title' => 'Benefit', 'description' => 'Happy customer moment that shows the benefit.', 'visual' => 'Customer smiling, lifestyle shot', 'on_screen_text' => 'Simple. Fast. Friendly.', 'voiceover' => 'Simple booking, fast service and a friendly team.', 'duration_s' => 4, 'transition' => 'zoomin'],
            ['title' => 'Call to action', 'description' => 'Logo and contact details on a brand-colour background.', 'visual' => 'Logo lock-up with contact details', 'on_screen_text' => $ctas[0], 'voiceover' => $ctas[2] . '.', 'duration_s' => 3.5, 'transition' => 'fade'],
        ];
        if ($duration > 0) {
            $scale = $duration / array_sum(array_column($scenes, 'duration_s'));
            foreach ($scenes as &$s) {
                $s['duration_s'] = round($s['duration_s'] * $scale, 1);
            }
            unset($s);
        }
        $music = ['mood' => 'Upbeat and confident', 'tempo' => '110-120 BPM', 'suggestion' => 'Royalty-free modern pop or Afro-house groove with light percussion'];
        $captions = [
            "{$headlines[0]} ✨ {$body} {$ctas[0]}!",
            "Ready for {$product}? {$business} has you covered. Tap the link to {$ctas[0]}.",
            "Quality, convenience and great service — that's {$product} by {$business}. 🙌",
        ];
        $voice = implode(' ', array_column($scenes, 'voiceover'));
        return match ($task) {
            'campaign' => ['headline' => $headlines[0], 'supporting_text' => $body, 'ctas' => array_slice($ctas, 0, 3), 'scenes' => $scenes, 'music' => $music, 'captions' => array_slice($captions, 0, 2), 'hashtags' => $hashtags],
            'headline' => ['headlines' => $headlines],
            'copy' => ['headline' => $headlines[1], 'body' => $body, 'ctas' => array_slice($ctas, 0, 3)],
            'cta' => ['ctas' => $ctas],
            'caption' => ['captions' => $captions, 'hashtags' => $hashtags],
            'script' => ['title' => "{$product} promo", 'lines' => array_map(fn ($s) => ['speaker' => 'Narrator', 'line' => $s['voiceover'], 'duration_s' => $s['duration_s']], $scenes)],
            'storyboard' => ['title' => "{$product} promo", 'scenes' => $scenes, 'music' => $music, 'cta' => $ctas[0]],
            'product_description' => ['short' => "{$product} from {$business}: dependable, great value and easy to get.", 'long' => $body . ' Get in touch to find the option that fits you best.',
                'bullets' => ['Trusted quality you can rely on', 'Friendly, responsive service', 'Simple, transparent booking', 'Great value for money']],
            'colors' => ['palettes' => [
                ['name' => 'Midnight & amber', 'colors' => ['#0f172a', '#f59e0b', '#f8fafc', '#334155', '#fbbf24']],
                ['name' => 'Fresh teal', 'colors' => ['#0e7490', '#ecfeff', '#164e63', '#22d3ee', '#f97316']],
                ['name' => 'Royal violet', 'colors' => ['#1e1b4b', '#6d28d9', '#ede9fe', '#a78bfa', '#facc15']],
            ]],
            'layout' => ['layouts' => [
                ['name' => 'Hero headline', 'description' => 'Large headline over an image with a CTA button at the bottom.', 'elements' => [
                    ['role' => 'image', 'text' => '', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 0.6], ['role' => 'headline', 'text' => $headlines[0], 'x' => 0.07, 'y' => 0.64, 'w' => 0.86, 'h' => 0.12],
                    ['role' => 'body', 'text' => 'Quality you can count on', 'x' => 0.07, 'y' => 0.77, 'w' => 0.86, 'h' => 0.06], ['role' => 'cta', 'text' => $ctas[0], 'x' => 0.07, 'y' => 0.86, 'w' => 0.4, 'h' => 0.08]]],
                ['name' => 'Split', 'description' => 'Copy on the left, product image on the right.', 'elements' => [
                    ['role' => 'headline', 'text' => $headlines[1], 'x' => 0.06, 'y' => 0.25, 'w' => 0.44, 'h' => 0.2], ['role' => 'body', 'text' => 'Simple. Fast. Friendly.', 'x' => 0.06, 'y' => 0.5, 'w' => 0.44, 'h' => 0.1],
                    ['role' => 'cta', 'text' => $ctas[0], 'x' => 0.06, 'y' => 0.68, 'w' => 0.32, 'h' => 0.08], ['role' => 'image', 'text' => '', 'x' => 0.55, 'y' => 0.1, 'w' => 0.4, 'h' => 0.8]]],
                ['name' => 'Centered minimal', 'description' => 'Logo top, centered headline, CTA beneath.', 'elements' => [
                    ['role' => 'logo', 'text' => '', 'x' => 0.4, 'y' => 0.08, 'w' => 0.2, 'h' => 0.1], ['role' => 'headline', 'text' => $headlines[4], 'x' => 0.1, 'y' => 0.35, 'w' => 0.8, 'h' => 0.15],
                    ['role' => 'subheading', 'text' => $business, 'x' => 0.15, 'y' => 0.53, 'w' => 0.7, 'h' => 0.06], ['role' => 'cta', 'text' => $ctas[0], 'x' => 0.3, 'y' => 0.72, 'w' => 0.4, 'h' => 0.08]]],
            ]],
            'subtitles' => ['cues' => ContentBuilder::cuesFromText($brief !== '' ? $brief : $voice)],
            default => throw new AiProviderException('Unknown task.'),
        };
    }
}
