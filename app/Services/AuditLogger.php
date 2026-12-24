<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Http\Request;

final class AuditLogger
{
    public function __construct(private Database $db, private ?Request $request = null)
    {
    }

    public function log(string $action, ?int $userId, ?string $entityType = null, ?int $entityId = null, array $old = [], array $new = [], ?int $workspaceId = null, array $metadata = []): void
    {
        $this->db->insert('audit_logs', [
            'user_id' => $userId,
            'workspace_id' => $workspaceId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $old === [] ? null : $old,
            'new_values' => $new === [] ? null : $new,
            'metadata' => $metadata === [] ? null : $metadata,
            'ip_address' => $this->request?->ip(),
            'user_agent' => $this->request ? mb_substr($this->request->userAgent(), 0, 512) : null,
            'created_at' => now(),
        ]);
    }
}
