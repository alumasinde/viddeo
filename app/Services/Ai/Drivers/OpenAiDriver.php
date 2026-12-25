<?php

declare(strict_types=1);

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiProviderException;
use App\Services\Ai\HttpClient;

/** OpenAI and any OpenAI-compatible endpoint (Azure, OpenRouter, local gateways) via base_url. */
final class OpenAiDriver implements AiDriver
{
    private const DEFAULT_MODELS = ['text' => 'gpt-4o-mini', 'image' => 'gpt-image-1', 'voice' => 'gpt-4o-mini-tts', 'captions' => 'whisper-1'];
    public const VOICES = ['alloy', 'ash', 'coral', 'echo', 'fable', 'nova', 'onyx', 'sage', 'shimmer'];

    public function __construct(private HttpClient $http, private string $apiKey, private string $baseUrl = 'https://api.openai.com/v1', private array $models = [])
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->models += self::DEFAULT_MODELS;
    }

    private function auth(): array
    {
        return ['Authorization: Bearer ' . $this->apiKey];
    }

    public function text(string $system, string $prompt, array $options = []): array
    {
        $model = $options['model'] ?? $this->models['text'];
        $res = $this->http->json($this->baseUrl . '/chat/completions', $this->auth(), [
            'model' => $model,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $prompt]],
            'response_format' => ['type' => 'json_object'],
            'temperature' => 0.8,
            'max_tokens' => (int) ($options['max_tokens'] ?? 1500),
        ]);
        $content = $res['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || $content === '') {
            throw new AiProviderException('AI provider returned no text.');
        }
        return ['content' => $content, 'model' => (string) ($res['model'] ?? $model), 'tokens_in' => $res['usage']['prompt_tokens'] ?? null, 'tokens_out' => $res['usage']['completion_tokens'] ?? null];
    }

    public function image(string $prompt, array $options = []): array
    {
        $model = $options['model'] ?? $this->models['image'];
        $payload = ['model' => $model, 'prompt' => $prompt, 'size' => $options['size'] ?? '1024x1024', 'n' => 1];
        if (str_starts_with($model, 'dall-e')) {
            $payload['response_format'] = 'b64_json';
        }
        $res = $this->http->json($this->baseUrl . '/images/generations', $this->auth(), $payload, 180);
        $b64 = $res['data'][0]['b64_json'] ?? null;
        if (!is_string($b64) || ($bytes = base64_decode($b64, true)) === false) {
            throw new AiProviderException('AI provider returned no image.');
        }
        return ['bytes' => $bytes, 'mime' => 'image/png', 'model' => $model];
    }

    public function voice(string $text, array $options = []): array
    {
        $model = $options['model'] ?? $this->models['voice'];
        $voice = in_array($options['voice'] ?? '', self::VOICES, true) ? $options['voice'] : 'alloy';
        [, $bytes] = $this->http->send('POST', $this->baseUrl . '/audio/speech', array_merge(['Content-Type: application/json'], $this->auth()),
            json_encode(['model' => $model, 'voice' => $voice, 'input' => $text, 'response_format' => 'mp3']), 180);
        if ($bytes === '') {
            throw new AiProviderException('AI provider returned no audio.');
        }
        return ['bytes' => $bytes, 'mime' => 'audio/mpeg', 'model' => $model];
    }

    public function transcribe(string $file, array $options = []): array
    {
        $model = $options['model'] ?? $this->models['captions'];
        $fields = ['file' => new \CURLFile($file), 'model' => $model, 'response_format' => 'verbose_json'];
        if (!empty($options['language'])) {
            $fields['language'] = $options['language'];
        }
        [, $body] = $this->http->send('POST', $this->baseUrl . '/audio/transcriptions', $this->auth(), $fields, 600);
        $res = json_decode($body, true);
        $cues = [];
        foreach ($res['segments'] ?? [] as $s) {
            $cues[] = ['start_s' => (float) $s['start'], 'end_s' => (float) $s['end'], 'text' => trim((string) $s['text'])];
        }
        if ($cues === [] && !empty($res['text'])) {
            $cues[] = ['start_s' => 0.0, 'end_s' => (float) ($res['duration'] ?? 5), 'text' => trim((string) $res['text'])];
        }
        return ['cues' => $cues, 'model' => $model];
    }
}
