<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\Database\Database;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Crypto;
use App\Services\Ai\Drivers\AiDriver;
use App\Services\Ai\Drivers\AnthropicDriver;
use App\Services\Ai\Drivers\LocalDriver;
use App\Services\Ai\Drivers\MockDriver;
use App\Services\Ai\Drivers\OpenAiDriver;

/** Data-driven provider list (ai_providers). Credentials are stored encrypted with APP_KEY. */
class ProviderRegistry
{
    public const DRIVERS = ['mock', 'local', 'openai', 'openai_compatible', 'anthropic'];
    public const CAPABILITIES = ['text', 'image', 'voice', 'captions'];

    public function __construct(private Database $db, private Crypto $crypto, private HttpClient $http)
    {
    }

    public function all(): array
    {
        return $this->db->fetchAll('SELECT * FROM ai_providers ORDER BY priority, id');
    }

    public function config(array $row): array
    {
        if (empty($row['config_encrypted'])) {
            return [];
        }
        try {
            return (array) json_decode($this->crypto->decrypt((string) $row['config_encrypted']), true);
        } catch (\Throwable) {
            return [];
        }
    }

    public function make(array $row): ?AiDriver
    {
        $cfg = $this->config($row);
        $models = array_filter((array) (is_string($row['default_models'] ?? null) ? json_decode($row['default_models'], true) : ($row['default_models'] ?? [])));
        $key = (string) ($cfg['api_key'] ?? config('services.ai.' . $row['driver'] . '.api_key', ''));
        return match ($row['driver']) {
            'mock' => new MockDriver(),
            'local' => LocalDriver::fromConfig((array) config('services.ai.local', [])),
            'openai' => $key !== '' ? new OpenAiDriver($this->http, $key, 'https://api.openai.com/v1', $models) : null,
            'openai_compatible' => $key !== '' && !empty($cfg['base_url']) ? new OpenAiDriver($this->http, $key, (string) $cfg['base_url'], $models) : null,
            'anthropic' => $key !== '' ? new AnthropicDriver($this->http, $key, 'https://api.anthropic.com/v1', $models) : null,
            default => null,
        };
    }

    private static function caps(array $row): array
    {
        return (array) (is_string($row['capabilities']) ? json_decode($row['capabilities'], true) : $row['capabilities']);
    }

    /** Enabled, configured providers for a capability in priority order (lowest number first). @return list<array{0:array,1:AiDriver}> */
    public function candidates(string $capability): array
    {
        $out = [];
        foreach ($this->all() as $row) {
            if ((int) $row['is_enabled'] === 1 && in_array($capability, self::caps($row), true) && ($driver = $this->make($row)) !== null
                && (!$driver instanceof LocalDriver || $driver->supports($capability))) {
                $out[] = [$row, $driver];
            }
        }
        return $out;
    }

    public function availability(): array
    {
        $out = [];
        foreach (self::CAPABILITIES as $cap) {
            $out[$cap] = $this->candidates($cap) !== [];
        }
        return $out;
    }

    public function present(array $row): array
    {
        $cfg = $this->config($row);
        return [
            'slug' => $row['slug'], 'name' => $row['name'], 'driver' => $row['driver'], 'capabilities' => self::caps($row),
            'is_enabled' => (bool) $row['is_enabled'], 'priority' => (int) $row['priority'],
            'has_key' => !empty($cfg['api_key']) || (string) config('services.ai.' . $row['driver'] . '.api_key', '') !== '',
            'base_url' => $cfg['base_url'] ?? null,
            'default_models' => is_string($row['default_models'] ?? null) ? json_decode($row['default_models'], true) : ($row['default_models'] ?? null),
            'ready' => (int) $row['is_enabled'] === 1 && $this->make($row) !== null,
        ];
    }

    /** Creates or updates a provider. Accepts: name, driver, capabilities, api_key, base_url, enabled, priority, models. */
    public function configure(string $slug, array $in): array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,49}$/', $slug)) {
            throw ValidationException::withMessage('slug', 'Invalid provider slug.');
        }
        $row = $this->db->fetch('SELECT * FROM ai_providers WHERE slug = ?', [$slug]);
        if ($row === null && empty($in['driver'])) {
            throw new NotFoundException('Unknown AI provider.');
        }
        $data = ['updated_at' => now()];
        if (isset($in['driver'])) {
            if (!in_array($in['driver'], self::DRIVERS, true)) {
                throw ValidationException::withMessage('driver', 'Unknown driver.');
            }
            $data['driver'] = $in['driver'];
        }
        if (isset($in['name'])) {
            $data['name'] = mb_substr(trim((string) $in['name']), 0, 100);
        }
        if (isset($in['capabilities'])) {
            $caps = array_values(array_intersect(self::CAPABILITIES, (array) $in['capabilities']));
            if ($caps === []) {
                throw ValidationException::withMessage('capabilities', 'Choose at least one capability.');
            }
            $data['capabilities'] = $caps;
        }
        if (isset($in['enabled'])) {
            $data['is_enabled'] = filter_var($in['enabled'], FILTER_VALIDATE_BOOL) ? 1 : 0;
        }
        if (isset($in['priority'])) {
            $data['priority'] = max(0, min(32000, (int) $in['priority']));
        }
        if (isset($in['models'])) {
            $data['default_models'] = array_filter(array_map(fn ($m) => mb_substr(trim((string) $m), 0, 100), array_intersect_key((array) $in['models'], array_flip(self::CAPABILITIES))));
        }
        if (array_key_exists('api_key', $in) || array_key_exists('base_url', $in)) {
            $cfg = $row ? $this->config($row) : [];
            if (array_key_exists('api_key', $in)) {
                $cfg['api_key'] = trim((string) $in['api_key']);
            }
            if (array_key_exists('base_url', $in)) {
                $url = trim((string) $in['base_url']);
                if ($url !== '' && !preg_match('#^https://#i', $url) && !preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?/#i', $url)) {
                    throw ValidationException::withMessage('base_url', 'The base URL must use HTTPS.');
                }
                $cfg['base_url'] = $url;
            }
            $data['config_encrypted'] = $this->crypto->encrypt(json_encode(array_filter($cfg)));
        }
        if ($row === null) {
            $data += ['slug' => $slug, 'name' => $data['name'] ?? $slug, 'capabilities' => $data['capabilities'] ?? ['text'], 'is_enabled' => $data['is_enabled'] ?? 0, 'priority' => $data['priority'] ?? 100, 'created_at' => now()];
            $this->db->insert('ai_providers', $data);
        } else {
            $this->db->update('ai_providers', $data, ['id' => $row['id']]);
        }
        return $this->present($this->db->fetch('SELECT * FROM ai_providers WHERE slug = ?', [$slug]));
    }
}
