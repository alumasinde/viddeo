<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\WorkspaceService;

final class WorkspaceController extends Controller
{
    public function __construct(private WorkspaceService $workspaces)
    {
    }

    public function index(Request $request): Response
    {
        return $this->json(['data' => $this->workspaces->forUser((int) $this->user($request)['id'])]);
    }

    public function switch(Request $request): Response
    {
        $ws = $this->workspaces->switchTo($this->user($request), (string) $request->route('uuid'));
        return $request->wantsJson() ? $this->json(['data' => ['uuid' => $ws['uuid'], 'name' => $ws['name']]]) : Response::redirect('/dashboard');
    }

    public function storage(Request $request): Response
    {
        return $this->json(['data' => $this->workspaces->storageSummary((int) $this->workspace($request)['id'])]);
    }

    public function updateSettings(Request $request): Response
    {
        $data = $this->validate($request, ['ai_enabled' => 'required|bool']);
        return $this->json(['data' => $this->workspaces->updateSettings($this->user($request), (string) $request->route('uuid'), $data)]);
    }
}
