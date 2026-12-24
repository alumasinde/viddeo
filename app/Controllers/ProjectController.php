<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Support\Paginator;
use App\Services\ProjectService;

final class ProjectController extends Controller
{
    public function __construct(private ProjectService $projects)
    {
    }

    /** Web: project browser. */
    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $filters = [
            'type' => (string) $request->query('type', ''), 'q' => (string) $request->query('q', ''), 'status' => (string) $request->query('status', 'active'),
            'favourites' => $request->query('favourites') ? 1 : 0, 'shared' => $request->query('shared') ? 1 : 0, 'sort' => (string) $request->query('sort', 'updated'),
        ];
        $page = max(1, (int) $request->query('page', 1));
        $result = $this->projects->list($user, (int) $this->workspace($request)['id'], $filters, $page, 24);
        return $this->view($request, 'projects.index', ['result' => $result, 'filters' => $filters, 'page' => $page, 'perPage' => 24, 'presets' => (array) config('editor.presets', [])]);
    }

    /** Web: opens the right editor for the project. */
    public function edit(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user);
        $document = $this->projects->openDocument($project, $user);
        $template = ProjectService::editorType($project['type']) === 'video' ? 'editor.video' : 'editor.design';
        return $this->view($request, $template, ['project' => $project, 'document' => $document]);
    }

    // ---- JSON API -------------------------------------------------------

    public function apiIndex(Request $request): Response
    {
        $user = $this->user($request);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 24)));
        $result = $this->projects->list($user, (int) $this->workspace($request)['id'], $request->allQuery(), $page, $perPage);
        return $this->json(['data' => array_map([$this, 'present'], $result['items']), 'meta' => ['total' => $result['total'], 'page' => $page, 'per_page' => $perPage]]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, [
            'type' => 'required|in:design,video,presentation,advertisement',
            'title' => 'nullable|string|max:200',
            'preset' => 'nullable|string|max:60',
            'width' => 'nullable|int|between:16,8192',
            'height' => 'nullable|int|between:16,8192',
        ]);
        $project = $this->projects->create($this->user($request), (int) $this->workspace($request)['id'], $data['type'], (string) ($data['title'] ?? ''), $data['preset'] ?? null, $data['width'] ?? null, $data['height'] ?? null);
        return $this->json(['data' => $this->present($project), 'redirect' => '/projects/' . $project['uuid'] . '/edit'], 201);
    }

    public function show(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user);
        return $this->json(['data' => $this->present($project) + [
            'access' => $project['access'], 'revision' => (int) $project['revision'],
            'document' => $this->projects->openDocument($project, $user),
        ]]);
    }

    public function saveDocument(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user, 'editor');
        $body = $request->json();
        $data = \App\Validators\Validator::validate($body, ['revision' => 'required|int', 'document' => 'required|array', 'manual' => 'nullable|bool', 'label' => 'nullable|string|max:120']);
        $result = $this->projects->saveDocument($project, $user, $data['document'], $data['revision'], (bool) ($data['manual'] ?? false), $data['label'] ?? null);
        return $this->json(['data' => $result]);
    }

    public function update(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user, 'editor');
        $data = $this->validate($request, ['title' => 'nullable|string|min:1|max:200', 'description' => 'nullable|string|max:1000', 'visibility' => 'nullable|in:private,workspace,public']);
        $project = $this->projects->update($project, $user, array_filter($data, fn ($v) => $v !== null));
        return $this->json(['data' => $this->present($project)]);
    }

    public function duplicate(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user);
        $copy = $this->projects->duplicate($project, $user, (int) $this->workspace($request)['id']);
        return $this->json(['data' => $this->present($copy)], 201);
    }

    public function favourite(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user);
        return $this->json(['data' => ['favourite' => $this->projects->toggleFavourite($project, $user)]]);
    }

    public function trash(Request $request): Response
    {
        $user = $this->user($request);
        $this->projects->trash($this->projects->findForUser((string) $request->route('uuid'), $user, 'editor'), $user);
        return Response::noContent();
    }

    public function restore(Request $request): Response
    {
        $user = $this->user($request);
        $this->projects->restore($this->projects->findForUser((string) $request->route('uuid'), $user, 'editor'), $user);
        return Response::noContent();
    }

    public function destroy(Request $request): Response
    {
        $user = $this->user($request);
        $this->projects->destroy($this->projects->findForUser((string) $request->route('uuid'), $user, 'editor'), $user);
        return Response::noContent();
    }

    public function versions(Request $request): Response
    {
        $project = $this->projects->findForUser((string) $request->route('uuid'), $this->user($request));
        return $this->json(['data' => $this->projects->versions($project)]);
    }

    public function restoreVersion(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user, 'editor');
        return $this->json(['data' => $this->projects->restoreVersion($project, $user, (int) $request->route('id'))]);
    }

    /** Accepts a client-rendered PNG/JPEG/WebP preview (max 2 MB) for project cards. */
    public function uploadThumbnail(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user, 'editor');
        $data = $request->body();
        if ($data === '' || strlen($data) > 2 * 1024 * 1024) {
            throw \App\Core\Exceptions\ValidationException::withMessage('thumbnail', 'Thumbnail must be a non-empty image under 2 MB.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime] ?? null;
        $info = @getimagesizefromstring($data);
        if ($ext === null || $info === false || $info[0] > 2000 || $info[1] > 2000) {
            throw \App\Core\Exceptions\ValidationException::withMessage('thumbnail', 'Thumbnail must be a PNG, JPEG or WebP image up to 2000px.');
        }
        $path = 'projects/' . $project['uuid'] . '/thumbnail.' . $ext;
        $disk = app(\App\Core\Storage\StorageManager::class)->disk('previews');
        if ($project['thumbnail_path'] && $project['thumbnail_path'] !== $path) {
            $disk->delete($project['thumbnail_path']);
        }
        $disk->put($path, $data);
        $this->projects->setThumbnail((int) $project['id'], $path);
        return Response::noContent();
    }

    public function thumbnail(Request $request): Response
    {
        $project = $this->projects->findForUser((string) $request->route('uuid'), $this->user($request));
        $disk = app(\App\Core\Storage\StorageManager::class)->disk('previews');
        if (!$project['thumbnail_path'] || !$disk->exists($project['thumbnail_path'])) {
            throw new \App\Core\Exceptions\NotFoundException();
        }
        $ext = pathinfo($project['thumbnail_path'], PATHINFO_EXTENSION);
        return new \App\Core\Http\FileResponse($disk->localPath($project['thumbnail_path']), ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'image/png', null, $request, false);
    }

    public function present(array $p): array
    {
        return [
            'uuid' => $p['uuid'], 'type' => $p['type'], 'title' => $p['title'], 'preset' => $p['format_preset'],
            'width' => (int) $p['width'], 'height' => (int) $p['height'], 'duration_ms' => (int) ($p['duration_ms'] ?? 0),
            'visibility' => $p['visibility'], 'status' => $p['status'], 'favourite' => (bool) ($p['is_favourite'] ?? false),
            'thumbnail_url' => !empty($p['thumbnail_path']) ? '/projects/' . $p['uuid'] . '/thumbnail' : null,
            'edit_url' => '/projects/' . $p['uuid'] . '/edit', 'updated_at' => $p['updated_at'], 'created_at' => $p['created_at'],
        ];
    }
}
