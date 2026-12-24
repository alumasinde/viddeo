<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\FileResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Storage\StorageManager;
use App\Services\Media\MediaService;

final class MediaController extends Controller
{
    public function __construct(private MediaService $media, private StorageManager $storage)
    {
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $wsId = (int) $this->workspace($request)['id'];
        $filters = ['kind' => (string) $request->query('kind', ''), 'q' => (string) $request->query('q', ''), 'folder' => (string) $request->query('folder', '')];
        $page = max(1, (int) $request->query('page', 1));
        return $this->view($request, 'media.index', [
            'result' => $this->media->list($user, $wsId, $filters, $page, 40), 'filters' => $filters, 'page' => $page, 'perPage' => 40,
            'folders' => $this->media->folders($wsId), 'chunkSize' => (int) config('storage.uploads.chunk_size'),
        ]);
    }

    public function apiIndex(Request $request): Response
    {
        $user = $this->user($request);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 40)));
        $result = $this->media->list($user, (int) $this->workspace($request)['id'], $request->allQuery(), $page, $perPage);
        return $this->json(['data' => $result['items'], 'meta' => ['total' => $result['total'], 'page' => $page, 'per_page' => $perPage]]);
    }

    public function upload(Request $request): Response
    {
        $file = $request->file('file');
        if ($file === null) {
            throw ValidationException::withMessage('file', 'No file was uploaded.');
        }
        $source = in_array($request->input('source'), ['recording', 'upload'], true) ? (string) $request->input('source') : 'upload';
        $asset = $this->media->upload($this->user($request), (int) $this->workspace($request)['id'], $file, $request->input('folder') ?: null, $source);
        return $this->json(['data' => $this->media->present($asset)], 201);
    }

    public function startUpload(Request $request): Response
    {
        $data = $this->validate($request, ['name' => 'required|string|max:255', 'size' => 'required|int|min:1', 'folder' => 'nullable|uuid']);
        return $this->json(['data' => $this->media->startChunked($this->user($request), (int) $this->workspace($request)['id'], $data['name'], $data['size'], $data['folder'] ?? null)], 201);
    }

    public function uploadStatus(Request $request): Response
    {
        return $this->json(['data' => $this->media->uploadStatus($this->user($request), (string) $request->route('uuid'))]);
    }

    public function putChunk(Request $request): Response
    {
        return $this->json(['data' => $this->media->putChunk($this->user($request), (string) $request->route('uuid'), (int) $request->route('index'), $request->body())]);
    }

    public function completeUpload(Request $request): Response
    {
        $asset = $this->media->completeChunked($this->user($request), (string) $request->route('uuid'));
        return $this->json(['data' => $this->media->present($asset)], 201);
    }

    public function show(Request $request): Response
    {
        $asset = $this->media->findForUser((string) $request->route('uuid'), $this->user($request));
        return $this->json(['data' => $this->media->present($asset)]);
    }

    public function update(Request $request): Response
    {
        $data = $this->validate($request, ['name' => 'required|string|min:1|max:255']);
        $user = $this->user($request);
        $asset = $this->media->findForUser((string) $request->route('uuid'), $user);
        $this->media->rename($asset, $user, $data['name']);
        return $this->json(['data' => $this->media->present($this->media->findForUser($asset['uuid'], $user))]);
    }

    public function destroy(Request $request): Response
    {
        $user = $this->user($request);
        $this->media->delete($this->media->findForUser((string) $request->route('uuid'), $user), $user);
        return Response::noContent();
    }

    public function createFolder(Request $request): Response
    {
        $data = $this->validate($request, ['name' => 'required|string|min:1|max:120', 'parent' => 'nullable|uuid']);
        return $this->json(['data' => $this->media->createFolder($this->user($request), (int) $this->workspace($request)['id'], $data['name'], $data['parent'] ?? null)], 201);
    }

    /** Streams the original, thumbnail, proxy or waveform after an access check. */
    public function file(Request $request): Response
    {
        $asset = $this->media->findForUser((string) $request->route('uuid'), $this->user($request));
        $variant = (string) $request->route('variant');
        [$disk, $path, $mime] = match ($variant) {
            'file' => [$asset['storage_disk'], $asset['storage_path'], $asset['mime_type']],
            'thumbnail' => ['previews', $asset['thumbnail_path'], 'image/jpeg'],
            'proxy' => ['previews', $asset['proxy_path'], 'video/mp4'],
            'waveform' => ['previews', $asset['waveform_path'], 'application/json'],
            default => throw new NotFoundException(),
        };
        if ($path === null) {
            throw new NotFoundException();
        }
        $local = $this->storage->disk($disk)->localPath($path);
        if (!is_file($local)) {
            throw new NotFoundException();
        }
        return new FileResponse($local, $mime, $request->query('download') ? $asset['original_name'] : null, $request);
    }
}
