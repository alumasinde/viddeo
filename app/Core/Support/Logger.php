<?php

declare(strict_types=1);

namespace App\Core\Support;

/** JSON-lines file logger. One file per channel per day. */
final class Logger
{
    public function __construct(private string $dir, private string $channel = 'app')
    {
    }

    public function channel(string $channel): self
    {
        return new self($this->dir, $channel);
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $line = json_encode([
            'ts' => gmdate('c'),
            'level' => $level,
            'channel' => $this->channel,
            'message' => $message,
            'context' => $this->sanitise($context),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        @file_put_contents(sprintf('%s/%s-%s.log', $this->dir, $this->channel, gmdate('Y-m-d')), $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function sanitise(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match('/pass|secret|token|key|authorization/i', $key)) {
                $context[$key] = '[redacted]';
            } elseif ($value instanceof \Throwable) {
                $context[$key] = [
                    'class' => $value::class,
                    'message' => $value->getMessage(),
                    'file' => $value->getFile() . ':' . $value->getLine(),
                    'trace' => array_slice(explode("\n", $value->getTraceAsString()), 0, 15),
                ];
            } elseif (is_array($value)) {
                $context[$key] = $this->sanitise($value);
            }
        }
        return $context;
    }
}
