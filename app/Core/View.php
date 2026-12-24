<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Plain PHP templates. Templates call $this->layout('name') to wrap
 * themselves, $this->section('name') to emit sections, and e() for escaping.
 */
final class View
{
    /** @var array<string, mixed> */
    private array $shared = [];
    /** @var array<string, string> */
    private array $sections = [];
    private ?string $layout = null;
    /** @var array<string, mixed> */
    private array $layoutData = [];
    private ?string $currentSection = null;

    public function __construct(private string $path)
    {
    }

    public function share(string $key, mixed $value): void
    {
        $this->shared[$key] = $value;
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $view = clone $this;
        $view->sections = [];
        $view->layout = null;
        $content = $view->renderFile($template, $data);
        while ($view->layout !== null) {
            $layout = $view->layout;
            $view->layout = null;
            $view->sections['content'] ??= $content;
            $content = $view->renderFile($layout, array_merge($data, $view->layoutData));
        }
        return $content;
    }

    /** @param array<string, mixed> $data */
    public function partial(string $template, array $data = []): string
    {
        return (clone $this)->renderFile($template, $data);
    }

    /** @param array<string, mixed> $data */
    public function layout(string $name, array $data = []): void
    {
        $this->layout = $name;
        $this->layoutData = $data;
    }

    public function start(string $name): void
    {
        $this->currentSection = $name;
        ob_start();
    }

    public function stop(): void
    {
        if ($this->currentSection === null) {
            throw new RuntimeException('stop() called without start().');
        }
        $this->sections[$this->currentSection] = (string) ob_get_clean();
        $this->currentSection = null;
    }

    public function section(string $name, string $default = ''): string
    {
        return $this->sections[$name] ?? $default;
    }

    /** @param array<string, mixed> $data */
    private function renderFile(string $template, array $data): string
    {
        $file = $this->path . '/' . str_replace('.', '/', $template) . '.php';
        if (!is_file($file)) {
            throw new RuntimeException("View [{$template}] not found.");
        }
        $vars = array_merge($this->shared, $data);
        ob_start();
        try {
            (function () use ($file, $vars) {
                extract($vars, EXTR_SKIP);
                require $file;
            })->call($this);
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        $output = (string) ob_get_clean();
        if (!isset($this->sections['content']) && $this->layout !== null) {
            $this->sections['content'] = $output;
        }
        return $output;
    }
}
