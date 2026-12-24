<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\Editor\DocumentService;
use App\Services\ProjectService;
use App\Services\Templates\BrandKitService;

final class BrandKitController extends Controller
{
    public function __construct(private BrandKitService $kits, private ProjectService $projects, private DocumentService $documents)
    {
    }

    public function index(Request $request): Response
    {
        $kits = $this->kits->listForWorkspace($this->user($request), (int) $this->workspace($request)['id']);
        return $this->view($request, 'brand-kits.index', ['title' => 'Brand kits', 'kits' => $kits]);
    }

    public function apiIndex(Request $request): Response
    {
        return $this->json(['data' => $this->kits->listForWorkspace($this->user($request), (int) $this->workspace($request)['id'])]);
    }

    public function show(Request $request): Response
    {
        return $this->json(['data' => $this->kits->present($this->kits->findForUser((string) $request->route('uuid'), $this->user($request)))]);
    }

    public function store(Request $request): Response
    {
        $kit = $this->kits->create($this->user($request), (int) $this->workspace($request)['id'], $request->all());
        return $this->json(['data' => $this->kits->present($kit)], 201);
    }

    public function update(Request $request): Response
    {
        $user = $this->user($request);
        $kit = $this->kits->findForUser((string) $request->route('uuid'), $user, 'editor');
        return $this->json(['data' => $this->kits->present($this->kits->update($kit, $user, $request->all()))]);
    }

    public function destroy(Request $request): Response
    {
        $user = $this->user($request);
        $this->kits->delete($this->kits->findForUser((string) $request->route('uuid'), $user, 'admin'), $user);
        return $this->json(['data' => ['deleted' => true]]);
    }

    public function addAsset(Request $request): Response
    {
        $user = $this->user($request);
        $data = $this->validate($request, ['media' => 'required|uuid', 'role' => 'required|in:logo,logo_alt,icon,image,pattern,other']);
        $kit = $this->kits->findForUser((string) $request->route('uuid'), $user, 'editor');
        return $this->json(['data' => $this->kits->addAsset($kit, $user, $data['media'], $data['role'])]);
    }

    public function removeAsset(Request $request): Response
    {
        $user = $this->user($request);
        $kit = $this->kits->findForUser((string) $request->route('uuid'), $user, 'editor');
        return $this->json(['data' => $this->kits->removeAsset($kit, $user, (string) $request->route('media'))]);
    }

    /** Re-skins a project with a brand kit as a new revision (undoable through version history). */
    public function applyToProject(Request $request): Response
    {
        $user = $this->user($request);
        $data = $this->validate($request, ['brand_kit' => 'required|uuid', 'revision' => 'required|int']);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user, 'editor');
        $kit = $this->kits->findForUser($data['brand_kit'], $user);
        if ((int) $kit['workspace_id'] !== (int) $project['workspace_id']) {
            throw new \App\Core\Exceptions\ForbiddenException('That brand kit belongs to another workspace.');
        }
        $doc = $this->kits->apply($this->documents->upgrade(json_decode((string) $project['document'], true)), $kit);
        $saved = $this->projects->saveDocument($project, $user, $doc, (int) $data['revision'], true, 'Applied brand kit "' . $kit['name'] . '"');
        return $this->json(['data' => $saved]);
    }
}
