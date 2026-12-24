<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Exceptions\EntitlementException;

/**
 * Resolves plan limits for a workspace from the database (plan_features with
 * fallback to features.default_value) and records metered usage.
 */
final class EntitlementService
{
    private array $cache = [];

    public function __construct(private Database $db)
    {
    }

    public function plan(int $workspaceId): array
    {
        $plan = $this->db->fetch(
            "SELECT sp.*, s.status AS subscription_status, s.current_period_end, s.billing_cycle
               FROM subscriptions s JOIN subscription_plans sp ON sp.id = s.plan_id
              WHERE s.workspace_id = ? AND s.status IN ('active','trialing','past_due')
              ORDER BY s.id DESC LIMIT 1",
            [$workspaceId]
        );
        return $plan ?? (array) $this->db->fetch('SELECT * FROM subscription_plans WHERE is_default = 1 ORDER BY id LIMIT 1');
    }

    /** All resolved features for a workspace: key => value. */
    public function all(int $workspaceId): array
    {
        if (isset($this->cache[$workspaceId])) {
            return $this->cache[$workspaceId];
        }
        $planId = (int) ($this->plan($workspaceId)['id'] ?? 0);
        $rows = $this->db->fetchAll(
            'SELECT f.`key`, COALESCE(pf.value, f.default_value) AS value FROM features f
               LEFT JOIN plan_features pf ON pf.feature_key = f.`key` AND pf.plan_id = ?',
            [$planId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[$row['key']] = json_decode((string) $row['value'], true);
        }
        return $this->cache[$workspaceId] = $out;
    }

    public function value(int $workspaceId, string $key, mixed $default = null): mixed
    {
        return $this->all($workspaceId)[$key] ?? $default;
    }

    public function enabled(int $workspaceId, string $key): bool
    {
        return (bool) $this->value($workspaceId, $key, false);
    }

    public function requireEnabled(int $workspaceId, string $key, string $message): void
    {
        if (!$this->enabled($workspaceId, $key)) {
            throw new EntitlementException($message, $key);
        }
    }

    /** Throws when current + $adding would exceed the numeric limit. Negative limit = unlimited. */
    public function requireWithin(int $workspaceId, string $key, int|float $current, int|float $adding, string $message): void
    {
        $limit = $this->value($workspaceId, $key);
        if ($limit === null || (is_numeric($limit) && $limit < 0)) {
            return;
        }
        if ($current + $adding > (float) $limit) {
            throw new EntitlementException($message, $key);
        }
    }

    public function record(int $workspaceId, ?int $userId, string $metric, int $quantity = 1, ?string $refType = null, ?int $refId = null): void
    {
        $this->db->insert('usage_records', [
            'workspace_id' => $workspaceId, 'user_id' => $userId, 'metric' => $metric, 'quantity' => $quantity,
            'period' => gmdate('Y-m'), 'reference_type' => $refType, 'reference_id' => $refId, 'created_at' => now(),
        ]);
    }

    public function usedThisPeriod(int $workspaceId, string $metric): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COALESCE(SUM(quantity), 0) FROM usage_records WHERE workspace_id = ? AND metric = ? AND period = ?',
            [$workspaceId, $metric, gmdate('Y-m')]
        );
    }

    public function forget(int $workspaceId): void
    {
        unset($this->cache[$workspaceId]);
    }
}
