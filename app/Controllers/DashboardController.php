<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database\Database;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\EntitlementService;
use App\Services\Media\MediaService;
use App\Services\NotificationService;
use App\Services\ProjectService;
use App\Services\WorkspaceService;

final class DashboardController extends Controller
{
    public function __construct(
        private ProjectService $projects,
        private MediaService $media,
        private WorkspaceService $workspaces,
        private EntitlementService $entitlements,
        private NotificationService $notifications,
        private Database $db,
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $ws = $this->workspace($request);
        $wsId = (int) $ws['id'];
        $uid = (int) $user['id'];
        return $this->view($request, 'dashboard.index', [
            'recent' => $this->projects->list($user, $wsId, ['sort' => 'updated'], 1, 8)['items'],
            'designs' => $this->projects->list($user, $wsId, ['type' => 'design'], 1, 6),
            'videos' => $this->projects->list($user, $wsId, ['type' => 'video'], 1, 6),
            'favourites' => $this->projects->list($user, $wsId, ['favourites' => 1], 1, 6)['items'],
            'shared' => $this->projects->list($user, $wsId, ['shared' => 1], 1, 6)['items'],
            'assets' => $this->media->list($user, $wsId, [], 1, 8),
            'storage' => $this->workspaces->storageSummary($wsId),
            'entitlements' => $this->entitlements->all($wsId),
            'exportsUsed' => $this->entitlements->usedThisPeriod($wsId, 'exports'),
            'projectCount' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM projects WHERE workspace_id = ? AND status <> 'trashed'", [$wsId]),
            'exports' => $this->db->fetchAll('SELECT e.uuid, e.format, e.status, e.progress, e.created_at, p.title FROM exports e JOIN projects p ON p.id = e.project_id WHERE e.workspace_id = ? AND e.user_id = ? ORDER BY e.id DESC LIMIT 5', [$wsId, $uid]),
            'brandKits' => $this->db->fetchAll('SELECT uuid, name, colors FROM brand_kits WHERE workspace_id = ? AND deleted_at IS NULL ORDER BY is_default DESC, name LIMIT 4', [$wsId]),
            'notificationsList' => $this->notifications->forUser($uid, 5),
            'presets' => (array) config('editor.presets', []),
        ]);
    }
}
