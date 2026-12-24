<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Exceptions\NotFoundException;
use App\Core\Http\FileResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Storage\StorageManager;
use App\Services\ProjectService;
use App\Services\Templates\BrandKitService;
use App\Services\Templates\TemplateService;

final class TemplateController extends Controller
{
    public function __construct(private TemplateService $templates, private ProjectService $projects, private BrandKitService $brandKits, private StorageManager $storage)
    {
    }

    private function filters(Request $request): array
    {
        return [
            'q' => (string) $request->query('q', ''), 'category' => (string) $request->query('category', ''),
            'type' => (string) $request->query('type', ''), 'sort' => (string) $request->query('sort', 'featured'),
            'price' => (string) $request->query('price', ''), 'favourites' => $request->query('favourites') === '1',
        ];
    }

    /** Web: template marketplace. */
    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $ws = $this->workspace($request);
        $filters = $this->filters($request);
        $result = $this->templates->browse($user, (int) $ws['id'], $filters, max(1, (int) $request->query('page', 1)));
        return $this->view($request, 'templates.index', [
            'title' => 'Templates', 'templates' => $result['data'], 'meta' => $result['meta'], 'filters' => $filters,
            'categories' => $this->templates->categories(), 'brandKits' => $this->brandKits->listForWorkspace($user, (int) $ws['id']),
        ]);
    }

    public function apiIndex(Request $request): Response
    {
        return $this->json($this->templates->browse($this->user($request), (int) $this->workspace($request)['id'], $this->filters($request), max(1, (int) $request->query('page', 1)), (int) $request->query('per_page', 24)));
    }

    public function categories(Request $request): Response
    {
        return $this->json(['data' => $this->templates->categories()]);
    }

    public function show(Request $request): Response
    {
        $user = $this->user($request);
        $t = $this->templates->findVisible((string) $request->route('uuid'), $user, (int) $this->workspace($request)['id']);
        $data = $this->templates->present($t) + ['can_manage' => $this->templates->canManage($t, $user)];
        if ($data['can_manage']) {
            $data['versions'] = $this->templates->versions($t);
        }
        return $this->json(['data' => $data]);
    }

    public function document(Request $request): Response
    {
        $t = $this->templates->findVisible((string) $request->route('uuid'), $this->user($request), (int) $this->workspace($request)['id']);
        return $this->json(['data' => $this->templates->document($t)]);
    }

    public function use(Request $request): Response
    {
        $user = $this->user($request);
        $ws = $this->workspace($request);
        $data = $this->validate($request, ['title' => 'nullable|string|max:200', 'brand_kit' => 'nullable|uuid']);
        $t = $this->templates->findVisible((string) $request->route('uuid'), $user, (int) $ws['id']);
        $project = $this->templates->use($t, $user, (int) $ws['id'], $data['title'] ?? null, $data['brand_kit'] ?? null);
        return $this->json(['data' => ['uuid' => $project['uuid'], 'edit_url' => '/projects/' . $project['uuid'] . '/edit']], 201);
    }

    public function favourite(Request $request): Response
    {
        $user = $this->user($request);
        $t = $this->templates->findVisible((string) $request->route('uuid'), $user, (int) $this->workspace($request)['id']);
        return $this->json(['data' => ['favourite' => $this->templates->toggleFavourite($t, $user)]]);
    }

    public function thumbnail(Request $request): Response
    {
        $t = $this->templates->findVisible((string) $request->route('uuid'), $this->user($request), (int) $this->workspace($request)['id']);
        $disk = $this->storage->disk('previews');
        if (!$t['thumbnail_path'] || !$disk->exists($t['thumbnail_path'])) {
            throw new NotFoundException();
        }
        $ext = pathinfo($t['thumbnail_path'], PATHINFO_EXTENSION);
        return new FileResponse($disk->localPath($t['thumbnail_path']), ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'image/png', null, $request, false);
    }

    /** Save a project as a template (workspace template, or marketplace draft for managers). */
    public function storeFromProject(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user, 'editor');
        $data = $this->validate($request, [
            'title' => 'nullable|string|max:200', 'description' => 'nullable|string|max:5000', 'category' => 'nullable|slug',
            'tags' => 'nullable', 'marketplace' => 'nullable|bool', 'is_premium' => 'nullable|bool',
        ]);
        $t = $this->templates->createFromProject($project, $user, $data);
        return $this->json(['data' => $this->templates->present($this->templates->findByUuid($t['uuid']))], 201);
    }

    public function update(Request $request): Response
    {
        $user = $this->user($request);
        $t = $this->templates->findByUuid((string) $request->route('uuid'));
        $data = $this->validate($request, [
            'title' => 'nullable|string|max:200', 'description' => 'nullable|string|max:5000', 'category' => 'nullable|slug',
            'tags' => 'nullable', 'is_premium' => 'nullable|bool', 'is_featured' => 'nullable|bool', 'status' => 'nullable|in:draft,published,archived',
        ]);
        $data = array_intersect_key($data, $request->all());
        return $this->json(['data' => $this->templates->present($this->templates->update($t, $user, $data))]);
    }

    public function newVersion(Request $request): Response
    {
        $user = $this->user($request);
        $t = $this->templates->findByUuid((string) $request->route('uuid'));
        $data = $this->validate($request, ['project' => 'required|uuid', 'changelog' => 'nullable|string|max:500']);
        $project = $this->projects->findForUser($data['project'], $user, 'viewer');
        return $this->json(['data' => $this->templates->present($this->templates->newVersionFromProject($t, $project, $user, $data['changelog'] ?? null))]);
    }

    public function rollback(Request $request): Response
    {
        $user = $this->user($request);
        $t = $this->templates->findByUuid((string) $request->route('uuid'));
        return $this->json(['data' => $this->templates->present($this->templates->rollback($t, $user, (int) $request->route('id')))]);
    }

    public function destroy(Request $request): Response
    {
        $this->templates->delete($this->templates->findByUuid((string) $request->route('uuid')), $this->user($request));
        return $this->json(['data' => ['deleted' => true]]);
    }
}
