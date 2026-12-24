<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Session wrapper. Works with native PHP sessions in the web runtime and an
 * in-memory array in CLI / tests.
 */
class Session
{
    /** @var array<string, mixed> */
    private array $memory = [];
    private bool $started = false;
    private bool $native = false;

    public function __construct(private ?DatabaseSessionHandler $handler = null)
    {
    }

    public function start(Request $request): void
    {
        if ($this->started) {
            return;
        }
        $this->started = true;
        if (PHP_SAPI === 'cli' || $this->handler === null) {
            return;
        }
        $this->native = true;
        $cfg = (array) config('app.session');
        session_set_save_handler($this->handler, true);
        session_name((string) $cfg['name']);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => (bool) $cfg['secure'] || $request->isSecure(),
            'httponly' => true,
            'samesite' => (string) $cfg['same_site'],
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) $cfg['lifetime']);
        ini_set('session.sid_length', '64');
        ini_set('session.sid_bits_per_character', '6');
        session_start();
        $this->handler->setContext($this->get('user_id'), $request->ip(), $request->userAgent());
        $this->ageFlash();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $store = $this->native ? $_SESSION : $this->memory;
        return $store[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        if ($this->native) {
            $_SESSION[$key] = $value;
        } else {
            $this->memory[$key] = $value;
        }
        if ($key === 'user_id' && $this->handler !== null) {
            $this->handler->setContext($value, $_SERVER['REMOTE_ADDR'] ?? '', substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512));
        }
    }

    public function forget(string $key): void
    {
        if ($this->native) {
            unset($_SESSION[$key]);
        } else {
            unset($this->memory[$key]);
        }
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);
        return $value;
    }

    /** Prevents session fixation: call after login and privilege changes. */
    public function regenerate(): void
    {
        if ($this->native && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $this->put('_csrf', bin2hex(random_bytes(32)));
    }

    public function invalidate(): void
    {
        if ($this->native && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_regenerate_id(true);
        } else {
            $this->memory = [];
        }
    }

    public function id(): string
    {
        return $this->native ? (string) session_id() : 'cli';
    }

    public function flash(string $key, mixed $value): void
    {
        $flash = (array) $this->get('_flash_new', []);
        $flash[$key] = $value;
        $this->put('_flash_new', $flash);
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        $old = (array) $this->get('_flash_old', []);
        $new = (array) $this->get('_flash_new', []);
        return $new[$key] ?? $old[$key] ?? $default;
    }

    private function ageFlash(): void
    {
        $this->put('_flash_old', (array) $this->get('_flash_new', []));
        $this->put('_flash_new', []);
    }

    public function csrfToken(): string
    {
        $token = $this->get('_csrf');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $this->put('_csrf', $token);
        }
        return $token;
    }
}
