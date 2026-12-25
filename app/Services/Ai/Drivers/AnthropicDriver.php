<?php

declare(strict_types=1);

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiProviderException;
use App\Services\Ai\HttpClient;

final class AnthropicDriver implements AiDriver
{
    public function __construct(private HttpClient $http, private string $apiKey, private string $baseUrl = 'https://api.anthropic.com/v1', private array $models = [])
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->models += ['text' => 'claude-3-5-haiku-latest'];
    }

    public function text(string $system, string $prompt, array $options = []): array
    {
        $model = $options['model'] ?? $this->models['text'];
        $res = $this->http->json($this->baseUrl . '/messages', ['x-api-key: ' . $this->apiKey, 'anthropic-version: 2023-06-01'], [
            'model' => $model,
            'max_tokens' => (int) ($options['max_tokens'] ?? 1500),
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $prompt], ['role' => 'assistant', 'content' => '{']],
        ]);
        $text = $res['content'][0]['text'] ?? null;
        if (!is_string($text)) {
            throw new AiProviderException('AI provider returned no text.');
        }
        return ['content' => '{' . $text, 'model' => (string) ($res['model'] ?? $model), 'tokens_in' => $res['usage']['input_tokens'] ?? null, 'tokens_out' => $res['usage']['output_tokens'] ?? null];
    }

    public function image(string $prompt, array $options = []): array
    {
        throw new AiProviderException('Anthropic does not generate images.');
    }

    public function voice(string $text, array $options = []): array
    {
        throw new AiProviderException('Anthropic does not generate speech.');
    }

    public function transcribe(string $file, array $options = []): array
    {
        throw new AiProviderException('Anthropic does not transcribe audio.');
    }
}
