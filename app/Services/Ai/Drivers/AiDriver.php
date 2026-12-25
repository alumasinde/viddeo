<?php

declare(strict_types=1);

namespace App\Services\Ai\Drivers;

/**
 * One AI vendor. Capabilities a driver does not support throw AiProviderException.
 * text() returns ['content' => string, 'model' => string, 'tokens_in' => ?int, 'tokens_out' => ?int].
 * image()/voice() return ['bytes' => string, 'mime' => string, 'model' => string].
 * transcribe() returns ['cues' => [['start_s', 'end_s', 'text']], 'model' => string].
 */
interface AiDriver
{
    public function text(string $system, string $prompt, array $options = []): array;

    public function image(string $prompt, array $options = []): array;

    public function voice(string $text, array $options = []): array;

    public function transcribe(string $file, array $options = []): array;
}
