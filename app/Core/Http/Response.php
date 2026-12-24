<?php

declare(strict_types=1);

namespace App\Core\Http;

class Response
{
    /** @var array<string, string> */
    protected array $headers = [];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    protected array $cookies = [];

    /** @param array<string, string> $headers */
    public function __construct(protected string $content = '', protected int $status = 200, array $headers = [])
    {
        foreach ($headers as $k => $v) {
            $this->header($k, $v);
        }
    }

    /** @param array<string, string> $headers */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        return new self($body, $status, ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function redirect(string $to, int $status = 302): self
    {
        // Only allow relative redirects or redirects to our own origin.
        if (!str_starts_with($to, '/') || str_starts_with($to, '//')) {
            $appUrl = (string) config('app.url');
            if (!str_starts_with($to, $appUrl . '/') && $to !== $appUrl) {
                $to = '/';
            }
        }
        return new self('', $status, ['Location' => $to]);
    }

    public static function noContent(): self
    {
        return new self('', 204);
    }

    public function header(string $name, string $value): static
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /** @param array<string, mixed> $options */
    public function cookie(string $name, string $value, array $options = []): static
    {
        $this->cookies[] = [$name, $value, $options];
        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function content(): string
    {
        return $this->content;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}", true);
            }
            foreach ($this->cookies as [$name, $value, $options]) {
                setcookie($name, $value, $options);
            }
        }
        $this->sendBody();
    }

    protected function sendBody(): void
    {
        echo $this->content;
    }
}
