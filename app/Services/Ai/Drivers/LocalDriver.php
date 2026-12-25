<?php

declare(strict_types=1);

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiProviderException;
use App\Services\Media\FFmpeg;

/**
 * Offline speech engines that run on this server: whisper.cpp for speech-to-text and Piper for
 * text-to-speech. No external API is called. Binaries and models come from server config only.
 */
final class LocalDriver implements AiDriver
{
    public function __construct(private string $whisperBin, private string $whisperModel, private string $piperBin, private string $voicesDir, private int $threads = 4, private int $timeout = 1800)
    {
    }

    public static function fromConfig(array $c): ?self
    {
        $w = (string) ($c['whisper_bin'] ?? '');
        $wm = (string) ($c['whisper_model'] ?? '');
        $p = (string) ($c['piper_bin'] ?? '');
        $vd = rtrim((string) ($c['piper_voices'] ?? ''), '/');
        $hasW = $w !== '' && is_file($w) && is_executable($w) && is_file($wm);
        $hasP = $p !== '' && is_file($p) && is_executable($p) && self::voicesIn($vd) !== [];
        if (!$hasW && !$hasP) {
            return null;
        }
        return new self($hasW ? $w : '', $hasW ? $wm : '', $hasP ? $p : '', $hasP ? $vd : '', max(1, (int) ($c['threads'] ?? 4)), max(60, (int) ($c['timeout'] ?? 1800)));
    }

    /** @return list<string> */
    public static function voicesIn(string $dir): array
    {
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (glob($dir . '/*.onnx') ?: [] as $f) {
            if (is_file($f . '.json')) {
                $out[] = basename($f, '.onnx');
            }
        }
        sort($out);
        return $out;
    }

    public function supports(string $capability): bool
    {
        return match ($capability) {
            'captions' => $this->whisperBin !== '',
            'voice' => $this->piperBin !== '',
            default => false,
        };
    }

    public function voices(): array
    {
        return self::voicesIn($this->voicesDir);
    }

    public function text(string $system, string $prompt, array $options = []): array
    {
        throw new AiProviderException('The offline speech engines do not generate text.');
    }

    public function image(string $prompt, array $options = []): array
    {
        throw new AiProviderException('The offline speech engines do not generate images.');
    }

    public function voice(string $text, array $options = []): array
    {
        if (!$this->supports('voice')) {
            throw new AiProviderException('Offline text-to-speech is not installed.');
        }
        $voices = $this->voices();
        $voice = in_array($options['voice'] ?? '', $voices, true) ? $options['voice'] : $voices[0];
        $wav = $this->tmp('wav');
        $mp3 = $this->tmp('mp3');
        try {
            $this->run([$this->piperBin, '--model', $this->voicesDir . '/' . $voice . '.onnx', '--output_file', $wav], $text);
            app(FFmpeg::class)->run(['-y', '-i', $wav, '-codec:a', 'libmp3lame', '-q:a', '3', $mp3]);
            $bytes = (string) @file_get_contents($mp3);
            if ($bytes === '') {
                throw new AiProviderException('Offline text-to-speech produced no audio.');
            }
            return ['bytes' => $bytes, 'mime' => 'audio/mpeg', 'model' => 'piper/' . $voice];
        } finally {
            @unlink($wav);
            @unlink($mp3);
        }
    }

    public function transcribe(string $file, array $options = []): array
    {
        if (!$this->supports('captions')) {
            throw new AiProviderException('Offline speech-to-text is not installed.');
        }
        $lang = preg_match('/^[a-z]{2}$/', (string) ($options['language'] ?? '')) ? $options['language'] : 'auto';
        $wav = $this->tmp('wav');
        $base = $this->tmp('out');
        try {
            app(FFmpeg::class)->run(['-y', '-i', $file, '-vn', '-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le', $wav]);
            $this->run([$this->whisperBin, '-m', $this->whisperModel, '-f', $wav, '-l', $lang, '-t', (string) $this->threads, '-oj', '-of', $base, '-np']);
            $json = json_decode((string) @file_get_contents($base . '.json'), true);
            if (!is_array($json) || !isset($json['transcription'])) {
                throw new AiProviderException('Offline speech-to-text returned no transcript.');
            }
            $cues = [];
            foreach ($json['transcription'] as $seg) {
                $text = trim((string) ($seg['text'] ?? ''));
                if ($text === '' || preg_match('/^\[.*\]$|^\(.*\)$/', $text)) {
                    continue;
                }
                $cues[] = ['start_s' => ($seg['offsets']['from'] ?? 0) / 1000, 'end_s' => ($seg['offsets']['to'] ?? 0) / 1000, 'text' => $text];
            }
            return ['cues' => $cues, 'model' => 'whisper.cpp/' . basename($this->whisperModel, '.bin')];
        } finally {
            @unlink($wav);
            @unlink($base . '.json');
        }
    }

    private function tmp(string $ext): string
    {
        $dir = base_path('storage/temporary/ai');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir . '/' . bin2hex(random_bytes(12)) . '.' . $ext;
    }

    /** Runs a fixed binary with an argument array (no shell), optional stdin, and a hard timeout. */
    private function run(array $cmd, ?string $stdin = null): void
    {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new AiProviderException('Could not start the offline speech engine.');
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $err = '';
        $start = time();
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $w = $e = null;
            @stream_select($read, $w, $e, 1);
            foreach ($read as $r) {
                $chunk = (string) fread($r, 65536);
                if ($r === $pipes[2]) {
                    $err = substr($err . $chunk, -4000);
                }
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (time() - $start > $this->timeout) {
                proc_terminate($proc, 9);
                throw new AiProviderException('The offline speech engine timed out.');
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        if (($status['exitcode'] ?? 1) !== 0) {
            error_log('[ai.local] ' . basename($cmd[0]) . ' failed: ' . trim(substr($err, -800)));
            throw new AiProviderException('The offline speech engine failed.');
        }
    }
}
